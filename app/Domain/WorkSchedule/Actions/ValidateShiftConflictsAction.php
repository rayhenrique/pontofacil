<?php

namespace App\Domain\WorkSchedule\Actions;

use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\ShiftAssignment;
use Illuminate\Support\Collection;

class ValidateShiftConflictsAction
{
    /**
     * Valida conflitos, sobreposições e descansos interjornada para os plantões de um colaborador.
     *
     * @return array{has_critical_conflicts: bool, conflicts: array, warnings: array}
     */
    public function execute(Employee $employee, ?Collection $shifts = null): array
    {
        $shiftsList = $shifts ?? ShiftAssignment::with('workSchedule')->where('employee_id', $employee->id)
            ->whereIn('status', [ShiftStatus::Scheduled, ShiftStatus::Confirmed, ShiftStatus::Completed])
            ->where('is_day_off', false)
            ->orderBy('start_at_utc', 'asc')
            ->get();

        $conflicts = [];
        $warnings = [];

        $total = $shiftsList->count();
        $closedMonths = [];
        $assignments = collect();
        if ($total && $employee->work_schedule_id === null) {
            $dates = $shiftsList->map(fn (ShiftAssignment $shift) => $shift->start_at_local->toDateString());
            $assignments = $employee->workScheduleAssignments()
                ->where('effective_from', '<=', $dates->max())
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $dates->min()))
                ->get(['effective_from', 'effective_until']);
        }

        for ($i = 0; $i < $total; $i++) {
            /** @var ShiftAssignment $current */
            $current = $shiftsList[$i];

            // 1. Checagem de competência fechada
            $year = (int) $current->start_at_local->format('Y');
            $month = (int) $current->start_at_local->format('n');
            $closedMonths[$year][$month] ??= ClosedPeriod::isClosed($year, $month);
            if ($closedMonths[$year][$month]) {
                $monthLabel = sprintf('%02d/%04d', $month, $year);
                $conflicts[] = [
                    'type' => 'closed_period',
                    'shift_id' => $current->id,
                    'shift_code' => $current->shift_code,
                    'message' => "O plantão em {$current->start_at_local->format('d/m/Y')} incide sobre a competência já fechada ({$monthLabel}).",
                ];
            }

            // 2. Checagem de vigência da escala atribuída
            $date = $current->start_at_local->toDateString();
            $hasActiveAssignment = $employee->work_schedule_id !== null || $assignments->contains(
                fn ($assignment) => $assignment->getRawOriginal('effective_from') <= $date
                    && ($assignment->effective_until === null || $assignment->getRawOriginal('effective_until') >= $date)
            );
            if (! $hasActiveAssignment) {
                $warnings[] = [
                    'type' => 'out_of_assignment_period',
                    'shift_id' => $current->id,
                    'shift_code' => $current->shift_code,
                    'message' => "O plantão em {$current->start_at_local->format('d/m/Y')} foi programado sem escala atribuída formalmente para esta data.",
                ];
            }

            // Checagens com o próximo plantão
            if ($i + 1 < $total) {
                /** @var ShiftAssignment $next */
                $next = $shiftsList[$i + 1];

                // 3. Sobreposição física de horários
                if ($current->overlapsWith($next->start_at_utc, $next->end_at_utc)) {
                    $conflicts[] = [
                        'type' => 'overlap',
                        'shift_a_id' => $current->id,
                        'shift_b_id' => $next->id,
                        'message' => "Sobreposição crítica entre o plantão de {$current->start_at_local->format('d/m H:i')} a {$current->end_at_local->format('d/m H:i')} e o plantão de {$next->start_at_local->format('d/m H:i')} a {$next->end_at_local->format('d/m H:i')}.",
                    ];
                }

                // 4. Descanso Mínimo Interjornada
                $restHours = round($current->end_at_utc->diffInMinutes($next->start_at_utc, false) / 60, 2);

                $is12x36 = $current->shift_type === ShiftType::Shift12x36 || $current->isFlexible()
                    || $next->shift_type === ShiftType::Shift12x36 || $next->isFlexible();
                $requiredRest = match (true) {
                    $current->shift_type === ShiftType::Shift24x72 || $next->shift_type === ShiftType::Shift24x72 => 72,
                    $is12x36 => 36,
                    default => 11, // CLT Art. 66
                };

                if ($restHours < $requiredRest && $restHours >= 0) {
                    $warnings[] = [
                        'type' => 'insufficient_rest',
                        'shift_a_id' => $current->id,
                        'shift_b_id' => $next->id,
                        'rest_hours' => $restHours,
                        'required_hours' => $requiredRest,
                        'message' => "Descanso interjornada insuficiente ({$restHours}h apuradas vs. {$requiredRest}h exigidas) entre o plantão de {$current->start_at_local->format('d/m')} e o de {$next->start_at_local->format('d/m')}.",
                    ];
                }
            }
        }

        return [
            'has_critical_conflicts' => count($conflicts) > 0,
            'conflicts' => $conflicts,
            'warnings' => $warnings,
        ];
    }
}
