<?php

namespace App\Domain\WorkSchedule\Actions;

use App\Domain\Company\Services\SectorScopeService;
use App\Enums\ShiftOrigin;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\MonthlyAttendanceReview;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SwapShiftsAction
{
    public function __construct(
        private SectorScopeService $scope,
        private ValidateShiftConflictsAction $conflicts,
    ) {}

    /**
     * Transfere o plantão ao substituto. Só há transferência de volta se indicada explicitamente.
     */
    public function execute(
        ShiftAssignment $originalShift,
        Employee $replacementEmployee,
        string $reason,
        User $assignedBy,
        ?ShiftAssignment $replacementShift = null,
    ): ShiftAssignment {
        return DB::transaction(function () use ($originalShift, $replacementEmployee, $reason, $assignedBy, $replacementShift) {
            Company::query()->orderBy('id')->sharedLock()->first();
            $actor = User::withTrashed()->sharedLock()->findOrFail($assignedBy->getKey());
            $this->scope->authorizeSchedules($actor);

            // A ordem dos bloqueios é fixa quando duas solicitações invertem os participantes.
            $employeeIds = [$originalShift->employee_id, $replacementEmployee->getKey()];
            $employees = Employee::whereKey($employeeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $owner = $employees->get($originalShift->employee_id);
            $replacement = $employees->get($replacementEmployee->getKey());
            if (! $owner || ! $replacement) {
                throw ValidationException::withMessages(['shift' => 'Vínculo não encontrado. Atualize a lista de plantões.']);
            }

            $this->scope->authorizeEmployee($actor, $replacement);
            if ($owner->is($replacement)) {
                throw ValidationException::withMessages(['replacement_employee_id' => 'O substituto deve ser diferente do titular.']);
            }

            $shiftIds = [$originalShift->getKey()];
            if ($replacementShift !== null) {
                $shiftIds[] = $replacementShift->getKey();
            }
            $shifts = ShiftAssignment::whereKey($shiftIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $transfers = [[$shifts->get($originalShift->id), $owner, $replacement]];
            if ($replacementShift !== null) {
                $transfers[] = [$shifts->get($replacementShift->id), $replacement, $owner];
            }

            foreach ($transfers as [$shift, $from]) {
                if (! $shift || $shift->employee_id !== $from->id) {
                    throw ValidationException::withMessages(['shift' => 'O plantão não pertence mais ao titular informado. Atualize a lista.']);
                }
                $shift->setRelation('employee', $from);
                $this->scope->authorizeShift($actor, $shift);
                if (! $shift->status->isActive() || ! $shift->isWorkShift() || ! $shift->shift_type->isWorkShift()) {
                    throw ValidationException::withMessages(['shift' => 'Somente plantões ativos podem ser permutados. Confira cancelamentos, folgas e trocas anteriores.']);
                }
            }

            $this->lockOpenPeriods($shifts, $employeeIds);
            $shifts->load(['workSchedule' => fn ($query) => $query->sharedLock()]);
            $employees->load([
                'user' => fn ($query) => $query->sharedLock()->select('id', 'name'),
                'laborRuleProfile' => fn ($query) => $query->sharedLock(),
                'laborRuleProfileAssignments' => fn ($query) => $query
                    ->where('effective_from', '<=', $shifts->max('start_at_local')->toDateString())
                    ->where(fn ($dates) => $dates->whereNull('effective_until')
                        ->orWhere('effective_until', '>=', $shifts->min('start_at_local')->toDateString()))
                    ->sharedLock()->with(['laborRuleProfile' => fn ($profiles) => $profiles->sharedLock()]),
            ]);
            foreach ($transfers as [$shift, $from, $to]) {
                $this->validateAuthorization($shift, $from, $to);
                $this->validatePlacement($shift, $to, $shiftIds);
            }

            $created = [];
            foreach ($transfers as [$shift, $from, $to]) {
                $created[] = $this->transfer($shift, $from, $to, $reason, $actor);
            }

            return $created[0];
        }, attempts: 3);
    }

    /**
     * @param  iterable<ShiftAssignment>  $shifts
     * @param  list<int>  $employeeIds
     */
    private function lockOpenPeriods(iterable $shifts, array $employeeIds): void
    {
        $months = [];
        foreach ($shifts as $shift) {
            $month = $shift->start_at_local->copy()->startOfMonth();
            while ($month->lte($shift->end_at_local)) {
                $months[$month->format('Y-m')] = $month->copy();
                $month->addMonth();
            }
        }

        ksort($months);
        foreach ($months as $month) {
            $period = ['year' => $month->year, 'month' => $month->month];
            if (ClosedPeriod::where($period)->lockForUpdate()->first()?->status === 'closed') {
                throw ValidationException::withMessages(['shift' => "O plantão atinge uma competência já fechada ({$month->format('m/Y')})."]);
            }
            // O fechamento também bloqueia as conferências quando ainda não existe ClosedPeriod.
            MonthlyAttendanceReview::where($period)->whereIn('employee_id', $employeeIds)->sharedLock()->get(['id']);
        }
    }

    private function validateAuthorization(ShiftAssignment $shift, Employee $from, Employee $to): void
    {
        $type = $shift->effectiveShiftType();
        if ($type === ShiftType::Swapped) {
            throw ValidationException::withMessages(['shift' => 'Não foi possível identificar a modalidade original da permuta anterior. Confira a escala.']);
        }

        $schedule = $shift->workSchedule ? clone $shift->workSchedule : new WorkSchedule(['name' => $type->label()]);
        $modality = match ($type) {
            ShiftType::Shift12x36 => WorkScheduleModality::TwelveByThirtySix,
            ShiftType::Shift24x72 => WorkScheduleModality::TwentyFourBySeventyTwo,
            default => null,
        };

        if ($modality && ! $schedule->modality?->requiresSpecialAuthorization()) {
            $schedule->modality = $modality;
        } elseif ($modality && $modality !== $schedule->modality
            && ! ($type === ShiftType::Shift12x36 && $schedule->modality === WorkScheduleModality::FlexibleTwelveByThirtySix)) {
            throw ValidationException::withMessages(['shift' => 'A modalidade do plantão diverge da escala vinculada. Confira a programação.']);
        }

        foreach ([$from, $to] as $employee) {
            if (! $employee->user) {
                throw ValidationException::withMessages(['shift' => 'Confira se os dois servidores possuem cadastro ativo.']);
            }
            $date = $shift->start_at_local;
            if ($error = $schedule->modalityAuthorizationErrorFor($employee, $date)) {
                throw ValidationException::withMessages(['shift' => "{$employee->user->name} em {$date->format('d/m/Y')} — {$error}"]);
            }
        }
    }

    /** @param list<int> $outgoingIds */
    private function validatePlacement(ShiftAssignment $shift, Employee $recipient, array $outgoingIds): void
    {
        $window = ValidateShiftConflictsAction::MAX_REST_HOURS;
        $neighbors = ShiftAssignment::forEmployee($recipient->id)->active()
            ->where('is_day_off', false)
            ->where('shift_type', '!=', ShiftType::OffDay)
            ->whereNotIn('id', $outgoingIds)
            ->where('end_at_utc', '>', $shift->start_at_utc->copy()->subHours($window))
            ->where('start_at_utc', '<', $shift->end_at_utc->copy()->addHours($window))
            ->with('workSchedule')->orderBy('id')->lockForUpdate()->get();

        foreach ($neighbors as $other) {
            if ($issue = $this->conflicts->between($shift, $other)) {
                throw ValidationException::withMessages(['shift' => "{$recipient->user->name} — {$issue['message']}"]);
            }
        }
    }

    private function transfer(ShiftAssignment $shift, Employee $from, Employee $to, string $reason, User $actor): ShiftAssignment
    {
        $assigned = new ShiftAssignment($shift->only([
            'work_schedule_id', 'start_at_utc', 'end_at_utc', 'start_at_local', 'end_at_local',
            'timezone', 'break_minutes', 'expected_work_minutes', 'is_night_shift', 'crosses_midnight', 'recognized_turn',
        ]) + [
            'employee_id' => $to->id,
            'shift_type' => $shift->effectiveShiftType(),
            'origin' => ShiftOrigin::Swap,
            'status' => ShiftStatus::Scheduled,
            'reason' => "Permuta autorizada do titular {$from->user->name}: {$reason}",
            'assigned_by' => $actor->id,
            'swapped_with_employee_id' => $from->id,
            'notes' => "Assunção do plantão {$shift->shift_code} de {$from->user->name}",
        ]);

        $updated = $shift->update([
            'status' => ShiftStatus::Swapped,
            'swapped_with_employee_id' => $to->id,
            'notes' => trim(($shift->notes ?? '')." | Permutado para {$to->user->name}. Motivo: {$reason}"),
        ]);
        if (! $updated || ! $assigned->save()) {
            throw ValidationException::withMessages(['shift' => 'A permuta não foi concluída. Atualize a lista e tente novamente.']);
        }

        return $assigned;
    }
}
