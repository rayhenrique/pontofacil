<?php

namespace App\Domain\WorkSchedule\Services;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Enums\ShiftOrigin;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\WorkScheduleModality;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\ShiftAssignment;
use App\Models\TimeEntry;
use App\Models\TreatmentEvent;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class ShiftMidnightService
{
    /**
     * Valida estritamente se um plantão é real, ativo, vigente, autorizado
     * e habilitado para continuidade através da meia-noite.
     *
     * Regras obrigatórias da Portaria 671 e diretrizes do PTRP:
     * 1. Deve existir registro formal de ShiftAssignment atribuído ao colaborador.
     * 2. Status ativo: Scheduled, Confirmed ou Completed (Cancelado ou Rascunho = NÃO).
     * 3. Não pode ser folga (is_day_off = false, shift_type != OffDay).
     * 4. Não pode ser sobreaviso / prontidão (shift_type != OnCall).
     * 5. Deve ser modalidade identificada de plantão (12x36, 24x72, extraordinário ou trocado,
     *    ou vinculado a escala com modalidade de plantão).
     * 6. Deve ter início antes e término depois da meia-noite (start_at_local < midnight < end_at_local).
     * 7. Deve estar juridicamente autorizado pelo regime do colaborador e perfil normativo.
     *
     * NÃO autoriza continuidade apenas por:
     * - horário após 18h;
     * - última batida ser entrada;
     * - intervalo inferior a 16h/24h;
     * - atributo crosses_midnight isolado;
     * - vínculo estatutário ou CLT;
     * - escala genérica sem programação de plantão.
     */
    public function isAuthorizedCrossMidnightShift(
        ?ShiftAssignment $shift,
        Employee $employee,
        ?LaborRuleProfile $preloadedProfile = null,
        bool $usePreloadedProfile = false,
    ): bool {
        if ($shift === null) {
            return false;
        }

        if ((int) $shift->employee_id !== (int) $employee->id) {
            return false;
        }

        // 1. Status ativo
        $statusValue = $shift->status instanceof ShiftStatus ? $shift->status : ShiftStatus::tryFrom((string) $shift->status);
        if (! in_array($statusValue, [ShiftStatus::Scheduled, ShiftStatus::Confirmed, ShiftStatus::Completed], true)) {
            return false;
        }

        // 2. Não pode ser folga da escala
        $typeValue = $shift->shift_type instanceof ShiftType ? $shift->shift_type : ShiftType::tryFrom((string) $shift->shift_type);
        if ($shift->is_day_off || $typeValue === ShiftType::OffDay) {
            return false;
        }

        // 3. Não pode ser sobreaviso / prontidão (sobreaviso não habilita continuidade automática)
        if ($typeValue === ShiftType::OnCall) {
            return false;
        }

        $effectiveType = $shift->effectiveShiftType();

        // 4. Modalidade de plantão
        $isShiftTypePlantao = in_array($typeValue, [
            ShiftType::Shift12x36,
            ShiftType::Shift24x72,
            ShiftType::Extraordinary,
            ShiftType::Swapped,
        ], true);

        $schedule = $shift->relationLoaded('workSchedule') ? $shift->workSchedule : $shift->workSchedule()->first();
        $isSchedulePlantao = false;
        if ($schedule !== null) {
            $modality = $schedule->modality instanceof WorkScheduleModality
                ? $schedule->modality
                : WorkScheduleModality::tryFrom((string) $schedule->modality);

            $isSchedulePlantao = in_array($modality, [
                WorkScheduleModality::TwelveByThirtySix,
                WorkScheduleModality::FlexibleTwelveByThirtySix,
                WorkScheduleModality::TwentyFourBySeventyTwo,
                WorkScheduleModality::VariableShifts,
                WorkScheduleModality::CustomCycle,
            ], true);
        }

        if (! $isShiftTypePlantao && ! $isSchedulePlantao) {
            return false;
        }

        // 5. Início anterior e término posterior à meia-noite no timezone local
        $start = $shift->start_at_local ? Carbon::parse($shift->start_at_local) : null;
        $end = $shift->end_at_local ? Carbon::parse($shift->end_at_local) : null;

        if ($start === null || $end === null) {
            return false;
        }

        $startDayEnd = $start->copy()->addDay()->startOfDay();

        // Início deve ser antes da meia-noite do dia de início, e término deve ser estritamente posterior
        if (! ($start->lt($startDayEnd) && $end->gt($startDayEnd))) {
            return false;
        }

        // 6. Autorização normativa/jurídica (somente leitura; sem criação implícita ou herança CLT)
        $regime = $employee->legal_regime;
        if ($schedule !== null) {
            if (! $schedule->isAuthorizedForRegime($regime)) {
                return false;
            }
            if ($schedule->modalityAuthorizationErrorFor($employee, $start, $preloadedProfile, $usePreloadedProfile) !== null) {
                return false;
            }
        }

        $isShift12x36 = $effectiveType === ShiftType::Shift12x36;
        $isShift24x72 = $effectiveType === ShiftType::Shift24x72;
        $needsExplicitProfileCheck = ($isShift12x36 && ! in_array($schedule?->modality, [
            WorkScheduleModality::TwelveByThirtySix,
            WorkScheduleModality::FlexibleTwelveByThirtySix,
        ], true))
            || ($isShift24x72 && $schedule?->modality !== WorkScheduleModality::TwentyFourBySeventyTwo);

        if ($needsExplicitProfileCheck) {
            $profile = $usePreloadedProfile
                ? $preloadedProfile
                : $employee->getLaborRuleProfileForDate($start);
            $modKey = $isShift12x36 ? '12x36' : '24x72';
            if ($profile === null || ! $profile->isModalityAllowed($modKey)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Localiza se existe um plantão autorizado em andamento cobrindo o instante fornecido.
     * Suporta a travessia após a meia-noite com tolerância operacional de encerramento.
     */
    public function findCoveringAuthorizedShift(
        Employee $employee,
        CarbonInterface $targetTime,
        ?Establishment $establishment = null
    ): ?ShiftAssignment {
        $est = $establishment ?? $employee->sector?->establishment ?? CurrentCompany::defaultEstablishment();
        $tz = $est?->resolvedTimezone() ?? config('app.timezone', 'America/Maceio');

        $localTime = Carbon::parse($targetTime)->setTimezone($tz);
        $dayStart = $localTime->copy()->startOfDay();
        $prevDayStart = $localTime->copy()->subDay()->startOfDay();
        $dayEnd = $localTime->copy()->addDay()->startOfDay();

        // 1. Plantão que iniciou na véspera e atravessou a meia-noite
        $prevShifts = ShiftAssignment::where('employee_id', $employee->id)
            ->whereIn('status', [ShiftStatus::Scheduled, ShiftStatus::Confirmed, ShiftStatus::Completed])
            ->where('is_day_off', false)
            ->where('start_at_local', '>=', $prevDayStart)
            ->where('start_at_local', '<', $dayStart)
            ->orderBy('start_at_local', 'desc')
            ->get();

        // Avalia em memória plantão flexível da véspera ainda não sincronizado (sem persistir durante leitura)
        $evaluatedPrevShifts = $prevShifts->map(function (ShiftAssignment $s) use ($employee, $prevDayStart, $dayStart, $tz): ShiftAssignment {
            if (! $s->isFlexible() || $s->recognized_turn === FlexibleShiftService::TURN_NIGHT || $s->crosses_midnight) {
                return $s;
            }

            if (! $this->hasNightEntryOnDay($employee, $prevDayStart, $dayStart)) {
                return $s;
            }

            $schedule = $s->relationLoaded('workSchedule') ? $s->workSchedule : $s->workSchedule()->first();
            $nightStartStr = $schedule?->cycle_data['night_start_time'] ?? '19:00';
            $nightEndStr = $schedule?->cycle_data['night_end_time'] ?? '07:00';
            [$nSH, $nSM] = explode(':', $nightStartStr);
            [$nEH, $nEM] = explode(':', $nightEndStr);

            $startLocal = $prevDayStart->copy()->setTime((int) $nSH, (int) $nSM, 0);
            $endLocal = $dayStart->copy()->setTime((int) $nEH, (int) $nEM, 0);

            $candidate = clone $s;
            $candidate->start_at_local = $startLocal;
            $candidate->end_at_local = $endLocal;
            $candidate->start_at_utc = $startLocal->copy()->setTimezone('UTC');
            $candidate->end_at_utc = $endLocal->copy()->setTimezone('UTC');
            $candidate->timezone = $tz;
            $candidate->is_night_shift = true;
            $candidate->crosses_midnight = true;
            $candidate->recognized_turn = FlexibleShiftService::TURN_NIGHT;
            if ($schedule !== null) {
                $candidate->setRelation('workSchedule', $schedule);
            }

            return $candidate;
        });

        $authorizedPrevShifts = $evaluatedPrevShifts->filter(
            fn ($s) => $this->isAuthorizedCrossMidnightShift($s, $employee)
        );

        // Se não houver plantão formal pré-gerado na véspera, avalia em memória a escala flexível vigente (somente leitura)
        if ($authorizedPrevShifts->isEmpty()) {
            $wsYesterday = $employee->getWorkScheduleForDate($prevDayStart);
            if ($wsYesterday && app(FlexibleShiftService::class)->isFlexibleSchedule($wsYesterday)
                && $this->hasNightEntryOnDay($employee, $prevDayStart, $dayStart)) {
                $nightStartStr = $wsYesterday->cycle_data['night_start_time'] ?? '19:00';
                $nightEndStr = $wsYesterday->cycle_data['night_end_time'] ?? '07:00';
                [$nSH, $nSM] = explode(':', $nightStartStr);
                [$nEH, $nEM] = explode(':', $nightEndStr);

                $startLocal = $prevDayStart->copy()->setTime((int) $nSH, (int) $nSM, 0);
                $endLocal = $dayStart->copy()->setTime((int) $nEH, (int) $nEM, 0);
                $breakMin = (int) ($wsYesterday->cycle_data['break_minutes'] ?? 60);

                $dynamicShift = new ShiftAssignment([
                    'employee_id' => $employee->id,
                    'work_schedule_id' => $wsYesterday->id,
                    'start_at_utc' => $startLocal->copy()->setTimezone('UTC'),
                    'end_at_utc' => $endLocal->copy()->setTimezone('UTC'),
                    'start_at_local' => $startLocal,
                    'end_at_local' => $endLocal,
                    'timezone' => $tz,
                    'break_minutes' => $breakMin,
                    'expected_work_minutes' => 720 - $breakMin,
                    'shift_type' => ShiftType::Shift12x36,
                    'origin' => ShiftOrigin::GeneratedCycle,
                    'status' => ShiftStatus::Scheduled,
                    'is_day_off' => false,
                    'is_night_shift' => true,
                    'crosses_midnight' => true,
                    'recognized_turn' => FlexibleShiftService::TURN_NIGHT,
                ]);
                $dynamicShift->setRelation('workSchedule', $wsYesterday);

                if ($this->isAuthorizedCrossMidnightShift($dynamicShift, $employee)) {
                    $authorizedPrevShifts = collect([$dynamicShift]);
                }
            }
        }

        if ($authorizedPrevShifts->count() > 1) {
            Log::warning('shift_midnight.ambiguous_overlapping_prev_shifts', [
                'employee_id' => $employee->id,
                'target_time' => $localTime->toDateTimeString(),
                'shifts_count' => $authorizedPrevShifts->count(),
            ]);

            return null; // Situação ambígua: não escolher silenciosamente
        }

        $prevShift = $authorizedPrevShifts->first();

        if ($prevShift) {
            // Se o instante for antes ou no encerramento previsto: cobre o plantão
            if ($localTime->lte($prevShift->end_at_local)) {
                return $prevShift;
            }

            // Tolerância operacional de até 3 horas além do término previsto para troca de plantão
            $shiftEndWithGrace = $prevShift->end_at_local->copy()->addHours(3);
            if ($localTime->lte($shiftEndWithGrace)) {
                // A tolerância é estritamente contexto operacional: exige que o plantão tenha
                // sido efetivamente iniciado e esteja com sequência em aberto (sem saída registrada).
                $lastPunchInShift = PunchEvent::where(function ($q) use ($employee) {
                    $q->where('employee_id', $employee->id)
                        ->orWhere('user_id', $employee->user_id);
                })
                    ->where('occurred_at_local', '>=', $prevShift->start_at_local)
                    ->where('occurred_at_local', '<=', $localTime)
                    ->orderBy('occurred_at_local', 'desc')
                    ->orderBy('id', 'desc')
                    ->first();

                $lastPunchDirection = $lastPunchInShift?->direction;

                if ($lastPunchInShift === null) {
                    $lastManualPunch = TreatmentEvent::where('employee_id', $employee->id)
                        ->where('type', TreatmentEventType::ManualPunchAdded)
                        ->where('status', TreatmentEventStatus::Approved)
                        ->where('effective_at', '>=', $prevShift->start_at_local)
                        ->where('effective_at', '<=', $localTime)
                        ->orderBy('effective_at', 'desc')
                        ->first();

                    if ($lastManualPunch !== null) {
                        $lastPunchDirection = $lastManualPunch->new_value_json['direction'] ?? 'in';
                    }
                }

                // Se não houve nenhuma batida ou se a última batida já foi saída, o plantão não tem sequência aberta
                if ($lastPunchDirection === 'in') {
                    // Verificar se há novo plantão ativo já iniciando hoje cobrindo este horário
                    $hasNewShiftStartingNow = ShiftAssignment::where('employee_id', $employee->id)
                        ->whereIn('status', [ShiftStatus::Scheduled, ShiftStatus::Confirmed, ShiftStatus::Completed])
                        ->where('is_day_off', false)
                        ->where('start_at_local', '>=', $dayStart)
                        ->where('start_at_local', '<=', $localTime)
                        ->where('end_at_local', '>', $localTime)
                        ->exists();

                    if (! $hasNewShiftStartingNow) {
                        return $prevShift;
                    }
                }
            }
        }

        // 2. Plantão que iniciou hoje
        $todayShifts = ShiftAssignment::where('employee_id', $employee->id)
            ->whereIn('status', [ShiftStatus::Scheduled, ShiftStatus::Confirmed, ShiftStatus::Completed])
            ->where('is_day_off', false)
            ->where('start_at_local', '>=', $dayStart)
            ->where('start_at_local', '<', $dayEnd)
            ->orderBy('start_at_local', 'asc')
            ->get();

        $authorizedTodayShifts = $todayShifts->filter(
            fn ($s) => $this->isAuthorizedCrossMidnightShift($s, $employee)
        );

        if ($authorizedTodayShifts->count() > 1) {
            Log::warning('shift_midnight.ambiguous_overlapping_today_shifts', [
                'employee_id' => $employee->id,
                'target_time' => $localTime->toDateTimeString(),
                'shifts_count' => $authorizedTodayShifts->count(),
            ]);

            return null; // Situação ambígua: não escolher silenciosamente
        }

        $todayShift = $authorizedTodayShifts->first();

        if ($todayShift && $localTime->gte($todayShift->start_at_local)) {
            return $todayShift;
        }

        return null;
    }

    /**
     * Determina todas as competências (ano, mês) afetadas por um tratamento PTRP,
     * considerando a data civil do evento e eventuais jornadas noturnas que cruzam
     * a fronteira de mês ou ano.
     *
     * @return list<array{year: int, month: int}>
     */
    public function affectedCompetencesForTreatment(TreatmentEvent $event, ?Employee $employee = null): array
    {
        $employee ??= $event->relationLoaded('employee')
            ? $event->employee
            : ($event->employee_id ?? $event->employment_id
                ? Employee::with('sector.establishment')->find($event->employee_id ?? $event->employment_id)
                : null);

        $est = $employee?->sector?->establishment ?? CurrentCompany::defaultEstablishment();
        $tz = $est?->resolvedTimezone() ?? config('app.timezone', 'America/Maceio');
        $effectiveLocal = Carbon::parse($event->effective_at->format('Y-m-d H:i:s'), $tz);

        $competences = [
            sprintf('%04d-%02d', $effectiveLocal->year, $effectiveLocal->month) => [
                'year' => $effectiveLocal->year,
                'month' => $effectiveLocal->month,
            ],
        ];

        $isBoundaryRelevantType = in_array($event->type, [
            TreatmentEventType::ManualPunchAdded,
            TreatmentEventType::PunchDisregarded,
        ], true);

        if ($employee !== null && $isBoundaryRelevantType) {
            if ($effectiveLocal->day === 1) {
                $prevDay = $effectiveLocal->copy()->subDay()->startOfDay();
                $dayStart = $effectiveLocal->copy()->startOfDay();

                if ($this->fallsWithinPreviousDayOvernightWindow($employee, $prevDay, $dayStart, $effectiveLocal)) {
                    $competences[sprintf('%04d-%02d', $prevDay->year, $prevDay->month)] = [
                        'year' => $prevDay->year,
                        'month' => $prevDay->month,
                    ];
                }
            }

            if ($effectiveLocal->isLastOfMonth()) {
                $dayStart = $effectiveLocal->copy()->startOfDay();
                $nextDayStart = $dayStart->copy()->addDay();

                if ($this->hasNextDayActivityInOvernightWindow($employee, $dayStart, $nextDayStart, $effectiveLocal)) {
                    $competences[sprintf('%04d-%02d', $nextDayStart->year, $nextDayStart->month)] = [
                        'year' => $nextDayStart->year,
                        'month' => $nextDayStart->month,
                    ];
                }
            }
        }

        ksort($competences);

        return array_values($competences);
    }

    /**
     * Verifica se há tratamento pendente no 1º dia da competência seguinte vinculado a
     * jornada noturna iniciada no último dia da competência informada.
     */
    public function hasPendingBoundaryTreatmentForPeriod(int $year, int $month): bool
    {
        $nextDayStart = Carbon::createFromDate($year, $month, 1)->endOfMonth()->addDay()->startOfDay();
        $nextDayEnd = $nextDayStart->copy()->addDay();

        $pendingBoundary = TreatmentEvent::with('employee.sector.establishment')
            ->where('status', TreatmentEventStatus::Pending)
            ->whereIn('type', [TreatmentEventType::ManualPunchAdded, TreatmentEventType::PunchDisregarded])
            ->where('effective_at', '>=', $nextDayStart)
            ->where('effective_at', '<', $nextDayEnd)
            ->get();

        foreach ($pendingBoundary as $event) {
            foreach ($this->affectedCompetencesForTreatment($event) as $competence) {
                if ($competence['year'] === $year && $competence['month'] === $month) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasNightEntryOnDay(Employee $employee, Carbon $dayStart, Carbon $nextDayStart): bool
    {
        $windowStart = $dayStart->copy()->setTime(17, 0, 0);

        $hasPunch = PunchEvent::where(function ($q) use ($employee) {
            $q->where('employee_id', $employee->id);
            if ($employee->user_id !== null) {
                $q->orWhere('user_id', $employee->user_id);
            }
        })
            ->where('occurred_at_local', '>=', $windowStart)
            ->where('occurred_at_local', '<', $nextDayStart)
            ->where('direction', 'in')
            ->exists();

        if ($hasPunch) {
            return true;
        }

        return TreatmentEvent::where(function ($q) use ($employee) {
            $q->where('employee_id', $employee->id)
                ->orWhere('employment_id', $employee->id);
        })
            ->where('type', TreatmentEventType::ManualPunchAdded)
            ->where('status', TreatmentEventStatus::Approved)
            ->where('effective_at', '>=', $windowStart)
            ->where('effective_at', '<', $nextDayStart)
            ->where(function ($q) {
                $q->where('new_value_json->direction', 'in')
                    ->orWhereNull('new_value_json->direction');
            })
            ->exists();
    }

    private function fallsWithinPreviousDayOvernightWindow(
        Employee $employee,
        Carbon $prevDayStart,
        Carbon $dayStart,
        Carbon $effectiveLocal,
    ): bool {
        $prevOvernightEnd = $this->resolveOvernightWindowEndForDay($employee, $prevDayStart, $dayStart);

        return $prevOvernightEnd !== null && $effectiveLocal->lte($prevOvernightEnd);
    }

    private function hasNextDayActivityInOvernightWindow(
        Employee $employee,
        Carbon $dayStart,
        Carbon $nextDayStart,
        Carbon $effectiveLocal,
    ): bool {
        $overnightEnd = $this->resolveOvernightWindowEndForDay($employee, $dayStart, $nextDayStart, $effectiveLocal);
        if ($overnightEnd === null) {
            return false;
        }

        $hasPunch = PunchEvent::where(function ($q) use ($employee) {
            $q->where('employee_id', $employee->id);
            if ($employee->user_id !== null) {
                $q->orWhere('user_id', $employee->user_id);
            }
        })
            ->where('occurred_at_local', '>=', $nextDayStart)
            ->where('occurred_at_local', '<=', $overnightEnd)
            ->exists();

        if ($hasPunch) {
            return true;
        }

        if ($employee->user_id !== null && TimeEntry::where('user_id', $employee->user_id)
            ->where('timestamp', '>=', $nextDayStart)
            ->where('timestamp', '<=', $overnightEnd)
            ->exists()) {
            return true;
        }

        return TreatmentEvent::where(function ($q) use ($employee) {
            $q->where('employee_id', $employee->id)
                ->orWhere('employment_id', $employee->id);
        })
            ->whereIn('status', [TreatmentEventStatus::Approved, TreatmentEventStatus::Pending])
            ->whereIn('type', [TreatmentEventType::ManualPunchAdded, TreatmentEventType::PunchDisregarded])
            ->where('effective_at', '>=', $nextDayStart)
            ->where('effective_at', '<=', $overnightEnd)
            ->exists();
    }

    private function resolveOvernightWindowEndForDay(
        Employee $employee,
        Carbon $dayStart,
        Carbon $nextDayStart,
        ?Carbon $candidateEveningEvent = null,
    ): ?Carbon {
        $maxEnd = null;

        $overnightShifts = ShiftAssignment::active()
            ->where('employee_id', $employee->id)
            ->where('is_day_off', false)
            ->where('start_at_local', '>=', $dayStart)
            ->where('start_at_local', '<', $nextDayStart)
            ->where('end_at_local', '>', $nextDayStart)
            ->get(['end_at_local']);

        foreach ($overnightShifts as $shift) {
            $endWithGrace = Carbon::parse($shift->end_at_local->format('Y-m-d H:i:s'), $dayStart->getTimezone())->addHours(3);
            if ($maxEnd === null || $endWithGrace->gt($maxEnd)) {
                $maxEnd = $endWithGrace;
            }
        }

        $schedule = $employee->getWorkScheduleForDate($dayStart);
        if ($schedule !== null && $schedule->isAuthorizedForRegime($employee->legal_regime)) {
            $daySchedule = $schedule->getScheduleForDay($dayStart->dayOfWeek);
            foreach ($daySchedule['periods'] ?? [] as $period) {
                if (! empty($period['start']) && ! empty($period['end']) && strcmp((string) $period['start'], (string) $period['end']) > 0) {
                    [$eH, $eM] = explode(':', (string) $period['end']);
                    $schedEndWithGrace = $nextDayStart->copy()->setTime((int) $eH, (int) $eM, 0)->addHours(3);
                    if ($maxEnd === null || $schedEndWithGrace->gt($maxEnd)) {
                        $maxEnd = $schedEndWithGrace;
                    }
                }
            }
        }

        // Heurística de entrada noturna sem plantão formal (mesma janela de 12:00 + 3h de CalculateDailyJourneyAction)
        $eveningStart = $dayStart->copy()->setTime(18, 0, 0);
        $hasEveningActivity = ($candidateEveningEvent !== null && $candidateEveningEvent->gte($eveningStart))
            || $this->hasEveningActivityOnDay($employee, $eveningStart, $nextDayStart);

        if ($hasEveningActivity) {
            $heuristicEnd = $nextDayStart->copy()->setTime(15, 0, 0);
            if ($maxEnd === null || $heuristicEnd->gt($maxEnd)) {
                $maxEnd = $heuristicEnd;
            }
        }

        return $maxEnd;
    }

    private function hasEveningActivityOnDay(Employee $employee, Carbon $eveningStart, Carbon $nextDayStart): bool
    {
        $hasPunch = PunchEvent::where(function ($q) use ($employee) {
            $q->where('employee_id', $employee->id);
            if ($employee->user_id !== null) {
                $q->orWhere('user_id', $employee->user_id);
            }
        })
            ->where('occurred_at_local', '>=', $eveningStart)
            ->where('occurred_at_local', '<', $nextDayStart)
            ->exists();

        if ($hasPunch) {
            return true;
        }

        if ($employee->user_id !== null && TimeEntry::where('user_id', $employee->user_id)
            ->where('timestamp', '>=', $eveningStart)
            ->where('timestamp', '<', $nextDayStart)
            ->exists()) {
            return true;
        }

        return TreatmentEvent::where(function ($q) use ($employee) {
            $q->where('employee_id', $employee->id)
                ->orWhere('employment_id', $employee->id);
        })
            ->where('status', TreatmentEventStatus::Approved)
            ->where('type', TreatmentEventType::ManualPunchAdded)
            ->where('effective_at', '>=', $eveningStart)
            ->where('effective_at', '<', $nextDayStart)
            ->exists();
    }
}
