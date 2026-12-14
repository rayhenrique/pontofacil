<?php

namespace Tests\Feature;

use App\Domain\Attendance\Services\MonthlyAttendanceReportService;
use App\Domain\Calendar\Services\WorkCalendarService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyBatchContext;
use App\Domain\PTRP\Services\TimesheetJourneyService;
use App\Domain\WorkSchedule\Actions\GenerateCyclicShiftsAction;
use App\Domain\WorkSchedule\Services\FlexibleShiftService;
use App\Enums\CalendarEventScope;
use App\Enums\CalendarEventType;
use App\Enums\LegalRegime;
use App\Enums\ShiftOrigin;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkBehavior;
use App\Enums\WorkScheduleModality;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Rc022ScheduleCalendarBatchParityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Establishment $establishment;

    protected Sector $sector;

    protected User $admin;

    protected int $nsr = 2000;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura Municipal RC022',
            'trade_name' => 'PM RC022',
            'cnpj' => '12345678000195',
            'rep_p_software_name' => 'PontoFacil',
            'rep_p_software_version' => '2.7.0',
        ]);

        $this->establishment = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Hospital Municipal',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '12345678000195',
            'state' => 'AL',
            'city' => 'Maceió',
            'timezone' => 'America/Sao_Paulo',
        ]);

        $this->sector = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Urgência',
        ]);

        $this->admin = User::create([
            'name' => 'Admin RC022',
            'email' => 'admin-rc022@test.local',
            'password' => 'secret',
            'role' => UserRole::Admin,
        ]);
    }

    private function createEmployee(
        string $name,
        LegalRegime $regime = LegalRegime::CLT,
        ?WorkSchedule $defaultSchedule = null,
        ?LaborRuleProfile $profile = null,
    ): Employee {
        $seq = $this->nsr++;
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.$seq.'@test.local',
            'password' => 'secret',
            'role' => UserRole::Employee,
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'sector_id' => $this->sector->id,
            'work_schedule_id' => $defaultSchedule?->id,
            'labor_rule_profile_id' => $profile?->id,
            'registration_number' => 'RC022-'.$seq,
            'cpf' => sprintf('%011d', 50000000000 + $seq),
            'job_title' => 'Servidor',
            'legal_regime' => $regime,
        ]);
    }

    private function addPunch(Employee $employee, string $localDateTime, string $direction): PunchEvent
    {
        $local = Carbon::parse($localDateTime, 'America/Sao_Paulo');

        return PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $this->establishment->id,
            'employee_id' => $employee->id,
            'user_id' => $employee->user_id,
            'nsr' => $this->nsr++,
            'direction' => $direction,
            'occurred_at_utc' => $local->copy()->utc(),
            'occurred_at_local' => $local,
            'timezone' => 'America/Sao_Paulo',
            'fiscal_hash' => hash('sha256', Str::random()),
            'audit_chain_hash' => hash('sha256', Str::random()),
            'payload_hash' => hash('sha256', Str::random()),
            'hash_type_7' => hash('sha256', Str::random()),
            'integrity_hash' => hash('sha256', Str::random()),
        ]);
    }

    private function createOvernightRegularSchedule(string $name = 'Noturno 22x06', int $tolerance = 5, int $dailyTolerance = 10): WorkSchedule
    {
        $days = [];
        for ($d = 0; $d <= 6; $d++) {
            $days[$d] = [
                'day_name' => 'Dia '.$d,
                'is_work_day' => true,
                'is_day_off' => false,
                'periods' => [
                    ['start' => '22:00', 'end' => '06:00'],
                ],
                'break_minutes' => 0,
                'expected_minutes' => 480,
            ];
        }

        return WorkSchedule::create([
            'name' => $name,
            'code' => 'NOT-'.Str::upper(Str::random(4)),
            'modality' => WorkScheduleModality::FixedWeekly,
            'expected_daily_minutes' => 480,
            'expected_weekly_minutes' => 2400,
            'tolerance_minutes' => $tolerance,
            'daily_tolerance_minutes' => $dailyTolerance,
            'schedule_data' => $days,
            'active' => true,
        ]);
    }

    private function createApprovedStatutoryProfile(array $allowedModalities = ['fixed_weekly', '12x36', '24x72']): LaborRuleProfile
    {
        return LaborRuleProfile::create([
            'code' => 'mun_rc022_'.Str::lower(Str::random(5)),
            'name' => 'Estatutário Municipal RC022',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal nº 100/2026',
            'approval_status' => 'approved',
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'configuration' => [
                'night_start' => '22:00',
                'night_end' => '05:00',
                'night_hour_minutes' => 52.5,
                'extends_night_after_end' => true,
                'allowed_modalities' => $allowedModalities,
            ],
        ]);
    }

    private function assertZeroDbWrites(callable $callback): mixed
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        try {
            $result = $callback();
        } finally {
            DB::flushQueryLog();
        }

        $this->assertSame([], $writes, 'Consultas em lote/leitura não devem gravar no banco: '.implode(' | ', $writes));

        return $result;
    }

    public function test_batch_resolves_shift_specific_schedule_different_from_employee_default_and_matches_direct(): void
    {
        $defaultAdmin = WorkSchedule::create([
            'name' => 'Admin 40h Tol 5/10',
            'code' => 'ADM-40',
            'modality' => WorkScheduleModality::FixedWeekly,
            'expected_daily_minutes' => 480,
            'expected_weekly_minutes' => 2400,
            'tolerance_minutes' => 5,
            'daily_tolerance_minutes' => 10,
            'schedule_data' => WorkSchedule::createDefault40h()->schedule_data,
            'active' => true,
        ]);

        // Escala específica do plantão com tolerância diferenciada (20 min) e modalidade 12x36
        $shiftSchedule = WorkSchedule::create([
            'name' => 'Plantão 12x36 Específico',
            'code' => 'P12X36-ESP',
            'modality' => WorkScheduleModality::TwelveByThirtySix,
            'expected_daily_minutes' => 660,
            'expected_weekly_minutes' => 2160,
            'tolerance_minutes' => 20,
            'daily_tolerance_minutes' => 20,
            'cycle_data' => [
                'work_hours' => 12,
                'rest_hours' => 36,
                'start_time' => '07:00',
                'end_time' => '19:00',
                'break_minutes' => 60,
            ],
            'active' => true,
        ]);

        $employee = $this->createEmployee('Servidor Escala Plantao', LegalRegime::CLT, $defaultAdmin);

        // Feriado no dia do plantão: na escala padrão (Fixed) zeraria expected; na 12x36 do plantão mantém 660 min (CLT 59-A)
        CalendarEvent::create([
            'name' => 'Feriado Municipal',
            'event_date' => '2026-10-12',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        // 1. Dia útil (13/10): trabalha 11h15 (675 min) — 15 min acima dos 660 min.
        //    Na escala padrão (tolerância 10 min) geraria 15 min de extra; na escala específica do plantão (20 min) é tolerado!
        $shiftStart = Carbon::parse('2026-10-13 07:00:00', 'America/Sao_Paulo');
        $shiftEnd = Carbon::parse('2026-10-13 19:00:00', 'America/Sao_Paulo');
        ShiftAssignment::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $shiftSchedule->id,
            'start_at_local' => $shiftStart,
            'end_at_local' => $shiftEnd,
            'start_at_utc' => $shiftStart->copy()->utc(),
            'end_at_utc' => $shiftEnd->copy()->utc(),
            'timezone' => 'America/Sao_Paulo',
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
            'shift_type' => ShiftType::Regular,
            'origin' => ShiftOrigin::ManualAssignment,
            'status' => ShiftStatus::Confirmed,
            'is_day_off' => false,
            'is_night_shift' => false,
            'crosses_midnight' => false,
            'recognized_turn' => FlexibleShiftService::TURN_DAY,
        ]);

        // 2. Feriado (12/10): shift_type Regular vinculado à escala 12x36 do plantão mantém 660 min previstos (CLT 59-A),
        //    enquanto a escala padrão (FixedWeekly) zeraria expectedMinutes se usada indevidamente pelo lote!
        $holidayStart = Carbon::parse('2026-10-12 07:00:00', 'America/Sao_Paulo');
        $holidayEnd = Carbon::parse('2026-10-12 19:00:00', 'America/Sao_Paulo');
        ShiftAssignment::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $shiftSchedule->id,
            'start_at_local' => $holidayStart,
            'end_at_local' => $holidayEnd,
            'start_at_utc' => $holidayStart->copy()->utc(),
            'end_at_utc' => $holidayEnd->copy()->utc(),
            'timezone' => 'America/Sao_Paulo',
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
            'shift_type' => ShiftType::Regular,
            'origin' => ShiftOrigin::ManualAssignment,
            'status' => ShiftStatus::Confirmed,
            'is_day_off' => false,
            'is_night_shift' => false,
            'crosses_midnight' => false,
            'recognized_turn' => FlexibleShiftService::TURN_DAY,
        ]);

        $this->addPunch($employee, '2026-10-13 07:00:00', 'in');
        $this->addPunch($employee, '2026-10-13 12:00:00', 'out');
        $this->addPunch($employee, '2026-10-13 13:00:00', 'in');
        $this->addPunch($employee, '2026-10-13 19:15:00', 'out');

        $date = Carbon::parse('2026-10-13', 'America/Sao_Paulo');
        $holidayDate = Carbon::parse('2026-10-12', 'America/Sao_Paulo');
        $direct = app(CalculateDailyJourneyAction::class)->execute($employee, $date);
        $directHoliday = app(CalculateDailyJourneyAction::class)->execute($employee, $holidayDate);

        $batch = new MonthlyBatchContext(collect([$employee]), 2026, 10);
        $fromBatch = $batch->journeyFor($employee, $date);
        $batchHoliday = $batch->journeyFor($employee, $holidayDate);

        $this->assertSame($shiftSchedule->id, $direct->workScheduleId);
        $this->assertSame($direct->workScheduleId, $fromBatch->workScheduleId);
        $this->assertSame($direct->scheduledMinutes, $fromBatch->scheduledMinutes);
        $this->assertSame(0, $direct->overtimeMinutes);
        $this->assertSame($direct->overtimeMinutes, $fromBatch->overtimeMinutes);
        $this->assertSame($direct->toleratedMinutes, $fromBatch->toleratedMinutes);
        $this->assertSame(15, $fromBatch->toleratedMinutes);
        $this->assertSame($direct->ordinaryMinutes, $fromBatch->ordinaryMinutes);
        $this->assertSame(660, $directHoliday->scheduledMinutes);
        $this->assertSame($directHoliday->scheduledMinutes, $batchHoliday->scheduledMinutes);

        // Alterar a tolerância na escala específica do plantão deve alterar o fingerprint da competência
        $fpBefore = $batch->fingerprintFor($employee);
        $shiftSchedule->update(['daily_tolerance_minutes' => 5]);
        $batchAfter = new MonthlyBatchContext(collect([$employee]), 2026, 10);
        $fpAfter = $batchAfter->fingerprintFor($employee);

        $this->assertNotSame($fpBefore, $fpAfter);
    }

    public function test_batch_preserves_recognized_turn_tracks_fingerprint_and_performs_zero_writes_for_flexible_night_shift(): void
    {
        $flexSchedule = WorkSchedule::create([
            'name' => 'Plantonista Flexível 12x36',
            'code' => 'FLEX-12X36',
            'modality' => WorkScheduleModality::FlexibleTwelveByThirtySix,
            'expected_daily_minutes' => 660,
            'expected_weekly_minutes' => 2160,
            'tolerance_minutes' => 5,
            'daily_tolerance_minutes' => 10,
            'cycle_data' => [
                'work_hours' => 12,
                'rest_hours' => 36,
                'is_flexible' => true,
                'day_start_time' => '07:00',
                'day_end_time' => '19:00',
                'night_start_time' => '19:00',
                'night_end_time' => '07:00',
                'break_minutes' => 60,
            ],
            'active' => true,
        ]);

        $employee = $this->createEmployee('Médico Plantonista', LegalRegime::CLT, $flexSchedule);

        app(GenerateCyclicShiftsAction::class)->execute(
            employee: $employee,
            schedule: $flexSchedule,
            anchorDate: '2026-10-10',
            startDate: '2026-10-10',
            endDate: '2026-10-12',
            assignedBy: $this->admin,
        );

        $shift = ShiftAssignment::where('employee_id', $employee->id)
            ->whereDate('start_at_local', '2026-10-10')
            ->firstOrFail();
        $this->assertSame(FlexibleShiftService::TURN_UNDEFINED, $shift->recognized_turn);

        // Marcações de plantão noturno: entra 19:00 em 10/10, sai 07:00 em 11/10 (1h intervalo 00:00–01:00)
        $this->addPunch($employee, '2026-10-10 19:00:00', 'in');
        $this->addPunch($employee, '2026-10-11 00:00:00', 'out');
        $this->addPunch($employee, '2026-10-11 01:00:00', 'in');
        $this->addPunch($employee, '2026-10-11 07:00:00', 'out');

        // 1. Leitura em lote, conferência, espelho (ordem decrescente) e relatório NÃO podem gravar no banco!
        $batch = new MonthlyBatchContext(collect([$employee]), 2026, 10);
        $prefetch10 = $batch->prefetchFor($employee, Carbon::parse('2026-10-10', 'America/Sao_Paulo'));
        $this->assertSame(FlexibleShiftService::TURN_UNDEFINED, $prefetch10->shift?->recognized_turn);

        [$batchDay10, $batchDay11, $reviewData, $timesheetData, $reportData] = $this->assertZeroDbWrites(function () use ($batch, $employee) {
            $d10 = $batch->journeyFor($employee, Carbon::parse('2026-10-10', 'America/Sao_Paulo'));
            $d11 = $batch->journeyFor($employee, Carbon::parse('2026-10-11', 'America/Sao_Paulo'));
            $review = app(MonthlyAttendanceReviewService::class)->resolveEmployeeReviewData($employee, 2026, 10, $batch);
            $timesheet = app(TimesheetJourneyService::class)->resolveMonthData($employee->user, 2026, 10);
            $report = app(MonthlyAttendanceReportService::class)->getReportData(2026, 10, $this->admin);

            return [$d10, $d11, $review, $timesheet, $report];
        });

        // Banco deve permanecer intacto após leituras
        $shift->refresh();
        $this->assertSame(FlexibleShiftService::TURN_UNDEFINED, $shift->recognized_turn);
        $this->assertFalse($shift->crosses_midnight);

        // Resultado em modo somente leitura deve classificar noturno, absorver saída 07:00 do dia 11 e zerar falta/duplicidade no dia 11
        $this->assertSame(FlexibleShiftService::TURN_NIGHT, $batchDay10->identifiedShiftTurn);
        $this->assertSame(660, $batchDay10->scheduledMinutes);
        $this->assertSame(660, $batchDay10->workedMinutes);
        $this->assertSame(0, $batchDay10->absenceMinutes);
        $this->assertGreaterThan(0, $batchDay10->physicalNightMinutes);
        $this->assertSame(0, $batchDay11->workedMinutes);
        $this->assertSame(0, $batchDay11->absenceMinutes);

        // Espelho (ordem decrescente) e revisão/relatório devem concordar com o lote
        $this->assertSame($batchDay10->workedMinutes, $reviewData['worked_minutes']);
        $this->assertSame($batchDay10->workedMinutes, $reportData['rows'][0]['worked_minutes']);
        $this->assertSame(660, $timesheetData['totalWorkedMinutes']);
        $this->assertSame(660, $timesheetData['daysCalculated']['2026-10-10']['minutes']);
        $this->assertSame(0, $timesheetData['daysCalculated']['2026-10-11']['minutes']);

        // 2. Paridade com apuração individual direta (que pode sincronizar) e sensibilidade do fingerprint a recognized_turn
        $fpBefore = $batch->fingerprintFor($employee);
        $directDay10 = app(CalculateDailyJourneyAction::class)->execute($employee, Carbon::parse('2026-10-10', 'America/Sao_Paulo'));
        $directDay11 = app(CalculateDailyJourneyAction::class)->execute($employee, Carbon::parse('2026-10-11', 'America/Sao_Paulo'));

        $this->assertSame($directDay10->workedMinutes, $batchDay10->workedMinutes);
        $this->assertSame($directDay10->scheduledMinutes, $batchDay10->scheduledMinutes);
        $this->assertSame($directDay10->physicalNightMinutes, $batchDay10->physicalNightMinutes);
        $this->assertSame($directDay10->identifiedShiftTurn, $batchDay10->identifiedShiftTurn);
        $this->assertSame($directDay11->workedMinutes, $batchDay11->workedMinutes);

        // Após persistir recognized_turn = 'night', preloadShifts deve preservar e fingerprint deve mudar
        $shift->refresh();
        $this->assertSame(FlexibleShiftService::TURN_NIGHT, $shift->recognized_turn);
        $batchAfter = new MonthlyBatchContext(collect([$employee]), 2026, 10);
        $this->assertSame(FlexibleShiftService::TURN_NIGHT, $batchAfter->prefetchFor($employee, Carbon::parse('2026-10-10', 'America/Sao_Paulo'))->shift?->recognized_turn);
        $this->assertNotSame($fpBefore, $batchAfter->fingerprintFor($employee));
    }

    public function test_partial_calendar_events_on_overnight_schedule_before_crossing_and_after_midnight(): void
    {
        $calendar = app(WorkCalendarService::class);
        $periods = [['start' => '22:00', 'end' => '06:00']];

        // 1. Suspensão parcial ANTES do início da jornada noturna (14:00–18:00): sem sobreposição → NÃO pode zerar jornada!
        CalendarEvent::create([
            'name' => 'Suspensão vespertina',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '14:00',
            'ends_at' => '18:00',
        ]);

        $dayNoOverlap = $calendar->resolveDay('2026-10-05', $this->establishment, 480, $periods);
        $this->assertTrue($dayNoOverlap->expectedWork);
        $this->assertSame(480, $dayNoOverlap->expectedMinutes);

        // 2. Suspensão parcial ANTES da meia-noite sobrepondo início (22:00–23:30 = 90 min)
        CalendarEvent::create([
            'name' => 'Suspensão parcial pré-meia-noite',
            'event_date' => '2026-10-06',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '22:00',
            'ends_at' => '23:30',
        ]);

        $dayBeforeMidnight = $calendar->resolveDay('2026-10-06', $this->establishment, 480, $periods);
        $this->assertTrue($dayBeforeMidnight->expectedWork);
        $this->assertSame(390, $dayBeforeMidnight->expectedMinutes);

        // 3. Suspensão parcial CRUZANDO a meia-noite (23:00–02:00 = 180 min)
        CalendarEvent::create([
            'name' => 'Suspensão parcial cruzando meia-noite',
            'event_date' => '2026-10-07',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '23:00',
            'ends_at' => '02:00',
        ]);

        $dayCrossing = $calendar->resolveDay('2026-10-07', $this->establishment, 480, $periods);
        $this->assertTrue($dayCrossing->expectedWork);
        $this->assertSame(300, $dayCrossing->expectedMinutes);

        // 4. Suspensão parcial DEPOIS da meia-noite (00:00–02:00 na madrugada de 09/10):
        //    - Afeta o plantão iniciado em 08/10 22:00 → 09/10 06:00 (desconta 120 min → 360 min)
        //    - NÃO desconta do plantão iniciado em 09/10 22:00 → 10/10 06:00 (00:00–02:00 de 09/10 já passou!)
        CalendarEvent::create([
            'name' => 'Suspensão madrugada 00h-02h',
            'event_date' => '2026-10-09',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '00:00',
            'ends_at' => '02:00',
        ]);

        $day08 = $calendar->resolveDay('2026-10-08', $this->establishment, 480, $periods);
        $day09 = $calendar->resolveDay('2026-10-09', $this->establishment, 480, $periods);
        $this->assertTrue($day08->expectedWork);
        $this->assertSame(360, $day08->expectedMinutes);
        $this->assertTrue($day09->expectedWork);
        $this->assertSame(480, $day09->expectedMinutes);

        // 5. Expediente reduzido cruzando meia-noite (22:00–02:00 = 240 min ativos)
        CalendarEvent::create([
            'name' => 'Expediente noturno reduzido',
            'event_date' => '2026-10-10',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::ReducedWorkday,
            'all_day' => false,
            'starts_at' => '22:00',
            'ends_at' => '02:00',
        ]);

        $dayReduced = $calendar->resolveDay('2026-10-10', $this->establishment, 480, $periods);
        $this->assertTrue($dayReduced->expectedWork);
        $this->assertSame(240, $dayReduced->expectedMinutes);
    }

    public function test_partial_suspension_does_not_create_artificial_credits_or_hide_worked_hours_and_handles_month_year_rollover(): void
    {
        $overnightSchedule = $this->createOvernightRegularSchedule();
        $employee = $this->createEmployee('Vigia Noturno', LegalRegime::CLT, $overnightSchedule);

        // Suspensão vespertina sem sobreposição em 31/10 (virada de mês) + suspensão na madrugada de 01/11 (00:00–02:00)
        CalendarEvent::create([
            'name' => 'Ponto facultativo tarde 31/10',
            'event_date' => '2026-10-31',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '13:00',
            'ends_at' => '17:00',
        ]);
        CalendarEvent::create([
            'name' => 'Suspensão madrugada 01/11',
            'event_date' => '2026-11-01',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '00:00',
            'ends_at' => '02:00',
        ]);

        // Trabalhou a jornada integral 31/10 22:00 → 01/11 06:00 (480 min)
        $this->addPunch($employee, '2026-10-31 22:00:00', 'in');
        $this->addPunch($employee, '2026-11-01 06:00:00', 'out');

        $oct31 = Carbon::parse('2026-10-31', 'America/Sao_Paulo');
        $directOct31 = app(CalculateDailyJourneyAction::class)->execute($employee, $oct31);
        $batchOct = new MonthlyBatchContext(collect([$employee]), 2026, 10);
        $batchOct31 = $batchOct->journeyFor($employee, $oct31);

        // 480 - 120 (00:00–02:00 de 01/11) = 360 min previstos; 480 min trabalhados preservados (360 ordinários + 120 extras, 0 holidayMinutes artificiais)
        $this->assertSame(360, $directOct31->scheduledMinutes);
        $this->assertSame(480, $directOct31->workedMinutes);
        $this->assertSame(360, $directOct31->ordinaryMinutes);
        $this->assertSame(120, $directOct31->overtimeMinutes);
        $this->assertSame(0, $directOct31->holidayMinutes);

        // Paridade 100% entre apuração individual e lote na virada de mês
        $this->assertSame($directOct31->scheduledMinutes, $batchOct31->scheduledMinutes);
        $this->assertSame($directOct31->workedMinutes, $batchOct31->workedMinutes);
        $this->assertSame($directOct31->ordinaryMinutes, $batchOct31->ordinaryMinutes);
        $this->assertSame($directOct31->overtimeMinutes, $batchOct31->overtimeMinutes);
        $this->assertSame($directOct31->holidayMinutes, $batchOct31->holidayMinutes);

        // Virada de ano: 31/12/2026 22:00 → 01/01/2027 06:00 com suspensão parcial 01/01/2027 02:00–04:00 (120 min)
        CalendarEvent::create([
            'name' => 'Suspensão parcial madrugada Ano Novo',
            'event_date' => '2027-01-01',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '02:00',
            'ends_at' => '04:00',
        ]);
        $this->addPunch($employee, '2026-12-31 22:00:00', 'in');
        $this->addPunch($employee, '2027-01-01 06:00:00', 'out');

        $dec31 = Carbon::parse('2026-12-31', 'America/Sao_Paulo');
        $directDec31 = app(CalculateDailyJourneyAction::class)->execute($employee, $dec31);
        $batchDec = new MonthlyBatchContext(collect([$employee]), 2026, 12);
        $batchDec31 = $batchDec->journeyFor($employee, $dec31);

        $this->assertSame(360, $directDec31->scheduledMinutes);
        $this->assertSame(480, $directDec31->workedMinutes);
        $this->assertSame(0, $directDec31->holidayMinutes);
        $this->assertSame($directDec31->scheduledMinutes, $batchDec31->scheduledMinutes);
        $this->assertSame($directDec31->workedMinutes, $batchDec31->workedMinutes);
        $this->assertSame($directDec31->overtimeMinutes, $batchDec31->overtimeMinutes);
    }

    public function test_authorized_24x72_shift_with_partial_suspension_preserves_parity_across_review_report_and_closing(): void
    {
        $profile = $this->createApprovedStatutoryProfile(['fixed_weekly', '12x36', '24x72']);
        $schedule24x72 = WorkSchedule::create([
            'name' => 'Plantão 24x72 Autorizado',
            'code' => 'P24X72-AUT',
            'modality' => WorkScheduleModality::TwentyFourBySeventyTwo,
            'expected_daily_minutes' => 1320,
            'expected_weekly_minutes' => 2400,
            'tolerance_minutes' => 5,
            'daily_tolerance_minutes' => 10,
            'allowed_legal_regimes' => [LegalRegime::MunicipalStatutory->value],
            'cycle_data' => [
                'work_hours' => 24,
                'rest_hours' => 72,
                'start_time' => '07:00',
                'end_time' => '07:00',
                'break_minutes' => 120,
            ],
            'active' => true,
        ]);

        $employee = $this->createEmployee('Enfermeiro 24x72', LegalRegime::MunicipalStatutory, $schedule24x72, $profile);

        $start = Carbon::parse('2026-10-15 07:00:00', 'America/Sao_Paulo');
        $end = Carbon::parse('2026-10-16 07:00:00', 'America/Sao_Paulo');
        ShiftAssignment::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule24x72->id,
            'start_at_local' => $start,
            'end_at_local' => $end,
            'start_at_utc' => $start->copy()->utc(),
            'end_at_utc' => $end->copy()->utc(),
            'timezone' => 'America/Sao_Paulo',
            'break_minutes' => 120,
            'expected_work_minutes' => 1320,
            'shift_type' => ShiftType::Shift24x72,
            'origin' => ShiftOrigin::ManualAssignment,
            'status' => ShiftStatus::Confirmed,
            'is_day_off' => false,
            'is_night_shift' => true,
            'crosses_midnight' => true,
        ]);

        // Suspensão parcial de 2h (14:00–16:00) no dia do plantão 24x72: NÃO deve zerar os 1320 min!
        CalendarEvent::create([
            'name' => 'Suspensão parcial 2h',
            'event_date' => '2026-10-15',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '14:00',
            'ends_at' => '16:00',
        ]);

        $this->addPunch($employee, '2026-10-15 07:00:00', 'in');
        $this->addPunch($employee, '2026-10-15 12:00:00', 'out');
        $this->addPunch($employee, '2026-10-15 14:00:00', 'in');
        $this->addPunch($employee, '2026-10-16 07:00:00', 'out');

        $oct15 = Carbon::parse('2026-10-15', 'America/Sao_Paulo');
        $direct = app(CalculateDailyJourneyAction::class)->execute($employee, $oct15);
        $batch = new MonthlyBatchContext(collect([$employee]), 2026, 10);
        $fromBatch = $batch->journeyFor($employee, $oct15);

        // 1320 - 120 (suspensão 14h-16h) = 1200 min previstos; 1320 trabalhados (1200 ordinários + 120 extras)
        $this->assertSame(1200, $direct->scheduledMinutes);
        $this->assertSame(1320, $direct->workedMinutes);
        $this->assertSame(0, $direct->holidayMinutes);
        $this->assertSame($direct->scheduledMinutes, $fromBatch->scheduledMinutes);
        $this->assertSame($direct->workedMinutes, $fromBatch->workedMinutes);
        $this->assertSame($direct->overtimeMinutes, $fromBatch->overtimeMinutes);

        // Revisão, relatório e fechamento preservam paridade e snapshot imutável
        $reviewService = app(MonthlyAttendanceReviewService::class);
        $reviewData = $reviewService->resolveEmployeeReviewData($employee, 2026, 10, $batch);
        $reportData = app(MonthlyAttendanceReportService::class)->getReportData(2026, 10, $this->admin);

        $this->assertSame($reviewData['worked_minutes'], $reportData['rows'][0]['worked_minutes']);
        $this->assertSame($reviewData['scheduled_minutes'], $reportData['rows'][0]['scheduled_minutes']);

        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee(
            employee: $employee,
            year: 2026,
            month: 10,
            reviewer: $this->admin,
            reservationNotes: 'Conferido RC022',
        );

        $closed = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin);
        $this->assertInstanceOf(ClosedPeriod::class, $closed);

        // Alterar evento de calendário após fechamento não altera snapshot fechado
        CalendarEvent::where('event_date', '2026-10-15')->update(['all_day' => true, 'starts_at' => null, 'ends_at' => null]);
        $closedReport = app(MonthlyAttendanceReportService::class)->getReportData(2026, 10, $this->admin);
        $this->assertSame($reportData['rows'][0]['scheduled_minutes'], $closedReport['rows'][0]['scheduled_minutes']);
        $this->assertSame($reportData['rows'][0]['worked_minutes'], $closedReport['rows'][0]['worked_minutes']);
    }

    public function test_rc021_guardrails_preserved_no_auto_clt_or_unauthorized_statutory_12x36_and_legacy_link_untouched(): void
    {
        $schedule12x36 = WorkSchedule::create([
            'name' => 'Escala 12x36 RC022',
            'code' => 'P12X36-RC022',
            'modality' => WorkScheduleModality::TwelveByThirtySix,
            'expected_daily_minutes' => 660,
            'expected_weekly_minutes' => 2160,
            'tolerance_minutes' => 5,
            'daily_tolerance_minutes' => 10,
            'cycle_data' => [
                'work_hours' => 12,
                'rest_hours' => 36,
                'start_time' => '19:00',
                'end_time' => '07:00',
                'break_minutes' => 60,
            ],
            'active' => true,
        ]);

        // Servidor estatutário legado sem perfil normativo vigente
        $statutory = $this->createEmployee('Estatutário Sem Perfil', LegalRegime::MunicipalStatutory, $schedule12x36, null);

        $start = Carbon::parse('2026-10-20 19:00:00', 'America/Sao_Paulo');
        $end = Carbon::parse('2026-10-21 07:00:00', 'America/Sao_Paulo');
        ShiftAssignment::create([
            'employee_id' => $statutory->id,
            'work_schedule_id' => $schedule12x36->id,
            'start_at_local' => $start,
            'end_at_local' => $end,
            'start_at_utc' => $start->copy()->utc(),
            'end_at_utc' => $end->copy()->utc(),
            'timezone' => 'America/Sao_Paulo',
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
            'shift_type' => ShiftType::Shift12x36,
            'origin' => ShiftOrigin::ManualAssignment,
            'status' => ShiftStatus::Confirmed,
            'is_day_off' => false,
            'is_night_shift' => true,
            'crosses_midnight' => true,
        ]);

        $this->addPunch($statutory, '2026-10-20 19:00:00', 'in');
        $this->addPunch($statutory, '2026-10-21 07:00:00', 'out');

        $profilesBefore = LaborRuleProfile::count();
        $batch = new MonthlyBatchContext(collect([$statutory]), 2026, 10);

        $journey = $this->assertZeroDbWrites(fn () => $batch->journeyFor($statutory, Carbon::parse('2026-10-20', 'America/Sao_Paulo')));

        $this->assertSame($profilesBefore, LaborRuleProfile::count());
        $this->assertNull($statutory->fresh()->labor_rule_profile_id);
        $this->assertSame(720, $journey->workedMinutes);
        $this->assertNotNull($journey->reviewReason);
    }

    public function test_scope_priority_day1_holiday_shift_without_default_schedule_and_rollover_fingerprint(): void
    {
        // 1. Servidor sem escala padrão, apenas com escala específica no plantão
        $shiftOnlySchedule = WorkSchedule::create([
            'name' => 'Escala Plantão Sem Padrão',
            'code' => 'ESP-SP',
            'modality' => WorkScheduleModality::FixedWeekly,
            'expected_daily_minutes' => 480,
            'expected_weekly_minutes' => 2400,
            'tolerance_minutes' => 15,
            'daily_tolerance_minutes' => 15,
            'schedule_data' => WorkSchedule::createDefault40h()->schedule_data,
            'active' => true,
        ]);
        $empNoDefault = $this->createEmployee('Sem Escala Padrao', LegalRegime::CLT, null);
        $sStart = Carbon::parse('2026-10-05 08:00:00', 'America/Sao_Paulo');
        $sEnd = Carbon::parse('2026-10-05 17:00:00', 'America/Sao_Paulo');
        ShiftAssignment::create([
            'employee_id' => $empNoDefault->id,
            'work_schedule_id' => $shiftOnlySchedule->id,
            'start_at_local' => $sStart,
            'end_at_local' => $sEnd,
            'start_at_utc' => $sStart->copy()->utc(),
            'end_at_utc' => $sEnd->copy()->utc(),
            'timezone' => 'America/Sao_Paulo',
            'break_minutes' => 60,
            'expected_work_minutes' => 480,
            'shift_type' => ShiftType::Regular,
            'origin' => ShiftOrigin::ManualAssignment,
            'status' => ShiftStatus::Confirmed,
            'is_day_off' => false,
            'is_night_shift' => false,
            'crosses_midnight' => false,
        ]);
        $this->addPunch($empNoDefault, '2026-10-05 08:00:00', 'in');
        $this->addPunch($empNoDefault, '2026-10-05 12:00:00', 'out');
        $this->addPunch($empNoDefault, '2026-10-05 13:00:00', 'in');
        $this->addPunch($empNoDefault, '2026-10-05 17:12:00', 'out');

        $directNoDef = app(CalculateDailyJourneyAction::class)->execute($empNoDefault, Carbon::parse('2026-10-05', 'America/Sao_Paulo'));
        $batchNoDef = new MonthlyBatchContext(collect([$empNoDefault]), 2026, 10);
        $fromBatchNoDef = $batchNoDef->journeyFor($empNoDefault, Carbon::parse('2026-10-05', 'America/Sao_Paulo'));

        $this->assertSame($shiftOnlySchedule->id, $fromBatchNoDef->workScheduleId);
        $this->assertSame(0, $directNoDef->overtimeMinutes);
        $this->assertSame($directNoDef->overtimeMinutes, $fromBatchNoDef->overtimeMinutes);
        $this->assertSame(12, $fromBatchNoDef->toleratedMinutes);

        // 2. Feriado no dia 1 do mês + prioridade de escopo (Estabelecimento sobrepõe Nacional) em escala noturna
        $overnightSchedule = $this->createOvernightRegularSchedule('Noturno Escopo');
        $adminSchedule = WorkSchedule::createDefault40h();
        $empNight = $this->createEmployee('Noturno Prioridade', LegalRegime::CLT, $overnightSchedule);
        $empAdmin = $this->createEmployee('Admin Dia 1', LegalRegime::CLT, $adminSchedule);

        // Feriado Nacional dia 01/10 (all_day = true)
        CalendarEvent::create([
            'name' => 'Feriado Dia 1',
            'event_date' => '2026-10-01',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        // Em 10/10: Feriado Nacional integral + exceção do Estabelecimento com suspensão apenas parcial 22:00–23:00
        CalendarEvent::create([
            'name' => 'Feriado Nacional 10/10',
            'event_date' => '2026-10-10',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);
        CalendarEvent::create([
            'name' => 'Exceção Parcial Estabelecimento 10/10',
            'event_date' => '2026-10-10',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '22:00',
            'ends_at' => '23:00',
        ]);

        $batchMix = new MonthlyBatchContext(collect([$empNight, $empAdmin]), 2026, 10);

        // Dia 1 administrativo: feriado integral zera expected e absence em ambos
        $directAdminDay1 = app(CalculateDailyJourneyAction::class)->execute($empAdmin, Carbon::parse('2026-10-01', 'America/Sao_Paulo'));
        $batchAdminDay1 = $batchMix->journeyFor($empAdmin, Carbon::parse('2026-10-01', 'America/Sao_Paulo'));
        $this->assertSame(0, $directAdminDay1->scheduledMinutes);
        $this->assertSame($directAdminDay1->scheduledMinutes, $batchAdminDay1->scheduledMinutes);
        $this->assertSame(0, $batchAdminDay1->absenceMinutes);

        // Dia 10 noturno: Estabelecimento (parcial 1h) vence Nacional (integral) → 480 - 60 = 420 min previstos
        $directNightDay10 = app(CalculateDailyJourneyAction::class)->execute($empNight, Carbon::parse('2026-10-10', 'America/Sao_Paulo'));
        $batchNightDay10 = $batchMix->journeyFor($empNight, Carbon::parse('2026-10-10', 'America/Sao_Paulo'));
        $this->assertSame(420, $directNightDay10->scheduledMinutes);
        $this->assertSame($directNightDay10->scheduledMinutes, $batchNightDay10->scheduledMinutes);

        // 3. Fingerprint de 10/2026 detecta inclusão de suspensão parcial na madrugada de 01/11 para jornada noturna de 31/10
        $fpOctBefore = $batchMix->fingerprintFor($empNight);
        CalendarEvent::create([
            'name' => 'Suspensão madrugada 01/11',
            'event_date' => '2026-11-01',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '01:00',
            'ends_at' => '03:00',
        ]);
        $batchMixAfter = new MonthlyBatchContext(collect([$empNight, $empAdmin]), 2026, 10);
        $fpOctAfter = $batchMixAfter->fingerprintFor($empNight);

        $this->assertNotSame($fpOctBefore, $fpOctAfter);
    }
}
