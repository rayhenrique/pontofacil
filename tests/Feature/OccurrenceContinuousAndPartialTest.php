<?php

namespace Tests\Feature;

use App\Domain\Attendance\Services\MonthlyAttendanceReportService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\RequestTreatmentEventAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Domain\PTRP\Services\OccurrenceCoverageService;
use App\Domain\PTRP\Services\TimesheetJourneyService;
use App\Domain\WorkSchedule\Actions\AssignWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\CalendarEventScope;
use App\Enums\CalendarEventType;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkBehavior;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class OccurrenceContinuousAndPartialTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Establishment $establishment;

    private Sector $sector;

    private User $admin;

    private User $manager;

    private WorkSchedule $schedule40h;

    private WorkSchedule $schedule30h;

    private LaborRuleProfile $municipalProfile;

    private LaborRuleProfile $cltProfile;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura Municipal 10.3.4',
            'trade_name' => 'Prefeitura 10.3.4',
            'cnpj' => '12345678000195',
            'rep_p_software_name' => 'PontoFacil',
            'rep_p_software_version' => '2.7.0',
        ]);
        $this->establishment = Establishment::create([
            'company_id' => $this->company->id,
            'code' => 'MATRIZ',
            'name' => 'Sede Municipal',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '12345678000195',
            'state' => 'CE',
            'city' => 'Fortaleza',
            'timezone' => 'America/Fortaleza',
            'nsr_next' => 1,
        ]);
        $this->admin = User::factory()->create(['name' => 'RH Admin', 'role' => UserRole::Admin]);
        $this->manager = User::factory()->create(['name' => 'Gestor Setor', 'role' => UserRole::Manager]);
        $this->sector = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Saúde e Administração',
            'manager_id' => $this->manager->id,
        ]);
        $this->sector->syncManagers([$this->manager->id]);

        $scheduleAction = app(ConfigureWorkScheduleAction::class);
        $this->schedule40h = $scheduleAction->createAdministrative([
            'name' => 'ADM 40h',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
            'daily_tolerance_minutes' => 10,
            'tolerance_minutes' => 5,
        ], $this->admin);

        $this->schedule30h = $scheduleAction->createContinuous([
            'name' => 'ADM 30h Corrido',
            'days' => [1, 2, 3, 4, 5],
            'start_time' => '07:00',
            'end_time' => '13:00',
            'daily_tolerance_minutes' => 0,
            'tolerance_minutes' => 0,
        ], $this->admin);

        $rules = [
            'vacation' => 'suspend',
            'certificate' => 'justify',
            'partial_certificate' => 'justify',
            'certificate_period' => 'justify',
            'health_leave' => 'justify',
            'legal_leave' => 'justify',
            'maternity_leave' => 'suspend',
            'paternity_leave' => 'justify',
            'unpaid_leave' => 'suspend',
            'assignment' => 'suspend',
            'administrative_leave' => 'justify',
        ];

        $this->municipalProfile = LaborRuleProfile::create([
            'code' => 'MUN-1034-V1',
            'name' => 'Estatuto Municipal 10.3.4',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 1.034/2026',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => [
                'occurrence_rules' => $rules,
                'allowed_modalities' => ['standard', '12x36', '24x72'],
            ],
        ]);

        $this->cltProfile = LaborRuleProfile::create([
            'code' => 'CLT-1034-V1',
            'name' => 'CLT 10.3.4',
            'legal_regime' => LegalRegime::CLT,
            'legal_reference' => 'CLT + Portaria 10.3.4',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => ['occurrence_rules' => $rules],
        ]);
    }

    private function makeEmployee(
        string $name,
        LegalRegime $regime = LegalRegime::MunicipalStatutory,
        ?WorkSchedule $schedule = null,
        ?LaborRuleProfile $profile = null,
        string $effectiveFrom = '2026-01-01',
        ?string $effectiveUntil = null,
    ): Employee {
        $seq = $this->seq++;
        $user = User::factory()->create(['name' => $name, 'role' => UserRole::Employee]);
        $schedule ??= $this->schedule40h;
        $emp = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $this->sector->id,
            'work_schedule_id' => $schedule->id,
            'registration_number' => 'REG-1034-'.$seq,
            'legal_regime' => $regime,
        ]);

        $profile ??= $regime === LegalRegime::CLT ? $this->cltProfile : $this->municipalProfile;
        $emp->laborRuleProfileAssignments()->create([
            'labor_rule_profile_id' => $profile->id,
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'assigned_by' => $this->admin->id,
        ]);

        return $emp->fresh(['user', 'sector.establishment', 'workSchedule']);
    }

    private function approveOccurrence(
        Employee $emp,
        string $type,
        string $from,
        string $until,
        array $extra = [],
        string $reason = 'SENTINELA-CLINICA-1034',
        ?string $act = 'PORTARIA-1034',
    ): array {
        $service = app(EmployeeOccurrenceService::class);
        $payload = array_merge([
            'type' => $type,
            'from' => $from,
            'until' => $until,
            'reason' => $reason,
        ], $extra);
        if ($act !== null) {
            $payload['act'] = $act;
        }
        $key = 'occ-'.$this->seq++;
        $req = $service->request($emp->user, $emp->id, $key, $payload);

        return $service->approve($this->admin, $emp->id, $req['id'], 1, $key.'-app', 'Aprovação determinística');
    }

    private function recordPunch(Employee $emp, string $localDateTime, string $direction): PunchEvent
    {
        $local = Carbon::parse($localDateTime, 'America/Fortaleza');

        return PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $this->establishment->id,
            'employee_id' => $emp->id,
            'user_id' => $emp->user_id,
            'nsr' => $this->seq++,
            'occurred_at_local' => $local->format('Y-m-d H:i:s'),
            'occurred_at_utc' => $local->copy()->utc()->format('Y-m-d H:i:s'),
            'direction' => $direction,
            'payload_hash' => hash('sha256', $emp->id.'|'.$localDateTime.'|'.$direction.'|'.$this->seq),
        ]);
    }

    private function punchPairs(Employee $emp, string $date, array $pairs): void
    {
        foreach ($pairs as [$in, $out]) {
            $this->recordPunch($emp, $date.' '.$in.':00', 'in');
            $this->recordPunch($emp, $date.' '.$out.':00', 'out');
        }
    }

    public function test_continuous_certificate_period_spans_month_year_holidays_dsr_and_schedule_change(): void
    {
        $this->travelTo(Carbon::parse('2027-01-20 12:00:00', 'America/Fortaleza'));
        $emp = $this->makeEmployee('Servidor Virada Ano');

        // Escala 40h em dez/2026 e mudança para 30h a partir de 01/01/2027
        app(AssignWorkScheduleAction::class)->execute($emp, $this->schedule40h, '2026-12-01', '2026-12-31', 'Atribuição dez/2026', $this->admin);
        app(AssignWorkScheduleAction::class)->execute($emp, $this->schedule30h, '2027-01-01', null, 'Mudança 30h jan/2027', $this->admin);

        // Feriado nacional em 01/01/2027
        CalendarEvent::create([
            'name' => 'Confraternização Universal',
            'event_date' => '2027-01-01',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
            'created_by' => $this->admin->id,
        ]);

        // Atestado multidia atravessando mês, ano, feriado e fim de semana (DSR): 30/12/2026 a 04/01/2027
        $approved = $this->approveOccurrence($emp, 'certificate_period', '2026-12-30', '2027-01-04');
        $this->assertSame('approved', $approved['status']);
        $this->assertSame(6, EmployeeOccurrence::findOrFail($approved['id'])->days_count);

        $calc = app(CalculateDailyJourneyAction::class);
        $decBatch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 12);
        $janBatch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2027, 1);

        $expectedByDate = [
            '2026-12-30' => ['S' => 480, 'J' => 480, 'A' => 0, 'gross' => -480, 'func' => 0, 'batch' => $decBatch],
            '2026-12-31' => ['S' => 480, 'J' => 480, 'A' => 0, 'gross' => -480, 'func' => 0, 'batch' => $decBatch],
            '2027-01-01' => ['S' => 0, 'J' => 0, 'A' => 0, 'gross' => 0, 'func' => 0, 'batch' => $janBatch], // Feriado
            '2027-01-02' => ['S' => 0, 'J' => 0, 'A' => 0, 'gross' => 0, 'func' => 0, 'batch' => $janBatch], // Sábado
            '2027-01-03' => ['S' => 0, 'J' => 0, 'A' => 0, 'gross' => 0, 'func' => 0, 'batch' => $janBatch], // Domingo DSR
            '2027-01-04' => ['S' => 360, 'J' => 360, 'A' => 0, 'gross' => -360, 'func' => 0, 'batch' => $janBatch], // Nova escala 30h
        ];

        foreach ($expectedByDate as $dateStr => $exp) {
            $date = Carbon::parse($dateStr, 'America/Fortaleza');
            $direct = $calc->execute($emp, $date);
            $batched = $exp['batch']->journeyFor($emp, $date);

            foreach ([$direct, $batched] as $j) {
                $this->assertFalse($j->occurrenceConflict, "Conflito inesperado em {$dateStr}");
                $this->assertSame($exp['S'], $j->scheduledMinutes, "Scheduled em {$dateStr}");
                $this->assertSame($exp['J'], $j->justifiedMinutes, "Justified em {$dateStr}");
                $this->assertSame($exp['A'], $j->absenceMinutes, "Absence em {$dateStr}");
                $this->assertSame($exp['gross'], $j->grossBalanceMinutes(), "Gross em {$dateStr}");
                $this->assertSame($exp['func'], $j->functionalBalanceMinutes(), "Functional em {$dateStr}");
            }
        }
    }

    public function test_continuous_leave_over_366_days_with_profile_change_and_segmented_processing(): void
    {
        $this->travelTo(Carbon::parse('2027-09-01 12:00:00', 'America/Fortaleza'));

        $profile2026 = LaborRuleProfile::create([
            'code' => 'MUN-LONG-2026',
            'name' => 'Estatuto 2026',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 2026',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'effective_until' => '2026-12-31',
            'version' => 1,
            'configuration' => ['occurrence_rules' => ['health_leave' => 'justify']],
        ]);
        $profile2027 = LaborRuleProfile::create([
            'code' => 'MUN-LONG-2027',
            'name' => 'Estatuto 2027',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 2027',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2027-01-01',
            'version' => 1,
            'configuration' => ['occurrence_rules' => ['health_leave' => 'suspend']],
        ]);

        $emp = $this->makeEmployee('Servidor Afastamento Longo', LegalRegime::MunicipalStatutory, $this->schedule40h, $profile2026, '2026-01-01', '2026-12-31');
        $emp->laborRuleProfileAssignments()->create([
            'labor_rule_profile_id' => $profile2027->id,
            'effective_from' => '2027-01-01',
            'effective_until' => null,
            'assigned_by' => $this->admin->id,
        ]);

        // 441 dias (> 366 dias) com mudança de perfil normativo (justify -> suspend) no meio do período
        DB::enableQueryLog();
        DB::flushQueryLog();
        $approved = $this->approveOccurrence($emp, 'health_leave', '2026-06-01', '2027-08-15');
        $approvalQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $savedLong = EmployeeOccurrence::findOrFail($approved['id']);
        $this->assertSame('approved', $approved['status']);
        $this->assertSame(441, $savedLong->days_count);
        $this->assertSame('by_period', $savedLong->work_impact_mode);
        $this->assertLessThan(60, $approvalQueries, 'Validação de período >366d deve ser O(1) por faixas, não dia a dia.');

        // Processamento segmentado por competência mensal (15 segmentos, cada um <= 31 dias)
        $coverage = app(OccurrenceCoverageService::class);
        $segments = [];
        $totalDays = 0;
        foreach ($coverage->forSegmentedRange(collect([$emp]), Carbon::parse('2026-06-01'), Carbon::parse('2027-08-15')) as $ym => $daysByEmp) {
            $days = $daysByEmp[$emp->id] ?? [];
            $this->assertLessThanOrEqual(31, count($days));
            $segments[] = $ym;
            $totalDays += count($days);
        }
        $this->assertCount(15, $segments);
        $this->assertSame('2026-06', $segments[0]);
        $this->assertSame('2027-08', $segments[14]);
        $this->assertSame(441, $totalDays);

        // 2026-06-15 -> efeito justify (S=480, J=480, gross=-480, functional=0)
        $calc = app(CalculateDailyJourneyAction::class);
        $j2026 = $calc->execute($emp, Carbon::parse('2026-06-15', 'America/Fortaleza'));
        $this->assertFalse($j2026->occurrenceConflict);
        $this->assertSame(480, $j2026->scheduledMinutes);
        $this->assertSame(480, $j2026->justifiedMinutes);
        $this->assertSame(0, $j2026->absenceMinutes);
        $this->assertSame(-480, $j2026->grossBalanceMinutes());
        $this->assertSame(0, $j2026->functionalBalanceMinutes());

        // 2027-03-15 -> efeito suspend (S=0, originalScheduled=480, J=0, gross=0, functional=0)
        $j2027 = $calc->execute($emp, Carbon::parse('2027-03-15', 'America/Fortaleza'));
        $this->assertFalse($j2027->occurrenceConflict);
        $this->assertSame(0, $j2027->scheduledMinutes);
        $this->assertSame(480, $j2027->originalScheduledMinutes);
        $this->assertSame(0, $j2027->justifiedMinutes);
        $this->assertSame(0, $j2027->absenceMinutes);
        $this->assertSame(0, $j2027->functionalBalanceMinutes());

        // Alteração posterior de vínculo/regime tornando perfil incompatível gera conflito SEM ocultar falta real
        $emp->update(['legal_regime' => LegalRegime::CLT]);
        $emp->refresh();
        $conflictDay = $calc->execute($emp, Carbon::parse('2027-03-15', 'America/Fortaleza'));
        $this->assertTrue($conflictDay->occurrenceConflict);
        $this->assertSame(480, $conflictDay->absenceMinutes);
        $this->assertNull($conflictDay->functionalBalanceMinutes());
        $this->assertTrue($conflictDay->isPendingSettlement);
    }

    public function test_continuous_period_over_12x36_and_authorized_24x72_shifts_and_boundary_rejection(): void
    {
        $scheduleAction = app(ConfigureWorkScheduleAction::class);
        $shift12x36 = $scheduleAction->createShift12h([
            'name' => 'Plantão 12x36 Noturno',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-11',
            'is_night_shift' => true,
        ], $this->admin);

        $nurse = $this->makeEmployee('Enfermeira 12x36', LegalRegime::MunicipalStatutory, $shift12x36);

        // Plantão noturno integralmente contido em 10/10 a 12/10 (11/10 19:00 -> 12/10 07:00)
        ShiftAssignment::create([
            'employee_id' => $nurse->id,
            'work_schedule_id' => $shift12x36->id,
            'start_at_local' => '2026-10-11 19:00:00',
            'end_at_local' => '2026-10-12 07:00:00',
            'start_at_utc' => '2026-10-11 22:00:00',
            'end_at_utc' => '2026-10-12 10:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::Shift12x36,
            'status' => 'scheduled',
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
        ]);

        ShiftAssignment::create([
            'employee_id' => $nurse->id,
            'work_schedule_id' => $shift12x36->id,
            'start_at_local' => '2026-10-12 00:00:00',
            'end_at_local' => '2026-10-12 23:59:59',
            'start_at_utc' => '2026-10-12 03:00:00',
            'end_at_utc' => '2026-10-13 02:59:59',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::OffDay,
            'status' => 'scheduled',
            'is_day_off' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 0,
        ]);

        $approved12 = $this->approveOccurrence($nurse, 'certificate_period', '2026-10-10', '2026-10-12');
        $this->assertSame('approved', $approved12['status']);

        $calc = app(CalculateDailyJourneyAction::class);
        $d11 = $calc->execute($nurse, Carbon::parse('2026-10-11', 'America/Fortaleza'));
        $this->assertFalse($d11->occurrenceConflict);
        $this->assertSame(660, $d11->scheduledMinutes);
        $this->assertSame(660, $d11->justifiedMinutes);
        $this->assertSame(0, $d11->absenceMinutes);
        $this->assertSame(0, $d11->functionalBalanceMinutes());

        $d12 = $calc->execute($nurse, Carbon::parse('2026-10-12', 'America/Fortaleza'));
        $this->assertFalse($d12->occurrenceConflict);
        $this->assertSame(0, $d12->scheduledMinutes);
        $this->assertSame(0, $d12->justifiedMinutes);

        // Plantão atravessando a fronteira final do período (16/10 19:00 -> 17/10 07:00 para período 15/10..16/10) deve ser rejeitado
        ShiftAssignment::create([
            'employee_id' => $nurse->id,
            'work_schedule_id' => $shift12x36->id,
            'start_at_local' => '2026-10-16 19:00:00',
            'end_at_local' => '2026-10-17 07:00:00',
            'start_at_utc' => '2026-10-16 22:00:00',
            'end_at_utc' => '2026-10-17 10:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::Shift12x36,
            'status' => 'scheduled',
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
        ]);
        $this->assertThrows(
            fn () => $this->approveOccurrence($nurse, 'certificate_period', '2026-10-15', '2026-10-16'),
            DomainException::class,
            'Escala ou extensão do plantão exige análise.'
        );

        // Escala 24x72 autorizada (perfil estatutário municipal com authorized_modalities = ['shift_24x72'])
        $shift24x72 = $scheduleAction->createShift24h([
            'name' => 'Plantão 24x72 SAMU',
            'start_time' => '07:00',
            'anchor_date' => '2026-10-21',
            'allowed_legal_regimes' => [LegalRegime::MunicipalStatutory->value],
            'legal_authorization_reference' => 'Lei Municipal SAMU 24x72',
        ], $this->admin);

        $samu = $this->makeEmployee('Médico 24x72', LegalRegime::MunicipalStatutory, $shift24x72);
        ShiftAssignment::create([
            'employee_id' => $samu->id,
            'work_schedule_id' => $shift24x72->id,
            'start_at_local' => '2026-10-21 07:00:00',
            'end_at_local' => '2026-10-22 07:00:00',
            'start_at_utc' => '2026-10-21 10:00:00',
            'end_at_utc' => '2026-10-22 10:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::Shift24x72,
            'status' => 'scheduled',
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 1440,
        ]);

        ShiftAssignment::create([
            'employee_id' => $samu->id,
            'work_schedule_id' => $shift24x72->id,
            'start_at_local' => '2026-10-22 00:00:00',
            'end_at_local' => '2026-10-22 23:59:59',
            'start_at_utc' => '2026-10-22 03:00:00',
            'end_at_utc' => '2026-10-23 02:59:59',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::OffDay,
            'status' => 'scheduled',
            'is_day_off' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 0,
        ]);

        $approved24 = $this->approveOccurrence($samu, 'health_leave', '2026-10-20', '2026-10-22');
        $this->assertSame('approved', $approved24['status']);

        $d21 = $calc->execute($samu, Carbon::parse('2026-10-21', 'America/Fortaleza'));
        $this->assertFalse($d21->occurrenceConflict);
        $this->assertSame(1440, $d21->scheduledMinutes);
        $this->assertSame(1440, $d21->justifiedMinutes);
        $this->assertSame(0, $d21->absenceMinutes);
        $this->assertSame(0, $d21->functionalBalanceMinutes());

        $d22 = $calc->execute($samu, Carbon::parse('2026-10-22', 'America/Fortaleza'));
        $this->assertFalse($d22->occurrenceConflict);
        $this->assertSame(0, $d22->scheduledMinutes);

        // 24x72 sem autorização normativa (CLT) bloqueia aprovação
        $unauthEmp = $this->makeEmployee('CLT Sem 24x72', LegalRegime::CLT, $shift24x72);
        $this->assertThrows(
            fn () => $this->approveOccurrence($unauthEmp, 'health_leave', '2026-10-20', '2026-10-22'),
            DomainException::class,
            'Escala ou extensão do plantão exige análise.'
        );
    }

    public function test_partial_certificate_eligible_minutes_breaks_residual_tolerance_caps_and_treatments(): void
    {
        $emp = $this->makeEmployee('Servidor Parcial CLT', LegalRegime::CLT);
        $calc = app(CalculateDailyJourneyAction::class);

        // Caso A: Parcial 11:00–14:00 (intervalo 12:00–13:00 excluído -> 120 min elegíveis), trabalho 08:00–11:00 e 14:00–17:00
        $this->punchPairs($emp, '2026-10-05', [['08:00', '11:00'], ['14:00', '17:00']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-05', '2026-10-05', ['start' => '11:00', 'end' => '14:00']);
        $a = $calc->execute($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertFalse($a->occurrenceConflict);
        $this->assertSame(480, $a->scheduledMinutes);
        $this->assertSame(360, $a->workedMinutes);
        $this->assertSame(120, $a->justifiedMinutes);
        $this->assertSame(-120, $a->grossBalanceMinutes());
        $this->assertSame(0, $a->functionalBalanceMinutes());
        $this->assertSame(0, $a->lateMinutes);
        $this->assertSame(0, $a->absenceMinutes);

        // Caso B: Saída antecipada residual além da tolerância (trabalho 08:00–11:00 + 14:00–16:00 = 300, J=120, residual -60)
        $this->punchPairs($emp, '2026-10-06', [['08:00', '11:00'], ['14:00', '16:00']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-06', '2026-10-06', ['start' => '11:00', 'end' => '14:00']);
        $b = $calc->execute($emp, Carbon::parse('2026-10-06', 'America/Fortaleza'));
        $this->assertFalse($b->occurrenceConflict);
        $this->assertSame(300, $b->workedMinutes);
        $this->assertSame(120, $b->justifiedMinutes);
        $this->assertSame(-180, $b->grossBalanceMinutes());
        $this->assertSame(-60, $b->functionalBalanceMinutes());
        $this->assertSame(60, $b->lateMinutes);
        $this->assertSame(0, $b->absenceMinutes);

        // Caso C: Residual dentro da tolerância CLT de 5 min por batida / 10 min diário (trabalho 08:00–11:00 + 14:00–16:56 = 356, J=120, residual -4)
        $this->punchPairs($emp, '2026-10-07', [['08:00', '11:00'], ['14:00', '16:56']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-07', '2026-10-07', ['start' => '11:00', 'end' => '14:00']);
        $c = $calc->execute($emp, Carbon::parse('2026-10-07', 'America/Fortaleza'));
        $this->assertFalse($c->occurrenceConflict);
        $this->assertSame(356, $c->workedMinutes);
        $this->assertSame(120, $c->justifiedMinutes);
        $this->assertSame(0, $c->lateMinutes);
        $this->assertSame(4, $c->toleratedMinutes);
        $this->assertSame(0, $c->absenceMinutes);
        $this->assertSame(0, $c->bankDebitMinutes);

        // Caso D: Sem trabalho no dia (T=0, J=120 -> falta residual 360)
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-08', '2026-10-08', ['start' => '11:00', 'end' => '14:00']);
        $d = $calc->execute($emp, Carbon::parse('2026-10-08', 'America/Fortaleza'));
        $this->assertFalse($d->occurrenceConflict);
        $this->assertSame(0, $d->workedMinutes);
        $this->assertSame(120, $d->justifiedMinutes);
        $this->assertSame(360, $d->absenceMinutes);
        $this->assertSame(-480, $d->grossBalanceMinutes());
        $this->assertSame(-360, $d->functionalBalanceMinutes());

        // Caso E: Sem crédito artificial (trabalho 08:00–11:00 + 14:00–18:00 = 420 -> J limitado a 60, extra=0)
        $this->punchPairs($emp, '2026-10-09', [['08:00', '11:00'], ['14:00', '18:00']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-09', '2026-10-09', ['start' => '11:00', 'end' => '14:00']);
        $e1 = $calc->execute($emp, Carbon::parse('2026-10-09', 'America/Fortaleza'));
        $this->assertFalse($e1->occurrenceConflict);
        $this->assertSame(420, $e1->workedMinutes);
        $this->assertSame(60, $e1->justifiedMinutes);
        $this->assertSame(0, $e1->overtimeMinutes);
        $this->assertSame(0, $e1->functionalBalanceMinutes());
        $this->assertSame(0, $e1->bankCreditMinutes);

        // Trabalho excede S fora da parcial (T=500 -> J=0, extra real=20)
        $this->punchPairs($emp, '2026-10-13', [['08:00', '11:00'], ['14:00', '19:20']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-13', '2026-10-13', ['start' => '11:00', 'end' => '14:00']);
        $e2 = $calc->execute($emp, Carbon::parse('2026-10-13', 'America/Fortaleza'));
        $this->assertFalse($e2->occurrenceConflict);
        $this->assertSame(500, $e2->workedMinutes);
        $this->assertSame(0, $e2->justifiedMinutes);
        $this->assertSame(20, $e2->overtimeMinutes);
        $this->assertSame(20, $e2->functionalBalanceMinutes());

        // Caso F: Duas parciais disjuntas no mesmo dia (08:00–10:00 + 15:00–17:00), trabalho 10:00–12:00 + 13:00–15:00
        $this->punchPairs($emp, '2026-10-14', [['10:00', '12:00'], ['13:00', '15:00']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-14', '2026-10-14', ['start' => '08:00', 'end' => '10:00']);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-14', '2026-10-14', ['start' => '15:00', 'end' => '17:00']);
        $f = $calc->execute($emp, Carbon::parse('2026-10-14', 'America/Fortaleza'));
        $this->assertFalse($f->occurrenceConflict);
        $this->assertSame(240, $f->workedMinutes);
        $this->assertSame(240, $f->justifiedMinutes);
        $this->assertSame(0, $f->functionalBalanceMinutes());

        // Caso G: Suspensão parcial do calendário (10:00–12:00) + parcial 11:00–14:00 -> apenas 13:00–14:00 (60 min) elegível
        CalendarEvent::create([
            'name' => 'Ponto Facultativo Parcial',
            'event_date' => '2026-10-15',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Municipal,
            'state' => 'CE',
            'city' => 'Fortaleza',
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '10:00:00',
            'ends_at' => '12:00:00',
            'active' => true,
            'created_by' => $this->admin->id,
        ]);
        $this->punchPairs($emp, '2026-10-15', [['08:00', '10:00'], ['14:00', '17:00']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-15', '2026-10-15', ['start' => '11:00', 'end' => '14:00']);
        $g = $calc->execute($emp, Carbon::parse('2026-10-15', 'America/Fortaleza'));
        $this->assertFalse($g->occurrenceConflict);
        $this->assertSame(360, $g->scheduledMinutes);
        $this->assertSame(300, $g->workedMinutes);
        $this->assertSame(60, $g->justifiedMinutes);
        $this->assertSame(0, $g->functionalBalanceMinutes());

        // Caso H: Tratamentos autorizados (ManualPunchAdded saída 11:00 + PunchDisregarded batida indevida 12:30) conciliam com parcial 11:00–14:00
        $this->recordPunch($emp, '2026-10-16 08:00:00', 'in');
        $badPunch = $this->recordPunch($emp, '2026-10-16 12:30:00', 'out');
        $this->recordPunch($emp, '2026-10-16 14:00:00', 'in');
        $this->recordPunch($emp, '2026-10-16 17:00:00', 'out');

        $manualOut = app(RequestTreatmentEventAction::class)->execute(
            employee: $emp,
            type: TreatmentEventType::ManualPunchAdded,
            effectiveAt: Carbon::parse('2026-10-16 11:00:00', 'America/Fortaleza'),
            reasonText: 'Esquecimento saída para exame',
            requestedBy: $emp->user,
            newValueJson: ['direction' => 'out', 'time' => '11:00'],
        );
        app(ApproveTreatmentEventAction::class)->execute($manualOut, $this->admin);

        $disregard = app(RequestTreatmentEventAction::class)->execute(
            employee: $emp,
            type: TreatmentEventType::PunchDisregarded,
            effectiveAt: Carbon::parse('2026-10-16 12:30:00', 'America/Fortaleza'),
            reasonText: 'Marcação acidental',
            requestedBy: $emp->user,
            referencePunchId: $badPunch->id,
        );
        app(ApproveTreatmentEventAction::class)->execute($disregard, $this->admin);

        $approvedH = $this->approveOccurrence($emp, 'partial_certificate', '2026-10-16', '2026-10-16', ['start' => '11:00', 'end' => '14:00']);
        $this->assertSame('approved', $approvedH['status']);
        $h = $calc->execute($emp, Carbon::parse('2026-10-16', 'America/Fortaleza'));
        $this->assertFalse($h->occurrenceConflict);
        $this->assertSame(360, $h->workedMinutes);
        $this->assertSame(120, $h->justifiedMinutes);
        $this->assertSame(0, $h->functionalBalanceMinutes());

        // Caso I: Batida posterior sobreposta à parcial aprovada preserva T, zera J e exige conciliação
        $this->punchPairs($emp, '2026-10-19', [['08:00', '11:00'], ['14:00', '17:00']]);
        $this->approveOccurrence($emp, 'partial_certificate', '2026-10-19', '2026-10-19', ['start' => '11:00', 'end' => '14:00']);
        $this->punchPairs($emp, '2026-10-19', [['11:30', '12:00']]);
        $i = $calc->execute($emp, Carbon::parse('2026-10-19', 'America/Fortaleza'));
        $this->assertTrue($i->occurrenceConflict);
        $this->assertSame(390, $i->workedMinutes);
        $this->assertSame(0, $i->justifiedMinutes);
        $this->assertNull($i->functionalBalanceMinutes());
        $this->assertTrue($i->isPendingSettlement);
    }

    public function test_overnight_shift_cross_month_partial_certificate_parity_closing_privacy_and_block(): void
    {
        $shift12x36 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 Virada Mês',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-31',
            'is_night_shift' => true,
        ], $this->admin);

        $nurse = $this->makeEmployee('Enfermeira Virada Out-Nov', LegalRegime::MunicipalStatutory, $shift12x36);

        // Plantão 31/10 19:00–01/11 07:00 (intervalo 60 min -> S=660) e folgas nos dias anteriores de outubro
        for ($d = 1; $d <= 30; $d++) {
            $ds = sprintf('2026-10-%02d', $d);
            ShiftAssignment::create([
                'employee_id' => $nurse->id,
                'work_schedule_id' => $shift12x36->id,
                'start_at_local' => $ds.' 00:00:00',
                'end_at_local' => $ds.' 23:59:59',
                'start_at_utc' => $ds.' 03:00:00',
                'end_at_utc' => Carbon::parse($ds, 'America/Fortaleza')->addDay()->format('Y-m-d').' 02:59:59',
                'timezone' => 'America/Fortaleza',
                'shift_type' => ShiftType::OffDay,
                'status' => 'scheduled',
                'is_day_off' => true,
                'break_minutes' => 0,
                'expected_work_minutes' => 0,
            ]);
        }
        ShiftAssignment::create([
            'employee_id' => $nurse->id,
            'work_schedule_id' => $shift12x36->id,
            'start_at_local' => '2026-10-31 19:00:00',
            'end_at_local' => '2026-11-01 07:00:00',
            'start_at_utc' => '2026-10-31 22:00:00',
            'end_at_utc' => '2026-11-01 10:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::Shift12x36,
            'status' => 'scheduled',
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
        ]);

        // Trabalho 19:00–00:00 (300) + intervalo 00:00–01:00 (60) + parcial 01:00–03:00 (120) + trabalho 03:00–07:00 (240)
        $this->recordPunch($nurse, '2026-10-31 19:00:00', 'in');
        $this->recordPunch($nurse, '2026-11-01 00:00:00', 'out');
        $this->recordPunch($nurse, '2026-11-01 03:00:00', 'in');
        $this->recordPunch($nurse, '2026-11-01 07:00:00', 'out');

        $approved = $this->approveOccurrence(
            $nurse,
            'partial_certificate',
            '2026-11-01',
            '2026-11-01',
            ['start' => '01:00', 'end' => '03:00'],
            'SENTINELA-CLINICA-1034'
        );
        $this->assertSame('approved', $approved['status']);

        $calc = app(CalculateDailyJourneyAction::class);
        $octBatch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$nurse]), 2026, 10);
        $novBatch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$nurse]), 2026, 11);

        // Outubro (31/10): S=660, T=540, J=120, gross=-120, functional=0
        $octDirect = $calc->execute($nurse, Carbon::parse('2026-10-31', 'America/Fortaleza'));
        $octBatched = $octBatch->journeyFor($nurse, Carbon::parse('2026-10-31', 'America/Fortaleza'));
        foreach ([$octDirect, $octBatched] as $j) {
            $this->assertFalse($j->occurrenceConflict);
            $this->assertSame(660, $j->scheduledMinutes);
            $this->assertSame(540, $j->workedMinutes);
            $this->assertSame(120, $j->justifiedMinutes);
            $this->assertSame(-120, $j->grossBalanceMinutes());
            $this->assertSame(0, $j->functionalBalanceMinutes());
            $this->assertSame(0, $j->lateMinutes);
            $this->assertSame(0, $j->absenceMinutes);
        }

        // Novembro (01/11): 0 minutos repetidos (nenhuma dupla contagem!)
        $novDirect = $calc->execute($nurse, Carbon::parse('2026-11-01', 'America/Fortaleza'));
        $novBatched = $novBatch->journeyFor($nurse, Carbon::parse('2026-11-01', 'America/Fortaleza'));
        foreach ([$novDirect, $novBatched] as $j) {
            $this->assertFalse($j->occurrenceConflict);
            $this->assertSame(0, $j->scheduledMinutes);
            $this->assertSame(0, $j->workedMinutes);
            $this->assertSame(0, $j->justifiedMinutes);
            $this->assertSame(0, $j->grossBalanceMinutes());
            $this->assertSame(0, $j->functionalBalanceMinutes());
        }

        // Paridade entre Conferência, Relatório Consolidado, Espelho Aberto e Fechado + Privacidade Clínica
        $reviewService = app(MonthlyAttendanceReviewService::class);
        $reviewSummary = $reviewService->resolveEmployeeReviewData($nurse, 2026, 10, $octBatch);
        $this->assertSame(660, $reviewSummary['scheduled_minutes']);
        $this->assertSame(540, $reviewSummary['worked_minutes']);
        $this->assertSame(120, $reviewSummary['justified_minutes']);
        $this->assertSame(-120, $reviewSummary['balance_minutes']);
        $this->assertSame(0, $reviewSummary['functional_balance_minutes']);
        $this->assertSame(0, $reviewSummary['absence_minutes']);

        $reportService = app(MonthlyAttendanceReportService::class);
        $reportOpen = $reportService->getReportData(2026, 10, $this->admin);
        $rowOpen = collect($reportOpen['rows'])->firstWhere('employee_id', $nurse->id);
        $this->assertSame(660, $rowOpen['scheduled_minutes']);
        $this->assertSame(540, $rowOpen['worked_minutes']);
        $this->assertSame(120, $rowOpen['justified_minutes']);
        $this->assertSame(-120, $rowOpen['balance_minutes']);
        $this->assertSame(0, $rowOpen['functional_balance_minutes']);

        $timesheetOpen = app(TimesheetJourneyService::class)->resolveMonthData($nurse->user, 2026, 10);
        $this->assertSame(120, $timesheetOpen['daysCalculated']['2026-10-31']['justified_minutes']);
        $this->assertSame(0, $timesheetOpen['daysCalculated']['2026-10-31']['functional_balance_minutes']);
        $this->assertStringNotContainsString('SENTINELA-CLINICA-1034', json_encode($timesheetOpen));

        // Conferir e fechar Outubro/2026
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($nurse, 2026, 10, $this->admin);
        app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin);

        $closedPeriod = ClosedPeriod::findForPeriod(2026, 10);
        $snapshot = ClosedPeriodEmployeeSnapshot::where('closed_period_id', $closedPeriod->id)
            ->where('employee_id', $nurse->id)
            ->firstOrFail();

        $this->assertCount(1, $snapshot->occurrence_snapshot);
        $this->assertTrue($snapshot->occurrence_snapshot[0]['partial']);
        $this->assertSame($approved['id'], $snapshot->occurrence_snapshot[0]['id']);
        $this->assertStringNotContainsString('SENTINELA-CLINICA-1034', json_encode($snapshot->toArray()));

        $timesheetClosed = app(TimesheetJourneyService::class)->resolveMonthData($nurse->user, 2026, 10);
        $this->assertSame(120, $timesheetClosed['daysCalculated']['2026-10-31']['justified_minutes']);
        $this->assertSame(0, $timesheetClosed['daysCalculated']['2026-10-31']['functional_balance_minutes']);

        $reportClosed = $reportService->getReportData(2026, 10, $this->admin);
        $rowClosed = collect($reportClosed['rows'])->firstWhere('employee_id', $nurse->id);
        $this->assertSame(120, $rowClosed['justified_minutes']);
        $this->assertSame(-120, $rowClosed['balance_minutes']);
        $this->assertSame(0, $rowClosed['functional_balance_minutes']);

        $csv = $this->actingAs($this->admin)->get('/admin/reports/consolidated-csv?year=2026&month=10')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('SENTINELA-CLINICA-1034', $csv);

        // Competência fechada (10/2026) bloqueia revogação da parcial de 01/11 vinculada ao plantão de 31/10!
        $this->assertThrows(
            fn () => app(EmployeeOccurrenceService::class)->revoke($this->admin, $nurse->id, $approved['id'], 2, 'rev-closed', 'Tentativa em mês fechado'),
            DomainException::class,
            'Competência fechada (10/2026)'
        );

        // Módulo operacional permanece bloqueado em produção até validação final (10.5)
        $this->assertFalse((bool) config('occurrences.ui_enabled'));
        $this->actingAs($this->admin)->get('/admin/occurrences')->assertNotFound();
        $this->assertFalse(Route::has('occurrences.index'));
    }
}
