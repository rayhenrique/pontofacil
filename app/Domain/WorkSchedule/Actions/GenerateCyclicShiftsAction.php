<?php

namespace App\Domain\WorkSchedule\Actions;

use App\Domain\Calendar\Services\WorkCalendarService;
use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Actions\ResolveEffectiveJourneySequenceAction;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\WorkSchedule\Services\FlexibleShiftService;
use App\Enums\LegalRegime;
use App\Enums\ShiftOrigin;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\WorkScheduleModality;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GenerateCyclicShiftsAction
{
    /**
     * Produz jornadas e plantões previstos a partir do modelo de escala,
     * suportando escalas fixas, 6x1, 12x36 (diurna/noturna), 24x72 e ciclos personalizados.
     *
     * @throws ValidationException
     */
    public function execute(
        Employee $employee,
        WorkSchedule $schedule,
        CarbonInterface|string $anchorDate,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
        ?string $timezone = null,
        ?User $assignedBy = null,
        bool $includeOffDays = false,
    ): Collection {
        if ($assignedBy !== null) {
            app(SectorScopeService::class)->authorizeEmployee($assignedBy, $employee);
        }

        $tz = $timezone ?? $schedule->timezone ?? 'America/Sao_Paulo';

        $anchor = $anchorDate instanceof CarbonInterface
            ? $anchorDate->copy()->setTimezone($tz)->startOfDay()
            : Carbon::parse($anchorDate, $tz)->startOfDay();

        $start = $startDate instanceof CarbonInterface
            ? $startDate->copy()->setTimezone($tz)->startOfDay()
            : Carbon::parse($startDate, $tz)->startOfDay();

        $end = $endDate instanceof CarbonInterface
            ? $endDate->copy()->setTimezone($tz)->endOfDay()
            : Carbon::parse($endDate, $tz)->endOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => ['A data final não pode ser anterior à data inicial.'],
            ]);
        }

        // 1. Verificação de competências fechadas no período
        $periodCursor = $start->copy()->startOfMonth();
        $periodLimit = $end->copy()->startOfMonth();

        while ($periodCursor->lte($periodLimit)) {
            $year = (int) $periodCursor->format('Y');
            $month = (int) $periodCursor->format('n');

            if (ClosedPeriod::isClosed($year, $month)) {
                $monthLabel = sprintf('%02d/%04d', $month, $year);
                throw ValidationException::withMessages([
                    'period' => ["Não é permitido gerar ou alterar plantões para a competência já fechada ({$monthLabel})."],
                ]);
            }

            $periodCursor->addMonth();
        }

        // 2. Jornadas fixas usam a atribuição vigente: não gerar plantões artificiais.
        $cyclicModalities = [
            WorkScheduleModality::TwelveByThirtySix,
            WorkScheduleModality::FlexibleTwelveByThirtySix,
            WorkScheduleModality::TwentyFourBySeventyTwo,
            WorkScheduleModality::SixByOne,
            WorkScheduleModality::CustomCycle,
            WorkScheduleModality::VariableShifts,
        ];

        if (! in_array($schedule->modality, $cyclicModalities, true)) {
            throw ValidationException::withMessages([
                'work_schedule_id' => ['Horários fixos (administrativo/corrido) usam a atribuição vigente e não precisam de plantões gerados. Gere ciclos apenas para escalas 12×36, 24×72, 6×1 ou personalizadas.'],
            ]);
        }

        $calendarService = app(WorkCalendarService::class);

        return DB::transaction(function () use (
            $employee,
            $schedule,
            $anchor,
            $start,
            $end,
            $tz,
            $assignedBy,
            $includeOffDays,
            $calendarService
        ) {
            Company::query()->orderBy('id')->sharedLock()->first();
            $originalSector = $employee->sector_id;
            $employee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $closedPeriod = ClosedPeriod::where('status', 'closed')
                ->whereRaw('year * 100 + month between ? and ?', [
                    (int) $start->format('Ym'),
                    (int) $end->format('Ym'),
                ])
                ->orderBy('year')
                ->orderBy('month')
                ->sharedLock()
                ->first(['year', 'month']);
            if ($closedPeriod !== null) {
                $monthLabel = sprintf('%02d/%04d', $closedPeriod->month, $closedPeriod->year);
                throw ValidationException::withMessages([
                    'period' => ["Não é permitido gerar ou alterar plantões para a competência já fechada ({$monthLabel})."],
                ]);
            }
            if ($assignedBy && $originalSector !== $employee->sector_id) {
                app(SectorScopeService::class)->authorizeEmployee($assignedBy, $employee);
            }
            $establishment = $employee->sector?->establishment ?? Establishment::first();
            $changes = $schedule->modality->requiresSpecialAuthorization()
                ? $this->authorizationChanges($employee, $start, $end)
                : [];
            $this->assertAuthorized($employee, $schedule, $start);

            $existingShifts = ShiftAssignment::where('employee_id', $employee->id)
                ->whereBetween('start_at_utc', [$start->copy()->utc(), $end->copy()->utc()])
                ->orderBy('id')->lockForUpdate()->get()
                ->groupBy(fn (ShiftAssignment $shift) => $shift->start_at_utc->toDateTimeString());

            $calendarEvents = in_array($schedule->modality, [WorkScheduleModality::TwentyFourBySeventyTwo, WorkScheduleModality::SixByOne], true)
                ? collect()
                : CalendarEvent::applicableTo($establishment)
                    ->whereBetween('event_date', [$start->toDateString(), $end->toDateTimeString()])->get()
                    ->groupBy(fn (CalendarEvent $event) => $event->event_date->toDateString());

            $punches = $treatments = collect();
            if ($schedule->modality === WorkScheduleModality::FlexibleTwelveByThirtySix || ! empty($schedule->cycle_data['is_flexible'])) {
                $punches = PunchEvent::where(function ($query) use ($employee) {
                    $query->where('employee_id', $employee->id);
                    if ($employee->user_id) {
                        $query->orWhere('user_id', $employee->user_id);
                    }
                })->whereBetween('occurred_at_local', [$start, $end])->orderBy('occurred_at_local')->get()
                    ->groupBy(fn (PunchEvent $punch) => substr((string) $punch->occurred_at_local, 0, 10));

                if ($punches->isNotEmpty()) {
                    $treatments = TreatmentEvent::where(fn ($q) => $q->where('employee_id', $employee->id)
                        ->orWhere('employment_id', $employee->id))
                        ->where('status', TreatmentEventStatus::Approved)
                        ->whereBetween('effective_at', [$start, $end])->get()
                        ->groupBy(fn (TreatmentEvent $event) => $event->effective_at->toDateString());
                }
            }

            $generatedShifts = collect();
            $currentDay = $start->copy();

            // Obter assignment vigente atual do funcionário para vincular chave estrangeira
            $activeAssignment = $employee->workScheduleAssignments()
                ->where('effective_from', '<=', $start->format('Y-m-d'))
                ->where(function ($q) use ($start) {
                    $q->whereNull('effective_until')
                        ->orWhere('effective_until', '>=', $start->format('Y-m-d'));
                })
                ->first();

            $needsCheck = false;
            while ($currentDay->lte($end)) {
                $needsCheck = $needsCheck || isset($changes[$currentDay->toDateString()]);
                $dayShifts = $this->resolveShiftsForDay(
                    employee: $employee,
                    schedule: $schedule,
                    anchor: $anchor,
                    targetDate: $currentDay,
                    tz: $tz,
                    includeOffDays: $includeOffDays,
                    calendarService: $calendarService,
                    establishment: $establishment,
                    calendarEvents: $calendarEvents->get($currentDay->toDateString(), collect()),
                    punchesOnDay: $punches->get($currentDay->toDateString(), collect()),
                    approvedTreatments: $treatments->get($currentDay->toDateString(), collect()),
                );

                foreach ($dayShifts as $shiftData) {
                    // IDEMPOTÊNCIA E PRESERVAÇÃO:
                    // Se já existir plantão manual ou troca para este mesmo dia/horário, NÃO sobrescreve!
                    $startUtc = $shiftData['start_at_local']->copy()->setTimezone('UTC');
                    $endUtc = $shiftData['end_at_local']->copy()->setTimezone('UTC');

                    $existing = $existingShifts->get($startUtc->toDateTimeString())?->first();
                    if ($existing && in_array($existing->origin, [ShiftOrigin::ManualAssignment, ShiftOrigin::Swap, ShiftOrigin::Extraordinary], true)) {
                        $generatedShifts->push($existing);

                        continue;
                    }

                    if ($needsCheck && ! $shiftData['is_day_off']) {
                        $this->assertAuthorized($employee, $schedule, $shiftData['start_at_local']);
                        $needsCheck = false;
                    }

                    $lastDay = $shiftData['end_at_local']->copy()->subSecond();
                    if ($lastDay->format('Y-m') > $end->format('Y-m') && ClosedPeriod::isClosed($lastDay->year, $lastDay->month)) {
                        throw ValidationException::withMessages(['period' => "O plantão termina em competência fechada ({$lastDay->format('m/Y')})."]);
                    }

                    if ($existing) {
                        // Se for gerado de ciclo prévio, atualiza dados sem duplicar
                        $existing->update([
                            'work_schedule_id' => $schedule->id,
                            'work_schedule_assignment_id' => $activeAssignment?->id,
                            'end_at_utc' => $endUtc,
                            'start_at_local' => $shiftData['start_at_local'],
                            'end_at_local' => $shiftData['end_at_local'],
                            'break_minutes' => $shiftData['break_minutes'],
                            'expected_work_minutes' => $shiftData['expected_work_minutes'],
                            'shift_type' => $shiftData['shift_type'],
                            'is_day_off' => $shiftData['is_day_off'],
                            'is_night_shift' => $shiftData['is_night_shift'],
                            'crosses_midnight' => $shiftData['crosses_midnight'],
                            'recognized_turn' => $shiftData['recognized_turn'] ?? $existing->recognized_turn,
                            'notes' => $shiftData['notes'] ?? null,
                        ]);

                        $generatedShifts->push($existing);

                        continue;
                    }

                    // Criação do novo plantão
                    $created = ShiftAssignment::create([
                        'shift_code' => (string) Str::uuid(),
                        'employee_id' => $employee->id,
                        'work_schedule_assignment_id' => $activeAssignment?->id,
                        'work_schedule_id' => $schedule->id,
                        'start_at_utc' => $startUtc,
                        'end_at_utc' => $endUtc,
                        'start_at_local' => $shiftData['start_at_local'],
                        'end_at_local' => $shiftData['end_at_local'],
                        'timezone' => $tz,
                        'break_minutes' => $shiftData['break_minutes'],
                        'expected_work_minutes' => $shiftData['expected_work_minutes'],
                        'shift_type' => $shiftData['shift_type'],
                        'origin' => ShiftOrigin::GeneratedCycle,
                        'status' => ShiftStatus::Scheduled,
                        'is_day_off' => $shiftData['is_day_off'],
                        'is_night_shift' => $shiftData['is_night_shift'],
                        'crosses_midnight' => $shiftData['crosses_midnight'],
                        'recognized_turn' => $shiftData['recognized_turn'] ?? null,
                        'reason' => 'Geração automatizada de escala cíclica',
                        'assigned_by' => $assignedBy?->id,
                        'notes' => $shiftData['notes'] ?? null,
                    ]);

                    $generatedShifts->push($created);
                }

                $currentDay->addDay();
            }

            return $generatedShifts;
        });
    }

    private function assertAuthorized(Employee $employee, WorkSchedule $schedule, CarbonInterface $date): void
    {
        if ($error = $schedule->modalityAuthorizationErrorFor($employee, $date)) {
            throw ValidationException::withMessages(['work_schedule_id' => "Em {$date->format('d/m/Y')}: {$error}"]);
        }

        // O firstOrCreate dos padrões pode devolver um registro já vencido ou revogado.
        if ($schedule->modality->requiresSpecialAuthorization()
            && in_array($employee->legal_regime, [LegalRegime::CLT, LegalRegime::FederalStatutory], true)) {
            $profile = $employee->getLaborRuleProfileForDate($date);
            if (! $profile || ! $employee->isProfileCompatible($profile, $date)) {
                throw ValidationException::withMessages(['work_schedule_id' => "Em {$date->format('d/m/Y')}, confira a aprovação, a vigência e o ente do perfil normativo."]);
            }
        }
    }

    /**
     * Revalidar no primeiro plantão após cada mudança, mesmo se a mudança cair na folga.
     * Inclui os perfis do regime usados na ausência de vínculo explícito.
     *
     * @return array<string, true>
     */
    private function authorizationChanges(Employee $employee, CarbonInterface $start, CarbonInterface $end): array
    {
        $duringCycle = fn ($query) => $query
            ->where('effective_from', '<=', $end->toDateTimeString())
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $start->toDateString()))
            ->sharedLock();

        $employee->load([
            'laborRuleProfile' => fn ($query) => $query->sharedLock(),
            'laborRuleProfileAssignments' => fn ($query) => $duringCycle($query)
                ->with(['laborRuleProfile' => fn ($profiles) => $profiles->sharedLock()]),
        ]);

        $profiles = $duringCycle(LaborRuleProfile::approved()->where('legal_regime', $employee->legal_regime))
            ->get(['effective_from', 'effective_until']);

        $changes = [];
        foreach ($profiles->concat($employee->laborRuleProfileAssignments) as $period) {
            $changes[$period->effective_from->toDateString()] = true;
            if ($period->effective_until) {
                $changes[$period->effective_until->copy()->addDay()->toDateString()] = true;
            }
        }
        unset($changes[$start->toDateString()]);

        return $changes;
    }

    /**
     * Resolve os parâmetros de plantão para um dia específico dentro do ciclo.
     */
    protected function resolveShiftsForDay(
        Employee $employee,
        WorkSchedule $schedule,
        Carbon $anchor,
        Carbon $targetDate,
        string $tz,
        bool $includeOffDays,
        WorkCalendarService $calendarService,
        ?Establishment $establishment,
        Collection $calendarEvents,
        Collection $punchesOnDay,
        Collection $approvedTreatments,
    ): array {
        $modality = $schedule->modality ?? WorkScheduleModality::FixedWeekly;
        $diffDays = (int) $anchor->diffInDays($targetDate, false);

        // 1. Modalidade 12x36 e Plantonista Flexível 12x36
        if ($modality === WorkScheduleModality::TwelveByThirtySix || $modality === WorkScheduleModality::FlexibleTwelveByThirtySix) {
            $cycleIndex = ($diffDays % 2 + 2) % 2;

            if ($cycleIndex === 0) {
                $isFlexible = ($modality === WorkScheduleModality::FlexibleTwelveByThirtySix) || ! empty($schedule->cycle_data['is_flexible']);

                $recognizedTurn = FlexibleShiftService::TURN_UNDEFINED;
                $isNight = false;
                $startTime = $schedule->cycle_data['day_start_time'] ?? $schedule->cycle_data['start_time'] ?? '07:00';
                $endTime = $schedule->cycle_data['day_end_time'] ?? $schedule->cycle_data['end_time'] ?? '19:00';

                if ($isFlexible) {
                    if ($punchesOnDay->isNotEmpty()) {
                        $flexService = app(FlexibleShiftService::class);
                        $resolvedSequence = app(ResolveEffectiveJourneySequenceAction::class)->execute(
                            employee: $employee,
                            date: $targetDate,
                            rawPunches: $punchesOnDay,
                            approvedTreatments: $approvedTreatments,
                            establishment: $establishment
                        );
                        $recognizedTurn = $flexService->classifyTurn($resolvedSequence, $schedule, $tz);
                        if ($recognizedTurn === FlexibleShiftService::TURN_NIGHT) {
                            $isNight = true;
                            $startTime = $schedule->cycle_data['night_start_time'] ?? '19:00';
                            $endTime = $schedule->cycle_data['night_end_time'] ?? '07:00';
                        }
                    }
                } else {
                    $isNight = ! empty($schedule->cycle_data['is_night_shift']) ||
                        ($schedule->cycle_data['start_time'] ?? '') === '19:00';
                    $startTime = $schedule->cycle_data['start_time'] ?? ($isNight ? '19:00' : '07:00');
                    $endTime = $schedule->cycle_data['end_time'] ?? ($isNight ? '07:00' : '19:00');
                }

                $breakMinutes = (int) ($schedule->cycle_data['break_minutes'] ?? 60);

                [$startH, $startM] = explode(':', $startTime);
                [$endH, $endM] = explode(':', $endTime);

                $startLocal = $targetDate->copy()->setTime((int) $startH, (int) $startM, 0);

                // Se o término for menor ou igual ao início, cruza meia-noite para o dia seguinte!
                if ($isNight || (int) $endH < (int) $startH || ((int) $endH === (int) $startH && (int) $endM <= (int) $startM)) {
                    $endLocal = $targetDate->copy()->addDay()->setTime((int) $endH, (int) $endM, 0);
                    $crossesMidnight = true;
                } else {
                    $endLocal = $targetDate->copy()->setTime((int) $endH, (int) $endM, 0);
                    $crossesMidnight = false;
                }

                $calendarDay = $calendarService->resolveDay($targetDate, $establishment, 720, prefetchedEvents: $calendarEvents);
                $calendarNotes = [];
                foreach ($calendarDay->appliedEvents as $ev) {
                    $calendarNotes[] = "Calendário: {$ev->name} ({$ev->type->label()})";
                }

                $notesPrefix = $isFlexible
                    ? ($recognizedTurn === FlexibleShiftService::TURN_UNDEFINED ? 'Plantão Flexível 12×36 (Turno a definir pelas marcações)' : 'Plantão Flexível 12×36 (Turno '.($isNight ? 'Noturno' : 'Diurno').' reconhecido)')
                    : '';
                if ($notesPrefix && ! empty($calendarNotes)) {
                    $calendarNotes = array_merge([$notesPrefix], $calendarNotes);
                } elseif ($notesPrefix) {
                    $calendarNotes[] = $notesPrefix;
                }

                return [[
                    'start_at_local' => $startLocal,
                    'end_at_local' => $endLocal,
                    'break_minutes' => $breakMinutes,
                    'expected_work_minutes' => 720 - $breakMinutes,
                    'shift_type' => ShiftType::Shift12x36,
                    'is_day_off' => false,
                    'is_night_shift' => $isNight,
                    'crosses_midnight' => $crossesMidnight,
                    'recognized_turn' => $isFlexible ? $recognizedTurn : ($isNight ? 'night' : 'day'),
                    'notes' => implode('. ', $calendarNotes),
                ]];
            }

            if ($includeOffDays) {
                return [[
                    'start_at_local' => $targetDate->copy()->setTime(0, 0, 0),
                    'end_at_local' => $targetDate->copy()->setTime(23, 59, 59),
                    'break_minutes' => 0,
                    'expected_work_minutes' => 0,
                    'shift_type' => ShiftType::OffDay,
                    'is_day_off' => true,
                    'is_night_shift' => false,
                    'crosses_midnight' => false,
                    'recognized_turn' => null,
                    'notes' => 'Folga da escala 12×36 (36h de descanso)',
                ]];
            }

            return [];
        }

        // 2. Modalidade 24x72
        if ($modality === WorkScheduleModality::TwentyFourBySeventyTwo) {
            $cycleIndex = ($diffDays % 4 + 4) % 4;

            if ($cycleIndex === 0) {
                // Dia de plantão 24h: 07:00 de hoje às 07:00 de amanhã
                $startTime = $schedule->cycle_data['start_time'] ?? '07:00';
                $endTime = $schedule->cycle_data['end_time'] ?? '07:00';
                $breakMinutes = (int) ($schedule->cycle_data['break_minutes'] ?? 120);

                [$startH, $startM] = explode(':', $startTime);
                [$endH, $endM] = explode(':', $endTime);

                $startLocal = $targetDate->copy()->setTime((int) $startH, (int) $startM, 0);
                $endLocal = $targetDate->copy()->addDay()->setTime((int) $endH, (int) $endM, 0);

                return [[
                    'start_at_local' => $startLocal,
                    'end_at_local' => $endLocal,
                    'break_minutes' => $breakMinutes,
                    'expected_work_minutes' => 1440 - $breakMinutes,
                    'shift_type' => ShiftType::Shift24x72,
                    'is_day_off' => false,
                    'is_night_shift' => true, // 24h sempre cruza período noturno 22h-05h
                    'crosses_midnight' => true,
                    'notes' => 'Plantão 24h seguido de 72h de descanso',
                ]];
            }

            if ($includeOffDays) {
                return [[
                    'start_at_local' => $targetDate->copy()->setTime(0, 0, 0),
                    'end_at_local' => $targetDate->copy()->setTime(23, 59, 59),
                    'break_minutes' => 0,
                    'expected_work_minutes' => 0,
                    'shift_type' => ShiftType::OffDay,
                    'is_day_off' => true,
                    'is_night_shift' => false,
                    'crosses_midnight' => false,
                    'notes' => "Folga da escala 24×72 (Dia {$cycleIndex} de 3)",
                ]];
            }

            return [];
        }

        // 3. Modalidade 6x1
        if ($modality === WorkScheduleModality::SixByOne) {
            $cycleIndex = ($diffDays % 7 + 7) % 7;
            $offDayIndex = (int) ($schedule->cycle_data['off_day_index'] ?? 6); // 6º índice como folga

            if ($cycleIndex !== $offDayIndex) {
                $startTime = $schedule->cycle_data['start_time'] ?? '08:00';
                $endTime = $schedule->cycle_data['end_time'] ?? '16:00';
                $breakMinutes = (int) ($schedule->cycle_data['break_minutes'] ?? 60);

                [$startH, $startM] = explode(':', $startTime);
                [$endH, $endM] = explode(':', $endTime);

                $startLocal = $targetDate->copy()->setTime((int) $startH, (int) $startM, 0);
                $endLocal = $targetDate->copy()->setTime((int) $endH, (int) $endM, 0);

                return [[
                    'start_at_local' => $startLocal,
                    'end_at_local' => $endLocal,
                    'break_minutes' => $breakMinutes,
                    'expected_work_minutes' => 480 - $breakMinutes,
                    'shift_type' => ShiftType::Regular,
                    'is_day_off' => false,
                    'is_night_shift' => false,
                    'crosses_midnight' => false,
                    'notes' => 'Escala 6×1 - Dia de trabalho',
                ]];
            }

            if ($includeOffDays) {
                return [[
                    'start_at_local' => $targetDate->copy()->setTime(0, 0, 0),
                    'end_at_local' => $targetDate->copy()->setTime(23, 59, 59),
                    'break_minutes' => 0,
                    'expected_work_minutes' => 0,
                    'shift_type' => ShiftType::OffDay,
                    'is_day_off' => true,
                    'is_night_shift' => false,
                    'crosses_midnight' => false,
                    'notes' => 'Folga semanal da escala 6×1',
                ]];
            }

            return [];
        }

        // 4. Modalidade Padrão Semanal Fixa (5x2 ou configurada em schedule_data)
        $dayConfig = $schedule->getScheduleForDay($targetDate->dayOfWeek);
        if (! empty($dayConfig['is_work_day'])) {
            $periods = $dayConfig['periods'] ?? [];
            $startTime = ! empty($periods) ? ($periods[0]['start'] ?? '08:00') : '08:00';
            $endTime = ! empty($periods) ? ($periods[count($periods) - 1]['end'] ?? '18:00') : '18:00';
            $breakMinutes = (int) ($dayConfig['break_minutes'] ?? 120);
            $expectedMinutes = (int) ($dayConfig['expected_minutes'] ?? 480);

            [$startH, $startM] = explode(':', $startTime);
            [$endH, $endM] = explode(':', $endTime);

            $startLocal = $targetDate->copy()->setTime((int) $startH, (int) $startM, 0);
            $endLocal = $targetDate->copy()->setTime((int) $endH, (int) $endM, 0);

            // Verificar se há feriado/recesso no calendário laboral
            $calendarDay = $calendarService->resolveDay($targetDate, $establishment, $expectedMinutes, prefetchedEvents: $calendarEvents);
            $calendarNotes = [];
            foreach ($calendarDay->appliedEvents as $ev) {
                $calendarNotes[] = "{$ev->name} ({$ev->type->label()})";
            }

            return [[
                'start_at_local' => $startLocal,
                'end_at_local' => $endLocal,
                'break_minutes' => $breakMinutes,
                'expected_work_minutes' => $calendarDay->expectedMinutes,
                'shift_type' => ShiftType::Regular,
                'is_day_off' => false,
                'is_night_shift' => false,
                'crosses_midnight' => false,
                'notes' => ! empty($calendarNotes) ? implode('. ', $calendarNotes) : null,
            ]];
        }

        if ($includeOffDays) {
            return [[
                'start_at_local' => $targetDate->copy()->setTime(0, 0, 0),
                'end_at_local' => $targetDate->copy()->setTime(23, 59, 59),
                'break_minutes' => 0,
                'expected_work_minutes' => 0,
                'shift_type' => ShiftType::OffDay,
                'is_day_off' => true,
                'is_night_shift' => false,
                'crosses_midnight' => false,
                'notes' => 'Descanso Semanal Remunerado (DSR)',
            ]];
        }

        return [];
    }
}
