<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\LaborRules\OccurrenceRules;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Consultas administrativas paginadas, filtradas e estritamente escopadas para a
 * Central Unificada de Ocorrências. Nunca executa apuração de jornada na listagem
 * nem seleciona ou pesquisa campos clínicos/cifrados.
 */
final class OccurrenceQueryService
{
    /** @var array<string, list<string>> */
    public const GROUPS = [
        'vacation' => ['vacation'],
        'certificates' => ['certificate', 'partial_certificate', 'certificate_period'],
        'rest' => ['compensatory_rest'],
        'leaves' => ['legal_leave', 'maternity_leave', 'paternity_leave', 'unpaid_leave'],
        'absences' => ['health_leave', 'assignment', 'administrative_leave'],
    ];

    /** @var array<string, string> */
    public const GROUP_LABELS = [
        'vacation' => 'Férias',
        'certificates' => 'Atestados',
        'rest' => 'Folgas compensatórias',
        'leaves' => 'Licenças',
        'absences' => 'Afastamentos',
    ];

    /** @var array<string, string> */
    public const WARNING_LABELS = [
        'overlap' => 'Sobreposição com outra ocorrência ativa',
        'active_shift' => 'Plantão ativo na data (mantido sem cancelamento automático)',
        'punch' => 'Marcações registradas no período exigem conciliação',
        'treatment' => 'Tratamento de ponto concorrente exige conciliação',
        'normative_pending' => 'Pendência normativa (perfil, vigência ou fundamento)',
        'act_required' => 'Referência a ato administrativo ou portaria obrigatória',
        'clt_vacation_start_window' => 'Início de férias nos 2 dias anteriores a feriado ou DSR (CLT Art. 134, § 3º)',
        'compensatory_origin_invalid' => 'Origem compensatória indisponível, incompatível ou já quitada',
        'compensatory_duplicate' => 'Crédito compensatório já vinculado a outra ocorrência ativa',
        'compensatory_policy_invalid' => 'Política de compensação ausente ou sem fundamento normativo válido',
        'compensatory_expired' => 'Crédito compensatório expirado ou fora da vigência',
        'compensatory_insufficient_balance' => 'Saldo disponível insuficiente para a folga compensatória',
        'compensatory_schedule_mismatch' => 'Jornada prevista incompatível ou sem expediente na data',
    ];

    public function __construct(
        private SectorScopeService $scope,
        private OccurrencePrivacyService $privacy,
    ) {}

    public static function subtypeLabel(string $subtype): string
    {
        return (OccurrenceRules::TYPES + OccurrenceRules::SUBTYPES)[$subtype] ?? $subtype;
    }

    public static function groupForSubtype(string $subtype): string
    {
        foreach (self::GROUPS as $group => $subtypes) {
            if (in_array($subtype, $subtypes, true)) {
                return $group;
            }
        }

        return 'absences';
    }

    public static function warningLabel(string $code): string
    {
        return self::WARNING_LABELS[$code] ?? $code;
    }

    /**
     * Listagem paginada priorizando pendências e conflitos, sem N+1 e sem campos clínicos.
     *
     * @param  array{search?:string, competence?:string, sector_id?:int|string|null, modality?:string, status?:string}  $filters
     */
    public function paginate(User $actor, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->baseScopedQuery($actor, $filters);
        $hasWarningsSql = $this->hasWarningsSql($query);

        $query = $query
            ->select([
                'employee_occurrences.id',
                'employee_occurrences.employee_id',
                'employee_occurrences.category',
                'employee_occurrences.subtype',
                'employee_occurrences.status',
                'employee_occurrences.version',
                'employee_occurrences.start_date',
                'employee_occurrences.end_date',
                'employee_occurrences.starts_at_local',
                'employee_occurrences.ends_at_local',
                'employee_occurrences.timezone',
                'employee_occurrences.days_count',
                'employee_occurrences.work_impact_mode',
                'employee_occurrences.public_summary',
                'employee_occurrences.has_sensitive_medical_data',
                'employee_occurrences.warnings',
                'employee_occurrences.replaces_occurrence_id',
                'employee_occurrences.work_time_settlement_id',
                'employee_occurrences.compensated_minutes',
                'employee_occurrences.requested_by',
                'employee_occurrences.approved_by',
                'employee_occurrences.decided_at',
                'employee_occurrences.created_at',
            ])
            ->with([
                'employee:id,user_id,sector_id,registration_number,legal_regime',
                'employee.user:id,name',
                'employee.sector:id,name',
            ])
            ->withExists('replacement')
            ->withExists([
                'revisions as actor_edited' => fn (Builder $q) => $q->where('action', 'edit')->where('actor_id', $actor->id),
            ])
            ->orderByRaw("CASE WHEN employee_occurrences.status = 'pending' THEN 0 ELSE 1 END ASC")
            ->orderByRaw("CASE WHEN {$hasWarningsSql} THEN 0 ELSE 1 END ASC")
            ->orderByDesc('employee_occurrences.start_date')
            ->orderByDesc('employee_occurrences.id');

        $paginator = $query->paginate(max(5, min(50, $perPage)));
        $paginator->through(fn (EmployeeOccurrence $item) => $this->formatListRow($actor, $item));

        return $paginator;
    }

    /**
     * Contadores compactos em consulta única para o recorte atual (ignorando filtro de situação).
     *
     * @param  array{search?:string, competence?:string, sector_id?:int|string|null, modality?:string}  $filters
     * @return array{total:int, pending:int, conflicts:int, approved:int}
     */
    public function summaryCounts(User $actor, array $filters = []): array
    {
        $scoped = $this->baseScopedQuery($actor, array_merge($filters, ['status' => 'all']));
        $hasWarningsSql = $this->hasWarningsSql($scoped);
        $row = $scoped->selectRaw("
            COUNT(*) as total_count,
            SUM(CASE WHEN employee_occurrences.status = 'pending' THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN employee_occurrences.status IN ('pending', 'approved') AND ({$hasWarningsSql}) THEN 1 ELSE 0 END) as conflict_count,
            SUM(CASE WHEN employee_occurrences.status = 'approved' THEN 1 ELSE 0 END) as approved_count
        ")->first();

        return [
            'total' => (int) ($row->total_count ?? 0),
            'pending' => (int) ($row->pending_count ?? 0),
            'conflicts' => (int) ($row->conflict_count ?? 0),
            'approved' => (int) ($row->approved_count ?? 0),
        ];
    }

    /** @return Collection<int, Sector> */
    public function availableSectors(User $actor): Collection
    {
        $this->assertStaff($actor);
        $query = Sector::query()->select(['id', 'name'])->orderBy('name');
        if ($actor->isManager()) {
            $ids = $this->scope->managedSectorIds($actor);
            if ($ids === []) {
                return collect();
            }
            $query->whereIn('id', $ids);
        }

        return $query->get();
    }

    /**
     * Busca paginada/limitada de servidores no escopo autorizado (carregada sob demanda no formulário).
     *
     * @return list<array{id:int, name:string, registration_number:string, sector_name:string, legal_regime:string}>
     */
    public function searchEmployees(User $actor, string $term = '', int $limit = 15): array
    {
        $this->assertStaff($actor);

        $query = Employee::query()
            ->select(['employees.id', 'employees.user_id', 'employees.sector_id', 'employees.registration_number', 'employees.legal_regime'])
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->with(['user:id,name', 'sector:id,name'])
            ->whereNull('users.deleted_at');

        if ($actor->isManager()) {
            $ids = $this->scope->managedSectorIds($actor);
            if ($ids === []) {
                return [];
            }
            $query->whereIn('employees.sector_id', $ids);
        }

        $clean = trim($term);
        if ($clean !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $clean).'%';
            $query->where(fn (Builder $q) => $q
                ->where('users.name', 'like', $like)
                ->orWhere('employees.registration_number', 'like', $like));
        }

        return $query->orderBy('users.name')
            ->limit(max(1, min(25, $limit)))
            ->get()
            ->map(fn (Employee $emp) => [
                'id' => (int) $emp->id,
                'name' => (string) ($emp->user?->name ?? 'Servidor #'.$emp->id),
                'registration_number' => (string) ($emp->registration_number ?? '—'),
                'sector_name' => (string) ($emp->sector?->name ?? 'Sem setor'),
                'legal_regime' => $emp->legal_regime?->label() ?? 'Não informado',
            ])
            ->values()
            ->all();
    }

    /**
     * Créditos compensatórios elegíveis para seleção no formulário (somente para o vínculo autorizado).
     *
     * @return list<array{id:string, minutes:int, formatted_minutes:string, reference_period:string, operation_date:string, origin_label:string}>
     */
    public function eligibleCompensatoryCredits(User $actor, int $employeeId, ?string $ignoreOccurrenceId = null): array
    {
        $this->assertStaff($actor);
        $employee = Employee::with('sector')->findOrFail($employeeId);
        if (! $this->scope->canManageEmployee($actor, $employee)) {
            throw new AuthorizationException;
        }

        $boundIds = EmployeeOccurrence::where('employee_id', $employee->id)
            ->whereNotNull('work_time_settlement_id')
            ->whereIn('status', [TreatmentEventStatus::Pending, TreatmentEventStatus::Approved])
            ->when($ignoreOccurrenceId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreOccurrenceId))
            ->pluck('work_time_settlement_id')
            ->all();

        return WorkTimeSettlement::query()
            ->where('employee_id', $employee->id)
            ->where('settlement_type', WorkTimeSettlementType::TimeOffCompensation)
            ->whereIn('status', [WorkTimeSettlementStatus::Approved, WorkTimeSettlementStatus::AwaitingExecution])
            ->whereNull('executed_at')
            ->whereNull('cancelled_at')
            ->whereNull('reversal_of_id')
            ->where('minutes', '>', 0)
            ->when($boundIds !== [], fn (Builder $q) => $q->whereNotIn('id', $boundIds))
            ->whereDoesntHave('discharge')
            ->whereDoesntHave('reversals')
            ->orderBy('operation_date')
            ->limit(30)
            ->get(['id', 'minutes', 'reference_period', 'operation_date', 'origin_type', 'document_reference'])
            ->map(fn (WorkTimeSettlement $s) => [
                'id' => $s->id,
                'minutes' => (int) $s->minutes,
                'formatted_minutes' => $s->formattedMinutes(),
                'reference_period' => (string) $s->reference_period,
                'operation_date' => $s->operation_date->format('d/m/Y'),
                'origin_label' => $s->origin_type?->label() ?? 'Crédito autorizado',
            ])
            ->values()
            ->all();
    }

    /**
     * Detalhes administrativos e histórico auditável (sem incorporar conteúdo clínico no estado Livewire).
     *
     * @return array<string, mixed>
     */
    public function inspectDetail(User $actor, string $id): array
    {
        $this->assertStaff($actor);
        $summary = $this->privacy->summary($actor, $id);
        $historyRaw = $this->privacy->history($actor, $id);
        $accessInfo = $this->privacy->protectedAccessInfo($actor, $id);

        $record = EmployeeOccurrence::select([
            'id', 'employee_id', 'category', 'subtype', 'status', 'version', 'start_date', 'end_date',
            'starts_at_local', 'ends_at_local', 'timezone', 'days_count', 'work_impact_mode',
            'public_summary', 'has_sensitive_medical_data', 'warnings', 'replaces_occurrence_id',
            'work_time_settlement_id', 'compensated_minutes', 'requested_by', 'approved_by', 'decided_at',
        ])->with([
            'employee:id,user_id,sector_id,registration_number,legal_regime',
            'employee.user:id,name',
            'employee.sector:id,name',
        ])->withExists('replacement')
            ->withExists([
                'revisions as actor_edited' => fn (Builder $q) => $q->where('action', 'edit')->where('actor_id', $actor->id),
            ])
            ->findOrFail($id);

        $actorIds = array_values(array_unique(array_filter(array_column($historyRaw, 'actor_id'))));
        $actorNames = $actorIds !== []
            ? User::withTrashed()->whereIn('id', $actorIds)->pluck('name', 'id')->all()
            : [];

        $actionLabels = [
            'request' => 'Solicitação registrada',
            'edit' => 'Pendência editada',
            'approve' => 'Aprovada',
            'reject' => 'Recusada',
            'cancel' => 'Cancelada',
            'revoke' => 'Revogada',
        ];

        $history = array_map(fn (array $rev) => [
            'version' => (int) $rev['version'],
            'action' => (string) $rev['action'],
            'action_label' => $actionLabels[$rev['action']] ?? $rev['action'],
            'status' => (string) $rev['status'],
            'actor_name' => $actorNames[$rev['actor_id']] ?? 'Usuário #'.$rev['actor_id'],
            'created_at' => CarbonImmutable::parse($rev['created_at'])->format('d/m/Y H:i'),
        ], $historyRaw);

        $row = $this->formatListRow($actor, $record);

        return array_merge($row, [
            'summary' => $summary,
            'work_impact_mode' => $record->work_impact_mode,
            'replaces_occurrence_id' => $record->replaces_occurrence_id,
            'work_time_settlement_id' => $record->work_time_settlement_id,
            'compensated_minutes' => $record->compensated_minutes,
            'timezone' => $record->timezone,
            'history' => $history,
            'can_view_details' => $accessInfo['can_view_details'],
            'has_attachment' => $accessInfo['has_attachment'],
            'has_sensitive_medical_data' => $accessInfo['has_sensitive_medical_data'],
            'can_edit_content' => $actor->id === (int) $record->requested_by,
        ]);
    }

    /**
     * @param  array{search?:string, competence?:string, sector_id?:int|string|null, modality?:string, status?:string}  $filters
     */
    private function baseScopedQuery(User $actor, array $filters): Builder
    {
        $this->assertStaff($actor);

        $query = EmployeeOccurrence::query()
            ->whereHas('employee', function (Builder $empQuery) use ($actor, $filters): void {
                if ($actor->isManager()) {
                    $managedIds = $this->scope->managedSectorIds($actor);
                    if ($managedIds === []) {
                        $empQuery->whereRaw('1 = 0');

                        return;
                    }
                    $empQuery->whereIn('sector_id', $managedIds);
                }

                $sectorId = ! empty($filters['sector_id']) ? (int) $filters['sector_id'] : null;
                if ($sectorId !== null) {
                    if ($actor->isManager() && ! $this->scope->canManageSector($actor, $sectorId)) {
                        $empQuery->whereRaw('1 = 0');

                        return;
                    }
                    $empQuery->where('sector_id', $sectorId);
                }

                $search = trim((string) ($filters['search'] ?? ''));
                if ($search !== '') {
                    $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                    $empQuery->where(function (Builder $sq) use ($like): void {
                        $sq->where('registration_number', 'like', $like)
                            ->orWhereHas('user', fn (Builder $uq) => $uq->where('name', 'like', $like));
                    });
                }
            });

        $competence = trim((string) ($filters['competence'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}$/', $competence)) {
            $start = CarbonImmutable::parse($competence.'-01', 'UTC');
            $end = $start->endOfMonth();
            $query->where('employee_occurrences.start_date', '<=', $end->toDateString())
                ->where('employee_occurrences.end_date', '>=', $start->toDateString());
        }

        $modality = trim((string) ($filters['modality'] ?? ''));
        if ($modality !== '' && $modality !== 'all') {
            if (isset(self::GROUPS[$modality])) {
                $query->whereIn('employee_occurrences.subtype', self::GROUPS[$modality]);
            } elseif (isset((OccurrenceRules::TYPES + OccurrenceRules::SUBTYPES)[$modality])) {
                $query->where('employee_occurrences.subtype', $modality);
            }
        }

        $status = trim((string) ($filters['status'] ?? 'all'));
        if ($status === 'conflicts') {
            $query->whereIn('employee_occurrences.status', [TreatmentEventStatus::Pending, TreatmentEventStatus::Approved])
                ->whereRaw($this->hasWarningsSql($query));
        } elseif ($status !== '' && $status !== 'all') {
            $enum = TreatmentEventStatus::tryFrom($status);
            if ($enum !== null) {
                $query->where('employee_occurrences.status', $enum->value);
            }
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function formatListRow(User $actor, EmployeeOccurrence $item): array
    {
        $employee = $item->employee;
        $isOwner = $employee && (int) $employee->user_id === (int) $actor->id;
        $isRequester = (int) $item->requested_by === (int) $actor->id;
        $actorEdited = (bool) ($item->getAttribute('actor_edited') ?? false);
        $hasReplacement = (bool) ($item->getAttribute('replacement_exists') ?? false);
        $statusVal = $item->status instanceof TreatmentEventStatus ? $item->status->value : (string) $item->status;
        $warnings = is_array($item->warnings) ? $item->warnings : [];

        $canDecide = ! $isOwner && ! $isRequester && ! $actorEdited;
        $isPending = $statusVal === TreatmentEventStatus::Pending->value;
        $isApproved = $statusVal === TreatmentEventStatus::Approved->value;
        $isRevoked = $statusVal === TreatmentEventStatus::Revoked->value;

        $hasWindow = $item->subtype === 'partial_certificate'
            || ($item->subtype === 'compensatory_rest'
                && CompensatoryRestService::hasExplicitWindow($item->start_date, $item->starts_at_local, $item->ends_at_local));

        $windowLabel = $hasWindow
            ? sprintf('%s – %s', substr($item->starts_at_local, 11, 5), substr($item->ends_at_local, 11, 5))
            : null;

        return [
            'id' => $item->id,
            'employee_id' => (int) $item->employee_id,
            'employee_name' => (string) ($employee?->user?->name ?? 'Servidor #'.$item->employee_id),
            'registration_number' => (string) ($employee?->registration_number ?? '—'),
            'sector_name' => (string) ($employee?->sector?->name ?? 'Sem setor'),
            'legal_regime' => $employee?->legal_regime?->label() ?? 'Não informado',
            'subtype' => $item->subtype,
            'subtype_label' => self::subtypeLabel($item->subtype),
            'group' => self::groupForSubtype($item->subtype),
            'group_label' => self::GROUP_LABELS[self::groupForSubtype($item->subtype)] ?? 'Ocorrência',
            'public_summary' => $item->public_summary,
            'status' => $statusVal,
            'status_label' => match ($statusVal) {
                'pending' => 'Pendente',
                'approved' => 'Aprovada',
                'rejected' => 'Recusada',
                'cancelled' => 'Cancelada',
                'revoked' => 'Revogada',
                default => $statusVal,
            },
            'version' => (int) $item->version,
            'start_date' => $item->start_date,
            'end_date' => $item->end_date,
            'period_label' => $item->start_date === $item->end_date
                ? CarbonImmutable::parse($item->start_date)->format('d/m/Y')
                : sprintf('%s a %s', CarbonImmutable::parse($item->start_date)->format('d/m/Y'), CarbonImmutable::parse($item->end_date)->format('d/m/Y')),
            'days_count' => (int) $item->days_count,
            'window_label' => $windowLabel,
            'starts_at_time' => $hasWindow ? substr($item->starts_at_local, 11, 5) : '',
            'ends_at_time' => $hasWindow ? substr($item->ends_at_local, 11, 5) : '',
            'compensated_minutes' => $item->compensated_minutes,
            'work_time_settlement_id' => $item->work_time_settlement_id,
            'warnings' => $warnings,
            'warning_labels' => array_map(fn (string $code) => self::warningLabel($code), $warnings),
            'has_warnings' => $warnings !== [],
            'can_edit' => $isPending,
            'can_approve' => $isPending && $canDecide,
            'can_reject' => $isPending && $canDecide,
            'can_cancel' => $isPending,
            'can_revoke' => $isApproved && $canDecide,
            'can_replace' => $isRevoked && ! $hasReplacement,
        ];
    }

    private function hasWarningsSql(Builder $query): string
    {
        return match ($query->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => 'employee_occurrences.warnings IS NOT NULL AND JSON_LENGTH(employee_occurrences.warnings) > 0',
            default => 'employee_occurrences.warnings IS NOT NULL AND json_valid(employee_occurrences.warnings) AND json_array_length(employee_occurrences.warnings) > 0',
        };
    }

    private function assertStaff(User $actor): void
    {
        if ($actor->trashed() || $actor->isAuditor() || (! $actor->isAdmin() && ! $actor->isManager())) {
            throw new AuthorizationException;
        }
    }
}
