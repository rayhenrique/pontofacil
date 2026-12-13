<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Calendar\Services\WorkCalendarService;
use App\Domain\LaborRules\OccurrenceRules;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\DTOs\DailyJourneyPrefetch;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Enums\LegalRegime;
use App\Enums\ShiftType;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\PunchEvent;
use App\Models\ShiftAssignment;
use App\Models\TimeEntry;
use App\Models\TreatmentEvent;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

final class OccurrenceConflictService
{
    private const ACTIVE = [TreatmentEventStatus::Pending, TreatmentEventStatus::Approved];

    public function overlapping(int $employeeId, string $start, string $end): Builder
    {
        return EmployeeOccurrence::where('employee_id', $employeeId)
            ->whereIn('status', self::ACTIVE)
            ->where('starts_at_local', '<', $end)->where('ends_at_local', '>', $start);
    }

    private function shifts(EmployeeOccurrence $record): Builder
    {
        return ShiftAssignment::active()->where('employee_id', $record->employee_id)
            ->where('is_day_off', false)->where('shift_type', '!=', ShiftType::OffDay)
            ->where('start_at_local', '<', $record->ends_at_local)
            ->where('end_at_local', '>', $record->starts_at_local);
    }

    /** Sob a trava da empresa, inclusive quando o mês ainda não possui linha. */
    public function assertOpen(EmployeeOccurrence $record): array
    {
        $bounds = $this->shifts($record)->selectRaw('min(start_at_local) as earliest, max(end_at_local) as latest')->first();
        $start = min($record->start_date, substr($bounds->earliest ?? $record->start_date, 0, 10));
        $end = $bounds->latest
            ? max($record->end_date, CarbonImmutable::parse($bounds->latest)->subSecond()->toDateString())
            : $record->end_date;
        $closed = ClosedPeriod::where('status', 'closed')
            ->whereBetween('year', [substr($start, 0, 4), substr($end, 0, 4)])
            ->whereRaw('year * 100 + month between ? and ?', [
                (int) str_replace('-', '', substr($start, 0, 7)), (int) str_replace('-', '', substr($end, 0, 7)),
            ])->orderBy('year')->orderBy('month')->sharedLock()->first(['year', 'month']);
        if ($closed) {
            throw new DomainException(sprintf('Competência fechada (%02d/%d). Reabertura formal necessária.', $closed->month, $closed->year));
        }

        return [(int) str_replace('-', '', substr($start, 0, 7)), (int) str_replace('-', '', substr($end, 0, 7))];
    }

    /** @return array{warnings: list<string>, rules: list<array<string, mixed>>} */
    public function analyze(Employee $employee, EmployeeOccurrence $record): array
    {
        $warnings = [];
        $start = $record->starts_at_local;
        $end = $record->ends_at_local;
        if ($this->overlapping($employee->id, $start, $end)->whereKeyNot($record->id)->exists()) {
            $warnings[] = 'overlap';
        }
        if ($this->shifts($record)->exists()) {
            $warnings[] = 'active_shift';
        }
        if ($this->hasPunches($employee, $record)) {
            $warnings[] = 'punch';
        }
        if ($record->subtype === 'compensatory_rest') {
            $eval = app(CompensatoryRestService::class)->evaluate(
                employee: $employee,
                settlementId: $record->work_time_settlement_id,
                enjoymentDate: $record->start_date,
                ignoreOccurrenceId: $record->exists ? $record->id : null,
                lock: false,
            );
            foreach ($eval['warnings'] as $w) {
                $warnings[] = $w;
            }
            $compMinutes = (int) ($eval['settlement']?->minutes ?? $record->compensated_minutes ?? 0);
            $hasWindow = CompensatoryRestService::hasExplicitWindow($record->start_date, $record->starts_at_local, $record->ends_at_local);
            if (! $hasWindow && $compMinutes > 0) {
                $baseline = app(CalculateDailyJourneyAction::class)->execute(
                    employee: $employee,
                    date: CarbonImmutable::parse($record->start_date, $record->timezone),
                    prefetch: new DailyJourneyPrefetch(readOnly: true, occurrences: []),
                );
                if ($baseline->scheduledMinutes <= 0 || $compMinutes > $baseline->scheduledMinutes) {
                    $warnings[] = 'compensatory_schedule_mismatch';
                }
                if ($baseline->isIncomplete || $baseline->workedMinutes > max(0, $baseline->scheduledMinutes - $compMinutes)) {
                    $warnings[] = 'punch';
                }
            }
        }
        if (TreatmentEvent::where(fn ($q) => $q->where('employee_id', $employee->id)->orWhere('employment_id', $employee->id))
            ->whereIn('status', self::ACTIVE)
            ->where('effective_at', '>=', $record->start_date.' 00:00:00')
            ->where('effective_at', '<', CarbonImmutable::parse($record->end_date)->addDay())
            ->where(fn ($q) => $q->whereIn('type', [TreatmentEventType::AbsenceJustified, TreatmentEventType::AbsenceAdded, TreatmentEventType::ClassificationOverride])
                ->orWhere(fn ($pending) => $pending->where('status', TreatmentEventStatus::Pending)
                    ->where('effective_at', '>=', $start)->where('effective_at', '<', $end)))
            ->exists()) {
            $warnings[] = 'treatment';
        }
        $rules = $this->rules($employee, $record);
        if (! $rules) {
            $warnings[] = 'normative_pending';
        }
        if (blank($record->administrative_act_ref) && ($record->category === 'vacation'
            || $record->start_date < today($record->timezone)->toDateString())) {
            $warnings[] = 'act_required';
        }
        if ($record->subtype === 'vacation' && $employee->legal_regime === LegalRegime::CLT
            && $this->violatesCltVacationStartWindow($employee, $record)) {
            $warnings[] = 'clt_vacation_start_window';
        }

        return ['warnings' => array_values(array_unique($warnings)), 'rules' => $rules];
    }

    /**
     * CLT Art. 134, § 3º: é vedado o início das férias no período de dois dias que antecede
     * feriado ou dia de repouso semanal remunerado. Aplicado exclusivamente ao regime CLT.
     */
    private function violatesCltVacationStartWindow(Employee $employee, EmployeeOccurrence $record): bool
    {
        $start = CarbonImmutable::parse($record->start_date, $record->timezone);
        $establishment = $employee->sector?->establishment;
        $calendar = app(WorkCalendarService::class);

        for ($offset = 1; $offset <= 2; $offset++) {
            $candidate = $start->addDays($offset);
            $dayStr = $candidate->toDateString();

            if ($calendar->resolveDay($candidate, $establishment)->isHoliday) {
                return true;
            }

            $shift = ShiftAssignment::active()
                ->where('employee_id', $employee->id)
                ->where('start_at_local', '>=', $dayStr.' 00:00:00')
                ->where('start_at_local', '<', $candidate->addDay()->toDateString().' 00:00:00')
                ->first(['is_day_off', 'shift_type']);

            if ($shift !== null) {
                if ($shift->is_day_off || $shift->shift_type === ShiftType::OffDay) {
                    return true;
                }

                continue;
            }

            $schedule = $employee->getWorkScheduleForDate($candidate);
            if ($schedule === null || ! $schedule->isAuthorizedForRegime($employee->legal_regime)) {
                continue;
            }

            if (in_array($schedule->modality, [
                WorkScheduleModality::TwelveByThirtySix,
                WorkScheduleModality::FlexibleTwelveByThirtySix,
                WorkScheduleModality::TwentyFourBySeventyTwo,
            ], true)) {
                continue;
            }

            $dayCfg = $schedule->getScheduleForDay($candidate->dayOfWeek);
            if (! empty($dayCfg['is_dsr'])) {
                return true;
            }

            if (! empty($dayCfg['is_day_off']) && empty($dayCfg['is_work_day'])) {
                $daysOff = [];
                for ($dow = 0; $dow <= 6; $dow++) {
                    $cfg = $schedule->getScheduleForDay($dow);
                    if (! empty($cfg['is_day_off']) && empty($cfg['is_work_day'])) {
                        $daysOff[] = $dow;
                    }
                }
                // Em escala 5x2 (sábado compensado + domingo), o DSR corresponde ao domingo (Lei 605/1949).
                if ($daysOff === [0, 6]) {
                    if ($candidate->dayOfWeek === 0) {
                        return true;
                    }
                } else {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasPunches(Employee $employee, EmployeeOccurrence $record): bool
    {
        $isCompensatory = $record->subtype === 'compensatory_rest';
        $hasCompWindow = $isCompensatory && CompensatoryRestService::hasExplicitWindow($record->start_date, $record->starts_at_local, $record->ends_at_local);
        if ($isCompensatory && ! $hasCompWindow && (int) ($record->compensated_minutes ?? 0) > 0) {
            // Folga compensatória sem janela horária valida excesso de trabalho via jornada de referência em analyze()/approve().
            return false;
        }
        $partial = $record->subtype === 'partial_certificate' || $hasCompWindow;
        $windowStart = CarbonImmutable::parse($record->start_date)->subDay()->toDateTimeString();

        $approvedTreatments = TreatmentEvent::where(fn ($q) => $q->where('employee_id', $employee->id)->orWhere('employment_id', $employee->id))
            ->where('status', TreatmentEventStatus::Approved)
            ->where('effective_at', '>=', $windowStart)
            ->where('effective_at', '<', $record->ends_at_local)
            ->whereIn('type', [TreatmentEventType::PunchDisregarded, TreatmentEventType::ManualPunchAdded])
            ->get(['id', 'type', 'effective_at', 'reference_source', 'reference_punch_id', 'reference_time_entry_id', 'new_value_json']);

        $disregardedPunchIds = $approvedTreatments
            ->where('type', TreatmentEventType::PunchDisregarded)
            ->filter(fn ($t) => empty($t->reference_source) || $t->reference_source === 'punch_event' || ! empty($t->reference_punch_id))
            ->map(fn ($t) => (string) $t->reference_punch_id)
            ->filter()
            ->all();

        $disregardedEntryIds = $approvedTreatments
            ->where('type', TreatmentEventType::PunchDisregarded)
            ->filter(fn ($t) => $t->reference_source === 'time_entry' || ! empty($t->reference_time_entry_id))
            ->map(fn ($t) => (string) ($t->reference_time_entry_id ?? $t->reference_punch_id))
            ->filter()
            ->all();

        $punches = PunchEvent::where(fn ($q) => $q->where('employee_id', $employee->id)
            ->orWhere(fn ($q) => $q->whereNull('employee_id')->where('user_id', $employee->user_id)))
            ->when($disregardedPunchIds !== [], fn ($q) => $q->whereNotIn('id', $disregardedPunchIds));

        $entries = TimeEntry::where('user_id', $employee->user_id)
            ->when($disregardedEntryIds !== [], fn ($q) => $q->whereNotIn('id', $disregardedEntryIds));

        $manuals = $approvedTreatments->where('type', TreatmentEventType::ManualPunchAdded);

        foreach ([[$punches, 'occurred_at_local'], [$entries, 'timestamp']] as [$query, $column]) {
            if ((clone $query)->where($column, $partial ? '>' : '>=', $record->starts_at_local)->where($column, '<', $record->ends_at_local)->exists()) {
                return true;
            }
        }

        foreach ($manuals as $manual) {
            $ts = $manual->effective_at->format('Y-m-d H:i:s');
            if (($partial ? $ts > $record->starts_at_local : $ts >= $record->starts_at_local) && $ts < $record->ends_at_local) {
                return true;
            }
        }

        if ($partial) {
            $candidates = [];

            $prevPunch = (clone $punches)
                ->where('occurred_at_local', '>=', $windowStart)
                ->where('occurred_at_local', '<=', $record->starts_at_local)
                ->orderByDesc('occurred_at_local')->orderByDesc('id')
                ->first(['occurred_at_local', 'direction']);
            if ($prevPunch !== null) {
                $candidates[] = ['ts' => $prevPunch->occurred_at_local->format('Y-m-d H:i:s'), 'dir' => (string) $prevPunch->direction];
            }

            $prevEntry = (clone $entries)
                ->where('timestamp', '>=', $windowStart)
                ->where('timestamp', '<=', $record->starts_at_local)
                ->orderByDesc('timestamp')->orderByDesc('id')
                ->first(['timestamp', 'type']);
            if ($prevEntry !== null) {
                $candidates[] = ['ts' => CarbonImmutable::parse($prevEntry->timestamp)->format('Y-m-d H:i:s'), 'dir' => (string) $prevEntry->type];
            }

            foreach ($manuals as $manual) {
                $ts = $manual->effective_at->format('Y-m-d H:i:s');
                if ($ts >= $windowStart && $ts <= $record->starts_at_local) {
                    $candidates[] = ['ts' => $ts, 'dir' => (string) ($manual->new_value_json['direction'] ?? 'in')];
                }
            }

            if ($candidates !== []) {
                usort($candidates, fn ($a, $b) => strcmp($b['ts'], $a['ts']));
                if (! in_array($candidates[0]['dir'], ['out', 'clock_out'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Percorre faixas de vigência, nunca dias. Lacunas e ambiguidades impedem a decisão.
     * @return list<array<string, mixed>>
     */
    private function rules(Employee $employee, EmployeeOccurrence $record): array
    {
        $assignments = $employee->laborRuleProfileAssignments()
            ->where('effective_from', '<=', $record->end_date)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $record->start_date))
            ->with(['laborRuleProfile' => fn ($query) => $query->sharedLock()])
            ->reorder('effective_from', 'asc')->limit(129)->sharedLock()->get();
        if ($assignments->count() > 128) {
            return [];
        }
        $expected = $record->start_date;
        $rules = [];
        foreach ($assignments as $assignment) {
            $from = max($record->start_date, $assignment->effective_from->toDateString());
            $until = min($record->end_date, $assignment->effective_until?->toDateString() ?? $record->end_date);
            $profile = $assignment->laborRuleProfile;
            $effect = $profile?->configuration['occurrence_rules'][$record->subtype] ?? null;
            if ($from !== $expected || ! $profile || blank($profile->legal_reference)
                || ! $employee->isProfileCompatible($profile, $from) || ! $employee->isProfileCompatible($profile, $until)
                || ! OccurrenceRules::accepts($record->subtype, $effect)) {
                return [];
            }
            $rules[] = [
                'assignment_id' => $assignment->id, 'profile_id' => $profile->id, 'version' => $profile->version,
                'basis' => $profile->legal_reference, 'from' => $from, 'until' => $until, 'effect' => $effect,
            ];
            $expected = CarbonImmutable::parse($until)->addDay()->toDateString();
        }

        return $expected > $record->end_date ? $rules : [];
    }
}
