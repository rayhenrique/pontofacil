<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\PTRP\Enums\TimeBankClosingMode;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\Settlement\Services\WorkTimeSettlementService;
use App\Domain\WorkSchedule\Services\ShiftMidnightService;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\Establishment;
use App\Models\MonthlyAttendanceReview;
use App\Models\ShiftAssignment;
use App\Models\TimeBankAccount;
use App\Models\TimeBankPolicy;
use App\Models\TimeBankTransaction;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CloseMonthlyPeriodAction
{
    /**
     * Fecha formalmente uma competência mensal, realizando o congelamento analítico
     * de todos os empregados em snapshots imutáveis e aplicando as regras de banco de horas.
     *
     * A validação da Conferência Mensal é obrigatória e incondicional:
     * nenhuma rota, tela ou serviço pode fechar sem conferências concluídas,
     * tratamentos aprovados e ausência de ocorrências sem ressalva.
     * Somente RH/Administrador fecha a competência global.
     *
     * @throws \DomainException
     */
    public function execute(
        int $year,
        int $month,
        User $closedBy,
        ?string $notes = null,
    ): ClosedPeriod {
        if (! $closedBy->isAdmin()) {
            throw new \DomainException('Apenas usuários com perfil Administrador/RH podem realizar o fechamento formal da competência.');
        }

        $existingPeriod = ClosedPeriod::findForPeriod($year, $month);

        if ($existingPeriod && $existingPeriod->status === 'closed') {
            throw new \DomainException(sprintf('A competência %02d/%04d já se encontra fechada e congelada.', $month, $year));
        }

        $periodStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $periodEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth();

        return DB::transaction(function () use ($year, $month, $closedBy, $notes, $periodStart, $periodEnd) {
            // Trava exclusiva na empresa serializa fechamento com escritas concorrentes
            // (calendário, ocorrências e tratamentos) mesmo sem linha prévia da competência.
            Company::query()->orderBy('id')->lockForUpdate()->first();

            $lockedPeriod = ClosedPeriod::where('year', $year)
                ->where('month', $month)
                ->lockForUpdate()
                ->first();

            if ($lockedPeriod && $lockedPeriod->status === 'closed') {
                throw new \DomainException(sprintf('A competência %02d/%04d já se encontra fechada e congelada.', $month, $year));
            }

            // Trava as conferências para serializar contra confirmações simultâneas.
            MonthlyAttendanceReview::where('year', $year)
                ->where('month', $month)
                ->lockForUpdate()
                ->get();

            // Revalidação obrigatória dentro da transação, após as travas.
            $pendingTreatmentsCount = TreatmentEvent::where('status', TreatmentEventStatus::Pending)
                ->whereBetween('effective_at', [$periodStart, $periodEnd])
                ->count();

            if ($pendingTreatmentsCount > 0) {
                throw new \DomainException(sprintf(
                    'Não é possível fechar a competência %02d/%04d: existem %d solicitações de tratamento pendentes de aprovação pelo RH. Revise as pendências em /admin/treatment-requests antes de fechar.',
                    $month,
                    $year,
                    $pendingTreatmentsCount
                ));
            }

            if (app(ShiftMidnightService::class)->hasPendingBoundaryTreatmentForPeriod($year, $month)) {
                throw new \DomainException(sprintf(
                    'Não é possível fechar a competência %02d/%04d: existem solicitações de tratamento pendentes na virada de competência vinculadas a plantão noturno iniciado neste mês.',
                    $month,
                    $year
                ));
            }

            if (EmployeeOccurrence::where('status', TreatmentEventStatus::Pending)
                ->where('start_date', '<=', $periodEnd->toDateString())->where('end_date', '>=', $periodStart->toDateString())->exists()) {
                throw new \DomainException('Existem solicitações de ocorrência pendentes nesta competência.');
            }

            $overview = app(MonthlyAttendanceReviewService::class)
                ->getCompetenceOverview($year, $month, $closedBy);

            if ($overview['total_employees'] === 0) {
                throw new \DomainException(sprintf(
                    'Não é possível fechar a competência %02d/%04d: Nenhum servidor abrangido pela competência.',
                    $month,
                    $year
                ));
            }

            if (! empty($overview['blocking_reasons'])) {
                throw new \DomainException(sprintf(
                    'Não é possível fechar a competência %02d/%04d: %s',
                    $month,
                    $year,
                    implode(' ', $overview['blocking_reasons'])
                ));
            }

            // Localizar política de banco de horas vigente na competência
            $policy = TimeBankPolicy::forDate($periodEnd);

            $snapshotVersion = $lockedPeriod ? ($lockedPeriod->snapshot_version + 1) : 1;

            // 1. Criar ou atualizar registro de ClosedPeriod
            if ($lockedPeriod) {
                $lockedPeriod->update([
                    'status' => 'closed',
                    'snapshot_version' => $snapshotVersion,
                    'policy_id' => $policy?->id,
                    'policy_snapshot' => $policy ? [
                        'id' => $policy->id,
                        'name' => $policy->name,
                        'enabled' => $policy->enabled,
                        'closing_mode' => $policy->closing_mode->value,
                        'valid_from' => $policy->valid_from ? Carbon::parse($policy->valid_from)->toDateString() : null,
                    ] : null,
                    'closed_by' => $closedBy->id,
                    'closed_at' => now(),
                    'reopened_by' => null,
                    'reopened_at' => null,
                    'reopen_reason' => null,
                    'notes' => $notes,
                ]);
                $closedPeriod = $lockedPeriod;
            } else {
                $closedPeriod = ClosedPeriod::create([
                    'year' => $year,
                    'month' => $month,
                    'policy_id' => $policy?->id,
                    'policy_snapshot' => $policy ? [
                        'id' => $policy->id,
                        'name' => $policy->name,
                        'enabled' => $policy->enabled,
                        'closing_mode' => $policy->closing_mode->value,
                        'valid_from' => $policy->valid_from ? Carbon::parse($policy->valid_from)->toDateString() : null,
                    ] : null,
                    'snapshot_version' => $snapshotVersion,
                    'status' => 'closed',
                    'closed_by' => $closedBy->id,
                    'closed_at' => now(),
                    'notes' => $notes,
                ]);
            }

            // 2. Apurar e Congelar os dados de cada trabalhador (ordem determinística por employee.id ASC)
            $employees = Employee::with(['user', 'sector.establishment.company', 'workSchedule'])
                ->orderBy('id', 'asc')
                ->get();

            $batch = app(MonthlyJourneyBatchService::class)->forCompetence($employees, $year, $month);
            $privacy = app(TreatmentPrivacyService::class);
            $recordTimeBankTxAction = app(RecordTimeBankTransactionAction::class);

            $totalPunchesCount = 0;
            $totalTreatmentsCount = 0;
            $employeeHashes = [];

            foreach ($employees as $employee) {
                // a) Snapshot cadastral
                $establishment = $employee->sector?->establishment ?? Establishment::first();
                $employeeSnapshot = [
                    'id' => $employee->id,
                    'user_id' => $employee->user_id,
                    'sector_id' => $employee->sector_id,
                    'name' => $employee->user?->name ?? 'Colaborador '.$employee->id,
                    'cpf' => $employee->cpf,
                    'registration_number' => $employee->registration_number,
                    'job_title' => $employee->job_title,
                    'department' => $employee->sector?->name,
                    'legal_regime' => $employee->legal_regime?->value,
                    'contract_type' => $employee->contract_type ?: ($employee->legal_regime?->label() ?? 'CLT'),
                    'labor_rule_profile_id' => $employee->labor_rule_profile_id,
                    'workload_modality' => $employee->workload_modality?->value,
                    'workload_description' => $employee->getWorkloadDescription(),
                    'workload' => $employee->workload ?: $employee->getWorkloadDescription(),
                    'zone' => $employee->zone ?: 'Urbana',
                    'admission_date' => ! empty($employee->admission_date) ? Carbon::parse($employee->admission_date)->format('Y-m-d') : null,
                    'normative_effective_from' => $employee->normative_effective_from?->format('Y-m-d'),
                    'establishment_id' => $establishment?->id,
                    'establishment_name' => $establishment?->name,
                    'establishment_identifier' => $establishment?->identifier_number,
                    'establishment_address' => $establishment?->address,
                    'establishment_cnpj' => $establishment?->identifier_number,
                    'establishment_phone' => $establishment?->phone,
                    'establishment_email' => $establishment?->email,
                ];

                // b) Snapshot de escala e sua vigência
                $schedule = $employee->getWorkScheduleForDate($periodEnd) ?? $employee->workSchedule;
                $activeAssignment = $employee->workScheduleAssignments()->activeAt($periodEnd)->first();
                $scheduleSnapshot = [
                    'id' => $schedule?->id,
                    'name' => $schedule?->name ?? 'Sem escala atribuída',
                    'code' => $schedule?->code,
                    'modality' => $schedule?->modality?->value,
                    'type' => $schedule?->modality?->value ?? 'standard',
                    'weekly_hours' => $schedule?->expected_weekly_minutes ? round($schedule->expected_weekly_minutes / 60, 1) : null,
                    'tolerance_minutes' => $schedule?->tolerance_minutes ?? 5,
                    'daily_tolerance_minutes' => $schedule?->daily_tolerance_minutes ?? 10,
                    'expected_daily_minutes' => $schedule?->expected_daily_minutes,
                    'expected_weekly_minutes' => $schedule?->expected_weekly_minutes,
                    'cycle_days' => $schedule?->cycle_days,
                    'schedule_data' => $schedule?->schedule_data ?? [],
                    'days_config' => $schedule?->days_config ?? null,
                    'cycle_data' => $schedule?->cycle_data ?? [],
                    'assignment' => $activeAssignment ? [
                        'id' => $activeAssignment->id,
                        'effective_from' => $activeAssignment->effective_from->format('Y-m-d'),
                        'effective_until' => $activeAssignment->effective_until?->format('Y-m-d'),
                        'reason' => $activeAssignment->reason,
                    ] : null,
                ];

                // c) Snapshot de plantões e escalas cíclicas previstos/realizados
                $shifts = ShiftAssignment::where('employee_id', $employee->id)
                    ->forPeriod($periodStart, $periodEnd)
                    ->get();
                $shiftsSnapshot = $shifts->map(fn ($s) => [
                    'id' => $s->id,
                    'shift_code' => $s->shift_code,
                    'start_at_local' => $s->start_at_local->toDateTimeString(),
                    'end_at_local' => $s->end_at_local->toDateTimeString(),
                    'timezone' => $s->timezone,
                    'shift_type' => $s->shift_type?->value,
                    'origin' => $s->origin?->value,
                    'status' => $s->status?->value,
                    'is_day_off' => $s->is_day_off,
                    'is_night_shift' => $s->is_night_shift,
                    'crosses_midnight' => $s->crosses_midnight,
                    'break_minutes' => $s->break_minutes,
                    'expected_work_minutes' => $s->expected_work_minutes,
                ])->values()->all();

                // d) Snapshot do perfil de regras jurídicas aplicado
                $ruleProfile = $employee->getLaborRuleProfileForDate($periodEnd);
                $ruleProfileSnapshot = $ruleProfile?->snapshot();

                // e) Apuração diária e snapshot de jornadas
                $daysInMonth = $periodEnd->day;
                $journeysData = [];
                $empPunchesCount = 0;

                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $dayDate = Carbon::createFromDate($year, $month, $day);
                    $calculated = $batch->journeyFor($employee, $dayDate);
                    if ($calculated->occurrenceConflict || $calculated->pendingOccurrence) {
                        throw new \DomainException('Concilie as ocorrências antes de fechar a competência.');
                    }
                    $journeyArray = $calculated->toArray();
                    $dayTreatments = $batch->approvedTreatmentsFor($employee, $dayDate->toDateString());
                    if (! empty($journeyArray['treatment_notes']) && $dayTreatments->contains(fn ($t) => $privacy->isClinical($t))) {
                        $journeyArray['treatment_notes'] = array_map(
                            static fn (string $note): string => str_starts_with($note, 'Ausência integral abonada/justificada:')
                                ? 'Ausência integral abonada/justificada: Atestado médico / justificativa clínica (conteúdo restrito — LGPD).'
                                : $note,
                            $journeyArray['treatment_notes']
                        );
                    }
                    $journeysData[] = $journeyArray;

                    $empPunchesCount += count($journeyArray['effective_punches'] ?? []);
                }

                $totalPunchesCount += $empPunchesCount;

                // f) Snapshot de tratamentos aprovados na competência
                $treatments = TreatmentEvent::where(function ($q) use ($employee) {
                    $q->where('employee_id', $employee->id)
                        ->orWhere('employment_id', $employee->id);
                })
                    ->where('status', TreatmentEventStatus::Approved)
                    ->whereBetween('effective_at', [$periodStart, $periodEnd])
                    ->get();

                $treatmentsData = $treatments->map(fn ($t) => [
                    'id' => $t->id,
                    'type' => $t->type->value,
                    'effective_at' => $t->effective_at->toDateTimeString(),
                    'reason_text' => $privacy->isClinical($t) ? $privacy->administrativeSummary($t) : $t->reason_text,
                    'reference_punch_id' => $t->reference_punch_id,
                ])->values()->all();

                $totalTreatmentsCount += count($treatmentsData);
                $occurrencesSnapshot = $batch->occurrenceSnapshotFor($employee);

                // g) Snapshot e movimentação de Banco de Horas (21.0 - saldo estritamente até o fim da competência)
                // g) Snapshot e movimentação de Banco de Horas e Destinação Auditável (WorkTimeSettlement)
                $settlementService = app(WorkTimeSettlementService::class);
                $settlementManager = app(WorkTimeSettlementManager::class);
                $settlementPolicy = $settlementService->resolvePolicy($employee, $periodEnd);
                $referencePeriod = sprintf('%04d-%02d', $year, $month);

                $operatesBankOrCompensation = ($policy && $policy->enabled) ||
                    $settlementPolicy->operatesTimeBank() ||
                    $settlementPolicy->modality === SettlementModality::MonthlyCompensation;
                $account = null;
                $balanceBefore = 0;
                $balanceAtClosing = 0;
                $resetApplied = 0;
                $periodTransactions = [];

                if ($operatesBankOrCompensation) {
                    $account = TimeBankAccount::getOrCreateForEmployee($employee);
                    $balanceBefore = $account->balanceUntil($periodStart->copy()->subSecond());
                    $balanceAtClosing = $account->balanceUntil($periodEnd);

                    // 1. Localizar ou associar destinações já existentes da competência (ordem canônica: Employee -> TimeBankAccount -> WorkTimeSettlement)
                    Employee::whereKey($employee->id)->lockForUpdate()->first(['id']);
                    TimeBankAccount::where('id', $account->id)->lockForUpdate()->first();
                    $existingSettlements = WorkTimeSettlement::where('employee_id', $employee->id)
                        ->where('reference_period', $referencePeriod)
                        ->whereNotIn('status', [
                            WorkTimeSettlementStatus::Cancelled,
                            WorkTimeSettlementStatus::Reversed,
                        ])
                        ->orderBy('id', 'asc')
                        ->lockForUpdate()
                        ->get();

                    foreach ($existingSettlements as $s) {
                        if (! $s->closed_period_id) {
                            $s->update(['closed_period_id' => $closedPeriod->id]);
                        }
                    }

                    $isResetMode = ($policy && $policy->enabled && $policy->closing_mode === TimeBankClosingMode::MonthlyReset) ||
                        ($settlementPolicy->modality === SettlementModality::LegacyMonthlyReset);

                    // 2. Tratamento conforme a modalidade da política
                    // Regra Fundamental: Fechar competência não significa quitar saldo nem processar pagamentos.
                    // Zeramento automático sem quitação documental prévia é expressamente vedado para novos fechamentos.
                    // O PontoFácil é exclusivamente controle de frequência: não gera PayrollPayment nem quitações financeiras fictícias.
                    if ($isResetMode) {
                        if ($balanceAtClosing !== 0) {
                            // Preserva o saldo do trabalhador: não zera no banco sem quitação fática comprovada
                            $resetApplied = 0;

                            $hasExistingSettlement = $existingSettlements->contains(
                                fn ($s) => $s->reference_period === $referencePeriod && $s->reversal_of_id === null
                            );
                            if (! $hasExistingSettlement) {
                                $versionSuffix = $snapshotVersion > 1 ? sprintf('-V%d', $snapshotVersion) : '';
                                $settlementManager->createSettlement([
                                    'employee_id' => $employee->id,
                                    'closed_period_id' => $closedPeriod->id,
                                    'settlement_policy_id' => $settlementPolicy->id,
                                    'reference_period' => $referencePeriod,
                                    'minutes' => $balanceAtClosing,
                                    'settlement_type' => $balanceAtClosing > 0 ? WorkTimeSettlementType::LegacyMonthlyReset : WorkTimeSettlementType::DeficitCompensation,
                                    'status' => WorkTimeSettlementStatus::Pending,
                                    'origin_type' => SettlementOriginType::MonthlyClosingBalance,
                                    'operation_date' => $periodEnd->toDateString(),
                                    'justification' => sprintf('Fechamento de competência %02d/%04d. Saldo de %s preservado como pendente de destinação.', $month, $year, TimeBankAccount::formatMinutes($balanceAtClosing)),
                                    'idempotency_key' => sprintf('CLOSING-PENDING-%d-%04d-%02d%s', $employee->id, $year, $month, $versionSuffix),
                                ], $closedBy);
                            }
                        }
                    } elseif ($settlementPolicy->modality === SettlementModality::CumulativeBank) {
                        if ($balanceAtClosing !== 0) {
                            // Saldo transportado no banco de horas registrado como settlement de transporte (sem criar quitação documental fictícia)
                            $hasCarryOver = $existingSettlements->contains(
                                fn ($s) => $s->settlement_type === WorkTimeSettlementType::CarryOver && $s->reversal_of_id === null
                            );
                            if (! $hasCarryOver) {
                                $nonCarryOver = $existingSettlements
                                    ->where('settlement_type', '!=', WorkTimeSettlementType::CarryOver)
                                    ->whereNull('reversal_of_id');
                                $debitedIds = $nonCarryOver->isEmpty()
                                    ? []
                                    : array_flip(
                                        TimeBankTransaction::where('time_bank_account_id', $account->id)
                                            ->where('source_type', WorkTimeSettlement::class)
                                            ->whereIn('source_id', $nonCarryOver->pluck('id')->all())
                                            ->where('reference_date', '<=', $periodEnd->toDateString())
                                            ->pluck('source_id')
                                            ->all()
                                    );
                                $alreadyDestinedMinutes = (int) $nonCarryOver
                                    ->reject(fn ($s) => isset($debitedIds[(string) $s->id]))
                                    ->sum('minutes');
                                $remainingToCarryOver = $balanceAtClosing > 0
                                    ? max(0, $balanceAtClosing - max(0, $alreadyDestinedMinutes))
                                    : min(0, $balanceAtClosing - min(0, $alreadyDestinedMinutes));

                                if ($remainingToCarryOver !== 0) {
                                    $versionSuffix = $snapshotVersion > 1 ? sprintf('-V%d', $snapshotVersion) : '';
                                    $settlementManager->createSettlement([
                                        'employee_id' => $employee->id,
                                        'closed_period_id' => $closedPeriod->id,
                                        'settlement_policy_id' => $settlementPolicy->id,
                                        'reference_period' => $referencePeriod,
                                        'minutes' => $remainingToCarryOver,
                                        'settlement_type' => WorkTimeSettlementType::CarryOver,
                                        'status' => WorkTimeSettlementStatus::Executed,
                                        'origin_type' => SettlementOriginType::MonthlyClosingBalance,
                                        'operation_date' => $periodEnd->toDateString(),
                                        'execution_date' => $periodEnd->toDateString(),
                                        'document_reference' => sprintf('TRANSPORTE-%04d-%02d%s', $year, $month, $versionSuffix),
                                        'justification' => sprintf('Saldo transportado no banco de horas para a competência seguinte (%s)', TimeBankAccount::formatMinutes($remainingToCarryOver)),
                                        'idempotency_key' => sprintf('CARRYOVER-%d-%04d-%02d%s', $employee->id, $year, $month, $versionSuffix),
                                    ], $closedBy);
                                }
                            }
                        }
                    } elseif ($settlementPolicy->modality === SettlementModality::MonthlyCompensation) {
                        if ($balanceAtClosing !== 0) {
                            $hasMonthlyPending = $existingSettlements->contains(
                                fn ($s) => $s->origin_type === SettlementOriginType::MonthlyClosingBalance && $s->reversal_of_id === null
                            );
                            if (! $hasMonthlyPending) {
                                // Compensação restrita à competência: saldo residual fica registrado como Pendente de destinação de compensação
                                $versionSuffix = $snapshotVersion > 1 ? sprintf('-V%d', $snapshotVersion) : '';
                                $settlementManager->createSettlement([
                                    'employee_id' => $employee->id,
                                    'closed_period_id' => $closedPeriod->id,
                                    'settlement_policy_id' => $settlementPolicy->id,
                                    'reference_period' => $referencePeriod,
                                    'minutes' => $balanceAtClosing,
                                    'settlement_type' => $balanceAtClosing > 0 ? WorkTimeSettlementType::OtherPolicyDestination : WorkTimeSettlementType::DeficitCompensation,
                                    'status' => WorkTimeSettlementStatus::Pending,
                                    'origin_type' => SettlementOriginType::MonthlyClosingBalance,
                                    'operation_date' => $periodEnd->toDateString(),
                                    'justification' => sprintf('Saldo residual da compensação mensal na competência %02d/%04d pendente de destinação.', $month, $year),
                                    'idempotency_key' => sprintf('MONTHLY-COMP-PENDING-%d-%04d-%02d%s', $employee->id, $year, $month, $versionSuffix),
                                ], $closedBy);
                            }
                        }
                    }

                    $periodTransactions = TimeBankTransaction::where('time_bank_account_id', $account->id)
                        ->whereBetween('reference_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
                        ->orderBy('reference_date', 'asc')
                        ->orderBy('created_at', 'asc')
                        ->get()
                        ->map(fn ($tx) => [
                            'id' => $tx->id,
                            'reference_date' => $tx->reference_date->toDateString(),
                            'minutes' => (int) $tx->minutes,
                            'type' => $tx->type->value,
                            'tipo_mov_bh' => ($tx->minutes > 0) ? '1' : '2',
                        ])
                        ->values()
                        ->all();
                } else {
                    // Sem regime de banco de horas: vincula eventuais destinações prévias da competência
                    $existingSettlements = WorkTimeSettlement::where('employee_id', $employee->id)
                        ->where('reference_period', $referencePeriod)
                        ->get();

                    foreach ($existingSettlements as $s) {
                        if (! $s->closed_period_id) {
                            $s->update(['closed_period_id' => $closedPeriod->id]);
                        }
                    }

                    // Se já houver conta histórica de banco de horas, apenas consulta saldos sem criar novas movimentações
                    $historicalAccount = TimeBankAccount::where('employee_id', $employee->id)->first();
                    if ($historicalAccount) {
                        $balanceBefore = $historicalAccount->balanceUntil($periodStart->copy()->subSecond());
                        $balanceAtClosing = $historicalAccount->balanceUntil($periodEnd);
                    }
                }

                $timeBankSnapshot = [
                    'policy_mode' => $policy?->enabled ? $policy->closing_mode->value : ($settlementPolicy->operatesTimeBank() ? 'CARRY_OVER' : 'DISABLED'),
                    'balance_before' => $balanceBefore,
                    'balance_at_closing' => $balanceAtClosing,
                    'reset_applied' => $resetApplied,
                    'final_balance' => ($resetApplied !== 0) ? 0 : $balanceAtClosing,
                    'transactions' => $periodTransactions,
                    'settlement_policy' => $settlementPolicy->snapshot(),
                    'pending_settlements_minutes' => $settlementManager->getPendingMinutes($employee, $referencePeriod),
                    'executed_settlements_minutes' => $settlementManager->getExecutedMinutes($employee, $referencePeriod),
                ];

                // h) Snapshot do calendário laboral utilizado na competência (20.18.18)
                $calendarEvents = CalendarEvent::forMonth($year, $month, $establishment)
                    ->get();
                $calendarSnapshotData = $calendarEvents->map(fn (CalendarEvent $e) => $e->toSnapshotArray())->values()->all();

                // i) Hash individual do snapshot do trabalhador (SHA-256 canônico)
                $canonicalPayload = json_encode([
                    'employee' => $employeeSnapshot,
                    'schedule' => $scheduleSnapshot,
                    'shifts' => $shiftsSnapshot,
                    'rule_profile' => $ruleProfileSnapshot,
                    'journey' => $journeysData,
                    'treatments' => $treatmentsData,
                    'occurrences' => $occurrencesSnapshot,
                    'time_bank' => $timeBankSnapshot,
                    'calendar' => $calendarSnapshotData,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $empSnapshotHash = hash('sha256', $canonicalPayload);
                $employeeHashes[$employee->id] = $empSnapshotHash;

                // j) Gravar snapshot imutável
                ClosedPeriodEmployeeSnapshot::create([
                    'closed_period_id' => $closedPeriod->id,
                    'employee_id' => $employee->id,
                    'version' => $snapshotVersion,
                    'employee_snapshot' => $employeeSnapshot,
                    'schedule_snapshot' => $scheduleSnapshot,
                    'shifts_snapshot' => $shiftsSnapshot,
                    'rule_profile_snapshot' => $ruleProfileSnapshot,
                    'journey_snapshot' => $journeysData,
                    'treatment_snapshot' => $treatmentsData,
                    'occurrence_snapshot' => $occurrencesSnapshot,
                    'time_bank_snapshot' => $timeBankSnapshot,
                    'calendar_snapshot' => $calendarSnapshotData,
                    'snapshot_hash' => $empSnapshotHash,
                ]);
            }

            // 3. Hash agregado determinístico da competência
            ksort($employeeHashes);
            $aggregatedPayload = sprintf(
                'PERIOD:%04d-%02d|V:%d|EMPLOYEES:%d|HASHES:%s',
                $year,
                $month,
                $snapshotVersion,
                count($employees),
                implode(',', $employeeHashes)
            );
            $periodSnapshotHash = hash('sha256', $aggregatedPayload);

            $closedPeriod->update([
                'snapshot_hash' => $periodSnapshotHash,
                'employees_count' => count($employees),
                'punches_count' => $totalPunchesCount,
                'treatments_count' => $totalTreatmentsCount,
                'generated_at' => now(),
            ]);

            MonthlyAttendanceReview::where('year', $year)
                ->where('month', $month)
                ->update(['closed_period_id' => $closedPeriod->id]);

            Log::info('period.closed', [
                'year' => $year,
                'month' => $month,
                'version' => $snapshotVersion,
                'closed_by' => $closedBy->id,
                'policy_mode' => $policy?->closing_mode?->value ?? 'DISABLED',
                'employees_count' => count($employees),
                'punches_count' => $totalPunchesCount,
            ]);

            Log::info('period.snapshot_generated', [
                'period_id' => $closedPeriod->id,
                'year' => $year,
                'month' => $month,
                'version' => $snapshotVersion,
                'hash' => $periodSnapshotHash,
            ]);

            return $closedPeriod;
        });
    }
}
