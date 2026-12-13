<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\LaborRules\DTOs\WorkInterval;
use App\Domain\LaborRules\OccurrenceRules;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\DTOs\CalculatedJourney;
use App\Domain\PTRP\DTOs\DailyJourneyPrefetch;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\WorkSchedule\Services\FlexibleShiftService;
use App\Enums\ShiftType;
use App\Enums\WorkBehavior;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OccurrencePreviewService
{
    public function __construct(
        private MonthlyJourneyBatchService $batches,
        private CalculateDailyJourneyAction $calculate,
    ) {}

    /**
     * @return array{competences: list<string>, closed: list<string>, days: list<array<string, mixed>>}
     */
    public function preview(User $actor, int $employeeId, string $type, string $from, string $until, ?string $start = null, ?string $end = null, ?string $source = null): array
    {
        abort_unless(! $actor->trashed() && ($actor->isAdmin() || $actor->isManager()), 403);
        $partial = $type === 'partial_certificate';
        $compensatory = $type === 'compensatory_rest';
        Validator::make(compact('type', 'from', 'until', 'start', 'end', 'source'), [
            'type' => ['required', Rule::in(array_keys(OccurrenceRules::TYPES + OccurrenceRules::SUBTYPES))],
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', match ($type) {
                'certificate_period' => 'after:from',
                'certificate', 'partial_certificate', 'schedule_rest', 'compensatory_rest' => 'same:from',
                default => 'after_or_equal:from',
            }],
            'start' => match (true) {
                $partial => ['required', 'date_format:H:i'],
                $compensatory => ['nullable', 'required_with:end', 'date_format:H:i'],
                default => ['prohibited'],
            },
            'end' => match (true) {
                $partial => ['required', 'date_format:H:i', 'after:start'],
                $compensatory => ['nullable', 'required_with:start', 'date_format:H:i', 'after:start'],
                default => ['prohibited'],
            },
            'source' => $compensatory ? ['nullable', 'ulid'] : ['prohibited'],
        ], ['until.same' => 'Selecione um único dia para esta modalidade.', 'until.after' => 'Selecione mais de um dia.'])->validate();

        $employee = Employee::with(['laborRuleProfileAssignments.laborRuleProfile', 'sector.establishment', 'workSchedule'])->findOrFail($employeeId);
        abort_unless($actor->isAdmin() || app(SectorScopeService::class)->canManageEmployee($actor, $employee), 403);
        $establishment = $employee->sector?->establishment ?? Establishment::first();
        $tz = $establishment?->resolvedTimezone() ?? config('app.timezone');
        $first = Carbon::parse($from, $tz);
        $limit = Carbon::parse($until, $tz)->addDay();
        if ($limit->gt($first->copy()->addDays(366))) {
            throw ValidationException::withMessages(['until' => 'Consulte até 366 dias por vez.']);
        }

        $hasWindow = $partial || ($compensatory && filled($start) && filled($end));
        $window = $hasWindow ? new WorkInterval($first->copy()->setTimeFromTimeString($start), $first->copy()->setTimeFromTimeString($end)) : null;
        $shifts = ShiftAssignment::active()->where('employee_id', $employeeId)
            ->where('start_at_local', '<', $limit)->where('end_at_local', '>', $first)
            ->get(['start_at_local', 'end_at_local', 'is_day_off', 'shift_type'])
            ->reject(fn ($shift) => $shift->is_day_off || $shift->shift_type === ShiftType::OffDay);

        $months = [];
        for ($day = $first->copy()->startOfMonth(); $day->lt($limit); $day->addMonth()) {
            $months[] = $day->format('Y-m');
        }
        foreach ($shifts as $shift) {
            $months[] = $shift->start_at_local->format('Y-m');
            $months[] = $shift->end_at_local->copy()->subSecond()->format('Y-m');
        }
        $months = array_values(array_unique($months));
        sort($months);
        $closed = ClosedPeriod::where('status', 'closed')
            ->whereIn('year', array_map(fn ($month) => (int) substr($month, 0, 4), $months))
            ->get(['year', 'month'])->toBase()->map(fn ($period) => sprintf('%04d-%02d', $period->year, $period->month))
            ->intersect($months)->values()->all();
        $result = ['competences' => $months, 'closed' => $closed, 'days' => []];
        if ($closed) {
            return $result;
        }

        $occurrences = app(OccurrenceConflictService::class)->overlapping(
            $employeeId, ($window?->start ?? $first)->toDateTimeString(), ($window?->end ?? $limit)->toDateTimeString(),
        )->limit(501)->get(['starts_at_local', 'ends_at_local']);

        $pending = TreatmentEvent::where(fn ($query) => $query->where('employee_id', $employeeId)->orWhere('employment_id', $employeeId))
            ->where('status', TreatmentEventStatus::Pending)->where('effective_at', '>=', $first)->where('effective_at', '<', $limit)
            ->get(['effective_at'])->keyBy(fn ($event) => $event->effective_at->toDateString());

        $origin = $source ? WorkTimeSettlement::where('employee_id', $employeeId)
            ->where('settlement_type', WorkTimeSettlementType::TimeOffCompensation)
            ->whereIn('status', [WorkTimeSettlementStatus::Approved, WorkTimeSettlementStatus::AwaitingExecution])
            ->whereNull('executed_at')->whereNull('cancelled_at')->whereNull('reversal_of_id')
            ->where('operation_date', '<=', $from)
            ->where(fn ($query) => $query->where('origin_type', '!=', SettlementOriginType::DailyJourney)
                ->orWhereNotNull('origin_identifier')->where('origin_identifier', '!=', ''))
            ->where('minutes', '>', 0)->whereDoesntHave('discharge')->whereDoesntHave('reversals')
            ->find($source) : null;

        $batch = null;
        for ($day = $first->copy(); $day->lt($limit); $day->addDay()) {
            $key = $day->toDateString();
            $next = $day->copy()->addDay()->toDateString();
            $active = $shifts->filter(fn ($shift) => $shift->start_at_local->toDateString() < $next
                && $shift->end_at_local->toDateTimeString() > $key.' 00:00:00');
            $profile = OccurrenceRules::assignedProfile($employee, $day);
            $effect = $profile?->configuration['occurrence_rules'][$type] ?? null;
            $row = ['date' => $key, 'profile' => $profile ? $profile->code.' v'.$profile->version : null, 'warnings' => []];
            $warnings = [];
            if ($occurrences->count() > 500) {
                $warnings[] = 'Muitas ocorrências. Consulte um período menor.';
            } elseif ($occurrences->contains(fn ($item) => $item->starts_at_local < $next.' 00:00:00'
                && $item->ends_at_local > $key.' 00:00:00')) {
                $warnings[] = 'Ocorrência pendente ou aprovada exige conciliação.';
            }
            if ($active->isNotEmpty()) {
                $row['warnings'][] = 'Plantão ativo mantido.';
                if ($type === 'vacation') {
                    $warnings[] = 'Regularize o plantão antes das férias.';
                }
                if ($active->contains(fn ($shift) => $shift->start_at_local->toDateString() < $from
                    || $shift->end_at_local->toDateTimeString() > $limit->toDateTimeString())) {
                    $warnings[] = 'Plantão atravessa o limite do período. Revisar cobertura.';
                }
                if ($active->filter(fn ($shift) => $shift->start_at_local->toDateString() === $key)->count() > 1) {
                    $warnings[] = 'Múltiplos plantões na mesma jornada.';
                }
            }
            if ($pending->has($key)) {
                $warnings[] = 'Tratamento pendente.';
            }
            if (! $establishment || ! OccurrenceRules::accepts($type, $effect)
                || ($active->contains(fn ($shift) => $shift->start_at_local->toDateString() < $key)
                    && ! OccurrenceRules::assignedProfile($employee, $day->copy()->subDay()))) {
                $warnings[] = 'Pendência normativa. Confira estabelecimento, atribuição, vigência, fundamento e efeito.';
            } else {
                if (! $batch || $batch->month !== $day->month) {
                    $batch = $this->batches->forCompetence(collect([$employee]), $day->year, $day->month);
                }
                $inputs = $batch->prefetchFor($employee, $day, $profile);
                $treatments = $batch->approvedTreatmentsFor($employee, $key);
                if ($treatments->contains(fn ($event) => in_array($event->type, [
                    TreatmentEventType::AbsenceJustified, TreatmentEventType::AbsenceAdded, TreatmentEventType::ClassificationOverride,
                ], true))) {
                    $warnings[] = 'Tratamento aprovado exige conciliação.';
                }
                $journey = $this->calculate->execute(
                    employee: $employee, date: $day, settlementPolicy: $batch->settlementPolicyFor($employee, $day),
                    prefetchedRawPunches: $batch->rawPunchesFor($employee, $key),
                    prefetchedApprovedTreatments: $treatments, prefetch: $inputs,
                );
                $row += ['before' => $journey->scheduledMinutes, 'worked' => $journey->workedMinutes, 'effect' => $effect];
                $warnings = array_merge($warnings, $this->conflicts($employee, $day, $inputs, $journey, $effect, $window, $origin));
                $eligible = $journey->scheduledMinutes;
                if ($window && ! $warnings) {
                    $eligible = $this->eligibleMinutes($inputs, $window, $journey->scheduledMinutes);
                    if ($eligible === null) {
                        $warnings[] = 'Intervalos da jornada exigem análise.';
                    }
                }
                if (! $warnings) {
                    $projection = $journey->isFuture || $day->isToday();
                    $row += $this->simulate($journey, $effect, $eligible, $origin, $projection);
                    if ($projection) {
                        $row['warnings'][] = 'Projeção de jornada sem fechamento de saldo.';
                    }
                }
            }
            $row['warnings'] = array_merge($row['warnings'], $warnings);
            $result['days'][] = $row;
        }

        return $result;
    }

    /** @return list<string> */
    private function conflicts(Employee $employee, Carbon $day, DailyJourneyPrefetch $inputs, CalculatedJourney $journey, string $effect, ?WorkInterval $window, ?WorkTimeSettlement $origin): array
    {
        $warnings = [];
        $shift = $inputs->shift;
        $schedule = $shift?->workSchedule ?? $inputs->resolvedSchedule;
        $modality = match ($shift?->shift_type) {
            ShiftType::Shift12x36 => '12x36',
            ShiftType::Shift24x72 => '24x72',
            default => match ($schedule?->modality) {
                WorkScheduleModality::TwelveByThirtySix, WorkScheduleModality::FlexibleTwelveByThirtySix => '12x36',
                WorkScheduleModality::TwentyFourBySeventyTwo => '24x72',
                default => null,
            },
        };
        if (! $journey->hasSchedule || ($modality && (! $shift || ! $inputs->ruleProfile->isModalityAllowed($modality)))
            || $schedule?->modalityAuthorizationErrorFor($employee, $day) !== null
            || (! $shift?->is_day_off && in_array($journey->identifiedShiftTurn, [FlexibleShiftService::TURN_PENDING, FlexibleShiftService::TURN_UNDEFINED], true))) {
            $warnings[] = 'Pendência normativa ou escala sem turno definido.';
        }
        if ($journey->isIncomplete || $journey->isInProgress || $journey->reviewReason) {
            $warnings[] = 'Jornada incompleta ou em revisão.';
        }
        if ($effect === 'cycle' && ($journey->scheduledMinutes > 0 || ! $shift?->is_day_off)) {
            $warnings[] = 'Folga não identificada no ciclo.';
        }
        if ($effect === 'offset' && (! $origin || $origin->minutes > $journey->scheduledMinutes - $journey->workedMinutes)) {
            $warnings[] = 'Origem indisponível ou incompatível com a jornada.';
        }
        if ($window) {
            if ($journey->hasWorkDuring($window)) {
                $warnings[] = 'Trabalho sobreposto ao intervalo.';
            }
        } elseif ($effect !== 'offset' && collect($journey->effectivePunches)->contains(fn ($punch) => empty($punch['is_previous_day_exit']))) {
            $warnings[] = 'Marcações existentes exigem conciliação.';
        }

        return $warnings;
    }

    /** @return array<string, int|string|null> */
    private function simulate(CalculatedJourney $journey, string $effect, int $eligible, ?WorkTimeSettlement $origin, bool $projection): array
    {
        $planned = $journey->scheduledMinutes;
        $worked = $journey->workedMinutes;
        $scheduled = match ($effect) {
            'suspend' => 0,
            'offset' => $planned - $origin->minutes,
            default => $planned,
        };
        $justified = $effect === 'justify' ? min($eligible, max(0, $scheduled - $worked)) : 0;
        $balance = $worked + $justified - $scheduled;

        return [
            'scheduled' => $scheduled, 'justified' => $justified, 'source' => $origin?->id,
            'absence' => $projection ? null : min($journey->absenceMinutes, max(0, -$balance)),
            'gross' => $projection ? null : $worked - $scheduled,
            'balance' => $projection ? null : $balance,
        ];
    }

    private function eligibleMinutes(DailyJourneyPrefetch $inputs, WorkInterval $window, int $planned): ?int
    {
        if (! $planned) {
            return 0;
        }
        $date = $window->start;
        $shift = $inputs->shift;
        if ($shift) {
            if ($shift->break_minutes || $shift->end_at_local->toDateString() !== $date->toDateString()) {
                return null;
            }
            $periods = [['start' => $shift->start_at_local->format('H:i'), 'end' => $shift->end_at_local->format('H:i')]];
        } else {
            $periods = $inputs->resolvedSchedule->getScheduleForDay($date->dayOfWeek)['periods'] ?? [];
        }
        $event = $inputs->calendarEvents->first();
        $eligible = $total = 0;
        $previous = null;
        foreach ($periods as $period) {
            $interval = new WorkInterval($date->copy()->setTimeFromTimeString($period['start']), $date->copy()->setTimeFromTimeString($period['end']));
            if ($interval->end->lte($interval->start) || ($previous && $previous->gt($interval->start))) {
                return null;
            }
            $previous = $interval->end;
            $overlap = $interval->intersection($window->start, $window->end);
            $minutes = $interval->durationInMinutes();
            $covered = $overlap?->durationInMinutes() ?? 0;
            if ($event && ! $event->all_day && $event->starts_at && $event->ends_at && $shift?->shift_type !== ShiftType::Shift12x36) {
                $from = $date->copy()->setTimeFromTimeString($event->starts_at);
                $to = $date->copy()->setTimeFromTimeString($event->ends_at);
                $special = $interval->intersection($from, $to)?->durationInMinutes() ?? 0;
                $common = $overlap?->intersection($from, $to)?->durationInMinutes() ?? 0;
                if ($event->work_behavior->suspendsWork()) {
                    $minutes -= $special;
                    $covered -= $common;
                } elseif ($event->work_behavior === WorkBehavior::ReducedWorkday) {
                    $minutes = $special;
                    $covered = $common;
                }
            }
            $total += $minutes;
            $eligible += $covered;
        }

        return $total === $planned ? $eligible : null;
    }
}
