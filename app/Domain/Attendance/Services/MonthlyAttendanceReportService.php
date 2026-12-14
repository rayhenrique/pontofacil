<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Enums\AttendanceReviewStatus;
use App\Enums\UserRole;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\MonthlyAttendanceReportLog;
use App\Models\MonthlyAttendanceReview;
use App\Models\PunchEvent;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkScheduleAssignment;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

class MonthlyAttendanceReportService
{
    /**
     * Avalia se a emissão síncrona de prévia consolidada em competência aberta
     * excede o orçamento operacional calibrado pelos benchmarks em MySQL/InnoDB.
     * Competências fechadas (via snapshots) e consultas individuais nunca são bloqueadas.
     *
     * @param  array{establishment_id?: ?int, sector_id?: ?int, employee_id?: ?int, unassigned?: bool}  $filters
     * @return array{blocked: bool, is_closed: bool, employees_count: int, punches_count: int, estimated_seconds: float, budget_seconds: int, message: ?string}
     */
    public function assessOpenConsolidationScope(int $year, int $month, User $actor, array $filters = []): array
    {
        $budgetSeconds = (int) config('reports.open_consolidation.sync_budget_seconds', 25);
        $closedPeriod = ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod !== null && $closedPeriod->status === 'closed';

        $establishmentId = ! empty($filters['establishment_id']) ? (int) $filters['establishment_id'] : null;
        $sectorId = ! empty($filters['sector_id']) ? (int) $filters['sector_id'] : null;
        $employeeId = ! empty($filters['employee_id']) ? (int) $filters['employee_id'] : null;
        $unassigned = (bool) ($filters['unassigned'] ?? false);

        $scopeService = app(SectorScopeService::class);
        $managedSectorIds = $actor->role === UserRole::Manager
            ? $scopeService->managedSectorIds($actor)
            : null;

        $scopeService->validateReportFilters($actor, $establishmentId, $sectorId, $employeeId);
        if ($unassigned && (! $actor->isAdmin() || $sectorId !== null)) {
            throw new AuthorizationException('Filtro Sem Setor não autorizado.');
        }

        if ($isClosed || $employeeId !== null || $budgetSeconds <= 0) {
            return [
                'blocked' => false,
                'is_closed' => $isClosed,
                'employees_count' => 0,
                'punches_count' => 0,
                'estimated_seconds' => 0.0,
                'budget_seconds' => $budgetSeconds,
                'message' => null,
            ];
        }

        $scopedQuery = $this->scopedEmployeesQuery($actor, $establishmentId, $sectorId, null, $managedSectorIds, $unassigned);
        $employeesCount = (clone $scopedQuery)->count();

        $msPerEmployee = max(0.0, (float) config('reports.open_consolidation.ms_per_employee', 17.0));
        $msPerPunch = max(0.0, (float) config('reports.open_consolidation.ms_per_punch', 1.0));
        $minEmployeesForPunchCheck = max(1, (int) config('reports.open_consolidation.min_employees_for_punch_check', 100));
        $budgetMs = $budgetSeconds * 1000.0;
        $baseEmployeeMs = $employeesCount * $msPerEmployee;

        if ($baseEmployeeMs <= $budgetMs && $employeesCount < $minEmployeesForPunchCheck) {
            return [
                'blocked' => false,
                'is_closed' => false,
                'employees_count' => $employeesCount,
                'punches_count' => 0,
                'estimated_seconds' => round($baseEmployeeMs / 1000.0, 1),
                'budget_seconds' => $budgetSeconds,
                'message' => null,
            ];
        }

        $start = Carbon::createFromDate($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth()->endOfDay();

        $punchesCount = PunchEvent::query()
            ->whereIn('employee_id', (clone $scopedQuery)->select('employees.id'))
            ->where('occurred_at_local', '>=', $start)
            ->where('occurred_at_local', '<=', $end)
            ->count();

        $estimatedMs = $baseEmployeeMs + ($punchesCount * $msPerPunch);
        $estimatedSeconds = round($estimatedMs / 1000.0, 1);

        if ($estimatedMs <= $budgetMs) {
            return [
                'blocked' => false,
                'is_closed' => false,
                'employees_count' => $employeesCount,
                'punches_count' => $punchesCount,
                'estimated_seconds' => $estimatedSeconds,
                'budget_seconds' => $budgetSeconds,
                'message' => null,
            ];
        }

        $guidance = ($sectorId === null && ! $unassigned)
            ? 'Filtre por setor ou estabelecimento para emitir a prévia provisória com segurança, ou realize o fechamento formal da competência para emitir o consolidado geral via snapshots.'
            : 'Filtre por servidor específico para emitir a prévia provisória, ou realize o fechamento formal da competência para emitir o consolidado completo via snapshots.';

        return [
            'blocked' => true,
            'is_closed' => false,
            'employees_count' => $employeesCount,
            'punches_count' => $punchesCount,
            'estimated_seconds' => $estimatedSeconds,
            'budget_seconds' => $budgetSeconds,
            'message' => sprintf(
                'Prévia consolidada em aberto acima do limite operacional síncrono (%ds): o recorte atual reúne %d servidores e %d marcações (estimativa ~%.1fs). %s',
                $budgetSeconds,
                $employeesCount,
                $punchesCount,
                $estimatedSeconds,
                $guidance
            ),
        ];
    }

    /**
     * Resolve todos os dados do relatório mensal consolidado de frequência.
     * Na competência fechada, lê ESTRITAMENTE dos snapshots congelados imutáveis.
     * Na competência aberta, realiza a apuração preliminar ao vivo, identificada como Provisória.
     *
     * @param  array{establishment_id?: ?int, sector_id?: ?int, employee_id?: ?int, unassigned?: bool}  $filters
     */
    public function getReportData(int $year, int $month, User $actor, array $filters = []): array
    {
        $closedPeriod = ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod && $closedPeriod->status === 'closed';

        $establishmentId = ! empty($filters['establishment_id']) ? (int) $filters['establishment_id'] : null;
        $sectorId = ! empty($filters['sector_id']) ? (int) $filters['sector_id'] : null;
        $employeeId = ! empty($filters['employee_id']) ? (int) $filters['employee_id'] : null;
        $unassigned = $filters['unassigned'] ?? false;

        $scopeService = app(SectorScopeService::class);

        // Validação de Escopo / Permissão para Gestores
        $managedSectorIds = null;
        if ($actor->role === UserRole::Manager) {
            $managedSectorIds = $scopeService->managedSectorIds($actor);
        }

        $scopeService->validateReportFilters($actor, $establishmentId, $sectorId, $employeeId);
        if ($unassigned && (! $actor->isAdmin() || $sectorId !== null)) {
            throw new AuthorizationException('Filtro Sem Setor não autorizado.');
        }

        if ($isClosed) {
            return $this->resolveFromClosedSnapshots(
                closedPeriod: $closedPeriod,
                year: $year,
                month: $month,
                actor: $actor,
                establishmentId: $establishmentId,
                sectorId: $sectorId,
                employeeId: $employeeId,
                managedSectorIds: $managedSectorIds,
                unassigned: $unassigned,
            );
        }

        return $this->resolveFromLiveApuracao(
            year: $year,
            month: $month,
            actor: $actor,
            establishmentId: $establishmentId,
            sectorId: $sectorId,
            employeeId: $employeeId,
            managedSectorIds: $managedSectorIds,
            unassigned: $unassigned,
        );
    }

    /**
     * Resolve a apuração consolidada de competência fechada usando exclusivamente snapshots.
     */
    protected function resolveFromClosedSnapshots(
        ClosedPeriod $closedPeriod,
        int $year,
        int $month,
        User $actor,
        ?int $establishmentId,
        ?int $sectorId,
        ?int $employeeId,
        ?array $managedSectorIds,
        bool $unassigned,
    ): array {
        $company = CurrentCompany::get();
        if ($actor->trashed() || (! $actor->isAdmin() && ! $actor->isManager())) {
            throw new AuthorizationException('Acesso não autorizado.');
        }

        // Lotação e apuração vêm da população congelada. Consulte o cadastro atual só para snapshots legados.
        $hasSnapshots = false;
        $rows = [];
        $totals = $this->initializeTotals();
        $reviewService = app(MonthlyAttendanceReviewService::class);
        $snapshotQuery = $closedPeriod->currentSnapshots()->getQuery();

        foreach ((clone $snapshotQuery)->select(['id', 'employee_id', 'employee_snapshot'])->lazyById(100)->chunk(100) as $snapshots) {
            $hasSnapshots = true;
            $legacyIds = $snapshots->filter(fn ($snap) => ! array_key_exists('sector_id', $snap->employee_snapshot ?? []))->pluck('employee_id');
            $currentSectorsByEmployee = $legacyIds->isEmpty()
                ? collect()
                : Employee::whereIntegerInRaw('id', $legacyIds)->pluck('sector_id', 'id');

            $visible = [];
            foreach ($snapshots as $snap) {
                $empData = $snap->employee_snapshot ?? [];

                // Lotação congelada; reserva para snapshots legados.
                $frozenSectorId = isset($empData['sector_id']) && $empData['sector_id'] !== null
                    ? (int) $empData['sector_id']
                    : null;
                $frozenEstablishmentId = isset($empData['establishment_id']) && $empData['establishment_id'] !== null
                    ? (int) $empData['establishment_id']
                    : null;

                if (! array_key_exists('sector_id', $empData)) {
                    $frozenSectorId = $currentSectorsByEmployee->get($snap->employee_id);
                }

                // Escopo histórico explícito: sem lotação verificável, fora do alcance.
                if ($managedSectorIds !== null && ! in_array($frozenSectorId, $managedSectorIds, true)) {
                    continue;
                }

                if ($establishmentId && $frozenEstablishmentId != $establishmentId) {
                    continue;
                }

                if ($sectorId && $frozenSectorId != $sectorId) {
                    continue;
                }

                if ($unassigned && $frozenSectorId !== null) {
                    continue;
                }

                if ($employeeId && $snap->employee_id != $employeeId) {
                    continue;
                }

                $visible[$snap->id] = $frozenSectorId;
            }

            if ($visible === []) {
                continue;
            }

            $visibleSnapshots = (clone $snapshotQuery)->whereIn('id', array_keys($visible))->orderBy('id')->get([
                'id', 'employee_id', 'employee_snapshot', 'schedule_snapshot', 'shifts_snapshot',
                'journey_snapshot', 'treatment_snapshot', 'occurrence_snapshot',
            ]);
            $reviews = MonthlyAttendanceReview::with('reviewer:id,name')
                ->where('year', $year)->where('month', $month)
                ->whereIntegerInRaw('employee_id', $visibleSnapshots->pluck('employee_id'))->get()->keyBy('employee_id');

            foreach ($visibleSnapshots as $snap) {
                $frozenSectorId = $visible[$snap->id];
                $empData = $snap->employee_snapshot ?? [];
                $review = $reviews->get($snap->employee_id);

                $schedData = $snap->schedule_snapshot ?? [];
                $shiftsData = $snap->shifts_snapshot ?? [];
                $journeys = $snap->journey_snapshot ?? [];
                $treatments = $snap->treatment_snapshot ?? [];
                $approvedOccurrencesCount = is_array($snap->occurrence_snapshot) ? count($snap->occurrence_snapshot) : 0;

                $summary = $reviewService->summarizeClosedJourneys($journeys, $review);

                $reviewStatus = $review?->status ?? AttendanceReviewStatus::Pending;

                $row = [
                    'employee_id' => $snap->employee_id,
                    'sector_id' => $frozenSectorId,
                    'name' => $empData['name'] ?? 'Servidor #'.$snap->employee_id,
                    'registration_number' => $empData['registration_number'] ?? '—',
                    'cpf' => $empData['cpf'] ?? '—',
                    'legal_regime' => $empData['legal_regime'] ?? 'CLT',
                    'job_title' => $empData['job_title'] ?? 'Não informado',
                    'department' => $empData['department'] ?? 'Geral',
                    'establishment_name' => $empData['establishment_name'] ?? 'Sede',
                    'schedule_name' => $schedData['name'] ?? 'Padrão',
                    'schedule_modality' => $schedData['modality'] ?? $schedData['type'] ?? 'Semanal',
                    ...$summary,
                    'shifts_count' => count($shiftsData),
                    'treatments_count' => count($treatments),
                    'approved_occurrences_count' => $approvedOccurrencesCount,
                    'review_status' => $reviewStatus,
                    'review_status_label' => $reviewStatus->label(),
                    'reservation_notes' => $review?->reservation_notes,
                    'reviewed_by_name' => $review?->reviewer?->name,
                    'reviewed_at' => $review?->reviewed_at,
                    'history_unavailable' => false,
                ];

                $rows[] = $row;
                $this->accumulateTotals($totals, $row);
            }
        }

        // Servidores atuais com vestígios na competência mas sem snapshot:
        // histórico indisponível, sem inventar horas ou aprovação.
        $candidates = $this->scopedEmployeesQuery($actor, null, $sectorId, $employeeId, $managedSectorIds, $unassigned)
            ->whereNotIn('id', (clone $snapshotQuery)->select('employee_id'));

        // Sem snapshot, não há estabelecimento congelado para atender ao filtro.
        $candidateChunks = $establishmentId ? [] : $candidates->lazyById(100)->chunk(100);
        foreach ($candidateChunks as $chunk) {
            $candidates = $chunk->collect();
            $tracedIds = $this->tracedEmployeeIds(
                $candidates->map(fn (Employee $employee) => $employee->id)->all(),
                $year,
                $month
            );
            if ($tracedIds === []) {
                continue;
            }

            $candidateReviews = MonthlyAttendanceReview::with('reviewer:id,name')->where('year', $year)
                ->where('month', $month)
                ->whereIn('employee_id', array_keys($tracedIds))
                ->get()
                ->keyBy('employee_id');

            foreach ($candidates as $candidate) {
                if (! isset($tracedIds[$candidate->id])) {
                    continue;
                }

                $unavailableRow = $this->unavailableRow($candidate, $candidateReviews->get($candidate->id));
                $rows[] = $unavailableRow;
                $this->accumulateTotals($totals, $unavailableRow);
            }
        }

        // Ordenar alfabeticamente por nome
        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return [
            'year' => $year,
            'month' => $month,
            'is_closed' => true,
            'is_provisional' => false,
            'report_type_title' => 'RELATÓRIO MENSAL CONSOLIDADO DE FREQUÊNCIA',
            'report_badge_label' => 'DEFINITIVO / FECHADO',
            'provisional_notice' => null,
            'history_unavailable' => ! $hasSnapshots,
            'closed_period_id' => $closedPeriod->id,
            'closed_version' => $closedPeriod->snapshot_version,
            'closed_hash' => $closedPeriod->snapshot_hash,
            'closed_at' => $closedPeriod->closed_at,
            'closed_by_name' => $closedPeriod->closer?->name ?? 'Administrador',
            'company_name' => $company?->legal_name ?? 'Órgão / Empresa Pública',
            'company_cnpj' => $company?->cnpj,
            'generated_at' => now(),
            'generated_by_name' => $actor->name,
            'totals' => $totals,
            'rows' => $rows,
        ];
    }

    /**
     * Consulta base de servidores com os mesmos filtros de escopo
     * da prévia ao vivo (gestão, estabelecimento, setor e servidor).
     */
    protected function scopedEmployeesQuery(
        User $actor,
        ?int $establishmentId,
        ?int $sectorId,
        ?int $employeeId,
        ?array $managedSectorIds,
        bool $unassigned,
    ): Builder {
        $empQuery = Employee::with(['user:id,name', 'sector.establishment', 'workSchedule']);

        if ($actor->role === UserRole::Manager && $managedSectorIds !== null) {
            $empQuery->whereIn('sector_id', $managedSectorIds);
        }

        if ($establishmentId) {
            $empQuery->whereHas('sector', fn ($q) => $q->where('establishment_id', $establishmentId));
        }

        if ($sectorId) {
            $empQuery->where('sector_id', $sectorId);
        }

        if ($unassigned) {
            $empQuery->whereNull('sector_id');
        }

        if ($employeeId) {
            $empQuery->where('id', $employeeId);
        }

        return $empQuery;
    }

    /**
     * Identificadores com vestígios na competência (marcações, plantões,
     * tratamentos ou atribuições), para distinguir ausência de snapshot
     * de vínculo fora da competência.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, true>
     */
    protected function tracedEmployeeIds(array $employeeIds, int $year, int $month): array
    {
        if (empty($employeeIds)) {
            return [];
        }

        $start = Carbon::createFromDate($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth()->endOfDay();
        $traced = [];

        $punchOwners = PunchEvent::whereIn('employee_id', $employeeIds)
            ->where('occurred_at_local', '>=', $start)
            ->where('occurred_at_local', '<=', $end)
            ->distinct()
            ->pluck('employee_id')
            ->all();
        foreach ($punchOwners as $ownerId) {
            $traced[$ownerId] = true;
        }

        $shiftOwners = ShiftAssignment::whereIn('employee_id', $employeeIds)
            ->where('start_at_local', '<=', $end)
            ->where('end_at_local', '>=', $start)
            ->distinct()
            ->pluck('employee_id')
            ->all();
        foreach ($shiftOwners as $ownerId) {
            $traced[$ownerId] = true;
        }

        $treatmentOwners = TreatmentEvent::where(function ($query) use ($employeeIds) {
            $query->whereIn('employee_id', $employeeIds)
                ->orWhereIn('employment_id', $employeeIds);
        })
            ->where('effective_at', '>=', $start)
            ->where('effective_at', '<=', $end)
            ->get(['employee_id', 'employment_id']);
        foreach ($treatmentOwners as $treatment) {
            foreach (array_unique(array_filter([$treatment->employee_id, $treatment->employment_id])) as $ownerId) {
                $traced[$ownerId] = true;
            }
        }

        $assignmentOwners = WorkScheduleAssignment::whereIn('employee_id', $employeeIds)
            ->where('effective_from', '<=', $end->format('Y-m-d'))
            ->where(function ($query) use ($start) {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $start->format('Y-m-d'));
            })
            ->distinct()
            ->pluck('employee_id')
            ->all();
        foreach ($assignmentOwners as $ownerId) {
            $traced[$ownerId] = true;
        }

        $occurrenceOwners = EmployeeOccurrence::whereIn('employee_id', $employeeIds)
            ->where('start_date', '<=', $end->format('Y-m-d'))
            ->where('end_date', '>=', $start->format('Y-m-d'))
            ->distinct()
            ->pluck('employee_id')
            ->all();
        foreach ($occurrenceOwners as $ownerId) {
            $traced[$ownerId] = true;
        }

        return $traced;
    }

    /**
     * Linha de indisponibilidade histórica: zeros honestos, sem apuração ao vivo.
     */
    protected function unavailableRow(Employee $employee, ?MonthlyAttendanceReview $review): array
    {
        $reviewStatus = $review?->status ?? AttendanceReviewStatus::Pending;

        return [
            'employee_id' => $employee->id,
            'sector_id' => $employee->sector_id,
            'name' => $employee->user?->name ?? 'Servidor #'.$employee->id,
            'registration_number' => $employee->registration_number ?: '—',
            'cpf' => $employee->cpf ?: '—',
            'legal_regime' => $employee->legal_regime?->value ?? 'CLT',
            'job_title' => $employee->job_title ?: 'Não informado',
            'department' => $employee->sector?->name ?? 'Geral',
            'establishment_name' => $employee->sector?->establishment?->name ?? 'Sede',
            'schedule_name' => 'Histórico indisponível',
            'schedule_modality' => '—',
            'original_scheduled_minutes' => 0,
            'scheduled_minutes' => 0,
            'suspended_minutes' => 0,
            'compensated_minutes' => 0,
            'worked_minutes' => 0,
            'justified_minutes' => null,
            'coverage_known' => false,
            'balance_minutes' => 0,
            'gross_balance_minutes' => 0,
            'functional_balance_minutes' => null,
            'positive_minutes' => 0,
            'negative_minutes' => 0,
            'absence_minutes' => 0,
            'delay_minutes' => 0,
            'night_minutes' => 0,
            'shifts_count' => 0,
            'treatments_count' => 0,
            'approved_occurrences_count' => 0,
            'review_status' => $reviewStatus,
            'review_status_label' => 'Histórico indisponível',
            'reservation_notes' => $review?->reservation_notes,
            'reviewed_by_name' => $review?->reviewer?->name,
            'reviewed_at' => $review?->reviewed_at,
            'history_unavailable' => true,
        ];
    }

    /**
     * Resolve a apuração consolidada ao vivo na competência aberta (Prévia Provisória).
     */
    protected function resolveFromLiveApuracao(
        int $year,
        int $month,
        User $actor,
        ?int $establishmentId,
        ?int $sectorId,
        ?int $employeeId,
        ?array $managedSectorIds,
        bool $unassigned,
    ): array {
        $company = CurrentCompany::get();
        $employees = $this->scopedEmployeesQuery($actor, $establishmentId, $sectorId, $employeeId, $managedSectorIds, $unassigned);
        $reviewService = app(MonthlyAttendanceReviewService::class);
        $rows = [];
        $totals = $this->initializeTotals();

        $employees->chunkById(100, function ($chunk) use ($reviewService, $year, $month, &$rows, &$totals): void {
            $employeesById = $chunk->keyBy('id');
            foreach ($reviewService->buildLiveReportItems($chunk, $year, $month) as $item) {
                $employee = $employeesById->get($item['employee_id']);
                $status = $item['status'];
                $row = [
                    ...$item,
                    'sector_id' => $employee->sector_id,
                    'cpf' => $item['cpf'] ?: '—',
                    'registration_number' => $item['registration_number'] ?: '—',
                    'legal_regime' => $employee->legal_regime?->value ?? 'CLT',
                    'job_title' => $item['job_title'] ?: 'Não informado',
                    'department' => $employee->sector?->name ?? 'Geral',
                    'establishment_name' => $employee->sector?->establishment?->name ?? 'Sede',
                    'review_status' => $status,
                    'review_status_label' => $item['stale'] ? 'Conferência desatualizada' : $status->label(),
                ];

                $rows[] = $row;
                $this->accumulateTotals($totals, $row);
            }
        });
        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return [
            'year' => $year,
            'month' => $month,
            'is_closed' => false,
            'is_provisional' => true,
            'report_type_title' => 'PRÉVIA PROVISÓRIA DE FREQUÊNCIA MENSAL',
            'report_badge_label' => 'PROVISÓRIO — COMPETÊNCIA EM ABERTO',
            'provisional_notice' => 'ATENÇÃO: Documento preliminar de conferência. Não possui validade como relatório final para fechamento da folha até a homologação e fechamento formal da competência pelo RH.',
            'history_unavailable' => false,
            'closed_period_id' => null,
            'closed_version' => null,
            'closed_hash' => null,
            'closed_at' => null,
            'closed_by_name' => null,
            'company_name' => $company?->legal_name ?? 'Órgão / Empresa Pública',
            'company_cnpj' => $company?->cnpj,
            'generated_at' => now(),
            'generated_by_name' => $actor->name,
            'totals' => $totals,
            'rows' => $rows,
        ];
    }

    /**
     * Gera CSV em UTF-8 com BOM (\xEF\xBB\xBF) e separador ponto-e-vírgula (;).
     */
    public function generateCsv(array $reportData): string
    {
        return implode('', iterator_to_array($this->csvLines($reportData), false));
    }

    /** @return \Generator<int, string> */
    public function csvLines(array $reportData): \Generator
    {
        yield "\xEF\xBB\xBF";

        // Cabeçalhos administrativos
        $headers = [
            'Nome do Servidor',
            'Matrícula',
            'CPF',
            'Regime / Vínculo',
            'Cargo / Função',
            'Lotação / Setor',
            'Estabelecimento',
            'Escala de Trabalho',
            'Modalidade de Escala',
            'Carga Prevista (h)',
            'Horas Físicas Trabalhadas (h)',
            'Diferença Líquida (h)',
            'Horas Positivas (h)',
            'Horas Negativas (h)',
            'Faltas (h)',
            'Atrasos (h)',
            'Horas Noturnas (h)',
            'Plantões Realizados (qtd)',
            'Tratamentos Aprovados (qtd)',
            'Situação da Conferência',
            'Ressalvas / Observações',
            'Responsável Conferência',
            'Data da Conferência',
            'Tipo do Relatório',
            'Competência',
            'Versão Fechamento',
            'Previsão Original (h)',
            'Horas Justificadas (h)',
            'Saldo Funcional (h)',
            'Ocorrências Aprovadas (qtd)',
        ];

        yield implode(';', array_map([$this, 'escapeCsvField'], $headers))."\r\n";

        $competenceStr = sprintf('%02d/%04d', $reportData['month'], $reportData['year']);
        $versionStr = $reportData['is_closed'] ? ('V'.$reportData['closed_version']) : 'PROVISÓRIO';
        $reportType = $reportData['is_provisional'] ? 'PRÉVIA PROVISÓRIA' : 'OFICIAL DEFINITIVO';

        foreach ($reportData['rows'] as $r) {
            $row = [
                $r['name'],
                $r['registration_number'],
                $r['cpf'],
                $r['legal_regime'],
                $r['job_title'],
                $r['department'],
                $r['establishment_name'],
                $r['schedule_name'],
                $r['schedule_modality'],
                $this->formatMinutesToHoursString($r['scheduled_minutes']),
                $this->formatMinutesToHoursString($r['worked_minutes']),
                $this->formatMinutesToHoursString($r['balance_minutes'], true),
                $this->formatMinutesToHoursString($r['positive_minutes']),
                $this->formatMinutesToHoursString($r['negative_minutes'], true),
                $this->formatMinutesToHoursString($r['absence_minutes']),
                $this->formatMinutesToHoursString($r['delay_minutes']),
                $this->formatMinutesToHoursString($r['night_minutes']),
                (string) $r['shifts_count'],
                (string) $r['treatments_count'],
                $r['review_status_label'],
                $r['reservation_notes'] ?? '',
                $r['reviewed_by_name'] ?? '—',
                $r['reviewed_at'] ? Carbon::parse($r['reviewed_at'])->format('d/m/Y H:i') : '—',
                $reportType,
                $competenceStr,
                $versionStr,
                $this->formatMinutesToHoursString((int) ($r['original_scheduled_minutes'] ?? $r['scheduled_minutes'])),
                ($r['coverage_known'] ?? false)
                    ? $this->formatMinutesToHoursString((int) ($r['justified_minutes'] ?? 0))
                    : 'N/D',
                ($r['coverage_known'] ?? false)
                    ? $this->formatMinutesToHoursString((int) ($r['functional_balance_minutes'] ?? $r['balance_minutes']), true)
                    : 'N/D',
                (string) ($r['approved_occurrences_count'] ?? 0),
            ];

            yield implode(';', array_map([$this, 'escapeCsvField'], $row))."\r\n";
        }

    }

    /** @param array<array<string, mixed>> $rows */
    public function groupRowsBySector(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $sectorId = $row['sector_id'];
            $name = $sectorId === null && $row['department'] === 'Geral' ? 'Sem Setor' : $row['department'];
            $key = $sectorId === null ? 'without-id:'.$name : 'sector:'.$sectorId;
            $groups[$key] ??= ['name' => $name, 'rows' => [], 'totals' => $this->initializeTotals()];
            $groups[$key]['rows'][] = $row;
            $this->accumulateTotals($groups[$key]['totals'], $row);
        }

        uasort($groups, fn (array $left, array $right) => strcasecmp($left['name'], $right['name']));

        return $groups;
    }

    /**
     * Registra o log de emissão do relatório consolidado.
     */
    public function logReport(
        int $year,
        int $month,
        User $actor,
        string $format,
        array $reportData,
        array $filters = [],
    ): MonthlyAttendanceReportLog {
        return MonthlyAttendanceReportLog::create([
            'year' => $year,
            'month' => $month,
            'establishment_id' => ! empty($filters['establishment_id']) ? (int) $filters['establishment_id'] : null,
            'sector_id' => ! empty($filters['sector_id']) ? (int) $filters['sector_id'] : null,
            'generated_by' => $actor->id,
            'format' => $format,
            'is_provisional' => $reportData['is_provisional'],
            'filters' => $filters,
            'totals_snapshot' => $reportData['totals'],
        ]);
    }

    /**
     * Registra formalmente o encaminhamento ao setor de folha/pagamento (ação explícita do RH).
     */
    public function recordDispatchToPayroll(
        MonthlyAttendanceReportLog $log,
        User $actor,
        ?string $notes = null,
    ): MonthlyAttendanceReportLog {
        app(SectorScopeService::class)->authorizeReportLog($actor, $log);

        $log->update([
            'dispatched_to_payroll_at' => now(),
            'dispatched_by' => $actor->id,
            'dispatch_notes' => $notes ? trim($notes) : null,
        ]);

        return $log;
    }

    protected function initializeTotals(): array
    {
        return [
            'total_employees' => 0,
            'original_scheduled_minutes' => 0,
            'scheduled_minutes' => 0,
            'suspended_minutes' => 0,
            'compensated_minutes' => 0,
            'worked_minutes' => 0,
            'justified_minutes' => 0,
            'balance_minutes' => 0,
            'gross_balance_minutes' => 0,
            'functional_balance_minutes' => 0,
            'positive_minutes' => 0,
            'negative_minutes' => 0,
            'absence_minutes' => 0,
            'night_minutes' => 0,
            'delay_minutes' => 0,
            'shifts_count' => 0,
            'treatments_count' => 0,
            'approved_occurrences_count' => 0,
            'reviewed_count' => 0,
            'with_reservation_count' => 0,
            'all_coverage_known' => true,
        ];
    }

    protected function accumulateTotals(array &$totals, array $row): void
    {
        $totals['total_employees']++;
        $totals['original_scheduled_minutes'] += (int) ($row['original_scheduled_minutes'] ?? $row['scheduled_minutes']);
        $totals['scheduled_minutes'] += $row['scheduled_minutes'];
        $totals['suspended_minutes'] += (int) ($row['suspended_minutes'] ?? 0);
        $totals['compensated_minutes'] += (int) ($row['compensated_minutes'] ?? 0);
        $totals['worked_minutes'] += $row['worked_minutes'];
        $totals['balance_minutes'] += $row['balance_minutes'];
        $totals['gross_balance_minutes'] += (int) ($row['gross_balance_minutes'] ?? $row['balance_minutes']);
        if (($row['coverage_known'] ?? true) === false) {
            $totals['all_coverage_known'] = false;
        } else {
            $totals['justified_minutes'] += (int) ($row['justified_minutes'] ?? 0);
            $totals['functional_balance_minutes'] += (int) ($row['functional_balance_minutes'] ?? $row['balance_minutes']);
        }
        $totals['positive_minutes'] += $row['positive_minutes'];
        $totals['negative_minutes'] += $row['negative_minutes'];
        $totals['absence_minutes'] += $row['absence_minutes'];
        $totals['night_minutes'] += $row['night_minutes'];
        $totals['delay_minutes'] += $row['delay_minutes'];
        $totals['shifts_count'] += $row['shifts_count'];
        $totals['treatments_count'] += $row['treatments_count'];
        $totals['approved_occurrences_count'] += (int) ($row['approved_occurrences_count'] ?? 0);

        if ($row['review_status'] === AttendanceReviewStatus::Reviewed) {
            $totals['reviewed_count']++;
        } elseif ($row['review_status'] === AttendanceReviewStatus::ReviewedWithReservation) {
            $totals['with_reservation_count']++;
        }
    }

    protected function escapeCsvField(?string $value): string
    {
        if ($value === null) {
            return '""';
        }

        // Campos sistêmicos estritos (horas 00:00 e contagens) não oferecem vetor de fórmula.
        if (preg_match('/^[+-]?\d{2}:\d{2}$/', $value) === 1 || preg_match('/^\d+$/', $value) === 1) {
            // Preserva zeros à esquerda (CPF, matrícula) como texto.
            if (preg_match('/^0\d+$/', $value) === 1) {
                return '"\''.$value.'"';
            }

            return '"'.$value.'"';
        }

        // Neutraliza interpretação como fórmula em planilhas (OWASP CSV Injection).
        if (preg_match('/^[\s]*[=+\-@\t\r]/', $value) === 1) {
            $value = "'".$value;
        }

        $val = str_replace('"', '""', $value);

        return '"'.$val.'"';
    }

    public function formatMinutesToHoursString(int $minutes, bool $withSign = false): string
    {
        $sign = $minutes < 0 ? '-' : ($withSign && $minutes > 0 ? '+' : '');
        $abs = abs($minutes);
        $h = intdiv($abs, 60);
        $m = $abs % 60;

        return sprintf('%s%02d:%02d', $sign, $h, $m);
    }
}
