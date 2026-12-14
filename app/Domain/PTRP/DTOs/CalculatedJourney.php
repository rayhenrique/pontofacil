<?php

namespace App\Domain\PTRP\DTOs;

use App\Domain\LaborRules\DTOs\NightWorkCalculationResult;
use App\Domain\LaborRules\DTOs\WorkInterval;
use App\Domain\Settlement\DTOs\WorkTimeSettlementSummary;
use App\Domain\Settlement\Enums\SettlementModality;

class CalculatedJourney
{
    /**
     * @param  array<int, array{time: string, type: string, source: string, id: ?string}>  $effectivePunches
     * @param  array<int, string>  $treatmentNotes
     * @param  list<WorkInterval>  $previewIntervals  Intervalos físicos transitórios, fora dos snapshots.
     * @param  list<WorkInterval>  $previewExpectedIntervals  Intervalos esperados transitórios, fora dos snapshots.
     * @param  array<int, array{date: string, type: string, name: string, scope: string, work_behavior: string}>  $calendarSnapshot  Snapshot dos eventos de calendário utilizados na apuração
     */
    public function __construct(
        public string $date,
        public int $scheduledMinutes,
        public int $workedMinutes,
        public int $ordinaryMinutes,
        public int $overtimeMinutes,
        public int $lateMinutes,
        public int $earlyLeaveMinutes,
        public int $breakMinutes,
        public int $missingBreakMinutes,
        public int $absenceMinutes,
        public bool $isIncomplete,
        public int $bankCreditMinutes,
        public int $bankDebitMinutes,
        public int $holidayMinutes = 0,
        public bool $requiresCompensation = false,
        public array $effectivePunches = [],
        public array $treatmentNotes = [],
        public array $calendarSnapshot = [],
        public ?NightWorkCalculationResult $nightWorkResult = null,
        public int $physicalNightMinutes = 0,
        public int $legalNightEquivalentMinutes = 0,
        public int $nightFictionalBonusMinutes = 0,
        public int $compensableOvertimeMinutes = 0,
        public int $nonCompensableOvertimeMinutes = 0,
        public bool $hasSchedule = true,
        public bool $isPendingConfiguration = false,
        public ?int $laborRuleProfileId = null,
        public ?string $laborRuleProfileCode = null,
        public ?int $workScheduleId = null,
        public ?string $workScheduleCode = null,
        public ?int $shiftAssignmentId = null,
        public ?string $shiftCode = null,
        public ?SettlementModality $settlementModality = null,
        public ?int $settlementPolicyId = null,
        public ?string $settlementPolicyName = null,
        public int $destinedToPayrollMinutes = 0,
        public int $destinedToCompensationMinutes = 0,
        public bool $isPendingSettlement = false,
        public array $settlementNotes = [],
        public ?WorkTimeSettlementSummary $settlementSummary = null,
        public int $toleratedMinutes = 0,
        public int $justifiedMinutes = 0,
        public int $compensatedMinutes = 0,
        public bool $isFuture = false,
        public bool $isInProgress = false,
        public ?string $identifiedShiftTurn = null,
        public ?string $identifiedShiftTurnLabel = null,
        public ?string $reviewReason = null,
        private array $previewIntervals = [],
        public ?int $originalScheduledMinutes = null,
        public ?array $occurrence = null,
        public bool $occurrenceConflict = false,
        public bool $pendingOccurrence = false,
        private array $previewExpectedIntervals = [],
        private ?WorkInterval $previewShiftSpan = null,
        private int $previewShiftBreakMinutes = 0,
        private ?string $previewTimezone = null,
    ) {}

    public function grossBalanceMinutes(): int
    {
        return $this->workedMinutes - $this->scheduledMinutes;
    }

    public function functionalBalanceMinutes(): ?int
    {
        return $this->differenceState() === 'calculated' && ! $this->isInProgress
            ? $this->grossBalanceMinutes() + $this->justifiedMinutes : null;
    }

    public function hasWorkDuring(WorkInterval $window): bool
    {
        return array_any($this->previewIntervals, fn (WorkInterval $worked) => $worked->overlaps($window->start, $window->end));
    }

    /** @return list<WorkInterval> */
    public function previewWorkedIntervals(): array
    {
        return $this->previewIntervals;
    }

    /** @return list<WorkInterval> */
    public function previewExpectedIntervals(): array
    {
        return $this->previewExpectedIntervals;
    }

    public function previewShiftSpan(): ?WorkInterval
    {
        return $this->previewShiftSpan;
    }

    public function previewShiftBreakMinutes(): int
    {
        return $this->previewShiftBreakMinutes;
    }

    public function previewTimezone(): ?string
    {
        return $this->previewTimezone;
    }

    public static function formatMinutes(int $minutes, bool $withSign = false): string
    {
        $sign = $minutes < 0 ? '-' : ($withSign ? '+' : '');
        $abs = abs($minutes);
        $hours = intdiv($abs, 60);
        $rem = $abs % 60;

        return sprintf('%s%02d:%02d', $sign, $hours, $rem);
    }

    public function formattedWorked(): string
    {
        return self::formatMinutes($this->workedMinutes);
    }

    public function formattedScheduled(): string
    {
        return self::formatMinutes($this->scheduledMinutes);
    }

    public function formattedOvertime(): string
    {
        return self::formatMinutes($this->overtimeMinutes, true);
    }

    public function formattedLate(): string
    {
        return self::formatMinutes($this->lateMinutes);
    }

    public function formattedNetBank(): string
    {
        $net = $this->bankCreditMinutes - $this->bankDebitMinutes;

        return self::formatMinutes($net, true);
    }

    public function dailyDifferenceMinutes(): ?int
    {
        if ($this->differenceState() !== 'calculated') {
            return null;
        }

        // Se o colaborador não trabalhou mas a ausência foi integralmente abonada/justificada
        if ($this->workedMinutes === 0 && $this->scheduledMinutes > 0 && $this->absenceMinutes === 0) {
            return 0;
        }

        return $this->grossBalanceMinutes() + $this->justifiedMinutes;
    }

    public function differenceState(): string
    {
        if ($this->reviewReason !== null) {
            return 'pending';
        }

        if (! $this->hasSchedule || $this->isPendingConfiguration) {
            return 'uncalculable';
        }

        if ($this->isIncomplete || $this->isFuture) {
            return 'pending';
        }

        return 'calculated';
    }

    public function formattedDifference(): string
    {
        return match ($this->differenceState()) {
            'uncalculable' => 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.',
            'pending' => 'Apuração pendente',
            'calculated' => self::formatDifferenceMinutes($this->dailyDifferenceMinutes() ?? 0),
        };
    }

    public static function formatDifferenceMinutes(int $minutes): string
    {
        if ($minutes === 0) {
            return '00:00';
        }

        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);
        $hours = intdiv($abs, 60);
        $rem = $abs % 60;

        return sprintf('%s%02d:%02d', $sign, $hours, $rem);
    }

    public static function formatHumanHoursMinutes(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rem = $minutes % 60;

        if ($rem === 0) {
            return "{$hours}h";
        }

        return sprintf('%dh%02d', $hours, $rem);
    }

    public function humanWorkStatement(): string
    {
        if ($this->reviewReason !== null) {
            return $this->reviewReason;
        }

        if (! $this->hasSchedule || $this->isPendingConfiguration) {
            return 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.';
        }

        if ($this->isFuture) {
            return 'Jornada futura — ainda não apurada.';
        }

        if ($this->isIncomplete) {
            return 'Jornada incompleta: registre as marcações pendentes.';
        }

        if ($this->occurrence !== null && ($this->occurrence['effect'] ?? null) === 'offset' && $this->compensatedMinutes > 0) {
            if ($this->scheduledMinutes === 0 && $this->workedMinutes === 0) {
                return sprintf(
                    '%s — folga compensatória integral (%s).',
                    $this->occurrence['label'] ?? 'Folga compensatória',
                    self::formatHumanHoursMinutes($this->compensatedMinutes)
                );
            }
            if ($this->scheduledMinutes > 0 && $this->workedMinutes > 0) {
                return sprintf(
                    'Você trabalhou %s de uma jornada exigível de %s (folga compensatória de %s).',
                    self::formatHumanHoursMinutes($this->workedMinutes),
                    self::formatHumanHoursMinutes($this->scheduledMinutes),
                    self::formatHumanHoursMinutes($this->compensatedMinutes)
                );
            }
        }

        if ($this->scheduledMinutes > 0 && $this->workedMinutes > 0) {
            return sprintf(
                'Você trabalhou %s de uma jornada prevista de %s.',
                self::formatHumanHoursMinutes($this->workedMinutes),
                self::formatHumanHoursMinutes($this->scheduledMinutes)
            );
        }

        if ($this->scheduledMinutes === 0 && $this->workedMinutes > 0) {
            return sprintf('Você trabalhou %s em dia sem expediente previsto.', self::formatHumanHoursMinutes($this->workedMinutes));
        }

        if ($this->scheduledMinutes > 0 && $this->workedMinutes === 0) {
            if ($this->occurrence !== null && ($this->occurrence['effect'] ?? null) === 'justify' && $this->justifiedMinutes > 0) {
                if ($this->absenceMinutes > 0) {
                    return sprintf(
                        '%s — justificativa parcial (%s) com falta residual de %s.',
                        $this->occurrence['label'] ?? 'Ocorrência',
                        self::formatHumanHoursMinutes($this->justifiedMinutes),
                        self::formatHumanHoursMinutes($this->absenceMinutes)
                    );
                }

                return sprintf('%s — ausência integral justificada.', $this->occurrence['label'] ?? 'Ocorrência');
            }
            if ($this->absenceMinutes === 0) {
                return 'Ausência integral abonada/justificada.';
            }

            return sprintf('Ausência de %s de jornada prevista.', self::formatHumanHoursMinutes($this->scheduledMinutes));
        }

        if ($this->occurrence !== null && ($this->occurrence['effect'] ?? null) === 'suspend' && $this->workedMinutes === 0) {
            return sprintf('%s — previsão dispensada.', $this->occurrence['label'] ?? 'Férias');
        }

        return 'Dia de folga ou sem expediente previsto.';
    }

    public function humanDifference(): string
    {
        if ($this->reviewReason !== null) {
            return $this->reviewReason;
        }

        if (! $this->hasSchedule || $this->isPendingConfiguration) {
            return 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.';
        }

        if ($this->isIncomplete || $this->isFuture) {
            return 'Apuração pendente de marcações.';
        }

        $diff = $this->dailyDifferenceMinutes();
        if ($diff === null || $diff === 0) {
            return 'Diferença: 0 minutos (jornada cumprida exatamente conforme o previsto).';
        }

        if ($diff > 0) {
            return sprintf('Diferença: +%d minutos.', $diff);
        }

        return sprintf('Diferença: %d minutos.', $diff);
    }

    public function attentionReason(): ?string
    {
        if ($this->reviewReason !== null) {
            return $this->reviewReason;
        }

        if (! $this->hasSchedule || $this->isPendingConfiguration) {
            return 'Não foi possível calcular o saldo porque sua escala ainda precisa ser configurada.';
        }

        if ($this->isIncomplete) {
            return 'Jornada incompleta — saída não registrada. Solicite correção.';
        }

        if ($this->absenceMinutes > 0) {
            return 'Falta não justificada registrada.';
        }

        if ($this->lateMinutes > 0) {
            return 'Atraso na entrada registrado.';
        }

        if ($this->dailyDifferenceMinutes() !== null && $this->dailyDifferenceMinutes() < 0) {
            return sprintf('Diferença negativa de %d minutos apurada.', abs($this->dailyDifferenceMinutes()));
        }

        return null;
    }

    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'coverage_version' => 1,
            'original_scheduled_minutes' => $this->originalScheduledMinutes ?? $this->scheduledMinutes,
            'gross_balance_minutes' => $this->grossBalanceMinutes(),
            'functional_balance_minutes' => $this->functionalBalanceMinutes(),
            'occurrence' => $this->occurrence,
            'occurrence_conflict' => $this->occurrenceConflict,
            'pending_occurrence' => $this->pendingOccurrence,
            'scheduled_minutes' => $this->scheduledMinutes,
            'worked_minutes' => $this->workedMinutes,
            'ordinary_minutes' => $this->ordinaryMinutes,
            'overtime_minutes' => $this->overtimeMinutes,
            'late_minutes' => $this->lateMinutes,
            'early_leave_minutes' => $this->earlyLeaveMinutes,
            'break_minutes' => $this->breakMinutes,
            'missing_break_minutes' => $this->missingBreakMinutes,
            'absence_minutes' => $this->absenceMinutes,
            'is_incomplete' => $this->isIncomplete,
            'daily_difference_minutes' => $this->dailyDifferenceMinutes(),
            'difference_state' => $this->differenceState(),
            'formatted_difference' => $this->formattedDifference(),
            'bank_credit_minutes' => $this->bankCreditMinutes,
            'bank_debit_minutes' => $this->bankDebitMinutes,
            'holiday_minutes' => $this->holidayMinutes,
            'requires_compensation' => $this->requiresCompensation,
            'effective_punches' => $this->effectivePunches,
            'treatment_notes' => $this->treatmentNotes,
            'calendar_snapshot' => $this->calendarSnapshot,
            'night_work' => $this->nightWorkResult?->toArray(),
            'physical_night_minutes' => $this->physicalNightMinutes,
            'legal_night_equivalent_minutes' => $this->legalNightEquivalentMinutes,
            'night_fictional_bonus_minutes' => $this->nightFictionalBonusMinutes,
            'compensable_overtime_minutes' => $this->compensableOvertimeMinutes,
            'non_compensable_overtime_minutes' => $this->nonCompensableOvertimeMinutes,
            'has_schedule' => $this->hasSchedule,
            'is_pending_configuration' => $this->isPendingConfiguration,
            'labor_rule_profile_id' => $this->laborRuleProfileId,
            'labor_rule_profile_code' => $this->laborRuleProfileCode,
            'work_schedule_id' => $this->workScheduleId,
            'work_schedule_code' => $this->workScheduleCode,
            'shift_assignment_id' => $this->shiftAssignmentId,
            'shift_code' => $this->shiftCode,
            'settlement_modality' => $this->settlementModality?->value,
            'settlement_policy_id' => $this->settlementPolicyId,
            'settlement_policy_name' => $this->settlementPolicyName,
            'destined_to_payroll_minutes' => $this->destinedToPayrollMinutes,
            'destined_to_compensation_minutes' => $this->destinedToCompensationMinutes,
            'is_pending_settlement' => $this->isPendingSettlement,
            'settlement_notes' => $this->settlementNotes,
            'settlement_summary' => $this->settlementSummary?->toArray(),
            'tolerated_minutes' => $this->toleratedMinutes,
            'justified_minutes' => $this->justifiedMinutes,
            'compensated_minutes' => $this->compensatedMinutes,
            'is_future' => $this->isFuture,
            'is_in_progress' => $this->isInProgress,
            'identified_shift_turn' => $this->identifiedShiftTurn,
            'identified_shift_turn_label' => $this->identifiedShiftTurnLabel,
            'human_work_statement' => $this->humanWorkStatement(),
            'human_difference' => $this->humanDifference(),
            'attention_reason' => $this->attentionReason(),
        ];
    }

    public function nightWorkedMinutes(): int
    {
        return $this->physicalNightMinutes ?: ($this->nightWorkResult?->physicalNightMinutes() ?? 0);
    }

    public function legalNightEquivalentMinutes(): int
    {
        return $this->legalNightEquivalentMinutes ?: ($this->nightWorkResult?->legalNightEquivalentMinutes() ?? 0);
    }

    public function nightFictionalBonusMinutes(): int
    {
        return $this->nightFictionalBonusMinutes ?: ($this->nightWorkResult?->nightFictionalBonusMinutes() ?? 0);
    }
}
