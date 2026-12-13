<?php

namespace Tests\Feature;

use App\Domain\Attendance\Services\MonthlyAttendanceReportService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReopenMonthlyPeriodAction;
use App\Domain\PTRP\Actions\RequestTreatmentEventAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Domain\PTRP\Services\TimesheetJourneyService;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\AttendanceReviewStatus;
use App\Enums\CalendarEventScope;
use App\Enums\CalendarEventType;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Enums\WorkBehavior;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OccurrenceCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Establishment $establishment;

    private Sector $sector;

    private User $admin;

    private User $manager;

    private WorkSchedule $schedule;

    private LaborRuleProfile $municipalProfile;

    private LaborRuleProfile $cltProfile;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura Municipal Determinística',
            'trade_name' => 'Prefeitura Teste',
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

        $this->schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM 40h Determinístico',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $this->admin);

        $rules = [
            'allowed_modalities' => ['standard', '12x36'],
            'occurrence_rules' => [
                'vacation' => 'suspend',
                'certificate' => 'justify',
                'partial_certificate' => 'justify',
                'certificate_period' => 'justify',
                'legal_leave' => 'suspend',
                'health_leave' => 'justify',
                'unpaid_leave' => 'preserve',
            ],
        ];

        $this->municipalProfile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatuto Municipal Teste',
            'mun-1033',
            'Lei Municipal nº 1.033/2026',
            $rules,
        );
        $this->cltProfile = LaborRuleProfile::create([
            'name' => 'CLT Teste 1033',
            'code' => 'clt-1033',
            'legal_regime' => LegalRegime::CLT,
            'jurisdiction' => 'federal',
            'legal_reference' => 'CLT Decreto-Lei 5.452/1943',
            'effective_from' => '2026-01-01',
            'effective_until' => '2035-12-31',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'version' => 1,
            'configuration' => $rules,
        ]);
    }

    protected function tearDown(): void
    {
        CurrentCompany::clear();
        parent::tearDown();
    }

    private function makeEmployee(string $name, LegalRegime $regime = LegalRegime::MunicipalStatutory, ?WorkSchedule $schedule = null): Employee
    {
        $n = $this->seq++;
        $user = User::factory()->create(['name' => $name, 'role' => UserRole::Employee]);
        $emp = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $this->sector->id,
            'work_schedule_id' => ($schedule ?? $this->schedule)->id,
            'registration_number' => sprintf('MAT-1033-%03d', $n),
            'cpf' => sprintf('%011d', 20000000000 + $n),
            'job_title' => 'Servidor Municipal',
            'legal_regime' => $regime,
            'daily_workload_minutes' => 480,
            'weekly_workload_minutes' => 2400,
        ]);
        $profile = $regime === LegalRegime::CLT ? $this->cltProfile : $this->municipalProfile;
        $emp->assignLaborRuleProfile($profile, '2026-01-01', '2035-12-31');

        return $emp;
    }

    private function punchWorkday(Employee $employee, string $date, string $mStart = '08:00', string $mEnd = '12:00', string $aStart = '13:00', string $aEnd = '17:00'): void
    {
        foreach ([['in', $mStart], ['out', $mEnd], ['in', $aStart], ['out', $aEnd]] as [$dir, $time]) {
            $local = Carbon::parse("{$date} {$time}:00", 'America/Fortaleza');
            $nsr = $this->seq++;
            PunchEvent::create([
                'id' => (string) Str::ulid(),
                'establishment_id' => $this->establishment->id,
                'employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'nsr' => $nsr,
                'direction' => $dir,
                'occurred_at_utc' => $local->copy()->utc(),
                'occurred_at_local' => $local,
                'fiscal_hash' => hash('sha256', "f-{$nsr}"),
                'audit_chain_hash' => hash('sha256', "a-{$nsr}"),
                'payload_hash' => hash('sha256', "p-{$nsr}"),
                'hash_type_7' => hash('sha256', "t-{$nsr}"),
                'integrity_hash' => hash('sha256', "i-{$nsr}"),
            ]);
        }
    }

    private function approveOccurrence(Employee $employee, string $type, string $from, ?string $until = null, string $reason = 'Justificativa funcional', string $act = 'Portaria 10/2026'): array
    {
        $service = app(EmployeeOccurrenceService::class);
        $key = 'req-'.$this->seq++;
        $req = $service->request($employee->user, $employee->id, $key, [
            'type' => $type,
            'from' => $from,
            'until' => $until ?? $from,
            'reason' => $reason,
            'act' => $act,
        ]);

        return $service->approve($this->admin, $employee->id, $req['id'], 1, 'app-'.$this->seq++, 'Aprovação normativa');
    }

    public function test_gross_vs_functional_balance_and_settlement_classifier_avoid_undue_debit(): void
    {
        $emp = $this->makeEmployee('Servidor Justificado');

        // Atestado integral via employee_occurrences em 05/10/2026 (segunda)
        $this->approveOccurrence($emp, 'certificate', '2026-10-05', '2026-10-05', 'SENTINELA-CLINICA-CID-J11');

        // Abono integral legado via TreatmentEvent em 06/10/2026 (terça)
        $legacy = app(RequestTreatmentEventAction::class)->execute(
            employee: $emp,
            type: TreatmentEventType::AbsenceJustified,
            effectiveAt: Carbon::parse('2026-10-06 08:00:00', 'America/Fortaleza'),
            reasonText: 'Atestado legado CID-10 M54.5',
            requestedBy: $emp->user,
            reasonCode: 'medical_certificate',
        );
        app(ApproveTreatmentEventAction::class)->execute($legacy, $this->admin);

        $calc = app(CalculateDailyJourneyAction::class);
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 10);

        foreach (['2026-10-05', '2026-10-06'] as $dateStr) {
            $date = Carbon::parse($dateStr, 'America/Fortaleza');
            $direct = $calc->execute($emp, $date);
            $batched = $batch->journeyFor($emp, $date);

            $this->assertSame(480, $direct->originalScheduledMinutes);
            $this->assertSame(480, $direct->scheduledMinutes);
            $this->assertSame(0, $direct->workedMinutes);
            $this->assertSame(480, $direct->justifiedMinutes);
            $this->assertSame(0, $direct->absenceMinutes);
            $this->assertSame(-480, $direct->grossBalanceMinutes());
            $this->assertSame(0, $direct->functionalBalanceMinutes());
            $this->assertSame(0, $direct->dailyDifferenceMinutes());
            $this->assertFalse($direct->isPendingSettlement);
            $this->assertSame(0, $direct->bankDebitMinutes);
            $this->assertSame(480, $direct->settlementSummary->classificacao->justifiedMinutes);
            $this->assertSame(0, $direct->settlementSummary->classificacao->deductibleDeficitMinutes);
            $this->assertSame(0, $direct->settlementSummary->classificacao->compensableDeficitMinutes);

            // Paridade estrita direto x lote
            $this->assertSame($direct->scheduledMinutes, $batched->scheduledMinutes);
            $this->assertSame($direct->justifiedMinutes, $batched->justifiedMinutes);
            $this->assertSame($direct->absenceMinutes, $batched->absenceMinutes);
            $this->assertSame($direct->grossBalanceMinutes(), $batched->grossBalanceMinutes());
            $this->assertSame($direct->functionalBalanceMinutes(), $batched->functionalBalanceMinutes());
        }

        // Conferência e relatório preservam balance_minutes como saldo bruto e expõem saldo funcional
        $review = app(MonthlyAttendanceReviewService::class)->resolveEmployeeReviewData($emp, 2026, 10);
        $this->assertSame(10560, $review['scheduled_minutes']);
        $this->assertSame(960, $review['justified_minutes']);
        $this->assertSame(9600, $review['absence_minutes']);
        $this->assertSame(-10560, $review['balance_minutes']);
        $this->assertSame(-10560, $review['gross_balance_minutes']);
        $this->assertSame(-9600, $review['functional_balance_minutes']);
        $this->assertSame(1, $review['approved_occurrences_count']);
    }

    public function test_vacation_suspends_expected_work_respects_holidays_dsr_and_clt_two_day_rule(): void
    {
        CalendarEvent::create([
            'name' => 'Nossa Senhora Aparecida',
            'event_date' => '2026-10-12',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
        ]);

        // Estatutário municipal: férias de 09/10 (sexta) a 13/10 (terça) — inclui sábado, domingo (DSR) e feriado 12/10
        $municipal = $this->makeEmployee('Servidor Estatutário Férias', LegalRegime::MunicipalStatutory);
        $approved = $this->approveOccurrence($municipal, 'vacation', '2026-10-09', '2026-10-13');
        $this->assertSame('approved', $approved['status']);

        $calc = app(CalculateDailyJourneyAction::class);
        $fri = $calc->execute($municipal, Carbon::parse('2026-10-09', 'America/Fortaleza'));
        $sun = $calc->execute($municipal, Carbon::parse('2026-10-11', 'America/Fortaleza'));
        $hol = $calc->execute($municipal, Carbon::parse('2026-10-12', 'America/Fortaleza'));
        $tue = $calc->execute($municipal, Carbon::parse('2026-10-13', 'America/Fortaleza'));

        $this->assertSame([480, 0, 0, 0, 0, 0], [$fri->originalScheduledMinutes, $fri->scheduledMinutes, $fri->workedMinutes, $fri->justifiedMinutes, $fri->absenceMinutes, $fri->functionalBalanceMinutes()]);
        $this->assertSame([0, 0, 0, 0], [$sun->originalScheduledMinutes, $sun->scheduledMinutes, $sun->justifiedMinutes, $sun->absenceMinutes]);
        $this->assertSame([0, 0, 0, 0], [$hol->originalScheduledMinutes, $hol->scheduledMinutes, $hol->justifiedMinutes, $hol->absenceMinutes]);
        $this->assertSame([480, 0, 0, 0], [$tue->originalScheduledMinutes, $tue->scheduledMinutes, $tue->justifiedMinutes, $tue->absenceMinutes]);
        $this->assertSame('Férias', $fri->occurrence['label']);

        // CLT Art. 134, § 3º: bloqueia início em 09/10 (sexta) e 10/10 (sábado) antes do DSR 11/10 e feriado 12/10; permite 08/10 (quinta)
        $clt = $this->makeEmployee('Empregado CLT Férias', LegalRegime::CLT);
        $service = app(EmployeeOccurrenceService::class);

        foreach (['2026-10-09', '2026-10-10'] as $blockedStart) {
            $req = $service->request($clt->user, $clt->id, 'clt-blk-'.$blockedStart, [
                'type' => 'vacation', 'from' => $blockedStart, 'until' => '2026-10-15', 'reason' => 'Férias CLT', 'act' => 'Aviso 1',
            ]);
            $this->assertContains('clt_vacation_start_window', $req['warnings']);
            $this->assertThrows(
                fn () => $service->approve($this->admin, $clt->id, $req['id'], 1, 'clt-app-'.$blockedStart, 'Tentativa'),
                DomainException::class,
                'Regularize'
            );
            $service->cancel($clt->user, $clt->id, $req['id'], 1, 'clt-can-'.$blockedStart, 'Ajuste data');
        }

        $allowed = $service->request($clt->user, $clt->id, 'clt-ok', [
            'type' => 'vacation', 'from' => '2026-10-08', 'until' => '2026-10-15', 'reason' => 'Férias CLT válidas', 'act' => 'Aviso 2',
        ]);
        $this->assertSame([], $allowed['warnings']);
        $this->assertSame('approved', $service->approve($this->admin, $clt->id, $allowed['id'], 1, 'clt-ok-app', 'Aprovado')['status']);
    }

    public function test_integral_subtypes_preserve_effect_matrix_and_keep_module_unexposed(): void
    {
        $emp = $this->makeEmployee('Servidor Subtipos');
        $this->approveOccurrence($emp, 'legal_leave', '2026-10-05', '2026-10-05', 'Casamento');
        $this->approveOccurrence($emp, 'health_leave', '2026-10-06', '2026-10-06', 'DIAGNOSTICO-SECRETO-CID');
        $this->approveOccurrence($emp, 'unpaid_leave', '2026-10-07', '2026-10-07', 'Interesse particular');

        $calc = app(CalculateDailyJourneyAction::class);
        $legal = $calc->execute($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $health = $calc->execute($emp, Carbon::parse('2026-10-06', 'America/Fortaleza'));
        $unpaid = $calc->execute($emp, Carbon::parse('2026-10-07', 'America/Fortaleza'));

        // Licença legal (suspend): S=0, J=0, F=0
        $this->assertSame([480, 0, 0, 0, 0], [$legal->originalScheduledMinutes, $legal->scheduledMinutes, $legal->justifiedMinutes, $legal->absenceMinutes, $legal->functionalBalanceMinutes()]);
        $this->assertSame('Licença legal', $legal->occurrence['label']);

        // Afastamento saúde 1 dia (justify): S=480, J=480, F=0, bruto=-480, funcional=0, rótulo sanitizado
        $this->assertSame([480, 480, 480, 0, -480, 0], [$health->originalScheduledMinutes, $health->scheduledMinutes, $health->justifiedMinutes, $health->absenceMinutes, $health->grossBalanceMinutes(), $health->functionalBalanceMinutes()]);
        $this->assertSame('Ausência documental restrita', $health->occurrence['label']);
        $this->assertStringNotContainsString('DIAGNOSTICO-SECRETO', json_encode($health->toArray()));

        // Licença sem vencimentos 1 dia (preserve): S=480, J=0, F=480, bruto=-480, funcional=-480
        $this->assertSame([480, 480, 0, 480, -480, -480], [$unpaid->originalScheduledMinutes, $unpaid->scheduledMinutes, $unpaid->justifiedMinutes, $unpaid->absenceMinutes, $unpaid->grossBalanceMinutes(), $unpaid->functionalBalanceMinutes()]);

        // Módulo de ocorrências permanece bloqueado operacionalmente em produção até 10.5
        $this->assertFalse((bool) config('occurrences.ui_enabled'));
        $this->actingAs($this->admin)->get('/admin/occurrences')->assertNotFound();
    }

    public function test_no_double_counting_and_conflicts_with_treatments_punches_and_shifts(): void
    {
        $emp = $this->makeEmployee('Servidor Conflitos');
        $this->approveOccurrence($emp, 'certificate', '2026-10-05', '2026-10-05');

        // 1. Aprovação reversa de TreatmentEvent sobre dia com ocorrência aprovada deve ser bloqueada
        $tr = app(RequestTreatmentEventAction::class)->execute(
            employee: $emp,
            type: TreatmentEventType::AbsenceJustified,
            effectiveAt: Carbon::parse('2026-10-05 08:00:00', 'America/Fortaleza'),
            reasonText: 'Tentativa duplicada',
            requestedBy: $emp->user,
        );
        $this->assertThrows(
            fn () => app(ApproveTreatmentEventAction::class)->execute($tr, $this->admin),
            DomainException::class,
            'Concilie a ocorrência integral aprovada'
        );

        // 2. Forçar colisão legada (TreatmentEvent já aprovado + Occurrence aprovada): conflito preserva falta contestada, zera justificativa e bloqueia fechamento
        $tr->update(['status' => TreatmentEventStatus::Approved, 'approved_by' => $this->admin->id, 'decided_at' => now()]);
        $collision = app(CalculateDailyJourneyAction::class)->execute($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertTrue($collision->occurrenceConflict);
        $this->assertSame(0, $collision->justifiedMinutes);
        $this->assertSame(480, $collision->absenceMinutes);
        $this->assertTrue($collision->isPendingSettlement);
        $this->assertNull($collision->functionalBalanceMinutes());
        $this->assertSame('Ocorrência aprovada exige conciliação.', $collision->reviewReason);

        $tr->update(['status' => TreatmentEventStatus::Cancelled]);

        // 3. Batida posterior em dia de ocorrência aprovada preserva T e divergências reais, suspende destinação e sinaliza conciliação
        $this->punchWorkday($emp, '2026-10-05', '08:00', '12:00', '13:00', '18:00');
        $punched = app(CalculateDailyJourneyAction::class)->execute($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertTrue($punched->occurrenceConflict);
        $this->assertSame(540, $punched->workedMinutes);
        $this->assertSame(480, $punched->ordinaryMinutes);
        $this->assertSame(60, $punched->overtimeMinutes);
        $this->assertSame(0, $punched->absenceMinutes);
        $this->assertSame(0, $punched->bankCreditMinutes);
        $this->assertSame(0, $punched->bankDebitMinutes);
        $this->assertTrue($punched->isPendingSettlement);
        $this->assertNull($punched->functionalBalanceMinutes());

        // 4. Plantão 12x36 diurno (07h-19h): atestado 1 dia justifica 660 min preservando plantão; plantão noturno (virada) exige conciliação
        $shiftSchedule = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 Teste',
            'start_time' => '07:00',
            'end_time' => '19:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-05',
            'is_night_shift' => false,
        ], $this->admin);
        $nurse = $this->makeEmployee('Enfermeira Plantonista', LegalRegime::MunicipalStatutory, $shiftSchedule);
        $dayShift = ShiftAssignment::create([
            'employee_id' => $nurse->id,
            'work_schedule_id' => $shiftSchedule->id,
            'start_at_local' => '2026-10-05 07:00:00',
            'end_at_local' => '2026-10-05 19:00:00',
            'start_at_utc' => '2026-10-05 10:00:00',
            'end_at_utc' => '2026-10-05 22:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => 'shift_12x36',
            'status' => 'scheduled',
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
        ]);
        $this->approveOccurrence($nurse, 'certificate', '2026-10-05', '2026-10-05');
        $nurseJourney = app(CalculateDailyJourneyAction::class)->execute($nurse, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertFalse($nurseJourney->occurrenceConflict);
        $this->assertSame(660, $nurseJourney->scheduledMinutes);
        $this->assertSame(660, $nurseJourney->justifiedMinutes);
        $this->assertSame(0, $nurseJourney->absenceMinutes);
        $this->assertSame(-660, $nurseJourney->grossBalanceMinutes());
        $this->assertSame(0, $nurseJourney->functionalBalanceMinutes());
        $this->assertSame('scheduled', $dayShift->fresh()->status->value);

        // 5. Plantonista 12x36 flexível sem plantão no período de férias: férias aplicam sem falso conflito
        $flexSchedule = app(ConfigureWorkScheduleAction::class)->createFlexible12h([
            'name' => 'Flexível 12x36',
            'day_start_time' => '07:00',
            'day_end_time' => '19:00',
            'night_start_time' => '19:00',
            'night_end_time' => '07:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-05',
            'auto_detect_turn' => true,
        ], $this->admin);
        $flexEmp = $this->makeEmployee('Plantonista Flexível', LegalRegime::MunicipalStatutory, $flexSchedule);
        $this->approveOccurrence($flexEmp, 'vacation', '2026-10-05', '2026-10-07');
        $flexDay = app(CalculateDailyJourneyAction::class)->execute($flexEmp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertFalse($flexDay->occurrenceConflict);
        $this->assertSame(0, $flexDay->scheduledMinutes);
        $this->assertSame(0, $flexDay->absenceMinutes);
    }

    public function test_full_parity_open_and_closed_snapshots_sanitization_and_reopening(): void
    {
        $emp = $this->makeEmployee('Servidor Paridade Completa');

        // Trabalhou todos os dias úteis de outubro exceto 05-06/10 (férias), 07/10 (atestado ocorrência), 08/10 (abono legado)
        for ($d = 1; $d <= 31; $d++) {
            $date = Carbon::createFromDate(2026, 10, $d, 'America/Fortaleza');
            if ($date->isWeekday() && ! in_array($d, [5, 6, 7, 8], true)) {
                $this->punchWorkday($emp, $date->toDateString());
            }
        }

        $vacation = $this->approveOccurrence($emp, 'vacation', '2026-10-05', '2026-10-06', 'Férias regulamentares', 'Portaria 20/2026');
        $this->approveOccurrence($emp, 'certificate', '2026-10-07', '2026-10-07', 'SENTINELA-CLINICA-OCORRENCIA', 'Atestado 1');

        $legacy = app(RequestTreatmentEventAction::class)->execute(
            employee: $emp,
            type: TreatmentEventType::AbsenceJustified,
            effectiveAt: Carbon::parse('2026-10-08 08:00:00', 'America/Fortaleza'),
            reasonText: 'SENTINELA-CLINICA-LEGADA-CID-J11',
            requestedBy: $emp->user,
            reasonCode: 'medical_certificate',
        );
        app(ApproveTreatmentEventAction::class)->execute($legacy, $this->admin);

        // 22 dias úteis = 10560 previstos originais; 2 dias férias suspensos (-960) => S=9600; 18 dias trabalhados => T=8640; 2 dias justificados => J=960; F=0
        // Saldo bruto = T - S = -960; Saldo funcional = T + J - S = 0
        $reviewService = app(MonthlyAttendanceReviewService::class);
        $reportService = app(MonthlyAttendanceReportService::class);
        $timesheetService = app(TimesheetJourneyService::class);

        $openReview = $reviewService->resolveEmployeeReviewData($emp, 2026, 10);
        $openReport = $reportService->getReportData(2026, 10, $this->admin);
        $openTimesheet = $timesheetService->resolveMonthData($emp->user, 2026, 10);

        $this->assertSame(10560, $openReview['original_scheduled_minutes']);
        $this->assertSame(9600, $openReview['scheduled_minutes']);
        $this->assertSame(960, $openReview['suspended_minutes']);
        $this->assertSame(8640, $openReview['worked_minutes']);
        $this->assertSame(960, $openReview['justified_minutes']);
        $this->assertSame(0, $openReview['absence_minutes']);
        $this->assertSame(-960, $openReview['balance_minutes']);
        $this->assertSame(0, $openReview['functional_balance_minutes']);
        $this->assertSame(2, $openReview['approved_occurrences_count']);

        $openRow = $openReport['rows'][0];
        $this->assertSame($openReview['scheduled_minutes'], $openRow['scheduled_minutes']);
        $this->assertSame($openReview['worked_minutes'], $openRow['worked_minutes']);
        $this->assertSame($openReview['justified_minutes'], $openRow['justified_minutes']);
        $this->assertSame($openReview['balance_minutes'], $openRow['balance_minutes']);
        $this->assertSame($openReview['functional_balance_minutes'], $openRow['functional_balance_minutes']);
        $this->assertSame(2, $openRow['approved_occurrences_count']);

        // Espelho aberto inclui os dias sem batida (férias 05/10, 06/10; atestado 07/10; abono legado 08/10)
        foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'] as $zeroPunchDay) {
            $this->assertArrayHasKey($zeroPunchDay, $openTimesheet['daysCalculated']);
        }
        $this->assertSame(0, $openTimesheet['daysCalculated']['2026-10-05']['scheduled_minutes']);
        $this->assertSame(480, $openTimesheet['daysCalculated']['2026-10-05']['original_scheduled_minutes']);
        $this->assertSame(480, $openTimesheet['daysCalculated']['2026-10-07']['justified_minutes']);
        $this->assertSame(-480, $openTimesheet['daysCalculated']['2026-10-07']['gross_balance_minutes']);
        $this->assertSame(0, $openTimesheet['daysCalculated']['2026-10-07']['functional_balance_minutes']);

        // Conferir e fechar competência
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 10, $this->manager);
        $closed = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin);
        $snapshot = $closed->currentSnapshots()->where('employee_id', $emp->id)->sole();

        // Snapshot congela occurrence_snapshot e não vaza texto clínico em nenhum campo
        $this->assertCount(2, $snapshot->occurrence_snapshot);
        $snapshotJson = json_encode([
            $snapshot->journey_snapshot,
            $snapshot->treatment_snapshot,
            $snapshot->occurrence_snapshot,
        ]);
        $this->assertStringNotContainsString('SENTINELA-CLINICA-OCORRENCIA', $snapshotJson);
        $this->assertStringNotContainsString('SENTINELA-CLINICA-LEGADA-CID-J11', $snapshotJson);

        // Paridade pós-fechamento: conferência, relatório consolidado, setorial, CSV, impressão, espelho e folha de ponto
        $closedReview = $reviewService->resolveEmployeeReviewData($emp, 2026, 10);
        $closedReport = $reportService->getReportData(2026, 10, $this->admin);
        $closedSectorReport = $reportService->getReportData(2026, 10, $this->admin, ['sector_id' => $this->sector->id]);
        $closedTimesheet = $timesheetService->resolveMonthData($emp->user, 2026, 10);

        $this->assertSame($openReview['original_scheduled_minutes'], $closedReview['original_scheduled_minutes']);
        $this->assertSame($openReview['scheduled_minutes'], $closedReview['scheduled_minutes']);
        $this->assertSame($openReview['worked_minutes'], $closedReview['worked_minutes']);
        $this->assertSame($openReview['justified_minutes'], $closedReview['justified_minutes']);
        $this->assertSame($openReview['absence_minutes'], $closedReview['absence_minutes']);
        $this->assertSame($openReview['balance_minutes'], $closedReview['balance_minutes']);
        $this->assertSame($openReview['functional_balance_minutes'], $closedReview['functional_balance_minutes']);
        $this->assertSame(2, $closedReview['approved_occurrences_count']);

        $this->assertEquals($closedReport['rows'], $closedSectorReport['rows']);
        $this->assertSame($closedReview['justified_minutes'], $closedReport['rows'][0]['justified_minutes']);
        $this->assertSame($closedReview['functional_balance_minutes'], $closedReport['rows'][0]['functional_balance_minutes']);
        $this->assertSame($closedReview['balance_minutes'], $closedReport['rows'][0]['balance_minutes']);

        // Espelho fechado NÃO omite os dias sem batida (férias, atestado e abono legado)
        foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'] as $zeroPunchDay) {
            $this->assertArrayHasKey($zeroPunchDay, $closedTimesheet['daysCalculated'], "Espelho fechado omitiu {$zeroPunchDay}");
        }
        $this->assertSame('Férias', $closedTimesheet['daysCalculated']['2026-10-05']['occurrence']['label']);
        $this->assertSame(480, $closedTimesheet['daysCalculated']['2026-10-07']['justified_minutes']);
        $this->assertSame(0, $closedTimesheet['daysCalculated']['2026-10-07']['functional_balance_minutes']);
        $this->assertSame(-480, $closedTimesheet['daysCalculated']['2026-10-07']['gross_balance_minutes']);

        // CSV preserva índices 9/10/11 (previsto/trabalhado/bruto) e adiciona colunas de cobertura ao final
        $csvResponse = $this->actingAs($this->admin)->get('/admin/reports/consolidated-csv?year=2026&month=10');
        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringNotContainsString('SENTINELA-CLINICA', $csvContent);
        $lines = array_values(array_filter(explode("\r\n", $csvContent)));
        $fields = str_getcsv($lines[1], ';');
        $this->assertSame('160:00', $fields[9]);   // 9600 min previsto
        $this->assertSame('144:00', $fields[10]);  // 8640 min trabalhado
        $this->assertSame('-16:00', $fields[11]);  // -960 min bruto (balance_minutes preservado)
        $this->assertSame('176:00', $fields[26]);  // 10560 min previsão original
        $this->assertSame('16:00', $fields[27]);   // 960 min justificado
        $this->assertSame('00:00', $fields[28]);   // 0 min saldo funcional
        $this->assertSame('2', $fields[29]);       // 2 ocorrências aprovadas

        // Impressão PDF/HTML e Folha de Ponto sem vazamento clínico
        $printResponse = $this->actingAs($this->admin)->get('/admin/reports/consolidated-pdf?year=2026&month=10');
        $printResponse->assertOk()->assertSee('Just.: 16:00')->assertSee('Func.: 00:00')->assertDontSee('SENTINELA-CLINICA');

        Livewire::actingAs($this->admin)
            ->test('folha-ponto', ['userId' => $emp->user_id, 'month' => 10, 'year' => 2026])
            ->assertSee('FÉRIAS')
            ->assertDontSee('SENTINELA-CLINICA-OCORRENCIA')
            ->assertDontSee('SENTINELA-CLINICA-LEGADA-CID-J11');

        // Competência fechada bloqueia novas alterações e preserva hash
        $v1Hash = $closed->snapshot_hash;
        $occService = app(EmployeeOccurrenceService::class);
        $this->assertThrows(
            fn () => $occService->revoke($this->admin, $emp->id, $vacation['id'], 2, 'rev-closed', 'Tentativa em fechado'),
            DomainException::class,
            'Competência fechada'
        );
        $this->assertSame($v1Hash, $closed->fresh()->snapshot_hash);

        // Reabertura formal, revogação das férias, nova conferência e fechamento v2 preservando v1
        app(ReopenMonthlyPeriodAction::class)->execute(2026, 10, $this->admin, 'Revisão formal de férias do servidor');
        $occService->revoke($this->admin, $emp->id, $vacation['id'], 2, 'rev-open', 'Férias reprogramadas');
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 10, $this->manager, 'Reanálise após revogação de férias');
        $reclosed = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin);

        $this->assertSame(2, $reclosed->snapshot_version);
        $this->assertNotSame($v1Hash, $reclosed->snapshot_hash);
        $this->assertSame(1, ClosedPeriodEmployeeSnapshot::where('closed_period_id', $reclosed->id)->where('version', 1)->count());
        $this->assertSame(1, ClosedPeriodEmployeeSnapshot::where('closed_period_id', $reclosed->id)->where('version', 2)->count());
        $v2Report = $reportService->getReportData(2026, 10, $this->admin);
        $this->assertSame(10560, $v2Report['rows'][0]['scheduled_minutes']);
        $this->assertSame(960, $v2Report['rows'][0]['absence_minutes']);
        $this->assertSame(1, $v2Report['rows'][0]['approved_occurrences_count']);
    }

    public function test_retroactive_occurrence_invalidates_review_preserving_reservation_and_blocks_batch_and_close(): void
    {
        $emp = $this->makeEmployee('Servidor Retroativo');
        $reviewAction = app(ReviewMonthlyAttendanceAction::class);
        $reviewService = app(MonthlyAttendanceReviewService::class);
        $occService = app(EmployeeOccurrenceService::class);

        $review = $reviewAction->reviewEmployee($emp, 2026, 10, $this->manager, 'Ressalva original preservada');
        $this->assertSame(AttendanceReviewStatus::ReviewedWithReservation, $review->status);
        $this->assertFalse($reviewService->resolveEmployeeReviewData($emp, 2026, 10)['stale']);

        // Solicitação retroativa pendente invalida conferência, preserva ressalva e bloqueia fechamento
        $pending = $occService->request($emp->user, $emp->id, 'retro-1', [
            'type' => 'certificate', 'from' => '2026-10-05', 'until' => '2026-10-05',
            'reason' => 'Atestado entregue retroativamente', 'act' => 'Protocolo 99',
        ]);
        $item = $reviewService->resolveEmployeeReviewData($emp, 2026, 10);
        $this->assertTrue($item['stale']);
        $this->assertSame('Ressalva original preservada', $item['reservation_notes']);
        $this->assertSame(1, $item['pending_occurrences_count']);

        $overview = $reviewService->getCompetenceOverview(2026, 10, $this->admin);
        $this->assertFalse($overview['can_close']);
        $this->assertThrows(
            fn () => app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin),
            DomainException::class
        );

        // Conferência em lote ignora servidor com ocorrência pendente
        $batchRes = $reviewAction->reviewBatch([$emp->id], 2026, 10, $this->manager);
        $this->assertSame(0, $batchRes['reviewed_count']);
        $this->assertSame([$emp->id], $batchRes['skipped_ids']);

        // Aprovar ocorrência mantém conferência desatualizada até nova análise; após reconferir, fecha normalmente
        $occService->approve($this->admin, $emp->id, $pending['id'], 1, 'retro-app', 'Homologado');
        $this->assertTrue($reviewService->resolveEmployeeReviewData($emp, 2026, 10)['stale']);

        $reviewAction->reviewEmployee($emp, 2026, 10, $this->manager, 'Ressalva original preservada');
        $closed = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin);
        $this->assertSame('closed', $closed->status);
    }

    public function test_legacy_closed_snapshot_without_coverage_version_is_preserved_as_unknown(): void
    {
        $emp = $this->makeEmployee('Servidor Snapshot Legado');
        $closed = ClosedPeriod::create([
            'year' => 2026,
            'month' => 9,
            'status' => 'closed',
            'snapshot_version' => 1,
            'closed_by' => $this->admin->id,
            'closed_at' => now(),
            'snapshot_hash' => hash('sha256', 'legacy-period-2026-09'),
        ]);
        ClosedPeriodEmployeeSnapshot::create([
            'closed_period_id' => $closed->id,
            'employee_id' => $emp->id,
            'version' => 1,
            'employee_snapshot' => [
                'id' => $emp->id,
                'user_id' => $emp->user_id,
                'sector_id' => $this->sector->id,
                'name' => $emp->user->name,
                'registration_number' => $emp->registration_number,
                'cpf' => $emp->cpf,
                'department' => $this->sector->name,
                'establishment_id' => $this->establishment->id,
                'establishment_name' => $this->establishment->name,
            ],
            'schedule_snapshot' => ['name' => 'Escala Legada'],
            'shifts_snapshot' => [],
            'journey_snapshot' => [[
                'date' => '2026-09-10',
                'scheduled_minutes' => 480,
                'worked_minutes' => 0,
                'absence_minutes' => 0,
                'daily_difference_minutes' => 0,
                'is_incomplete' => false,
                'effective_punches' => [],
            ]],
            'treatment_snapshot' => [[
                'id' => '01LEGACY000000000000000001',
                'type' => TreatmentEventType::AbsenceJustified->value,
                'effective_at' => '2026-09-10 08:00:00',
                'reason_text' => 'Abono histórico',
            ]],
            'occurrence_snapshot' => null,
            'time_bank_snapshot' => ['final_balance' => 0],
            'snapshot_hash' => hash('sha256', 'legacy-emp-2026-09'),
        ]);

        $report = app(MonthlyAttendanceReportService::class)->getReportData(2026, 9, $this->admin);
        $row = $report['rows'][0];
        $this->assertFalse($row['coverage_known']);
        $this->assertNull($row['justified_minutes']);
        $this->assertNull($row['functional_balance_minutes']);
        $this->assertSame(-480, $row['balance_minutes']);
        $this->assertFalse($report['totals']['all_coverage_known']);

        $csv = $this->actingAs($this->admin)->get('/admin/reports/consolidated-csv?year=2026&month=9')->streamedContent();
        $lines = array_values(array_filter(explode("\r\n", $csv)));
        $fields = str_getcsv($lines[1], ';');
        $this->assertSame('-08:00', $fields[11]);
        $this->assertSame('N/D', $fields[27]);
        $this->assertSame('N/D', $fields[28]);

        // Espelho fechado inclui dia legado com tratamento mesmo sem batidas
        $ts = app(TimesheetJourneyService::class)->resolveMonthData($emp->user, 2026, 9);
        $this->assertArrayHasKey('2026-09-10', $ts['daysCalculated']);
        $this->assertSame(0, $ts['daysCalculated']['2026-09-10']['difference_minutes']);
    }
}
