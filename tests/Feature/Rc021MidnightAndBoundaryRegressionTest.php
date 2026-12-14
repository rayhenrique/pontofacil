<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Actions\CancelTreatmentEventAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Domain\TimeClock\Actions\DetermineNextPunchDirectionAction;
use App\Domain\WorkSchedule\Actions\AssignWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Domain\WorkSchedule\Services\ShiftMidnightService;
use App\Enums\AttendanceReviewStatus;
use App\Enums\LegalRegime;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Rc021MidnightAndBoundaryRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Establishment $establishment;

    private Sector $sector;

    private User $admin;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-15 12:00:00', 'America/Maceio'));
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura Municipal RC021',
            'trade_name' => 'Prefeitura RC021',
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
            'state' => 'AL',
            'city' => 'Maceió',
            'timezone' => 'America/Maceio',
            'nsr_next' => 1,
        ]);

        $this->admin = User::factory()->create([
            'name' => 'RH Admin RC021',
            'role' => UserRole::Admin,
        ]);

        $this->sector = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Saúde Plantão',
        ]);
    }

    private function makeEmployee(
        string $name,
        LegalRegime $regime,
        ?WorkSchedule $schedule = null,
        ?LaborRuleProfile $directProfile = null,
    ): Employee {
        $n = $this->seq++;
        $user = User::factory()->create([
            'name' => $name,
            'role' => UserRole::Employee,
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'sector_id' => $this->sector->id,
            'work_schedule_id' => $schedule?->id,
            'labor_rule_profile_id' => $directProfile?->id,
            'registration_number' => sprintf('RC021-%04d', $n),
            'cpf' => sprintf('%011d', 70000000000 + $n),
            'job_title' => 'Servidor Teste',
            'legal_regime' => $regime,
        ]);
    }

    private function makeNightShift(
        Employee $employee,
        string $startLocal,
        string $endLocal,
        ?WorkSchedule $schedule = null,
        ShiftType $shiftType = ShiftType::Shift12x36,
    ): ShiftAssignment {
        $start = Carbon::parse($startLocal, 'America/Maceio');
        $end = Carbon::parse($endLocal, 'America/Maceio');

        return ShiftAssignment::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule?->id,
            'start_at_local' => $start->format('Y-m-d H:i:s'),
            'end_at_local' => $end->format('Y-m-d H:i:s'),
            'start_at_utc' => $start->copy()->utc()->format('Y-m-d H:i:s'),
            'end_at_utc' => $end->copy()->utc()->format('Y-m-d H:i:s'),
            'timezone' => 'America/Maceio',
            'shift_type' => $shiftType,
            'status' => ShiftStatus::Scheduled,
            'is_day_off' => false,
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 720,
        ]);
    }

    private function recordPunch(Employee $employee, string $localDateTime, string $direction): PunchEvent
    {
        $local = Carbon::parse($localDateTime, 'America/Maceio');
        $nsr = $this->seq++;

        return PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $this->establishment->id,
            'employee_id' => $employee->id,
            'user_id' => $employee->user_id,
            'nsr' => $nsr,
            'occurred_at_local' => $local->format('Y-m-d H:i:s'),
            'occurred_at_utc' => $local->copy()->utc()->format('Y-m-d H:i:s'),
            'timezone' => 'America/Maceio',
            'direction' => $direction,
            'payload_hash' => hash('sha256', $employee->id.'|'.$localDateTime.'|'.$direction.'|'.$nsr),
        ]);
    }

    /** @return list<string> */
    private function captureWriteQueries(callable $callback): array
    {
        $writes = [];
        DB::listen(static function ($query) use (&$writes): void {
            $sql = ltrim($query->sql);
            if (preg_match('/^(insert|update|delete|replace)\b/i', $sql) === 1) {
                $writes[] = $sql;
            }
        });

        $callback();

        return $writes;
    }

    public function test_municipal_statutory_without_profile_is_not_authorized_for_12x36_and_never_creates_clt_profile_on_read(): void
    {
        $employee = $this->makeEmployee('Estatutário Sem Perfil', LegalRegime::MunicipalStatutory);
        $shiftWithoutSchedule = $this->makeNightShift($employee, '2026-10-10 19:00:00', '2026-10-11 07:00:00', null);

        $fixedSchedule = WorkSchedule::createDefault40h();
        $employeeWithFixed = $this->makeEmployee('Estatutário Escala Fixa', LegalRegime::MunicipalStatutory, $fixedSchedule);
        $shiftWithFixedSchedule = $this->makeNightShift($employeeWithFixed, '2026-10-10 19:00:00', '2026-10-11 07:00:00', $fixedSchedule);

        $this->recordPunch($employee, '2026-10-10 19:00:00', 'in');
        $this->recordPunch($employee, '2026-10-11 07:00:00', 'out');

        $midnight = app(ShiftMidnightService::class);
        $writes = $this->captureWriteQueries(function () use ($midnight, $shiftWithoutSchedule, $employee, $shiftWithFixedSchedule, $employeeWithFixed, &$authNoSchedule, &$authFixed, &$directDay1, &$directDay2, &$batchDay1, &$batchDay2): void {
            $authNoSchedule = $midnight->isAuthorizedCrossMidnightShift($shiftWithoutSchedule, $employee);
            $authFixed = $midnight->isAuthorizedCrossMidnightShift($shiftWithFixedSchedule, $employeeWithFixed);

            $calc = app(CalculateDailyJourneyAction::class);
            $day1 = Carbon::parse('2026-10-10', 'America/Maceio');
            $day2 = Carbon::parse('2026-10-11', 'America/Maceio');
            $directDay1 = $calc->execute($employee, $day1);
            $directDay2 = $calc->execute($employee, $day2);

            $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$employee]), 2026, 10);
            $batchDay1 = $batch->journeyFor($employee, $day1);
            $batchDay2 = $batch->journeyFor($employee, $day2);
        });

        $this->assertFalse($authNoSchedule);
        $this->assertFalse($authFixed);
        $this->assertDatabaseCount('labor_rule_profiles', 0);
        $this->assertSame([], $writes, 'Consultas e apurações não devem persistir registros no banco.');

        // Preserva trabalho físico (720 min) e marcações originais, mas sinaliza revisão e impede destinação automática.
        foreach ([$directDay1, $batchDay1] as $j1) {
            $this->assertSame(720, $j1->workedMinutes);
            $this->assertNotNull($j1->reviewReason);
            $this->assertSame('pending', $j1->differenceState());
            $this->assertTrue($j1->isPendingSettlement);
            $this->assertSame(0, $j1->bankCreditMinutes);
            $this->assertSame(0, $j1->bankDebitMinutes);
        }

        // Dia seguinte não duplica horas nem trata a saída das 07:00 como órfã.
        foreach ([$directDay2, $batchDay2] as $j2) {
            $this->assertSame(0, $j2->workedMinutes);
            $this->assertFalse($j2->isIncomplete);
        }

        $this->assertDatabaseCount('punch_events', 2);
    }

    public function test_expired_profile_assignment_or_direct_profile_does_not_authorize_12x36_via_legacy_fallback(): void
    {
        $schedule12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 Municipal',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 0,
            'anchor_date' => '2026-10-01',
            'is_night_shift' => true,
            'allowed_legal_regimes' => [LegalRegime::MunicipalStatutory->value],
        ], $this->admin);

        // Perfil municipal ativo globalmente, mas atribuição do servidor expira em 30/09/2026.
        $activeProfile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatuto Saúde',
            'est-saude-rc021',
            'Lei Municipal 27/2026',
            ['allowed_modalities' => ['standard', '12x36']]
        );
        // Outro perfil municipal não vinculado (não deve ser herdado).
        $expiredProfile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatuto Vencido',
            'est-vencido-rc021',
            'Lei Municipal 10/2020',
            ['allowed_modalities' => ['standard', '12x36']],
            ['effective_from' => '2020-01-01', 'effective_until' => '2026-09-30']
        );

        // Caso 1: Atribuição versionada expirada (com coluna legada sincronizada) não reativa em 10/10/2026.
        $empVersionedExpired = $this->makeEmployee('Servidor Vigência Vencida', LegalRegime::MunicipalStatutory, $schedule12);
        $empVersionedExpired->assignLaborRuleProfile($activeProfile, '2026-01-01', '2026-09-30', 'Vigência temporária', $this->admin);
        // Simula coluna legada previamente sincronizada durante vigência ativa.
        $empVersionedExpired->update(['labor_rule_profile_id' => $activeProfile->id]);

        // Caso 2: Vínculo legado direto apontando para perfil vencido (sem atribuições versionadas) não cai em fallback para $activeProfile.
        $empDirectExpired = $this->makeEmployee('Servidor Direto Vencido', LegalRegime::MunicipalStatutory, $schedule12, $expiredProfile);

        // Caso 3: Vínculo legado direto apontando para perfil ativo (sem atribuições versionadas) continua compatível.
        $empLegacyValid = $this->makeEmployee('Servidor Legado Válido', LegalRegime::MunicipalStatutory, $schedule12, $activeProfile);

        $targetDate = Carbon::parse('2026-10-10', 'America/Maceio');
        $shiftVersioned = $this->makeNightShift($empVersionedExpired, '2026-10-10 19:00:00', '2026-10-11 07:00:00', $schedule12);
        $shiftDirectExpired = $this->makeNightShift($empDirectExpired, '2026-10-10 19:00:00', '2026-10-11 07:00:00', $schedule12);
        $shiftLegacyValid = $this->makeNightShift($empLegacyValid, '2026-10-10 19:00:00', '2026-10-11 07:00:00', $schedule12);

        $midnight = app(ShiftMidnightService::class);
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(
            collect([$empVersionedExpired, $empDirectExpired, $empLegacyValid]),
            2026,
            10
        );

        // Caso 1: atribuição vencida -> null em ambos os caminhos e 12x36 negado.
        $this->assertNull($empVersionedExpired->getLaborRuleProfileForDate($targetDate));
        $this->assertNull($batch->ruleProfileFor($empVersionedExpired, $targetDate));
        $this->assertFalse($midnight->isAuthorizedCrossMidnightShift($shiftVersioned, $empVersionedExpired));

        // Caso 2: direto vencido -> null em ambos os caminhos (não herda $activeProfile) e 12x36 negado.
        $this->assertNull($empDirectExpired->getLaborRuleProfileForDate($targetDate));
        $this->assertNull($batch->ruleProfileFor($empDirectExpired, $targetDate));
        $this->assertFalse($midnight->isAuthorizedCrossMidnightShift($shiftDirectExpired, $empDirectExpired));

        // Caso 3: legado direto vigente -> preserva compatibilidade sem alterar vínculo.
        $this->assertSame($activeProfile->id, $empLegacyValid->getLaborRuleProfileForDate($targetDate)?->id);
        $this->assertSame($activeProfile->id, $batch->ruleProfileFor($empLegacyValid, $targetDate)?->id);
        $this->assertTrue($midnight->isAuthorizedCrossMidnightShift($shiftLegacyValid, $empLegacyValid));
        $this->assertSame(0, $empLegacyValid->laborRuleProfileAssignments()->count());
    }

    public function test_authorized_statutory_and_valid_clt_authorize_12x36_without_db_writes_on_read(): void
    {
        $schedule12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 Geral',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 0,
            'anchor_date' => '2026-10-01',
            'is_night_shift' => true,
            'allowed_legal_regimes' => [LegalRegime::CLT->value, LegalRegime::MunicipalStatutory->value],
        ], $this->admin);

        // CLT sem perfil gravado no banco deve autorizar 12x36 em memória SEM gravar labor_rule_profiles.
        $cltEmp = $this->makeEmployee('Enfermeiro CLT', LegalRegime::CLT, $schedule12);
        $cltShift = $this->makeNightShift($cltEmp, '2026-10-10 19:00:00', '2026-10-11 07:00:00', $schedule12);
        $this->recordPunch($cltEmp, '2026-10-10 19:00:00', 'in');
        $this->recordPunch($cltEmp, '2026-10-11 07:00:00', 'out');

        $writesClt = $this->captureWriteQueries(function () use ($cltEmp, $cltShift, &$cltAuthorized, &$cltDirect, &$cltBatch): void {
            $cltAuthorized = app(ShiftMidnightService::class)->isAuthorizedCrossMidnightShift($cltShift, $cltEmp);
            $day = Carbon::parse('2026-10-10', 'America/Maceio');
            $cltDirect = app(CalculateDailyJourneyAction::class)->execute($cltEmp, $day);
            $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$cltEmp]), 2026, 10);
            $cltBatch = $batch->journeyFor($cltEmp, $day);
        });

        $this->assertTrue($cltAuthorized);
        $this->assertSame([], $writesClt, 'Apuração CLT não deve inserir perfil padrão no banco durante leitura.');
        $this->assertDatabaseCount('labor_rule_profiles', 0);
        $this->assertSame(720, $cltDirect->workedMinutes);
        $this->assertSame(720, $cltBatch->workedMinutes);
        $this->assertNull($cltDirect->reviewReason);
        $this->assertNull($cltBatch->reviewReason);

        // Estatutário com perfil municipal aprovado autorizando 12x36.
        $munProfile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatuto Plantão 12x36',
            'mun-12x36-ok',
            'Lei Municipal 99/2026',
            ['allowed_modalities' => ['standard', '12x36']]
        );
        $munEmp = $this->makeEmployee('Médico Estatutário', LegalRegime::MunicipalStatutory, $schedule12);
        $munEmp->assignLaborRuleProfile($munProfile, '2026-01-01', null, 'Norma vigente', $this->admin);
        $munShift = $this->makeNightShift($munEmp, '2026-10-10 19:00:00', '2026-10-11 07:00:00', $schedule12);
        $this->recordPunch($munEmp, '2026-10-10 19:00:00', 'in');
        $this->recordPunch($munEmp, '2026-10-11 07:00:00', 'out');

        $writesMun = $this->captureWriteQueries(function () use ($munEmp, $munShift, &$munAuthorized, &$munDirect, &$munBatch): void {
            $munAuthorized = app(ShiftMidnightService::class)->isAuthorizedCrossMidnightShift($munShift, $munEmp);
            $day = Carbon::parse('2026-10-10', 'America/Maceio');
            $munDirect = app(CalculateDailyJourneyAction::class)->execute($munEmp, $day);
            $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$munEmp]), 2026, 10);
            $munBatch = $batch->journeyFor($munEmp, $day);
        });

        $this->assertTrue($munAuthorized);
        $this->assertSame([], $writesMun);
        $this->assertSame(720, $munDirect->workedMinutes);
        $this->assertSame(720, $munBatch->workedMinutes);
        $this->assertNull($munDirect->reviewReason);
        $this->assertNull($munBatch->reviewReason);
    }

    public function test_flexible_direction_lookup_does_not_persist_shift_assignments_on_read(): void
    {
        $flexSchedule = WorkSchedule::create([
            'name' => '12x36 Flexível Leitura Pura',
            'code' => 'flex-readonly-rc021',
            'modality' => WorkScheduleModality::FlexibleTwelveByThirtySix,
            'expected_daily_minutes' => 720,
            'expected_weekly_minutes' => 2520,
            'requires_legal_authorization' => true,
            'allowed_legal_regimes' => [LegalRegime::CLT->value],
            'cycle_data' => [
                'is_flexible' => true,
                'night_start_time' => '19:00',
                'night_end_time' => '07:00',
                'break_minutes' => 60,
            ],
            'active' => true,
        ]);

        $cltEmp = $this->makeEmployee('Flexível CLT', LegalRegime::CLT, $flexSchedule);
        $this->recordPunch($cltEmp, '2026-11-30 19:00:00', 'in');

        $writes = $this->captureWriteQueries(function () use ($cltEmp, &$dir): void {
            $dir = app(DetermineNextPunchDirectionAction::class)->execute(
                $cltEmp->user,
                Carbon::parse('2026-12-01 06:55:00', 'America/Maceio'),
                $this->establishment
            );
        });

        $this->assertSame('out', $dir);
        $this->assertSame([], $writes, 'Consulta de direção de batida não deve gravar shift_assignments ou labor_rule_profiles.');
        $this->assertDatabaseCount('shift_assignments', 0);
        $this->assertDatabaseCount('labor_rule_profiles', 0);
    }

    public function test_expired_work_schedule_assignment_does_not_reactivate_via_legacy_work_schedule_id(): void
    {
        $schedule40 = WorkSchedule::createDefault40h();
        $emp = $this->makeEmployee('Servidor Escala Vencida', LegalRegime::CLT);
        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule40,
            effectiveFrom: '2026-01-01',
            effectiveUntil: '2026-09-30',
            reason: 'Lotação temporária',
            assignedBy: $this->admin,
        );
        $emp->update(['work_schedule_id' => $schedule40->id]);

        $sepDate = Carbon::parse('2026-09-15', 'America/Maceio');
        $octDate = Carbon::parse('2026-10-15', 'America/Maceio');
        $batchOct = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 10);

        $this->assertSame($schedule40->id, $emp->getWorkScheduleForDate($sepDate)?->id);
        $this->assertNull($emp->getWorkScheduleForDate($octDate));
        $this->assertNull($batchOct->scheduleFor($emp, $octDate));
    }

    public function test_boundary_treatments_crossing_month_and_year_update_fingerprint_invalidate_reviews_and_respect_closed_periods(): void
    {
        $schedule12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 Virada',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 0,
            'anchor_date' => '2026-10-31',
            'is_night_shift' => true,
            'allowed_legal_regimes' => [LegalRegime::MunicipalStatutory->value],
        ], $this->admin);

        $profile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatuto Virada',
            'est-virada-rc021',
            'Lei Municipal 200/2026',
            ['allowed_modalities' => ['standard', '12x36']]
        );

        $emp = $this->makeEmployee('Plantonista Virada', LegalRegime::MunicipalStatutory, $schedule12);
        $emp->assignLaborRuleProfile($profile, '2026-01-01', null, 'Norma vigente', $this->admin);

        // 1) Virada de MÊS (31/10/2026 19:00 -> 01/11/2026 07:00) em competência ABERTA
        $this->makeNightShift($emp, '2026-10-31 19:00:00', '2026-11-01 07:00:00', $schedule12);
        $this->recordPunch($emp, '2026-10-31 19:00:00', 'in');

        // Conferir outubro com ressalva (ainda sem saída das 07:00 de 01/11)
        $reviewAction = app(ReviewMonthlyAttendanceAction::class);
        $reviewOct = $reviewAction->reviewEmployee($emp, 2026, 10, $this->admin, 'Ressalva de saída pendente na virada');
        $fingerprintBefore = $reviewOct->fingerprint;
        $this->assertNotNull($fingerprintBefore);

        // Solicitar inclusão manual de saída em 01/11/2026 07:00 (mês seguinte!)
        $manualExitNov1 = TreatmentEvent::create([
            'employee_id' => $emp->id,
            'requested_by' => $emp->user_id,
            'type' => TreatmentEventType::ManualPunchAdded,
            'status' => TreatmentEventStatus::Pending,
            'effective_at' => Carbon::parse('2026-11-01 07:00:00', 'America/Maceio'),
            'new_value_json' => ['direction' => 'out'],
            'reason_text' => 'Esquecimento na saída do plantão de 31/10',
        ]);

        // Pendência na fronteira deve impedir fechamento de outubro!
        $this->assertThrows(
            fn () => app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin),
            DomainException::class
        );

        // Aprovar o tratamento em 01/11 deve alterar o fingerprint de outubro e invalidar a conferência preservando ressalva.
        app(ApproveTreatmentEventAction::class)->execute($manualExitNov1, $this->admin, 'Aprovado pelo RH');

        $batchOctAfterApprove = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 10);
        $fingerprintAfterApprove = $batchOctAfterApprove->fingerprintFor($emp);
        $this->assertNotSame($fingerprintBefore, $fingerprintAfterApprove);

        $reviewOct->refresh();
        $this->assertNull($reviewOct->fingerprint);
        $this->assertSame('Ressalva de saída pendente na virada', $reviewOct->reservation_notes);
        $this->assertSame(AttendanceReviewStatus::ReviewedWithReservation, $reviewOct->status);

        // Paridade individual vs lote em 31/10 após aprovação da saída em 01/11
        $directOct31 = app(CalculateDailyJourneyAction::class)->execute($emp, Carbon::parse('2026-10-31', 'America/Maceio'));
        $batchOct31 = $batchOctAfterApprove->journeyFor($emp, Carbon::parse('2026-10-31', 'America/Maceio'));
        $this->assertSame(720, $directOct31->workedMinutes);
        $this->assertSame(720, $batchOct31->workedMinutes);

        // Re-conferir outubro e revogar o tratamento em 01/11 -> deve invalidar outubro novamente e alterar fingerprint.
        $reviewOct2 = $reviewAction->reviewEmployee($emp, 2026, 10, $this->admin, 'Ressalva mantida após revisão');
        $this->assertSame($fingerprintAfterApprove, $reviewOct2->fingerprint);

        app(CancelTreatmentEventAction::class)->execute($manualExitNov1, $this->admin, 'Reversão para correção de horário');
        $this->assertSame(TreatmentEventStatus::Revoked, $manualExitNov1->status);

        $batchOctAfterRevoke = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 10);
        $this->assertNotSame($fingerprintAfterApprove, $batchOctAfterRevoke->fingerprintFor($emp));
        $reviewOct2->refresh();
        $this->assertNull($reviewOct2->fingerprint);
        $this->assertSame('Ressalva mantida após revisão', $reviewOct2->reservation_notes);

        // 2) Virada de ANO (31/12/2026 19:00 -> 01/01/2027 07:00) com DEZEMBRO FECHADO e JANEIRO ABERTO
        $this->makeNightShift($emp, '2026-12-31 19:00:00', '2027-01-01 07:00:00', $schedule12);
        $this->recordPunch($emp, '2026-12-31 19:00:00', 'in');
        $exitPunchJan1 = $this->recordPunch($emp, '2027-01-01 07:00:00', 'out');

        // Conferir e fechar dezembro/2026 (janeiro/2027 permanece aberto!)
        $reviewAction->reviewEmployee($emp, 2026, 12, $this->admin);
        $closedDec = app(CloseMonthlyPeriodAction::class)->execute(2026, 12, $this->admin);
        $decHashBefore = $closedDec->snapshot_hash;

        // Tentar aprovar desconsideração da saída de 01/01/2027 07:00 (mês aberto!) vinculada ao plantão de 31/12/2026 (fechado!)
        $disregardJan1 = TreatmentEvent::create([
            'employee_id' => $emp->id,
            'requested_by' => $emp->user_id,
            'reference_punch_id' => $exitPunchJan1->id,
            'reference_source' => 'punch_event',
            'type' => TreatmentEventType::PunchDisregarded,
            'status' => TreatmentEventStatus::Pending,
            'effective_at' => Carbon::parse('2027-01-01 07:00:00', 'America/Maceio'),
            'reason_text' => 'Tentativa de desconsiderar saída de plantão fechado',
        ]);

        $this->assertThrows(
            fn () => app(ApproveTreatmentEventAction::class)->execute($disregardJan1, $this->admin, 'Teste bloqueio'),
            DomainException::class,
            '12/2026'
        );
        $this->assertSame(TreatmentEventStatus::Pending, $disregardJan1->fresh()->status);

        // Tentar cancelar/revogar também deve ser bloqueado enquanto 12/2026 estiver fechado.
        $this->assertThrows(
            fn () => app(CancelTreatmentEventAction::class)->execute($disregardJan1, $this->admin, 'Tentativa de cancelar com mês fechado'),
            DomainException::class,
            '12/2026'
        );

        // Snapshot e hash de dezembro/2026 permanecem intactos; marcações originais preservadas.
        $this->assertSame($decHashBefore, ClosedPeriod::findForPeriod(2026, 12)->snapshot_hash);
        $this->assertDatabaseHas('punch_events', ['id' => $exitPunchJan1->id]);
    }
}
