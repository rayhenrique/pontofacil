<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Enums\AttendanceReviewStatus;
use App\Enums\UserRole;
use App\Models\ClosedPeriod;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\MonthlyAttendanceReview;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MonthlyAttendanceReviewService
{
    public function __construct(
        protected CalculateDailyJourneyAction $calculateDailyJourneyAction,
    ) {}

    /**
     * Retorna os setores acessíveis pelo usuário para a tela inicial de seleção,
     * com contagem de servidores via SQL simples (sem carregar vínculos nem apurar jornadas).
     *
     * @return array{sectors: Collection, unassigned_employees_count: int, show_unassigned_card: bool}
     */
    public function getAvailableSectorsForReview(User $actor): array
    {
        $scopeService = app(SectorScopeService::class);
        $scopeService->authorizeSchedules($actor);

        $sectors = $scopeService->managedSectorsQuery($actor)
            ->with('establishment:id,name')
            ->withCount('employees')
            ->orderBy('name')
            ->get(['id', 'establishment_id', 'name', 'description']);

        $unassignedEmployeesCount = $actor->isAdmin()
            ? Employee::query()->whereNull('sector_id')->count()
            : 0;

        return [
            'sectors' => $sectors,
            'unassigned_employees_count' => $unassignedEmployeesCount,
            'show_unassigned_card' => $actor->isAdmin() && $unassignedEmployeesCount > 0,
        ];
    }

    /**
     * Valida e normaliza o identificador de setor selecionado para a conferência.
     * Aceita um ID numérico de setor autorizado ou 'unassigned'/'none' (exclusivo para Admin).
     *
     * @return array{mode: string, sector_id: ?int, sector_name: string}
     *
     * @throws AuthorizationException
     */
    public function authorizeAndNormalizeSectorFilter(User $actor, string|int|null $sectorFilter): array
    {
        $scopeService = app(SectorScopeService::class);
        $scopeService->authorizeSchedules($actor);

        $raw = trim((string) $sectorFilter);

        if ($raw === '') {
            return [
                'mode' => 'none',
                'sector_id' => null,
                'sector_name' => '',
            ];
        }

        if ($raw === 'unassigned' || $raw === 'none') {
            if (! $actor->isAdmin()) {
                throw new AuthorizationException('Acesso não autorizado.');
            }

            return [
                'mode' => 'unassigned',
                'sector_id' => null,
                'sector_name' => 'Sem Setor',
            ];
        }

        if (! ctype_digit($raw) || (int) $raw <= 0) {
            throw new AuthorizationException('Acesso não autorizado.');
        }

        $sectorId = (int) $raw;
        $scopeService->authorizeSector($actor, $sectorId);

        $sector = Sector::query()->find($sectorId, ['id', 'name']);
        if (! $sector) {
            throw new AuthorizationException('Acesso não autorizado.');
        }

        return [
            'mode' => 'sector',
            'sector_id' => (int) $sector->id,
            'sector_name' => (string) $sector->name,
        ];
    }

    /**
     * Calcula os indicadores operacionais dos cards do setor selecionado usando
     * consultas SQL leves sobre `employees` e `monthly_attendance_reviews`,
     * sem executar cálculo de jornada para os colaboradores fora da página atual.
     *
     * @param  array{mode: string, sector_id: ?int, sector_name: string}|null  $resolvedTarget
     * @return array{sector_name: string, total_employees: int, reviewed_count: int, reviewed_with_reservation_count: int, pending_or_occurrences_count: int}
     */
    public function getSectorSummaryIndicators(
        int $year,
        int $month,
        User $actor,
        string|int $sectorFilter,
        ?array $resolvedTarget = null,
    ): array {
        $target = $resolvedTarget ?? $this->authorizeAndNormalizeSectorFilter($actor, $sectorFilter);

        if ($target['mode'] === 'none') {
            return [
                'sector_name' => '',
                'total_employees' => 0,
                'reviewed_count' => 0,
                'reviewed_with_reservation_count' => 0,
                'pending_or_occurrences_count' => 0,
            ];
        }

        $baseEmployeeQuery = Employee::query();
        if ($target['mode'] === 'unassigned') {
            $baseEmployeeQuery->whereNull('employees.sector_id');
        } else {
            $baseEmployeeQuery->where('employees.sector_id', $target['sector_id']);
        }

        $totalEmployees = (clone $baseEmployeeQuery)->count();

        $statusCounts = $totalEmployees > 0
            ? MonthlyAttendanceReview::query()
                ->where('year', $year)
                ->where('month', $month)
                ->whereIn('employee_id', (clone $baseEmployeeQuery)->select('employees.id'))
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status')
            : collect();

        $reviewedCount = (int) ($statusCounts[AttendanceReviewStatus::Reviewed->value] ?? 0);
        $reviewedWithReservationCount = (int) ($statusCounts[AttendanceReviewStatus::ReviewedWithReservation->value] ?? 0);
        $pendingOrOccurrencesCount = max(0, $totalEmployees - $reviewedCount - $reviewedWithReservationCount);

        return [
            'sector_name' => $target['sector_name'],
            'total_employees' => $totalEmployees,
            'reviewed_count' => $reviewedCount,
            'reviewed_with_reservation_count' => $reviewedWithReservationCount,
            'pending_or_occurrences_count' => $pendingOrOccurrencesCount,
        ];
    }

    /**
     * Retorna a página atual da conferência mensal para um setor específico,
     * aplicando busca e paginação no banco de dados e processando o MonthlyBatchContext
     * exclusivamente para os colaboradores da página atual.
     *
     * @return array<string, mixed>
     */
    public function getPaginatedSectorOverview(
        int $year,
        int $month,
        User $actor,
        string|int $sectorFilter,
        string $search = '',
        string $statusFilter = 'all',
        int $page = 1,
        int $perPage = 20,
    ): array {
        $target = $this->authorizeAndNormalizeSectorFilter($actor, $sectorFilter);
        $perPage = min(max(1, $perPage), 50);
        $page = max(1, $page);

        $closedPeriod = ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod !== null && $closedPeriod->status === 'closed';

        if ($isClosed) {
            $closedPeriod->loadMissing('closer');
        }

        if ($target['mode'] === 'none') {
            return [
                'year' => $year,
                'month' => $month,
                'is_closed' => $isClosed,
                'closed_period' => $closedPeriod,
                'sector_name' => '',
                'total_employees' => 0,
                'reviewed_count' => 0,
                'reviewed_with_reservation_count' => 0,
                'pending_or_occurrences_count' => 0,
                'total_filtered' => 0,
                'current_page' => 1,
                'per_page' => $perPage,
                'total_pages' => 1,
                'items' => [],
            ];
        }

        $summary = $this->getSectorSummaryIndicators($year, $month, $actor, $sectorFilter, $target);

        $query = Employee::query()
            ->select([
                'employees.id',
                'employees.user_id',
                'employees.sector_id',
                'employees.work_schedule_id',
                'employees.labor_rule_profile_id',
                'employees.registration_number',
                'employees.cpf',
                'employees.job_title',
                'employees.legal_regime',
                'employees.daily_workload_minutes',
                'employees.weekly_workload_minutes',
                'employees.monthly_workload_minutes',
                'employees.workload_modality',
                'employees.is_variable_workload',
                'employees.workload',
                'employees.normative_entity',
                'employees.normative_effective_from',
                'employees.normative_effective_until',
            ])
            ->with([
                'user:id,name,email',
                'sector:id,establishment_id,name',
                'sector.establishment',
                'workSchedule',
            ]);

        if ($target['mode'] === 'unassigned') {
            $query->whereNull('employees.sector_id');
        } else {
            $query->where('employees.sector_id', $target['sector_id']);
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $cpfDigits = preg_replace('/\D+/', '', $trimmedSearch) ?? '';
            $likeTerm = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $trimmedSearch).'%';

            $query->where(function (Builder $q) use ($likeTerm, $cpfDigits, $trimmedSearch): void {
                $q->where('employees.registration_number', 'like', $likeTerm)
                    ->orWhere('employees.cpf', 'like', $likeTerm)
                    ->orWhereHas('user', static function (Builder $uq) use ($likeTerm): void {
                        $uq->where('users.name', 'like', $likeTerm);
                    });

                if ($cpfDigits !== '' && $cpfDigits !== $trimmedSearch) {
                    $q->orWhere('employees.cpf', 'like', '%'.$cpfDigits.'%');
                }
            });
        }

        if (! $isClosed && $statusFilter === 'all') {
            $query->withExists(['monthlyAttendanceReviews as has_completed_review' => static function (Builder $reviews) use ($year, $month): void {
                $reviews->where('year', $year)
                    ->where('month', $month)
                    ->whereIn('status', [
                        AttendanceReviewStatus::Reviewed->value,
                        AttendanceReviewStatus::ReviewedWithReservation->value,
                    ]);
            }])->orderBy('has_completed_review');
        }

        $query->orderByDesc('employees.id');

        $requiresLiveOccurrenceClassification = ! $isClosed
            && in_array($statusFilter, [
                AttendanceReviewStatus::Pending->value,
                AttendanceReviewStatus::WithOccurrences->value,
            ], true);

        if ($statusFilter === AttendanceReviewStatus::Reviewed->value) {
            $query->whereHas('monthlyAttendanceReviews', static function (Builder $rq) use ($year, $month): void {
                $rq->where('year', $year)
                    ->where('month', $month)
                    ->where('status', AttendanceReviewStatus::Reviewed->value);
            });
        } elseif ($statusFilter === AttendanceReviewStatus::ReviewedWithReservation->value) {
            $query->whereHas('monthlyAttendanceReviews', static function (Builder $rq) use ($year, $month): void {
                $rq->where('year', $year)
                    ->where('month', $month)
                    ->where('status', AttendanceReviewStatus::ReviewedWithReservation->value);
            });
        } elseif (in_array($statusFilter, [
            'unreviewed',
            AttendanceReviewStatus::Pending->value,
            AttendanceReviewStatus::WithOccurrences->value,
        ], true)) {
            $query->whereDoesntHave('monthlyAttendanceReviews', static function (Builder $rq) use ($year, $month): void {
                $rq->where('year', $year)
                    ->where('month', $month)
                    ->whereIn('status', [
                        AttendanceReviewStatus::Reviewed->value,
                        AttendanceReviewStatus::ReviewedWithReservation->value,
                    ]);
            });
        }

        if ($isClosed && $statusFilter === AttendanceReviewStatus::WithOccurrences->value) {
            return [
                'year' => $year,
                'month' => $month,
                'is_closed' => $isClosed,
                'closed_period' => $closedPeriod,
                'sector_name' => $summary['sector_name'],
                'total_employees' => $summary['total_employees'],
                'reviewed_count' => $summary['reviewed_count'],
                'reviewed_with_reservation_count' => $summary['reviewed_with_reservation_count'],
                'pending_or_occurrences_count' => $summary['pending_or_occurrences_count'],
                'total_filtered' => 0,
                'current_page' => 1,
                'per_page' => $perPage,
                'total_pages' => 1,
                'items' => [],
            ];
        }

        if (! $requiresLiveOccurrenceClassification) {
            $totalFiltered = (clone $query)->count();
            $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
            $currentPage = min($page, $totalPages);

            $pageEmployees = $totalFiltered > 0
                ? $query->forPage($currentPage, $perPage)->get()
                : collect();

            $items = $this->buildItemsForChunk($pageEmployees, $year, $month, $closedPeriod, $isClosed);

            return [
                'year' => $year,
                'month' => $month,
                'is_closed' => $isClosed,
                'closed_period' => $closedPeriod,
                'sector_name' => $summary['sector_name'],
                'total_employees' => $summary['total_employees'],
                'reviewed_count' => $summary['reviewed_count'],
                'reviewed_with_reservation_count' => $summary['reviewed_with_reservation_count'],
                'pending_or_occurrences_count' => $summary['pending_or_occurrences_count'],
                'total_filtered' => $totalFiltered,
                'current_page' => $currentPage,
                'per_page' => $perPage,
                'total_pages' => $totalPages,
                'items' => $items,
            ];
        }

        // A contagem exata percorre os candidatos não conferidos na mesma ordem da página.
        // Só a página resultante precisa dos totais e das mensagens de cada servidor.
        $matchingIds = [];
        foreach ($query->lazyByIdDesc(100, 'employees.id', 'id')->chunk(100) as $chunk) {
            $employees = $chunk->collect();
            foreach ($this->classifyOpenEmployees($employees, $year, $month) as $id => $status) {
                if ($status->value === $statusFilter) {
                    $matchingIds[] = $id;
                }
            }
        }

        $totalFiltered = count($matchingIds);
        $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
        $currentPage = min($page, $totalPages);
        $pageIds = array_slice($matchingIds, ($currentPage - 1) * $perPage, $perPage);
        $pagedItems = $pageIds === [] ? [] : $this->buildItemsForChunk(
            (clone $query)->whereIntegerInRaw('employees.id', $pageIds)->get(),
            $year,
            $month,
            $closedPeriod,
            false,
        );

        return [
            'year' => $year,
            'month' => $month,
            'is_closed' => $isClosed,
            'closed_period' => $closedPeriod,
            'sector_name' => $summary['sector_name'],
            'total_employees' => $summary['total_employees'],
            'reviewed_count' => $summary['reviewed_count'],
            'reviewed_with_reservation_count' => $summary['reviewed_with_reservation_count'],
            'pending_or_occurrences_count' => $summary['pending_or_occurrences_count'],
            'total_filtered' => $totalFiltered,
            'current_page' => $currentPage,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'items' => $pagedItems,
        ];
    }

    /**
     * Retorna a lista de colaboradores elegíveis para visualização/conferência
     * considerando a hierarquia de permissões (gestores apenas seus setores, admin todos).
     *
     * @return Builder<Employee>
     */
    public function getScopedEmployeesQuery(User $actor, ?int $sectorId = null): Builder
    {
        $scopeService = app(SectorScopeService::class);
        $scopeService->authorizeSchedules($actor);

        if ($sectorId !== null) {
            $scopeService->authorizeSector($actor, $sectorId);
        }

        $query = Employee::with(['user', 'sector.establishment', 'workSchedule']);

        if ($actor->role === UserRole::Manager) {
            $managedSectorIds = $scopeService->managedSectorIds($actor);
            $query->whereIn('sector_id', $managedSectorIds);
        }

        if ($sectorId) {
            $query->where('sector_id', $sectorId);
        }

        $query->orderBy('id', 'desc');

        return $query;
    }

    /**
     * Resolve o resumo analítico de conferência para um colaborador na competência especificada.
     * Se a competência estiver fechada, consulta ESTRITAMENTE os snapshots imutáveis (sem recálculo vivo).
     */
    public function resolveEmployeeReviewData(Employee $employee, int $year, int $month, ?MonthlyBatchContext $batch = null): array
    {
        $closedPeriod = ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod && $closedPeriod->status === 'closed';

        if ($isClosed) {
            return $this->resolveFromClosedSnapshot($employee, $closedPeriod, $year, $month);
        }

        $batch ??= app(MonthlyJourneyBatchService::class)->forCompetence(collect([$employee]), $year, $month);
        $review = $this->findReview($employee, $year, $month);

        return $this->buildLiveItem(
            employee: $employee,
            year: $year,
            month: $month,
            batch: $batch,
            pendingTreatmentsCount: $this->pendingTreatmentsCountFor($employee, $year, $month),
            hasShiftsInPeriod: $this->hasShiftsInPeriod($employee, $year, $month),
            review: $review,
            stale: $this->isReviewStale($employee, $review, $batch),
        );
    }

    /**
     * Resolve dados do colaborador a partir do snapshot congelado da competência fechada.
     */
    protected function resolveFromClosedSnapshot(Employee $employee, ClosedPeriod $closedPeriod, int $year, int $month): array
    {
        $snapshot = $closedPeriod->currentSnapshots()
            ->where('employee_id', $employee->id)
            ->first();

        // Buscar registro de conferência associado
        $review = MonthlyAttendanceReview::where('employee_id', $employee->id)
            ->where('year', $year)
            ->where('month', $month)
            ->first();

        return $this->buildClosedItem($employee, $closedPeriod, $snapshot, $review);
    }

    /**
     * Agrega os dados congelados de um colaborador (snapshots imutáveis, sem recálculo).
     */
    protected function buildClosedItem(
        Employee $employee,
        ClosedPeriod $closedPeriod,
        ?ClosedPeriodEmployeeSnapshot $snapshot,
        ?MonthlyAttendanceReview $review,
    ): array {
        // Sem snapshot congelado: estado de indisponibilidade histórica,
        // nunca apuração ao vivo apresentada como definitiva.
        if ($snapshot === null) {
            return [
                'employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'name' => $employee->user?->name ?? 'Colaborador #'.$employee->id,
                'cpf' => $employee->cpf,
                'registration_number' => $employee->registration_number,
                'job_title' => $employee->job_title,
                'department' => $employee->sector?->name ?? 'Sem setor',
                'schedule_name' => 'Histórico indisponível',
                'schedule_code' => null,
                'original_scheduled_minutes' => 0,
                'scheduled_minutes' => 0,
                'suspended_minutes' => 0,
                'compensated_minutes' => 0,
                'worked_minutes' => 0,
                'justified_minutes' => null,
                'coverage_known' => false,
                'absence_minutes' => 0,
                'balance_minutes' => 0,
                'gross_balance_minutes' => 0,
                'functional_balance_minutes' => null,
                'approved_occurrences_count' => 0,
                'pending_occurrences_count' => 0,
                'occurrence_conflict_count' => 0,
                'occurrences' => ['Histórico da competência indisponível para este servidor.'],
                'occurrences_count' => 1,
                'has_unresolved_occurrences' => true,
                'status' => AttendanceReviewStatus::Pending,
                'reviewed_by_name' => $review?->reviewer?->name,
                'reviewed_at' => $review?->reviewed_at,
                'reservation_notes' => $review?->reservation_notes,
                'is_closed' => true,
                'from_snapshot' => false,
                'history_unavailable' => true,
            ];
        }

        $empSnapshot = $snapshot?->employee_snapshot ?? [];
        $schedSnapshot = $snapshot?->schedule_snapshot ?? [];
        $summary = $this->summarizeClosedJourneys($snapshot->journey_snapshot ?? [], $review);
        $approvedOccurrencesCount = is_array($snapshot->occurrence_snapshot) ? count($snapshot->occurrence_snapshot) : 0;

        // Ausência de conferência registrada não significa conferência aprovada.
        $status = $review?->status ?? AttendanceReviewStatus::Pending;
        $hasUnresolved = $review === null;

        return [
            'employee_id' => $employee->id,
            'user_id' => $empSnapshot['user_id'] ?? $employee->user_id,
            'name' => $empSnapshot['name'] ?? $employee->user?->name ?? 'Colaborador #'.$employee->id,
            'cpf' => $empSnapshot['cpf'] ?? $employee->cpf,
            'registration_number' => $empSnapshot['registration_number'] ?? $employee->registration_number,
            'job_title' => $empSnapshot['job_title'] ?? $employee->job_title,
            'department' => $empSnapshot['department'] ?? $employee->sector?->name ?? 'Sem setor',
            'schedule_name' => $schedSnapshot['name'] ?? 'Sem escala',
            'schedule_code' => $schedSnapshot['code'] ?? null,
            ...$summary,
            'approved_occurrences_count' => $approvedOccurrencesCount,
            'pending_occurrences_count' => 0,
            'occurrence_conflict_count' => 0,
            'has_unresolved_occurrences' => $hasUnresolved,
            'status' => $status,
            'reviewed_by_name' => $review?->reviewer?->name ?? $closedPeriod->closer?->name ?? 'Sistema / RH',
            'reviewed_at' => $review?->reviewed_at ?? $closedPeriod->closed_at,
            'reservation_notes' => $review?->reservation_notes,
            'is_closed' => true,
            'from_snapshot' => true,
            'history_unavailable' => false,
        ];
    }

    /** @param array<array<string, mixed>> $journeys */
    public function summarizeClosedJourneys(array $journeys, ?MonthlyAttendanceReview $review): array
    {
        $summary = array_fill_keys([
            'original_scheduled_minutes', 'scheduled_minutes', 'worked_minutes', 'absence_minutes', 'delay_minutes',
            'night_minutes', 'positive_minutes', 'negative_minutes', 'compensated_minutes',
        ], 0);
        $justifiedMinutes = 0;
        $coverageKnown = $journeys !== [];
        $hasIncomplete = false;

        foreach ($journeys as $journey) {
            if (! is_array($journey)) {
                $coverageKnown = false;

                continue;
            }
            $scheduled = (int) ($journey['scheduled_minutes'] ?? $journey['scheduledMinutes'] ?? 0);
            $summary['original_scheduled_minutes'] += (int) ($journey['original_scheduled_minutes'] ?? $scheduled);
            $summary['scheduled_minutes'] += $scheduled;
            $summary['worked_minutes'] += (int) ($journey['worked_minutes'] ?? $journey['workedMinutes'] ?? 0);
            $summary['compensated_minutes'] += (int) ($journey['compensated_minutes'] ?? $journey['compensatedMinutes'] ?? 0);
            $summary['absence_minutes'] += (int) ($journey['absence_minutes'] ?? $journey['absenceMinutes'] ?? 0);
            $summary['delay_minutes'] += (int) ($journey['late_minutes'] ?? $journey['delay_minutes'] ?? $journey['delayMinutes'] ?? 0);
            $summary['night_minutes'] += (int) ($journey['physical_night_minutes'] ?? $journey['night_shift_minutes'] ?? $journey['nightMinutes'] ?? 0);
            $difference = (int) ($journey['daily_difference_minutes'] ?? 0);
            $summary['positive_minutes'] += max(0, $difference);
            $summary['negative_minutes'] += min(0, $difference);
            $hasIncomplete = $hasIncomplete || ! empty($journey['is_incomplete'] ?? $journey['isIncomplete'] ?? false);

            if (array_key_exists('coverage_version', $journey)) {
                $justifiedMinutes += (int) ($journey['justified_minutes'] ?? 0);
            } else {
                $coverageKnown = false;
            }
        }

        $occurrences = [];
        if ($hasIncomplete) {
            $occurrences[] = 'Registros de batida incompletos/ímpares identificados na competência';
        }
        if ($review === null) {
            $occurrences[] = 'Aguardando conferência.';
        }

        $balanceMinutes = $summary['worked_minutes'] - $summary['scheduled_minutes'];

        return [
            ...$summary,
            'suspended_minutes' => max(0, $summary['original_scheduled_minutes'] - $summary['scheduled_minutes']),
            'justified_minutes' => $coverageKnown ? $justifiedMinutes : null,
            'coverage_known' => $coverageKnown,
            'balance_minutes' => $balanceMinutes,
            'gross_balance_minutes' => $balanceMinutes,
            'functional_balance_minutes' => $coverageKnown
                ? $balanceMinutes + $justifiedMinutes
                : null,
            'occurrences' => $occurrences,
            'occurrences_count' => count($occurrences),
        ];
    }

    /**
     * Resolve dados do colaborador ao vivo na competência aberta utilizando o motor existente.
     */
    protected function resolveFromLiveCalculation(Employee $employee, int $year, int $month, ?MonthlyBatchContext $batch = null): array
    {
        $batch ??= app(MonthlyJourneyBatchService::class)->forCompetence(collect([$employee]), $year, $month);
        $review = $this->findReview($employee, $year, $month);

        return $this->buildLiveItem(
            employee: $employee,
            year: $year,
            month: $month,
            batch: $batch,
            pendingTreatmentsCount: $this->pendingTreatmentsCountFor($employee, $year, $month),
            hasShiftsInPeriod: $this->hasShiftsInPeriod($employee, $year, $month),
            review: $review,
            stale: $this->isReviewStale($employee, $review, $batch),
        );
    }

    /**
     * Agrega a apuração viva de um colaborador sobre o lote mensal compartilhado.
     */
    protected function buildLiveItem(
        Employee $employee,
        int $year,
        int $month,
        MonthlyBatchContext $batch,
        int $pendingTreatmentsCount,
        bool $hasShiftsInPeriod,
        ?MonthlyAttendanceReview $review,
        bool $stale = false,
        bool $forReport = false,
    ): array {
        $endDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $daysInMonth = $endDate->day;

        $originalScheduledMinutes = 0;
        $scheduledMinutes = 0;
        $workedMinutes = 0;
        $justifiedMinutes = 0;
        $compensatedMinutes = 0;
        $absenceMinutes = 0;
        $occurrences = [];
        $incompleteDaysCount = 0;
        $occurrenceConflictCount = 0;
        $reportMinutes = [
            'delay_minutes' => 0,
            'night_minutes' => 0,
            'positive_minutes' => 0,
            'negative_minutes' => 0,
        ];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $curDate = Carbon::createFromDate($year, $month, $d);
            $journey = $batch->journeyFor($employee, $curDate, forReport: $forReport);

            $originalScheduledMinutes += $journey->originalScheduledMinutes ?? $journey->scheduledMinutes;
            $scheduledMinutes += $journey->scheduledMinutes;
            $workedMinutes += $journey->workedMinutes;
            $justifiedMinutes += $journey->justifiedMinutes;
            $compensatedMinutes += $journey->compensatedMinutes;
            $absenceMinutes += $journey->absenceMinutes;

            if ($forReport) {
                $reportMinutes['delay_minutes'] += $journey->lateMinutes;
                $reportMinutes['night_minutes'] += $journey->physicalNightMinutes;
                $difference = $journey->dailyDifferenceMinutes() ?? 0;
                $reportMinutes['positive_minutes'] += max(0, $difference);
                $reportMinutes['negative_minutes'] += min(0, $difference);
            }

            if ($journey->isIncomplete) {
                $incompleteDaysCount++;
            }
            if ($journey->occurrenceConflict) {
                $occurrenceConflictCount++;
            }
            if ($journey->reviewReason !== null) {
                $occurrences[] = $curDate->format('d/m').' — '.$journey->reviewReason;
            }
        }

        // 1. Ausência total de escala ou plantões no período
        $hasNoScheduleAssigned = $this->hasNoScheduleOrShifts($batch, $employee, $endDate, $hasShiftsInPeriod);

        if ($hasNoScheduleAssigned) {
            $occurrences[] = 'Servidor sem escala de trabalho ou plantões atribuídos na competência';
        }

        // 2. Batidas incompletas ou ímpares
        if ($incompleteDaysCount > 0) {
            $occurrences[] = "{$incompleteDaysCount} dia(s) com marcações incompletas ou ímpares";
        }

        // 3. Tratamentos pendentes do colaborador no mês
        if ($pendingTreatmentsCount > 0) {
            $occurrences[] = "{$pendingTreatmentsCount} solicitação(ões) de tratamento aguardando aprovação pelo RH";
        }

        // 3.1. Ocorrências administrativas pendentes do colaborador no mês
        $pendingOccurrencesCount = $batch->pendingOccurrencesCountFor($employee);
        if ($pendingOccurrencesCount > 0) {
            $occurrences[] = "{$pendingOccurrencesCount} solicitação(ões) de ocorrência aguardando aprovação pelo RH";
        }

        // 4. Dados alterados após a conferência registrada
        if ($stale) {
            $occurrences[] = 'Conferência desatualizada — houve alterações após a última análise.';
        }

        $balanceMinutes = $workedMinutes - $scheduledMinutes;
        $functionalBalanceMinutes = $balanceMinutes + $justifiedMinutes;
        $hasUnresolvedOccurrences = count($occurrences) > 0;

        // Determinar status inteligente
        $status = AttendanceReviewStatus::Pending;
        if ($review) {
            $status = $review->status;
        } elseif ($hasUnresolvedOccurrences) {
            $status = AttendanceReviewStatus::WithOccurrences;
        }

        $schedule = $batch->scheduleFor($employee, $endDate) ?? $employee->workSchedule;

        return [
            'employee_id' => $employee->id,
            'user_id' => $employee->user_id,
            'name' => $employee->user?->name ?? 'Colaborador #'.$employee->id,
            'cpf' => $employee->cpf,
            'registration_number' => $employee->registration_number,
            'job_title' => $employee->job_title,
            'department' => $employee->sector?->name ?? 'Sem setor',
            'schedule_name' => $schedule?->name ?? 'Sem escala atribuída',
            'schedule_code' => $schedule?->code,
            'original_scheduled_minutes' => $originalScheduledMinutes,
            'scheduled_minutes' => $scheduledMinutes,
            'suspended_minutes' => max(0, $originalScheduledMinutes - $scheduledMinutes),
            'compensated_minutes' => $compensatedMinutes,
            'worked_minutes' => $workedMinutes,
            'justified_minutes' => $justifiedMinutes,
            'coverage_known' => true,
            'absence_minutes' => $absenceMinutes,
            'balance_minutes' => $balanceMinutes,
            'gross_balance_minutes' => $balanceMinutes,
            'functional_balance_minutes' => $functionalBalanceMinutes,
            'approved_occurrences_count' => $batch->approvedOccurrencesCountFor($employee),
            'pending_occurrences_count' => $pendingOccurrencesCount,
            'occurrence_conflict_count' => $occurrenceConflictCount,
            'occurrences' => $occurrences,
            'occurrences_count' => count($occurrences),
            'has_unresolved_occurrences' => $hasUnresolvedOccurrences,
            'status' => $status,
            'reviewed_by_name' => $review?->reviewer?->name,
            'reviewed_at' => $review?->reviewed_at,
            'reservation_notes' => $review?->reservation_notes,
            'is_closed' => false,
            'from_snapshot' => false,
            'history_unavailable' => false,
            'stale' => $stale,
            ...($forReport ? [
                ...$reportMinutes,
                'shifts_count' => $batch->shiftsCountInPeriod($employee, $endDate->copy()->startOfMonth(), $endDate),
                'treatments_count' => $batch->approvedTreatmentsCountFor($employee),
                'schedule_modality' => $schedule?->modality?->value ?? 'Semanal',
            ] : []),
        ];
    }

    /**
     * Usa a mesma conferência paginada para agregar um lote do relatório aberto.
     *
     * @param  Collection<int, Employee>  $employees
     */
    public function buildLiveReportItems(Collection $employees, int $year, int $month): array
    {
        return $this->buildItemsForChunk($employees, $year, $month, null, false, forReport: true);
    }

    /**
     * Processa um lote restrito de colaboradores (como os 20 itens da página atual)
     * retornando os itens analíticos prontos para exibição.
     *
     * @param  Collection<int, Employee>  $chunk
     * @param  Collection<int, MonthlyAttendanceReview>|null  $reviewsByEmployee
     * @return array<int, array<string, mixed>>
     */
    protected function buildItemsForChunk(
        Collection $chunk,
        int $year,
        int $month,
        ?ClosedPeriod $closedPeriod,
        bool $isClosed,
        ?Collection $reviewsByEmployee = null,
        bool $forReport = false,
    ): array {
        if ($chunk->isEmpty()) {
            return [];
        }

        $chunkIds = $chunk->map(static fn (Employee $employee): int => (int) $employee->id)->all();
        $startOfMonth = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        if ($reviewsByEmployee === null) {
            $reviewsByEmployee = MonthlyAttendanceReview::with('reviewer')
                ->where('year', $year)
                ->where('month', $month)
                ->whereIn('employee_id', $chunkIds)
                ->get()
                ->keyBy(static fn (MonthlyAttendanceReview $review): int => (int) $review->employee_id);
        }

        $batch = null;
        $pendingCounts = [];
        $snapshotsByEmployee = collect();

        if ($isClosed && $closedPeriod !== null) {
            $snapshotsByEmployee = $closedPeriod->currentSnapshots()
                ->whereIn('employee_id', $chunkIds)
                ->get()
                ->keyBy(static fn (ClosedPeriodEmployeeSnapshot $snapshot): int => (int) $snapshot->employee_id);
        } else {
            $batch = app(MonthlyJourneyBatchService::class)->forCompetence($chunk, $year, $month);

            $pendingCounts = $this->pendingCountsForChunk($chunkIds, $startOfMonth, $endOfMonth);
        }

        $items = [];

        /** @var Employee $emp */
        foreach ($chunk as $emp) {
            $review = $reviewsByEmployee->get($emp->id);
            $stale = ! $isClosed && $batch !== null && $this->isReviewStale($emp, $review, $batch);

            $items[] = ($isClosed && $closedPeriod !== null)
                ? $this->buildClosedItem($emp, $closedPeriod, $snapshotsByEmployee->get($emp->id), $review)
                : $this->buildLiveItem(
                    employee: $emp,
                    year: $year,
                    month: $month,
                    batch: $batch,
                    pendingTreatmentsCount: $pendingCounts[$emp->id] ?? 0,
                    hasShiftsInPeriod: $batch->shiftsCountInPeriod($emp, $startOfMonth, $endOfMonth) > 0,
                    review: $review,
                    stale: $stale,
                    forReport: $forReport,
                );
        }

        return $items;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, AttendanceReviewStatus>
     */
    private function classifyOpenEmployees(Collection $employees, int $year, int $month): array
    {
        $ids = $employees->pluck('id')->all();
        $start = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $reviews = MonthlyAttendanceReview::where('year', $year)->where('month', $month)
            ->whereIn('employee_id', $ids)->get(['employee_id', 'status'])->keyBy('employee_id');
        $pending = $this->pendingCountsForChunk($ids, $start, $end);
        $pendingOccurrenceOwners = EmployeeOccurrence::where('status', TreatmentEventStatus::Pending)
            ->whereIn('employee_id', $ids)
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->distinct()
            ->pluck('employee_id')
            ->flip()
            ->all();
        $batch = null;
        $statuses = [];

        foreach ($employees as $employee) {
            // Uma conferência registrada prevalece sobre as ocorrências, inclusive quando desatualizada.
            if ($review = $reviews->get($employee->id)) {
                $statuses[$employee->id] = $review->status;

                continue;
            }

            if (isset($pending[$employee->id]) || isset($pendingOccurrenceOwners[$employee->id])) {
                $statuses[$employee->id] = AttendanceReviewStatus::WithOccurrences;

                continue;
            }

            $batch ??= app(MonthlyJourneyBatchService::class)->forCompetence($employees, $year, $month);
            $hasOccurrence = $this->hasNoScheduleOrShifts($batch, $employee, $end, $batch->shiftsCountInPeriod($employee, $start, $end) > 0);

            if (! $hasOccurrence) {
                for ($day = 1; $day <= $end->day; $day++) {
                    $journey = $batch->journeyFor($employee, Carbon::createFromDate($year, $month, $day));
                    if ($journey->isIncomplete || $journey->reviewReason !== null || $journey->occurrenceConflict || $journey->pendingOccurrence) {
                        $hasOccurrence = true;

                        break;
                    }
                }
            }

            $statuses[$employee->id] = $hasOccurrence ? AttendanceReviewStatus::WithOccurrences : AttendanceReviewStatus::Pending;
        }

        return $statuses;
    }

    private function hasNoScheduleOrShifts(MonthlyBatchContext $batch, Employee $employee, Carbon $end, bool $hasShifts): bool
    {
        return ! $hasShifts && $batch->scheduleFor($employee, $end) === null;
    }

    /**
     * @param  list<int>  $chunkIds
     * @return array<int, int>
     */
    private function pendingCountsForChunk(array $chunkIds, Carbon $startOfMonth, Carbon $endOfMonth): array
    {
        $pendingCounts = [];
        $pendingEvents = TreatmentEvent::where('status', TreatmentEventStatus::Pending)
            ->whereBetween('effective_at', [$startOfMonth, $endOfMonth])
            ->where(function ($query) use ($chunkIds): void {
                $query->whereIn('employee_id', $chunkIds)
                    ->orWhereIn('employment_id', $chunkIds);
            })
            ->get(['employee_id', 'employment_id']);

        foreach ($pendingEvents as $event) {
            foreach (array_unique(array_filter([$event->employee_id, $event->employment_id])) as $ownerId) {
                $pendingCounts[$ownerId] = ($pendingCounts[$ownerId] ?? 0) + 1;
            }
        }

        return $pendingCounts;
    }

    /**
     * Indica se a conferência registrada diverge do conjunto atual de
     * insumos da apuração, exigindo nova validação antes do fechamento.
     *
     * Compara o fingerprint registrado na conferência com o fingerprint
     * atual calculado sobre o lote mensal. Conferências legadas sem
     * fingerprint seguem validação conservadora: exigem nova análise.
     */
    public function isReviewStale(
        Employee $employee,
        ?MonthlyAttendanceReview $review,
        MonthlyBatchContext $batch,
    ): bool {
        if ($review === null || $review->fingerprint === null) {
            return $review !== null;
        }

        return ! hash_equals($review->fingerprint, $batch->fingerprintFor($employee));
    }

    /**
     * Retorna os resumos agregados e contadores de elegibilidade para a competência.
     * Utilizado para validação global de fechamento (CloseMonthlyPeriodAction) e auditorias completas.
     */
    public function getCompetenceOverview(int $year, int $month, User $actor, ?int $sectorId = null): array
    {
        $closedPeriod = ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod && $closedPeriod->status === 'closed';

        if ($isClosed) {
            $closedPeriod->loadMissing('closer');
        }

        $employees = $this->getScopedEmployeesQuery($actor, $sectorId)->get();
        $totalEmployees = $employees->count();
        $employeeIds = $employees->map(fn (Employee $employee) => $employee->id)->all();

        $startOfMonth = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        // Conferências da competência em uma única consulta.
        $reviewsByEmployee = $employeeIds
            ? MonthlyAttendanceReview::with('reviewer')
                ->where('year', $year)
                ->where('month', $month)
                ->whereIn('employee_id', $employeeIds)
                ->get()
                ->keyBy(fn (MonthlyAttendanceReview $review) => $review->employee_id)
            : collect();

        $reviewedCount = 0;
        $reviewedWithReservationCount = 0;
        $pendingCount = 0;
        $withOccurrencesCount = 0;
        $staleCount = 0;
        $occurrenceConflictEmployees = 0;

        $items = [];

        // Processamento em blocos para limitar o pico de memória,
        // preservando totais e itens idênticos ao processamento integral.
        foreach ($employees->chunk(100) as $chunk) {
            $chunkItems = $this->buildItemsForChunk($chunk, $year, $month, $closedPeriod, $isClosed, $reviewsByEmployee);

            foreach ($chunkItems as $data) {
                if (! empty($data['stale'])) {
                    $staleCount++;
                }
                if (! empty($data['occurrence_conflict_count'])) {
                    $occurrenceConflictEmployees++;
                }

                $items[] = $data;

                match ($data['status']) {
                    AttendanceReviewStatus::Reviewed => $reviewedCount++,
                    AttendanceReviewStatus::ReviewedWithReservation => $reviewedWithReservationCount++,
                    AttendanceReviewStatus::WithOccurrences => $withOccurrencesCount++,
                    default => $pendingCount++,
                };
            }
        }

        $totalChecked = $reviewedCount + $reviewedWithReservationCount;
        $blockingReasons = [];

        if (! $isClosed) {
            // Verificar condições de fechamento ordinário
            if ($totalEmployees === 0) {
                $blockingReasons[] = 'Nenhum servidor abrangido pela competência.';
            }

            if ($totalChecked < $totalEmployees) {
                $missing = $totalEmployees - $totalChecked;
                $blockingReasons[] = "Existem {$missing} colaborador(es) sem conferência concluída.";
            }

            if ($withOccurrencesCount > 0) {
                $blockingReasons[] = "Existem {$withOccurrencesCount} colaborador(es) com ocorrências não resolvidas que exigem ressalva fundamentada.";
            }

            if ($staleCount > 0) {
                $blockingReasons[] = "Existem {$staleCount} conferência(s) com dados alterados após o registro, exigindo nova validação individual.";
            }

            // Tratamentos pendentes gerais
            $pendingTreatments = TreatmentEvent::where('status', TreatmentEventStatus::Pending)
                ->whereBetween('effective_at', [$startOfMonth, $endOfMonth])
                ->count();

            if ($pendingTreatments > 0) {
                $blockingReasons[] = "Existem {$pendingTreatments} solicitações de tratamento de ponto pendentes de aprovação pelo RH.";
            }

            $pendingOccurrences = EmployeeOccurrence::where('status', TreatmentEventStatus::Pending)
                ->where('start_date', '<=', $endOfMonth->toDateString())
                ->where('end_date', '>=', $startOfMonth->toDateString())
                ->count();

            if ($pendingOccurrences > 0) {
                $blockingReasons[] = "Existem {$pendingOccurrences} solicitação(ões) de ocorrência pendentes de aprovação pelo RH.";
            }

            if ($occurrenceConflictEmployees > 0) {
                $blockingReasons[] = "Existem {$occurrenceConflictEmployees} colaborador(es) com conflito de ocorrência que exige conciliação antes do fechamento.";
            }
        }

        return [
            'year' => $year,
            'month' => $month,
            'is_closed' => $isClosed,
            'closed_period' => $closedPeriod,
            'total_employees' => $totalEmployees,
            'reviewed_count' => $reviewedCount,
            'reviewed_with_reservation_count' => $reviewedWithReservationCount,
            'pending_count' => $pendingCount,
            'with_occurrences_count' => $withOccurrencesCount,
            'can_close' => empty($blockingReasons) && ! $isClosed && $totalEmployees > 0,
            'blocking_reasons' => $blockingReasons,
            'items' => $items,
        ];
    }

    /**
     * Quantidade de tratamentos pendentes do colaborador na competência.
     */
    protected function pendingTreatmentsCountFor(Employee $employee, int $year, int $month): int
    {
        $startDate = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        return TreatmentEvent::where(function ($query) use ($employee) {
            $query->where('employee_id', $employee->id)
                ->orWhere('employment_id', $employee->id);
        })
            ->where('status', TreatmentEventStatus::Pending)
            ->whereBetween('effective_at', [$startDate, $endDate])
            ->count();
    }

    /**
     * Indica se o colaborador possui plantões no período da competência.
     */
    protected function hasShiftsInPeriod(Employee $employee, int $year, int $month): bool
    {
        $startDate = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        return ShiftAssignment::where('employee_id', $employee->id)
            ->forPeriod($startDate, $endDate)
            ->exists();
    }

    /**
     * Registro de conferência salvo para o colaborador na competência.
     */
    protected function findReview(Employee $employee, int $year, int $month): ?MonthlyAttendanceReview
    {
        return MonthlyAttendanceReview::where('employee_id', $employee->id)
            ->where('year', $year)
            ->where('month', $month)
            ->first();
    }
}
