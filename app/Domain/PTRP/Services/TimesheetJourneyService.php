<?php

namespace App\Domain\PTRP\Services;

use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\DTOs\CalculatedJourney;
use App\Domain\PTRP\DTOs\MonthlyDifferencesSummary;
use App\Domain\PTRP\DTOs\TimeBankMonthlySummary;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Services\WorkTimeSettlementService;
use App\Domain\WorkSchedule\Services\ShiftMidnightService;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\ShiftAssignment;
use App\Models\TimeBankPolicy;
use App\Models\TimeEntry;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class TimesheetJourneyService
{
    public function __construct(
        protected CalculateDailyJourneyAction $calculateDailyJourneyAction,
        protected TimeBankStatementService $timeBankStatementService,
        protected ?TimeBankReconciliationService $reconciliationService = null,
    ) {
        $this->reconciliationService ??= app(TimeBankReconciliationService::class);
    }

    /**
     * Resolve de forma soberana e integrada ao PTRP todas as informações do espelho de ponto:
     * - Utiliza snapshots congelados quando a competência estiver fechada;
     * - Executa o motor analítico CalculateDailyJourneyAction quando estiver aberta;
     * - Classifica estados de jornada de forma consistente (concluída, em andamento, incompleta, etc.);
     * - Apura indicadores com separação rigorosa de critérios e identificação de dados provisórios/parciais.
     *
     * @return array<string, mixed>
     */
    public function resolveMonthData(User $targetUser, int $year, int $month): array
    {
        $employee = Employee::with(['sector.establishment', 'workSchedule'])
            ->where('user_id', $targetUser->id)
            ->first();

        // Se o usuário não possuir registro de Employee, NÃO cria cadastro ou CPF fictício
        if (! $employee) {
            return $this->resolveForMissingEmployee($targetUser, $year, $month);
        }

        $periodStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $periodEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth();

        $closedPeriod = ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod && $closedPeriod->status === 'closed';

        $policy = TimeBankPolicy::forDate($periodEnd);

        // Cenário 1: Competência Fechada — Carregar do Snapshot Imutável
        if ($isClosed) {
            $snapshot = $closedPeriod->currentSnapshots()
                ->where('employee_id', $employee->id)
                ->first();

            if ($snapshot && ! empty($snapshot->journey_snapshot)) {
                return $this->resolveFromClosedSnapshot(
                    targetUser: $targetUser,
                    employee: $employee,
                    closedPeriod: $closedPeriod,
                    snapshot: $snapshot,
                    policy: $policy,
                    year: $year,
                    month: $month
                );
            }

            // Competência fechada sem snapshot: NÃO executa cálculo ao vivo!
            return $this->resolveFromMissingClosedSnapshot(
                targetUser: $targetUser,
                employee: $employee,
                closedPeriod: $closedPeriod,
                year: $year,
                month: $month
            );
        }

        // Cenário 2: Competência Aberta — Apuração Analítica em Tempo Real via PTRP
        return $this->resolveFromLiveCalculation(
            targetUser: $targetUser,
            employee: $employee,
            policy: $policy,
            year: $year,
            month: $month,
            periodStart: $periodStart,
            periodEnd: $periodEnd
        );
    }

    /**
     * Monta dados a partir de snapshot congelado de competência fechada.
     */
    protected function resolveFromClosedSnapshot(
        User $targetUser,
        Employee $employee,
        ClosedPeriod $closedPeriod,
        $snapshot,
        ?TimeBankPolicy $policy,
        int $year,
        int $month
    ): array {
        $journeysData = $snapshot->journey_snapshot;
        $timeBankData = $snapshot->time_bank_snapshot;

        $groupedEntries = [];
        $daysCalculated = [];
        $totalWorkedMinutes = 0;
        $completedDaysCount = 0;
        $totalPunchesCount = 0;
        $incompleteDaysCount = 0;

        $positiveMinutes = 0;
        $negativeMinutes = 0;
        $provisionalPositiveMinutes = 0;
        $provisionalNegativeMinutes = 0;
        $concludedDaysCount = 0;
        $pendingDaysCount = 0;
        $uncalculableDaysCount = 0;
        $hasHistoricalUnavailable = false;
        $flexibleDayShiftsCount = 0;
        $flexibleNightShiftsCount = 0;
        $flexiblePendingShiftsCount = 0;

        $treatmentSnapshot = $snapshot->treatment_snapshot ?? [];
        $scheduleSnapshot = $snapshot->schedule_snapshot ?? [];
        $snapshotTreatmentsByDate = collect($treatmentSnapshot)
            ->groupBy(fn ($t) => substr($t['effective_at'] ?? '', 0, 10));

        // Recupera batidas brutas para compor a exibição de evidências e coordenadas
        $rawPunchesByDate = $this->loadRawEntriesGroupedByDate($targetUser, $employee, $year, $month);

        foreach ($journeysData as $j) {
            if (! is_array($j) || empty($j['date'])) {
                continue;
            }
            $date = $j['date'];
            $effectivePunches = $j['effective_punches'] ?? [];
            $workedMinutes = (int) ($j['worked_minutes'] ?? 0);
            $isIncomplete = (bool) ($j['is_incomplete'] ?? false);
            $hasSchedule = (bool) ($j['has_schedule'] ?? true);
            $isPendingConfig = (bool) ($j['is_pending_configuration'] ?? false);
            $hasScheduledKey = array_key_exists('scheduled_minutes', $j);
            $scheduledMinutes = $hasScheduledKey ? (int) $j['scheduled_minutes'] : null;
            $originalScheduledMinutes = array_key_exists('original_scheduled_minutes', $j)
                ? (int) $j['original_scheduled_minutes']
                : $scheduledMinutes;
            $justifiedMinutes = (int) ($j['justified_minutes'] ?? 0);
            $absenceMinutes = (int) ($j['absence_minutes'] ?? 0);
            $occurrence = is_array($j['occurrence'] ?? null) ? $j['occurrence'] : null;
            $occurrenceConflict = ! empty($j['occurrence_conflict']);
            $pendingOccurrence = ! empty($j['pending_occurrence']);
            $hasDayTreatments = $snapshotTreatmentsByDate->has($date);

            if ($workedMinutes > 0 || ! empty($effectivePunches) || isset($rawPunchesByDate[$date])
                || $hasDayTreatments || $occurrence !== null || $occurrenceConflict || $pendingOccurrence || $justifiedMinutes > 0) {
                $totalWorkedMinutes += $workedMinutes;
                $punchesCount = count($effectivePunches);
                $totalPunchesCount += $punchesCount;

                if (! $isIncomplete && $workedMinutes > 0) {
                    $completedDaysCount++;
                } elseif ($isIncomplete) {
                    $incompleteDaysCount++;
                }

                $hours = intdiv($workedMinutes, 60);
                $remMinutes = $workedMinutes % 60;

                // Apuração da Diferença a partir do Snapshot Imutável
                if ($scheduledMinutes === null) {
                    $diffState = 'historical_unavailable';
                    $diffMinutes = null;
                    $formattedDiff = 'Histórico indisponível';
                    $diffBadgeClass = 'bg-gray-100 text-gray-600 border-gray-200';
                    $hasHistoricalUnavailable = true;
                    $uncalculableDaysCount++;
                } elseif (! $hasSchedule || $isPendingConfig) {
                    $diffState = 'uncalculable';
                    $diffMinutes = null;
                    $formattedDiff = 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.';
                    $diffBadgeClass = 'bg-gray-100 text-gray-700 border-gray-300';
                    $uncalculableDaysCount++;
                } elseif ($isIncomplete) {
                    $diffState = 'pending';
                    $diffMinutes = null;
                    $formattedDiff = 'Apuração pendente';
                    $diffBadgeClass = 'bg-amber-50 text-amber-800 border-amber-300';
                    $pendingDaysCount++;

                    $prelimDiff = $workedMinutes - $scheduledMinutes;
                    if ($prelimDiff > 0) {
                        $provisionalPositiveMinutes += $prelimDiff;
                    } elseif ($prelimDiff < 0) {
                        $provisionalNegativeMinutes += $prelimDiff;
                    }
                } else {
                    $diffState = 'calculated';
                    if (array_key_exists('daily_difference_minutes', $j) && $j['daily_difference_minutes'] !== null) {
                        $diffMinutes = (int) $j['daily_difference_minutes'];
                    } elseif ($workedMinutes === 0 && $scheduledMinutes > 0 && ((int) ($j['absence_minutes'] ?? 0) === 0)) {
                        // Ausência abonada/justificada registrada no snapshot
                        $diffMinutes = 0;
                    } else {
                        $diffMinutes = $workedMinutes - $scheduledMinutes;
                    }

                    $formattedDiff = CalculatedJourney::formatDifferenceMinutes($diffMinutes);
                    $diffBadgeClass = match (true) {
                        $diffMinutes > 0 => 'bg-emerald-50 text-emerald-800 border-emerald-300',
                        $diffMinutes < 0 => 'bg-rose-50 text-rose-800 border-rose-300',
                        default => 'bg-slate-100 text-slate-700 border-slate-300',
                    };

                    $concludedDaysCount++;
                    if ($diffMinutes > 0) {
                        $positiveMinutes += $diffMinutes;
                    } elseif ($diffMinutes < 0) {
                        $negativeMinutes += $diffMinutes;
                    }
                }

                $humanWorked = CalculatedJourney::formatHumanHoursMinutes($workedMinutes);
                $humanScheduled = $scheduledMinutes !== null ? CalculatedJourney::formatHumanHoursMinutes($scheduledMinutes) : 'N/D';

                if ($diffState === 'uncalculable' || ! $hasSchedule || $isPendingConfig) {
                    $humanStatement = 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.';
                    $humanDiff = 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.';
                    $attReason = 'Escala precisa ser configurada';
                } elseif ($isIncomplete) {
                    $humanStatement = 'Jornada incompleta: registre as marcações pendentes.';
                    $humanDiff = 'Apuração pendente de marcações.';
                    $attReason = 'Jornada incompleta (marcação em aberto).';
                } elseif ($scheduledMinutes > 0 && $workedMinutes > 0) {
                    $humanStatement = sprintf('Você trabalhou %s de uma jornada prevista de %s.', $humanWorked, $humanScheduled);
                    $humanDiff = $diffMinutes === 0
                        ? 'Diferença: 0 minutos (jornada cumprida exatamente conforme o previsto).'
                        : sprintf('Diferença: %s%d minutos.', $diffMinutes > 0 ? '+' : '', $diffMinutes);
                    $attReason = $diffMinutes < 0 ? sprintf('Diferença negativa de %d minutos apurada.', abs($diffMinutes)) : null;
                } elseif ($scheduledMinutes === 0 && $workedMinutes > 0) {
                    $humanStatement = sprintf('Você trabalhou %s em dia sem expediente previsto.', $humanWorked);
                    $humanDiff = sprintf('Diferença: +%d minutos.', $workedMinutes);
                    $attReason = null;
                } elseif ($occurrence !== null && ($occurrence['effect'] ?? null) === 'offset' && $scheduledMinutes === 0 && $workedMinutes === 0) {
                    $compMin = (int) ($j['compensated_minutes'] ?? ($occurrence['compensated_minutes'] ?? 0));
                    $humanStatement = sprintf('%s — folga compensatória integral (%s).', $occurrence['label'] ?? 'Folga compensatória', CalculatedJourney::formatMinutes($compMin));
                    $humanDiff = 'Diferença: 0 minutos.';
                    $attReason = null;
                } elseif ($occurrence !== null && ($occurrence['effect'] ?? null) === 'suspend' && $workedMinutes === 0) {
                    $humanStatement = sprintf('%s — previsão dispensada.', $occurrence['label'] ?? 'Férias');
                    $humanDiff = 'Diferença: 0 minutos.';
                    $attReason = null;
                } elseif ($scheduledMinutes > 0 && $workedMinutes === 0 && ($justifiedMinutes > 0 || $absenceMinutes === 0)) {
                    if ($absenceMinutes > 0) {
                        $humanStatement = sprintf(
                            '%s — justificativa parcial (%s) com falta residual de %s.',
                            $occurrence['label'] ?? 'Ocorrência',
                            CalculatedJourney::formatMinutes($justifiedMinutes),
                            CalculatedJourney::formatMinutes($absenceMinutes)
                        );
                        $humanDiff = sprintf('Diferença funcional: %s%d minutos.', $diffMinutes > 0 ? '+' : '', $diffMinutes);
                        $attReason = sprintf('Falta residual de %d minutos após justificativa parcial.', $absenceMinutes);
                    } else {
                        $humanStatement = $occurrence !== null
                            ? sprintf('%s — ausência integral justificada.', $occurrence['label'] ?? 'Ocorrência')
                            : 'Ausência integral abonada/justificada.';
                        $humanDiff = 'Diferença funcional: 0 minutos (ausência integral justificada).';
                        $attReason = null;
                    }
                } else {
                    $humanStatement = 'Dia de folga ou sem expediente previsto.';
                    $humanDiff = 'Diferença: 0 minutos.';
                    $attReason = null;
                }

                $dayTreatments = collect($snapshotTreatmentsByDate->get($date, []))->map(fn ($t) => (object) [
                    'id' => $t['id'] ?? null,
                    'type' => is_string($t['type'] ?? null) ? TreatmentEventType::tryFrom($t['type']) ?? $t['type'] : $t['type'],
                    'status' => TreatmentEventStatus::Approved,
                    'effective_at' => isset($t['effective_at']) ? Carbon::parse($t['effective_at']) : null,
                    'reason_text' => $t['reason_text'] ?? null,
                    'reference_punch_id' => $t['reference_punch_id'] ?? null,
                ]);

                $grossBalanceMinutes = array_key_exists('gross_balance_minutes', $j)
                    ? (int) $j['gross_balance_minutes']
                    : ($scheduledMinutes !== null ? $workedMinutes - $scheduledMinutes : null);
                $functionalBalanceMinutes = array_key_exists('functional_balance_minutes', $j)
                    ? ($j['functional_balance_minutes'] !== null ? (int) $j['functional_balance_minutes'] : null)
                    : $diffMinutes;
                $isSuspendedByOccurrence = $occurrence !== null && in_array($occurrence['effect'] ?? null, ['suspend', 'offset'], true);

                $daysCalculated[$date] = [
                    'minutes' => $workedMinutes,
                    'hours' => $hours,
                    'remMinutes' => $remMinutes,
                    'formatted' => sprintf('%02dh %02dm', $hours, $remMinutes),
                    'status' => 'closed_period',
                    'status_label' => 'Período Fechado',
                    'status_badge_class' => 'bg-slate-100 text-slate-800 border-slate-300',
                    'is_incomplete' => $isIncomplete,
                    'is_open' => false,
                    'notes' => $j['treatment_notes'] ?? [],
                    'original_scheduled_minutes' => $originalScheduledMinutes ?? 0,
                    'scheduled_minutes' => $scheduledMinutes ?? 0,
                    'scheduled_formatted' => $scheduledMinutes !== null ? CalculatedJourney::formatMinutes($scheduledMinutes) : 'N/D',
                    'worked_formatted' => CalculatedJourney::formatMinutes($workedMinutes),
                    'absence_minutes' => $absenceMinutes,
                    'night_minutes' => (int) ($j['physical_night_minutes'] ?? ($j['night_work']['physical_night_minutes'] ?? 0)),
                    'night_equivalent_minutes' => (int) ($j['legal_night_equivalent_minutes'] ?? ($j['night_work']['legal_night_equivalent_minutes'] ?? 0)),
                    'overtime_minutes' => (int) ($j['overtime_minutes'] ?? 0),
                    'has_schedule' => $hasSchedule,
                    'is_pending_configuration' => $isPendingConfig,
                    'is_day_off' => ((int) ($scheduledMinutes ?? 0)) === 0 && $hasSchedule && ! $isSuspendedByOccurrence,
                    'shift_code' => $j['shift_code'] ?? null,
                    'identified_shift_turn' => $j['identified_shift_turn'] ?? null,
                    'identified_shift_turn_label' => $j['identified_shift_turn_label'] ?? null,
                    'treatments' => $dayTreatments,
                    'effective_punches' => $effectivePunches,
                    'difference_minutes' => $diffMinutes,
                    'gross_balance_minutes' => $grossBalanceMinutes,
                    'functional_balance_minutes' => $functionalBalanceMinutes,
                    'difference_state' => $diffState,
                    'formatted_difference' => $formattedDiff,
                    'difference_badge_class' => $diffBadgeClass,
                    'tolerated_minutes' => (int) ($j['tolerated_minutes'] ?? 0),
                    'justified_minutes' => $justifiedMinutes,
                    'compensated_minutes' => (int) ($j['compensated_minutes'] ?? 0),
                    'occurrence' => $occurrence,
                    'occurrence_conflict' => $occurrenceConflict,
                    'pending_occurrence' => $pendingOccurrence,
                    'settlement_modality' => $j['settlement_modality'] ?? null,
                    'destined_to_payroll_minutes' => (int) ($j['destined_to_payroll_minutes'] ?? 0),
                    'destined_to_compensation_minutes' => (int) ($j['destined_to_compensation_minutes'] ?? 0),
                    'human_work_statement' => $humanStatement,
                    'human_difference' => $humanDiff,
                    'human_worked' => $humanWorked,
                    'human_scheduled' => $humanScheduled,
                    'attention_reason' => $attReason,
                ];

                $snapTurn = $j['identified_shift_turn'] ?? null;
                if ($snapTurn === 'day') {
                    $flexibleDayShiftsCount++;
                } elseif ($snapTurn === 'night') {
                    $flexibleNightShiftsCount++;
                } elseif ($snapTurn === 'pending') {
                    $flexiblePendingShiftsCount++;
                }

                $entries = collect([]);
                $effectivePunchIds = collect($effectivePunches)->pluck('id')->filter()->all();

                if (isset($rawPunchesByDate[$date])) {
                    foreach ($rawPunchesByDate[$date] as $raw) {
                        $clone = clone $raw;
                        $isEffective = in_array($clone->id, $effectivePunchIds, true)
                            || collect($effectivePunches)->contains(fn ($p) => ($p['nsr'] ?? null) && (int) $p['nsr'] === (int) $clone->nsr);
                        $clone->is_disregarded = ! $isEffective;
                        $entries->push($clone);
                    }
                }

                foreach ($effectivePunches as $p) {
                    if (($p['source'] ?? '') === 'ptrp_manual') {
                        $pTime = isset($p['timestamp']) ? Carbon::parse($p['timestamp']) : Carbon::parse($date.' '.($p['time'] ?? '00:00'));
                        $dir = $p['type'] ?? ($p['direction'] ?? 'in');
                        $entries->push((object) [
                            'id' => (string) ($p['id'] ?? uniqid()),
                            'type' => $dir,
                            'timestamp' => $pTime,
                            'is_manual' => true,
                            'latitude' => null,
                            'longitude' => null,
                            'has_valid_location' => false,
                            'nsr' => null,
                            'receipt' => null,
                            'is_disregarded' => false,
                            'reason' => $p['reason'] ?? null,
                        ]);
                    }
                }

                if ($entries->isEmpty() && ! empty($effectivePunches)) {
                    $entries = $this->formatEffectivePunchesAsEntries($effectivePunches, $date);
                }

                $groupedEntries[$date] = $entries->sortBy('timestamp')->values();
            }
        }

        krsort($groupedEntries);

        $monthHours = intdiv($totalWorkedMinutes, 60);
        $monthRemMinutes = $totalWorkedMinutes % 60;
        $monthFormatted = sprintf('%dh %02dm', $monthHours, $monthRemMinutes);

        $workedDaysCount = $completedDaysCount;
        $avgMinutes = $workedDaysCount > 0 ? (int) round($totalWorkedMinutes / $workedDaysCount) : 0;
        $avgFormatted = $workedDaysCount > 0 ? sprintf('%02dh %02dm', intdiv($avgMinutes, 60), $avgMinutes % 60) : 'N/D';

        $netMinutes = $positiveMinutes + $negativeMinutes;
        $notes = [
            'Dados congelados em snapshot auditado. Competência fiscalmente fechada.',
            'A diferença líquida é uma apuração puramente matemática entre previstas e trabalhadas e não representa compensação jurídica automática de créditos e débitos.',
        ];

        if ($hasHistoricalUnavailable) {
            $notes[] = 'Campos de previsão ou escala não estavam disponíveis no snapshot legado.';
        }

        $summaryStatus = $hasHistoricalUnavailable && $concludedDaysCount === 0 ? 'historical' : 'definitive';
        $summaryStatusLabel = $summaryStatus === 'historical'
            ? 'Histórico Legado'
            : sprintf('Definitiva (Snapshot imutável v%s)', $closedPeriod->snapshot_version);

        $timeBankSummary = TimeBankMonthlySummary::fromSnapshot($timeBankData, $year, $month, $employee, $closedPeriod);

        $operatesTimeBank = ($timeBankSummary && $timeBankSummary->operatesTimeBank);

        $reconciliationResult = ($timeBankSummary && $operatesTimeBank)
            ? $this->reconciliationService->reconcile($employee, $year, $month, $timeBankSummary, $daysCalculated, $closedPeriod)
            : null;

        $differencesSummary = new MonthlyDifferencesSummary(
            positiveMinutes: $positiveMinutes,
            negativeMinutes: $negativeMinutes,
            netMinutes: $netMinutes,
            status: $summaryStatus,
            statusLabel: $summaryStatusLabel,
            concludedDaysCount: $concludedDaysCount,
            pendingDaysCount: $pendingDaysCount,
            uncalculableDaysCount: $uncalculableDaysCount,
            settlementModality: null,
            operatesTimeBank: $operatesTimeBank,
            provisionalPositiveMinutes: $provisionalPositiveMinutes,
            provisionalNegativeMinutes: $provisionalNegativeMinutes,
            notes: $notes,
            destinationDescription: $operatesTimeBank
                ? 'Competência fechada com registro em banco de horas.'
                : 'Competência fechada sem movimentação de banco de horas.',
        );

        return [
            'isClosedPeriod' => true,
            'closedPeriod' => $closedPeriod,
            'snapshotVersion' => $closedPeriod->snapshot_version,
            'groupedEntries' => $groupedEntries,
            'daysCalculated' => $daysCalculated,
            'totalMonthFormatted' => $monthFormatted,
            'totalWorkedMinutes' => $totalWorkedMinutes,
            'workedDaysCount' => $workedDaysCount,
            'completedDaysCount' => $completedDaysCount,
            'incompleteDaysCount' => $incompleteDaysCount,
            'totalPunches' => $totalPunchesCount,
            'avgFormatted' => $avgFormatted,
            'avgCriteria' => sprintf('Média apurada sobre os %d dias com jornada concluída (Snapshot imutável)', $workedDaysCount),
            'isPartial' => false,
            'timeBankSummary' => $timeBankSummary,
            'reconciliationResult' => $reconciliationResult,
            'policy' => $policy,
            'employee' => $employee,
            'differencesSummary' => $differencesSummary,
            'monthlyDifferencesSummary' => $differencesSummary,
            'operatesTimeBank' => $operatesTimeBank,
            'scheduleSnapshot' => $scheduleSnapshot,
            'shiftsSnapshot' => $snapshot->shifts_snapshot ?? [],
            'calendarSnapshot' => $snapshot->calendar_snapshot ?? [],
            'ruleProfileSnapshot' => $snapshot->rule_profile_snapshot ?? null,
            'treatmentSnapshot' => $treatmentSnapshot,
            'occurrenceSnapshot' => $snapshot->occurrence_snapshot ?? [],
            'employeeSnapshot' => $snapshot->employee_snapshot ?? [],
            'flexibleDayShiftsCount' => $flexibleDayShiftsCount,
            'flexibleNightShiftsCount' => $flexibleNightShiftsCount,
            'flexiblePendingShiftsCount' => $flexiblePendingShiftsCount,
            'hasFlexibleShifts' => ($flexibleDayShiftsCount + $flexibleNightShiftsCount + $flexiblePendingShiftsCount) > 0,
        ];
    }

    /**
     * Apura dados dinâmicos em tempo real via PTRP quando a competência estiver aberta.
     */
    protected function resolveFromLiveCalculation(
        User $targetUser,
        Employee $employee,
        ?TimeBankPolicy $policy,
        int $year,
        int $month,
        Carbon $periodStart,
        Carbon $periodEnd
    ): array {
        $allMonthTreatments = TreatmentEvent::with(['requester', 'approver', 'rejecter'])
            ->where(function ($q) use ($employee) {
                $q->where('employee_id', $employee->id)
                    ->orWhere('employment_id', $employee->id);
            })
            ->whereBetween('effective_at', [$periodStart, $periodEnd])
            ->orderBy('created_at', 'desc')
            ->get();

        $treatmentsByDate = $allMonthTreatments->groupBy(fn ($t) => $t->effective_at->format('Y-m-d'));
        $treatmentsByPunchId = $allMonthTreatments->whereNotNull('reference_punch_id')->groupBy('reference_punch_id');
        $pendingTreatments = $allMonthTreatments->where('status', TreatmentEventStatus::Pending)->groupBy(fn ($t) => $t->effective_at->format('Y-m-d'));

        $rawPunchesByDate = $this->loadRawEntriesGroupedByDate($targetUser, $employee, $year, $month);
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$employee]), $year, $month);

        // Identifica todas as datas no mês que possuem marcações, tratamentos ou ocorrências
        $activeDates = collect(array_keys($rawPunchesByDate))
            ->merge($treatmentsByDate->keys())
            ->merge($batch->occurrenceDatesFor($employee))
            ->unique()
            ->sortDesc()
            ->values();

        $groupedEntries = [];
        $daysCalculated = [];
        $totalWorkedMinutes = 0;
        $completedDaysCount = 0;
        $incompleteDaysCount = 0;
        $inProgressDaysCount = 0;
        $pendingTreatmentDaysCount = 0;
        $totalPunchesCount = 0;

        $positiveMinutes = 0;
        $negativeMinutes = 0;
        $provisionalPositiveMinutes = 0;
        $provisionalNegativeMinutes = 0;
        $concludedDaysCount = 0;
        $pendingDaysCount = 0;
        $uncalculableDaysCount = 0;
        $destinedToPayrollTotal = 0;
        $destinedToCompTotal = 0;
        $flexibleDayShiftsCount = 0;
        $flexibleNightShiftsCount = 0;
        $flexiblePendingShiftsCount = 0;

        foreach ($activeDates as $dateStr) {
            $date = Carbon::parse($dateStr);
            $calculated = $batch->journeyFor($employee, $date);

            $workedMinutes = $calculated->workedMinutes;
            $isIncomplete = $calculated->isIncomplete;
            $effectivePunches = $calculated->effectivePunches;
            $hasPendingTreatment = isset($pendingTreatments[$dateStr]);
            $hasPendingCoverage = $hasPendingTreatment || $calculated->pendingOccurrence;

            $totalWorkedMinutes += $workedMinutes;
            // A saída usada na continuidade já é contada na sua data de registro.
            $totalPunchesCount += count(array_filter($effectivePunches, fn ($punch) => empty($punch['is_next_day_exit'])));

            // Determinação de status contextual rigorosa
            $statusInfo = $this->determineDayStatus($date, $calculated, $hasPendingTreatment, $employee);

            if ($statusInfo['key'] === 'concluded') {
                $completedDaysCount++;
            } elseif ($statusInfo['key'] === 'in_progress') {
                $inProgressDaysCount++;
            } elseif ($statusInfo['key'] === 'incomplete') {
                $incompleteDaysCount++;
            }

            if ($hasPendingCoverage) {
                $pendingTreatmentDaysCount++;
            }

            $hours = intdiv($workedMinutes, 60);
            $remMinutes = $workedMinutes % 60;

            $dayTreatments = $treatmentsByDate->get($dateStr, collect([]));

            $diffMinutes = $calculated->dailyDifferenceMinutes();
            $diffState = $calculated->differenceState();
            $formattedDiff = $calculated->formattedDifference();

            if ($hasPendingCoverage && $diffState === 'calculated') {
                $diffState = 'partial';
            }

            $diffBadgeClass = match ($diffState) {
                'uncalculable' => 'bg-gray-100 text-gray-700 border-gray-300',
                'pending' => 'bg-amber-50 text-amber-800 border-amber-300',
                'partial' => 'bg-amber-50 text-amber-800 border-amber-300',
                'calculated' => match (true) {
                    $diffMinutes > 0 => 'bg-emerald-50 text-emerald-800 border-emerald-300',
                    $diffMinutes < 0 => 'bg-rose-50 text-rose-800 border-rose-300',
                    default => 'bg-slate-100 text-slate-700 border-slate-300',
                },
                default => 'bg-gray-100 text-gray-700 border-gray-300',
            };

            if ($diffState === 'calculated') {
                $concludedDaysCount++;
                if ($diffMinutes > 0) {
                    $positiveMinutes += $diffMinutes;
                } elseif ($diffMinutes < 0) {
                    $negativeMinutes += $diffMinutes;
                }
                $destinedToPayrollTotal += $calculated->destinedToPayrollMinutes;
                $destinedToCompTotal += $calculated->destinedToCompensationMinutes;
            } elseif ($diffState === 'pending' || $diffState === 'partial') {
                $pendingDaysCount++;
                $pDiff = $workedMinutes - $calculated->scheduledMinutes;
                if ($pDiff > 0) {
                    $provisionalPositiveMinutes += $pDiff;
                } elseif ($pDiff < 0) {
                    $provisionalNegativeMinutes += $pDiff;
                }
            } elseif ($diffState === 'uncalculable') {
                $uncalculableDaysCount++;
            }

            if ($calculated->identifiedShiftTurn === 'day') {
                $flexibleDayShiftsCount++;
            } elseif ($calculated->identifiedShiftTurn === 'night') {
                $flexibleNightShiftsCount++;
            } elseif ($calculated->identifiedShiftTurn === 'pending') {
                $flexiblePendingShiftsCount++;
            }

            $isSuspendedByOccurrence = $calculated->occurrence !== null && in_array($calculated->occurrence['effect'] ?? null, ['suspend', 'offset'], true);

            $daysCalculated[$dateStr] = [
                'minutes' => $workedMinutes,
                'hours' => $hours,
                'remMinutes' => $remMinutes,
                'formatted' => sprintf('%02dh %02dm', $hours, $remMinutes),
                'status' => $statusInfo['key'],
                'status_label' => $statusInfo['label'],
                'status_badge_class' => $statusInfo['badge_class'],
                'is_incomplete' => $isIncomplete,
                'is_open' => ($statusInfo['key'] === 'in_progress'),
                'notes' => $calculated->treatmentNotes,
                'original_scheduled_minutes' => $calculated->originalScheduledMinutes ?? $calculated->scheduledMinutes,
                'scheduled_minutes' => $calculated->scheduledMinutes,
                'scheduled_formatted' => $calculated->formattedScheduled(),
                'worked_formatted' => $calculated->formattedWorked(),
                'absence_minutes' => $calculated->absenceMinutes,
                'night_minutes' => $calculated->nightWorkedMinutes(),
                'night_equivalent_minutes' => $calculated->legalNightEquivalentMinutes(),
                'overtime_minutes' => $calculated->overtimeMinutes,
                'has_schedule' => $calculated->hasSchedule,
                'is_pending_configuration' => $calculated->isPendingConfiguration,
                'is_day_off' => $calculated->scheduledMinutes === 0 && $calculated->hasSchedule && ! $isSuspendedByOccurrence,
                'shift_code' => $calculated->shiftCode,
                'identified_shift_turn' => $calculated->identifiedShiftTurn,
                'identified_shift_turn_label' => $calculated->identifiedShiftTurnLabel,
                'has_pending_treatment' => $hasPendingCoverage,
                'treatments' => $dayTreatments,
                'difference_minutes' => $diffMinutes,
                'gross_balance_minutes' => $calculated->grossBalanceMinutes(),
                'functional_balance_minutes' => $calculated->functionalBalanceMinutes(),
                'difference_state' => $diffState,
                'formatted_difference' => $formattedDiff,
                'difference_badge_class' => $diffBadgeClass,
                'tolerated_minutes' => $calculated->toleratedMinutes,
                'justified_minutes' => $calculated->justifiedMinutes,
                'compensated_minutes' => $calculated->compensatedMinutes,
                'occurrence' => $calculated->occurrence,
                'occurrence_conflict' => $calculated->occurrenceConflict,
                'pending_occurrence' => $calculated->pendingOccurrence,
                'settlement_modality' => $calculated->settlementModality?->value,
                'destined_to_payroll_minutes' => $calculated->destinedToPayrollMinutes,
                'destined_to_compensation_minutes' => $calculated->destinedToCompensationMinutes,
                'human_work_statement' => $calculated->humanWorkStatement(),
                'human_difference' => $calculated->humanDifference(),
                'human_worked' => CalculatedJourney::formatHumanHoursMinutes($workedMinutes),
                'human_scheduled' => CalculatedJourney::formatHumanHoursMinutes($calculated->scheduledMinutes),
                'attention_reason' => $calculated->attentionReason() ?? ($hasPendingTreatment ? 'Tratamento pendente de análise' : null),
                'effective_punches' => $calculated->effectivePunches,
            ];

            $entries = collect([]);
            if (isset($rawPunchesByDate[$dateStr])) {
                foreach ($rawPunchesByDate[$dateStr] as $rawEntry) {
                    $entry = clone $rawEntry;
                    $punchTreatment = $treatmentsByPunchId->get($entry->id)?->first();
                    $entry->treatment = $punchTreatment;
                    $entry->is_disregarded = ($punchTreatment && $punchTreatment->type === TreatmentEventType::PunchDisregarded && $punchTreatment->status === TreatmentEventStatus::Approved);
                    $entry->has_pending_disregard = ($punchTreatment && $punchTreatment->type === TreatmentEventType::PunchDisregarded && $punchTreatment->status === TreatmentEventStatus::Pending);
                    $entry->has_rejected_disregard = ($punchTreatment && $punchTreatment->type === TreatmentEventType::PunchDisregarded && $punchTreatment->status === TreatmentEventStatus::Rejected);
                    $entries->push($entry);
                }
            }

            // Inserções manuais aprovadas pelo RH
            $approvedManuals = $dayTreatments
                ->where('type', TreatmentEventType::ManualPunchAdded)
                ->where('status', TreatmentEventStatus::Approved);

            foreach ($approvedManuals as $manual) {
                $dir = $manual->new_value_json['direction'] ?? null;
                if (! $dir) {
                    $priorEntry = $entries->filter(fn ($e) => Carbon::parse($e->timestamp)->lte(Carbon::parse($manual->effective_at)))->sortBy('timestamp')->last();
                    $dir = ($priorEntry && (($priorEntry->type ?? '') === 'in')) ? 'out' : 'in';
                }
                $entries->push((object) [
                    'id' => (string) $manual->id,
                    'type' => $dir,
                    'timestamp' => $manual->effective_at,
                    'is_manual' => true,
                    'latitude' => null,
                    'longitude' => null,
                    'has_valid_location' => false,
                    'nsr' => null, // Nunca criar NSR fictício
                    'receipt' => null,
                    'treatment' => $manual,
                    'is_disregarded' => false,
                    'has_pending_disregard' => false,
                    'has_rejected_disregard' => false,
                    'reason' => $manual->reason_text,
                ]);
            }

            // Sincronizar os sentidos efetivos e metadados de reclassificação a partir da apuração canônica
            $effPunchesMap = collect($calculated->effectivePunches)->keyBy(fn ($p) => (string) ($p['id'] ?? ''));
            foreach ($entries as $entry) {
                $eff = $effPunchesMap->get((string) $entry->id);
                if ($eff) {
                    $entry->effective_direction = $eff['effective_direction'] ?? $entry->type;
                    $entry->original_direction = $eff['original_direction'] ?? $entry->type;
                    $entry->is_direction_reclassified = ! empty($eff['is_direction_reclassified']);
                    $entry->reclassification_reason = $eff['reclassification_reason'] ?? null;
                    $entry->type = $entry->effective_direction;
                    $entry->direction = $entry->effective_direction;
                    $entry->is_duplicate = ! empty($eff['is_duplicate']);
                } else {
                    $entry->effective_direction = $entry->type;
                    $entry->original_direction = $entry->type;
                    $entry->is_direction_reclassified = false;
                    $entry->reclassification_reason = null;
                    $entry->direction = $entry->type;
                }
            }

            $groupedEntries[$dateStr] = $entries->sortBy('timestamp')->values();
        }

        $monthHours = intdiv($totalWorkedMinutes, 60);
        $monthRemMinutes = $totalWorkedMinutes % 60;
        $monthFormatted = sprintf('%dh %02dm', $monthHours, $monthRemMinutes);

        $workedDaysCount = $completedDaysCount;
        $hasIncompleteData = ($incompleteDaysCount > 0 || $inProgressDaysCount > 0 || $pendingTreatmentDaysCount > 0 || $pendingDaysCount > 0);

        $avgMinutes = $workedDaysCount > 0 ? (int) round($totalWorkedMinutes / $workedDaysCount) : 0;
        $avgFormatted = $workedDaysCount > 0 ? sprintf('%02dh %02dm', intdiv($avgMinutes, 60), $avgMinutes % 60) : ($totalWorkedMinutes > 0 ? 'Parcial' : 'N/D');

        $settlementService = app(WorkTimeSettlementService::class);
        $settlementPolicy = $settlementService->resolvePolicy($employee, $periodEnd);
        $modality = $settlementPolicy->modality;
        $operatesTimeBank = $settlementPolicy->operatesTimeBank();

        $timeBankSummary = null;
        $reconciliationResult = null;
        if ($operatesTimeBank) {
            $timeBankSummary = $this->timeBankStatementService->getMonthlySummary($employee, $year, $month);
            $reconciliationResult = $this->reconciliationService->reconcile($employee, $year, $month, $timeBankSummary, $daysCalculated);
        }

        $settledMinutes = 0;
        $pendingSettlementMinutes = 0;
        if (class_exists(WorkTimeSettlement::class) && Schema::hasTable('work_time_settlements')) {
            $refPeriod = sprintf('%04d-%02d', $year, $month);
            $settlements = WorkTimeSettlement::where('employee_id', $employee->id)
                ->where(function ($q) use ($refPeriod, $year, $month) {
                    $q->where('reference_period', $refPeriod)
                        ->orWhere(function ($q2) use ($year, $month) {
                            $q2->whereYear('operation_date', $year)->whereMonth('operation_date', $month);
                        });
                })
                ->get();
            $settledMinutes = $settlements->where('status', WorkTimeSettlementStatus::Executed)->sum('minutes');
            $pendingSettlementMinutes = $settlements->where('status', WorkTimeSettlementStatus::Pending)->sum('minutes');
        }

        $notes = [
            'A diferença líquida é uma apuração puramente matemática entre previstas e trabalhadas e não representa compensação jurídica automática de créditos e débitos.',
        ];
        if ($pendingDaysCount > 0) {
            $notes[] = sprintf('Foram excluídas do total definitivo %d jornada(s) com apuração pendente.', $pendingDaysCount);
        }
        if ($uncalculableDaysCount > 0) {
            $notes[] = sprintf('%d dia(s) sem escala configurada não puderam ser calculados.', $uncalculableDaysCount);
        }

        $destinationDescription = match ($modality) {
            SettlementModality::NoBank => $settlementPolicy->authorizesPayrollPayment()
                ? 'Empresa sem banco de horas ativo. Horas extras destinadas a pagamento em folha conforme autorização.'
                : 'Empresa sem banco de horas ativo. Diferenças apuradas aguardam definição de destinação.',
            SettlementModality::DirectPayroll => 'Empresa com destinação direta para folha de pagamento.',
            SettlementModality::CumulativeBank, SettlementModality::Hybrid => 'Empresa com banco de horas ativo. As diferenças da jornada são apuradas separadamente das movimentações do banco.',
            SettlementModality::MonthlyCompensation => 'Regime de compensação mensal. Valores destinados à compensação dentro do mês civil.',
            SettlementModality::TimeOff => 'Regime de compensação em folgas acordadas.',
            SettlementModality::LegacyMonthlyReset => 'Regime de fechamento mensal legado.',
        };

        $netMinutes = $positiveMinutes + $negativeMinutes;

        // Distinção estrita dos estados de apuração:
        // - Pendente de configuração: escala ausente em todos os dias ou política não configurada;
        // - Parcial: pendências de tratamento, jornadas incompletas ou escala ausente em parte dos dias;
        // - Apurada: todas as jornadas calculadas e políticas ativas.
        $isPendingConfig = ($uncalculableDaysCount > 0 && $concludedDaysCount === 0) || (! $settlementPolicy->isConfigured());

        if ($isPendingConfig && $totalWorkedMinutes === 0) {
            $monthFormatted = 'N/D';
        }

        if ($isPendingConfig) {
            $status = 'pending_configuration';
            $statusLabel = 'Pendente de configuração';
        } elseif ($hasIncompleteData || $uncalculableDaysCount > 0) {
            $status = 'partial';
            $statusLabel = 'Apuração Parcial (há jornadas pendentes)';
        } else {
            $status = 'definitive';
            $statusLabel = 'Apuração Definitiva';
        }

        $differencesSummary = new MonthlyDifferencesSummary(
            positiveMinutes: $positiveMinutes,
            negativeMinutes: $negativeMinutes,
            netMinutes: $netMinutes,
            status: $status,
            statusLabel: $statusLabel,
            concludedDaysCount: $concludedDaysCount,
            pendingDaysCount: $pendingDaysCount,
            uncalculableDaysCount: $uncalculableDaysCount,
            settlementModality: $modality,
            operatesTimeBank: $operatesTimeBank,
            provisionalPositiveMinutes: $provisionalPositiveMinutes,
            provisionalNegativeMinutes: $provisionalNegativeMinutes,
            destinedToPayrollMinutes: $destinedToPayrollTotal,
            destinedToCompensationMinutes: $destinedToCompTotal,
            settledMinutes: $settledMinutes,
            pendingSettlementMinutes: $pendingSettlementMinutes,
            destinationDescription: $destinationDescription,
            notes: $notes,
        );

        return [
            'isClosedPeriod' => false,
            'closedPeriod' => null,
            'snapshotVersion' => null,
            'groupedEntries' => $groupedEntries,
            'daysCalculated' => $daysCalculated,
            'totalMonthFormatted' => $monthFormatted,
            'totalWorkedMinutes' => $totalWorkedMinutes,
            'workedDaysCount' => $workedDaysCount,
            'completedDaysCount' => $completedDaysCount,
            'incompleteDaysCount' => $incompleteDaysCount,
            'inProgressDaysCount' => $inProgressDaysCount,
            'pendingTreatmentDaysCount' => $pendingTreatmentDaysCount,
            'totalPunches' => $totalPunchesCount,
            'avgFormatted' => $avgFormatted,
            'avgCriteria' => $workedDaysCount > 0
                ? sprintf('Média calculada sobre %d %s com jornada concluída', $workedDaysCount, $workedDaysCount === 1 ? 'dia' : 'dias')
                : 'Aguardando fechamento de jornadas completas para cálculo de média',
            'isPartial' => $hasIncompleteData,
            'timeBankSummary' => $timeBankSummary,
            'reconciliationResult' => $reconciliationResult,
            'policy' => $policy,
            'employee' => $employee,
            'differencesSummary' => $differencesSummary,
            'monthlyDifferencesSummary' => $differencesSummary,
            'operatesTimeBank' => $operatesTimeBank,
            'allTreatments' => $allMonthTreatments,
            'occurrenceSnapshot' => $batch->occurrenceSnapshotFor($employee),
            'flexibleDayShiftsCount' => $flexibleDayShiftsCount,
            'flexibleNightShiftsCount' => $flexibleNightShiftsCount,
            'flexiblePendingShiftsCount' => $flexiblePendingShiftsCount,
            'hasFlexibleShifts' => ($flexibleDayShiftsCount + $flexibleNightShiftsCount + $flexiblePendingShiftsCount) > 0,
        ];
    }

    /**
     * Classifica o status do dia de forma estrita e semântica com as regras do PTRP.
     *
     * @return array{key: string, label: string, badge_class: string}
     */
    protected function determineDayStatus(
        Carbon $date,
        CalculatedJourney $journey,
        bool $hasPendingTreatment,
        ?Employee $employee = null
    ): array {
        if ($hasPendingTreatment || $journey->pendingOccurrence || $journey->reviewReason !== null) {
            return [
                'key' => 'pending_treatment',
                'label' => $hasPendingTreatment ? 'Aguardando tratamento' : ($journey->pendingOccurrence ? 'Ocorrência pendente' : 'Pendente de conferência'),
                'badge_class' => 'bg-amber-50 text-amber-800 border-amber-200',
            ];
        }

        $punches = array_filter($journey->effectivePunches, fn ($punch) => empty($punch['is_previous_day_exit']));
        $punchCount = count($punches);

        if ($punchCount === 0) {
            if ($journey->occurrence !== null) {
                return [
                    'key' => 'occurrence',
                    'label' => $journey->occurrence['label'] ?? 'Ocorrência autorizada',
                    'badge_class' => 'bg-indigo-50 text-indigo-800 border-indigo-200',
                ];
            }

            return [
                'key' => 'no_punches',
                'label' => 'Sem marcações',
                'badge_class' => 'bg-gray-100 text-gray-700 border-gray-200',
            ];
        }

        $isToday = $date->isToday();
        $isYesterday = $date->isYesterday();

        // Se a jornada foi concluída (pares fechados)
        if (! $journey->isIncomplete && $journey->workedMinutes > 0) {
            return [
                'key' => 'concluded',
                'label' => 'Jornada concluída',
                'badge_class' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
            ];
        }

        // Se há batida sem par:
        // Caso A: Se for hoje e a última batida for uma entrada, está em andamento no expediente atual
        if ($isToday && $punchCount % 2 !== 0 && end($punches)['type'] === 'in') {
            return [
                'key' => 'in_progress',
                'label' => 'em andamento',
                'badge_class' => 'bg-amber-50 text-amber-800 border-amber-200 animate-pulse',
            ];
        }

        // Caso B: Se for ontem e tiver plantão noturno autorizado em andamento
        if ($isYesterday && $punchCount % 2 !== 0 && end($punches)['type'] === 'in' && $journey->shiftCode !== null && $employee !== null) {
            $shiftMidnightService = app(ShiftMidnightService::class);
            $shift = ShiftAssignment::where('shift_code', $journey->shiftCode)->first();
            if ($shift && $shiftMidnightService->isAuthorizedCrossMidnightShift($shift, $employee)) {
                $lastPunchTime = Carbon::parse(end($punches)['timestamp'] ?? ($date->format('Y-m-d').' '.end($punches)['time']));
                if (now()->diffInHours($lastPunchTime) <= 24 && now()->lte($shift->end_at_local->copy()->addHours(2))) {
                    return [
                        'key' => 'in_progress',
                        'label' => 'Jornada noturna em andamento',
                        'badge_class' => 'bg-indigo-50 text-indigo-800 border-indigo-200 animate-pulse',
                    ];
                }
            }
        }

        // Caso C: Entrada de dias anteriores sem saída correspondente não é "em andamento" — é jornada incompleta!
        return [
            'key' => 'incomplete',
            'label' => 'Jornada incompleta',
            'badge_class' => 'bg-rose-50 text-rose-800 border-rose-200',
        ];
    }

    /**
     * Carrega as marcações brutas de PunchEvent (com fallback para TimeEntry legada)
     * organizadas em objetos consistentes com coordenadas e metadados.
     *
     * @return array<string, Collection>
     */
    protected function loadRawEntriesGroupedByDate(User $user, Employee $employee, int $year, int $month): array
    {
        $punches = PunchEvent::with('receipt')
            ->where(function ($q) use ($user, $employee) {
                $q->where('employee_id', $employee->id)
                    ->orWhere('user_id', $user->id);
            })
            ->whereYear('occurred_at_local', $year)
            ->whereMonth('occurred_at_local', $month)
            ->orderBy('occurred_at_local', 'asc')
            ->get();

        if ($punches->isEmpty()) {
            $legacy = TimeEntry::where('user_id', $user->id)
                ->whereYear('timestamp', $year)
                ->whereMonth('timestamp', $month)
                ->orderBy('timestamp', 'asc')
                ->get();

            return $legacy->groupBy(fn ($e) => Carbon::parse($e->timestamp)->format('Y-m-d'))
                ->map(fn ($group) => $group->map(fn ($entry) => (object) [
                    'id' => (string) $entry->id,
                    'type' => $entry->type,
                    'timestamp' => Carbon::parse($entry->timestamp),
                    'is_manual' => (bool) $entry->is_manual,
                    'latitude' => $entry->latitude,
                    'longitude' => $entry->longitude,
                    'has_valid_location' => $this->isValidCoordinate($entry->latitude, $entry->longitude),
                    'nsr' => null,
                    'receipt' => null,
                ]))
                ->all();
        }

        return $punches->groupBy(fn ($p) => $p->occurred_at_local->format('Y-m-d'))
            ->map(fn ($group) => $group->map(fn ($punch) => (object) [
                'id' => (string) $punch->id,
                'type' => $punch->direction,
                'timestamp' => $punch->occurred_at_local,
                'is_manual' => false,
                'latitude' => $punch->latitude,
                'longitude' => $punch->longitude,
                'has_valid_location' => $this->isValidCoordinate($punch->latitude, $punch->longitude),
                'nsr' => $punch->nsr,
                'receipt' => $punch->receipt,
            ]))
            ->all();
    }

    /**
     * Valida se uma coordenada geográfica é real e não-nula/não-zerada artificialmente.
     */
    protected function isValidCoordinate(?float $lat, ?float $lng): bool
    {
        if ($lat === null || $lng === null) {
            return false;
        }

        // Evita falsos positivos como Lat: 0.0000, Lng: 0.0000
        if (abs($lat) < 0.0001 && abs($lng) < 0.0001) {
            return false;
        }

        return true;
    }

    /**
     * Converte batidas de snapshot imutável em objetos de entrada para exibição.
     */
    protected function formatEffectivePunchesAsEntries(array $effectivePunches, string $dateStr): Collection
    {
        return collect($effectivePunches)->map(function ($p) use ($dateStr) {
            $timestamp = isset($p['timestamp']) ? Carbon::parse($p['timestamp']) : Carbon::parse($dateStr.' '.($p['time'] ?? '00:00'));
            $effDir = $p['effective_direction'] ?? $p['type'] ?? 'in';
            $origDir = $p['original_direction'] ?? $effDir;

            return (object) [
                'id' => (string) ($p['id'] ?? uniqid()),
                'type' => $effDir,
                'direction' => $effDir,
                'effective_direction' => $effDir,
                'original_direction' => $origDir,
                'is_direction_reclassified' => ! empty($p['is_direction_reclassified']),
                'reclassification_reason' => $p['reclassification_reason'] ?? null,
                'is_duplicate' => ! empty($p['is_duplicate']),
                'timestamp' => $timestamp,
                'is_manual' => ($p['source'] ?? '') === 'ptrp_manual',
                'latitude' => null,
                'longitude' => null,
                'has_valid_location' => false,
                'nsr' => $p['nsr'] ?? null,
                'receipt' => null,
            ];
        });
    }

    /**
     * Retorna estado de leitura seguro quando o usuário ainda não possui vínculo funcional completo.
     * Não gera registros fictícios no banco de dados.
     *
     * @return array<string, mixed>
     */
    protected function resolveForMissingEmployee(User $targetUser, int $year, int $month): array
    {
        $differencesSummary = new MonthlyDifferencesSummary(
            positiveMinutes: 0,
            negativeMinutes: 0,
            netMinutes: 0,
            status: 'pending_configuration',
            statusLabel: 'Pendente de configuração',
            concludedDaysCount: 0,
            pendingDaysCount: 0,
            uncalculableDaysCount: 0,
            settlementModality: null,
            operatesTimeBank: false,
            notes: [
                'Seu cadastro funcional ainda não está completo. Procure o responsável pelo RH.',
            ],
            destinationDescription: 'Destinação pendente de definição.',
        );

        return [
            'isRegistrationPending' => true,
            'isMissingEmployee' => true,
            'registrationMessage' => 'Seu cadastro funcional ainda não está completo. Procure o responsável pelo RH.',
            'isClosedPeriod' => false,
            'isHistoricalUnavailable' => false,
            'closedPeriod' => null,
            'snapshotVersion' => null,
            'groupedEntries' => [],
            'daysCalculated' => [],
            'totalMonthFormatted' => 'N/D',
            'totalWorkedMinutes' => 0,
            'workedDaysCount' => 0,
            'completedDaysCount' => 0,
            'incompleteDaysCount' => 0,
            'inProgressDaysCount' => 0,
            'pendingTreatmentDaysCount' => 0,
            'totalPunches' => 0,
            'avgFormatted' => 'N/D',
            'avgCriteria' => 'Cadastro funcional incompleto',
            'isPartial' => false,
            'timeBankSummary' => null,
            'reconciliationResult' => null,
            'policy' => null,
            'employee' => null,
            'differencesSummary' => $differencesSummary,
            'monthlyDifferencesSummary' => $differencesSummary,
            'operatesTimeBank' => false,
        ];
    }

    /**
     * Retorna estado de leitura para competência fechada quando inexiste snapshot congelado para o vínculo.
     * Bloqueia execução de cálculo ao vivo e uso de escalas atuais para resguardar a integridade histórica.
     *
     * @return array<string, mixed>
     */
    protected function resolveFromMissingClosedSnapshot(
        User $targetUser,
        Employee $employee,
        ClosedPeriod $closedPeriod,
        int $year,
        int $month
    ): array {
        $diagnostic = sprintf(
            'A competência %02d/%04d encontra-se formalmente fechada (ID %s), porém inexiste snapshot imutável gerado para o colaborador ID %d. Conforme a Portaria 671/2021 MTP, o cálculo retroativo ao vivo foi bloqueado para resguardar a integridade histórica.',
            $month,
            $year,
            (string) $closedPeriod->id,
            $employee->id
        );

        $differencesSummary = new MonthlyDifferencesSummary(
            positiveMinutes: 0,
            negativeMinutes: 0,
            netMinutes: 0,
            status: 'historical_unavailable',
            statusLabel: 'Histórico indisponível',
            concludedDaysCount: 0,
            pendingDaysCount: 0,
            uncalculableDaysCount: 0,
            settlementModality: null,
            operatesTimeBank: false,
            notes: [
                'Competência fechada sem snapshot registrado. Cálculo ao vivo bloqueado para preservar a integridade histórica.',
            ],
            destinationDescription: 'Histórico indisponível para esta competência fechada.',
        );

        return [
            'isClosedPeriod' => true,
            'isHistoricalUnavailable' => true,
            'closedPeriod' => $closedPeriod,
            'snapshotVersion' => $closedPeriod->snapshot_version,
            'groupedEntries' => [],
            'daysCalculated' => [],
            'totalMonthFormatted' => 'N/D',
            'totalWorkedMinutes' => 0,
            'workedDaysCount' => 0,
            'completedDaysCount' => 0,
            'incompleteDaysCount' => 0,
            'inProgressDaysCount' => 0,
            'pendingTreatmentDaysCount' => 0,
            'totalPunches' => 0,
            'avgFormatted' => 'N/D',
            'avgCriteria' => 'Snapshot histórico não disponível para a competência fechada',
            'isPartial' => false,
            'timeBankSummary' => null,
            'reconciliationResult' => null,
            'policy' => null,
            'employee' => $employee,
            'differencesSummary' => $differencesSummary,
            'monthlyDifferencesSummary' => $differencesSummary,
            'operatesTimeBank' => false,
            'administrativeDiagnostic' => $diagnostic,
        ];
    }
}
