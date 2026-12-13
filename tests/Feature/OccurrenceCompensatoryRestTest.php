<?php

namespace Tests\Feature;

use App\Domain\Attendance\Services\MonthlyAttendanceReportService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TimeBankTransactionType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Domain\PTRP\Services\TimesheetJourneyService;
use App\Domain\Settlement\Enums\SettlementDischargeType;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\SettlementPolicyApprovalStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\AttendanceReviewStatus;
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
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkTimeSettlement;
use App\Models\WorkTimeSettlementDischarge;
use App\Models\WorkTimeSettlementPolicy;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OccurrenceCompensatoryRestTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Establishment $establishment;

    private Sector $sector;

    private User $admin;

    private User $manager;

    private WorkSchedule $schedule40h;

    private LaborRuleProfile $municipalProfile;

    private LaborRuleProfile $cltProfile;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura Municipal 10.3.5',
            'trade_name' => 'Prefeitura 10.3.5',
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

        $this->schedule40h = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM 40h',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
            'daily_tolerance_minutes' => 10,
            'tolerance_minutes' => 5,
        ], $this->admin);

        $rules = [
            'vacation' => 'suspend',
            'certificate' => 'justify',
            'partial_certificate' => 'justify',
            'certificate_period' => 'justify',
            'compensatory_rest' => 'offset',
            'health_leave' => 'justify',
            'administrative_leave' => 'suspend',
        ];

        $this->municipalProfile = LaborRuleProfile::create([
            'code' => 'MUN-1035-V1',
            'name' => 'Estatuto Municipal 10.3.5',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 1.035/2026',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => [
                'occurrence_rules' => $rules,
                'allowed_modalities' => ['standard', '12x36', '24x72'],
            ],
        ]);

        $this->cltProfile = LaborRuleProfile::create([
            'code' => 'CLT-1035-V1',
            'name' => 'CLT 10.3.5',
            'legal_regime' => LegalRegime::CLT,
            'legal_reference' => 'CLT + Acordo 10.3.5',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => [
                'occurrence_rules' => $rules,
                'allowed_modalities' => ['standard', '12x36'],
            ],
        ]);
    }

    private function makeEmployee(
        string $name,
        LegalRegime $regime = LegalRegime::MunicipalStatutory,
        ?WorkSchedule $schedule = null,
        ?WorkTimeSettlementPolicy $policy = null,
    ): Employee {
        $seq = $this->seq++;
        $user = User::factory()->create(['name' => $name, 'role' => UserRole::Employee]);
        $schedule ??= $this->schedule40h;
        $emp = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $this->sector->id,
            'work_schedule_id' => $schedule->id,
            'registration_number' => 'COMP-1035-'.$seq,
            'legal_regime' => $regime,
        ]);

        $profile = $regime === LegalRegime::CLT ? $this->cltProfile : $this->municipalProfile;
        $emp->laborRuleProfileAssignments()->create([
            'labor_rule_profile_id' => $profile->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $this->admin->id,
        ]);

        if ($policy !== null) {
            $policy->update(['employee_id' => $emp->id]);
        }

        return $emp->fresh(['user', 'sector.establishment', 'workSchedule']);
    }

    private function makePolicy(
        Employee $emp,
        SettlementModality $modality = SettlementModality::CumulativeBank,
        string $framework = 'Lei Municipal nº 1.035/2026 — Banco e Folgas Compensatórias',
        array $terms = ['max_months' => 6, 'allow_partial_time_off' => true],
        string $effectiveFrom = '2026-01-01',
        ?string $effectiveUntil = null,
    ): WorkTimeSettlementPolicy {
        return WorkTimeSettlementPolicy::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'legal_regime' => $emp->legal_regime,
            'name' => 'Política '.$modality->value.' '.$this->seq++,
            'modality' => $modality,
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'legal_framework' => $framework,
            'compensation_terms' => $terms,
            'approval_status' => SettlementPolicyApprovalStatus::Approved,
            'approved_by' => $this->admin->id,
            'approved_at' => now(),
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);
    }

    private function creditTimeBankAndSettlement(
        Employee $emp,
        int $bankMinutes,
        int $settlementMinutes,
        string $operationDate = '2026-10-01',
        string $referencePeriod = '2026-10',
        ?WorkTimeSettlementPolicy $policy = null,
        array $extraMetadata = [],
    ): WorkTimeSettlement {
        $account = TimeBankAccount::getOrCreateForEmployee($emp);
        if ($bankMinutes > 0) {
            TimeBankTransaction::create([
                'time_bank_account_id' => $account->id,
                'type' => TimeBankTransactionType::OvertimeCredit,
                'minutes' => $bankMinutes,
                'reference_date' => $operationDate,
                'description' => 'Crédito de banco para folga compensatória',
                'created_by' => $this->admin->id,
            ]);
        }

        $manager = app(WorkTimeSettlementManager::class);
        $settlement = $manager->createSettlement([
            'employee_id' => $emp->id,
            'settlement_policy_id' => $policy?->id,
            'reference_period' => $referencePeriod,
            'minutes' => $settlementMinutes,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::TimeBankBalance,
            'operation_date' => $operationDate,
            'justification' => 'Crédito autorizado para folga compensatória',
            'idempotency_key' => 'set-'.$this->seq++,
        ], $this->admin);
        $manager->approveSettlement($settlement, $this->admin);

        if ($extraMetadata !== []) {
            $settlement->refresh();
            $settlement->update(['metadata' => array_merge($settlement->metadata ?? [], $extraMetadata)]);
        }

        return $settlement->fresh();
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

    public function test_full_day_compensatory_rest_consumes_credit_once_without_double_debit_and_revocation_restores_balance(): void
    {
        $emp = $this->makeEmployee('Servidor Folga Integral');
        $policy = $this->makePolicy($emp);
        $settlement = $this->creditTimeBankAndSettlement($emp, 480, 480, '2026-10-01', '2026-10', $policy);
        $account = TimeBankAccount::where('employee_id', $emp->id)->firstOrFail();

        // Conferência prévia com ressalva em outubro para validar preservação na invalidação
        $reviewAction = app(ReviewMonthlyAttendanceAction::class);
        $reviewAction->reviewEmployee($emp, 2026, 10, $this->manager, 'Ressalva de outubro preservada');

        $occService = app(EmployeeOccurrenceService::class);
        $req = $occService->request($emp->user, $emp->id, 'comp-req-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-05',
            'until' => '2026-10-05',
            'source' => $settlement->id,
            'act' => 'PORTARIA-FOLGA-01',
            'reason' => 'Gozo integral de banco autorizado',
        ]);

        // Pendente: não debita banco nem executa quitação
        $this->assertSame('pending', $req['status']);
        $this->assertSame($settlement->id, $req['work_time_settlement_id']);
        $this->assertSame(480, $req['compensated_minutes']);
        $this->assertSame(480, $account->currentBalance());
        $this->assertSame(WorkTimeSettlementStatus::Approved, $settlement->fresh()->status);
        $this->assertDatabaseCount('work_time_settlement_discharges', 0);

        // Aprovação atômica: executa quitação única + 1 débito no banco
        $approved = $occService->approve($this->admin, $emp->id, $req['id'], 1, 'comp-app-1', 'Autorizado conforme saldo');
        $this->assertSame('approved', $approved['status']);
        $this->assertSame(WorkTimeSettlementStatus::Executed, $settlement->fresh()->status);
        $this->assertSame(0, $account->currentBalance());
        $this->assertDatabaseCount('work_time_settlement_discharges', 1);
        $discharge = WorkTimeSettlementDischarge::where('work_time_settlement_id', $settlement->id)->firstOrFail();
        $this->assertSame(SettlementDischargeType::TimeOffEnjoyed, $discharge->discharge_type);
        $this->assertSame(480, $discharge->minutes);
        $this->assertSame($req['id'], $discharge->metadata['employee_occurrence_id']);

        // Apuração direta e em lote: P=480, S=0, T=0, J=0, G=480, falta=0, bruto=0, funcional=0, sem débito duplicado
        $calc = app(CalculateDailyJourneyAction::class);
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 10);
        $date = Carbon::parse('2026-10-05', 'America/Fortaleza');
        foreach ([$calc->execute($emp, $date), $batch->journeyFor($emp, $date)] as $j) {
            $this->assertFalse($j->occurrenceConflict);
            $this->assertSame(480, $j->originalScheduledMinutes);
            $this->assertSame(0, $j->scheduledMinutes);
            $this->assertSame(0, $j->workedMinutes);
            $this->assertSame(0, $j->justifiedMinutes);
            $this->assertSame(480, $j->compensatedMinutes);
            $this->assertSame(0, $j->absenceMinutes);
            $this->assertSame(0, $j->grossBalanceMinutes());
            $this->assertSame(0, $j->functionalBalanceMinutes());
            $this->assertSame(0, $j->bankDebitMinutes);
            $this->assertSame(0, $j->bankCreditMinutes);
            $this->assertFalse($j->isPendingSettlement);
        }

        // Conferência invalidada preservando ressalva
        $review = $emp->monthlyAttendanceReviews()->where('year', 2026)->where('month', 10)->firstOrFail();
        $this->assertNull($review->fingerprint);
        $this->assertSame('Ressalva de outubro preservada', $review->reservation_notes);
        $this->assertSame(AttendanceReviewStatus::ReviewedWithReservation, $review->status);

        // Revogação atômica em competência aberta: estorna settlement, restitui banco (480) e restaura obrigação na data
        $revoked = $occService->revoke($this->admin, $emp->id, $req['id'], 2, 'comp-rev-1', 'Convocação extraordinária');
        $this->assertSame('revoked', $revoked['status']);
        $this->assertSame(WorkTimeSettlementStatus::Reversed, $settlement->fresh()->status);
        $this->assertSame(480, $account->currentBalance());
        $this->assertSame(1, WorkTimeSettlement::where('reversal_of_id', $settlement->id)->count());

        $afterRevoke = $calc->execute($emp, $date);
        $this->assertFalse($afterRevoke->occurrenceConflict);
        $this->assertSame(480, $afterRevoke->scheduledMinutes);
        $this->assertSame(0, $afterRevoke->compensatedMinutes);
        $this->assertSame(480, $afterRevoke->absenceMinutes);
    }

    public function test_partial_compensatory_rest_windowed_and_unwindowed_preserves_residual_and_blocks_artificial_credits(): void
    {
        $emp = $this->makeEmployee('Servidor Folga Parcial', LegalRegime::CLT);
        $policy = $this->makePolicy($emp, SettlementModality::CumulativeBank, 'Acordo Coletivo CLT 2026');
        $occService = app(EmployeeOccurrenceService::class);
        $calc = app(CalculateDailyJourneyAction::class);

        // Caso A: Parcial com janela 15:00–17:00 (G=120), trabalho 08:00–12:00 + 13:00–15:00 (T=360) -> S=360, saldo=0
        $setA = $this->creditTimeBankAndSettlement($emp, 360, 120, '2026-10-01', '2026-10', $policy);
        $this->punchPairs($emp, '2026-10-05', [['08:00', '12:00'], ['13:00', '15:00']]);
        $reqA = $occService->request($emp->user, $emp->id, 'part-a', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-05',
            'until' => '2026-10-05',
            'start' => '15:00',
            'end' => '17:00',
            'source' => $setA->id,
            'act' => 'ATO-PARCIAL-A',
            'reason' => 'Saída compensatória 15h-17h',
        ]);
        $occService->approve($this->admin, $emp->id, $reqA['id'], 1, 'part-a-ok', 'Aprovado');
        $a = $calc->execute($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertFalse($a->occurrenceConflict);
        $this->assertSame(480, $a->originalScheduledMinutes);
        $this->assertSame(360, $a->scheduledMinutes);
        $this->assertSame(360, $a->workedMinutes);
        $this->assertSame(120, $a->compensatedMinutes);
        $this->assertSame(0, $a->justifiedMinutes);
        $this->assertSame(0, $a->lateMinutes);
        $this->assertSame(0, $a->absenceMinutes);
        $this->assertSame(0, $a->grossBalanceMinutes());
        $this->assertSame(0, $a->functionalBalanceMinutes());
        $this->assertSame(0, $a->bankCreditMinutes);
        $this->assertSame(0, $a->bankDebitMinutes);

        // Caso B: Parcial sem janela (G=120), trabalho 08:00–12:00 + 13:00–14:00 (T=300) -> S=360, atraso residual=60
        $setB = $this->creditTimeBankAndSettlement($emp, 0, 120, '2026-10-01', '2026-10', $policy);
        $this->punchPairs($emp, '2026-10-06', [['08:00', '12:00'], ['13:00', '14:00']]);
        $reqB = $occService->request($emp->user, $emp->id, 'part-b', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-06',
            'until' => '2026-10-06',
            'source' => $setB->id,
            'act' => 'ATO-PARCIAL-B',
            'reason' => 'Gozo parcial 2h',
        ]);
        $occService->approve($this->admin, $emp->id, $reqB['id'], 1, 'part-b-ok', 'Aprovado');
        $b = $calc->execute($emp, Carbon::parse('2026-10-06', 'America/Fortaleza'));
        $this->assertFalse($b->occurrenceConflict);
        $this->assertSame(360, $b->scheduledMinutes);
        $this->assertSame(300, $b->workedMinutes);
        $this->assertSame(120, $b->compensatedMinutes);
        $this->assertSame(60, $b->lateMinutes);
        $this->assertSame(0, $b->absenceMinutes);
        $this->assertSame(-60, $b->grossBalanceMinutes());
        $this->assertSame(-60, $b->functionalBalanceMinutes());

        // Caso C: Trabalho posterior durante a janela da folga (15:05–17:00) gera conflito sem crédito artificial
        $this->punchPairs($emp, '2026-10-05', [['15:05', '17:00']]);
        $c = $calc->execute($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
        $this->assertTrue($c->occurrenceConflict);
        $this->assertSame(475, $c->workedMinutes);
        $this->assertSame(0, $c->compensatedMinutes);
        $this->assertSame(0, $c->bankCreditMinutes);
        $this->assertNull($c->functionalBalanceMinutes());
        $this->assertTrue($c->isPendingSettlement);

        // Caso D: Política que veda gozo parcial (allow_partial_time_off = false) rejeita G < P
        $empNoPartial = $this->makeEmployee('Servidor Sem Parcial', LegalRegime::MunicipalStatutory);
        $noPartialPolicy = $this->makePolicy(
            $empNoPartial,
            SettlementModality::CumulativeBank,
            'Lei Municipal nº 2.000/2026',
            ['max_months' => 6, 'allow_partial_time_off' => false]
        );
        $setPartialBlocked = $this->creditTimeBankAndSettlement($empNoPartial, 240, 120, '2026-10-01', '2026-10', $noPartialPolicy);
        $reqBlocked = $occService->request($empNoPartial->user, $empNoPartial->id, 'no-part', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-07',
            'until' => '2026-10-07',
            'source' => $setPartialBlocked->id,
            'act' => 'ATO-PARCIAL-VEDADO',
            'reason' => 'Tentativa parcial não autorizada',
        ]);
        $this->assertThrows(
            fn () => $occService->approve($this->admin, $empNoPartial->id, $reqBlocked['id'], 1, 'no-part-app', 'Teste'),
            DomainException::class,
            'não autoriza gozo parcial'
        );
    }

    public function test_blocks_insufficient_balance_expired_credit_duplicate_use_day_off_and_unconfigured_municipal_regime(): void
    {
        $occService = app(EmployeeOccurrenceService::class);

        // 1. Estatutário municipal SEM política estatutária configurada: nunca presume autorização de compensação
        $unauthEmp = $this->makeEmployee('Servidor Sem Política');
        $unauthSet = $this->creditTimeBankAndSettlement($unauthEmp, 480, 480, '2026-10-01', '2026-10');
        $unauthReq = $occService->request($unauthEmp->user, $unauthEmp->id, 'unauth-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-05',
            'until' => '2026-10-05',
            'source' => $unauthSet->id,
            'act' => 'ATO-SEM-POL',
            'reason' => 'Sem norma de compensação',
        ]);
        $this->assertContains('compensatory_policy_invalid', $unauthReq['warnings']);
        $this->assertThrows(
            fn () => $occService->approve($this->admin, $unauthEmp->id, $unauthReq['id'], 1, 'unauth-app', 'Teste'),
            DomainException::class
        );

        // 2. Saldo insuficiente após criação do settlement
        $emp = $this->makeEmployee('Servidor Restrições');
        $policy = $this->makePolicy($emp, SettlementModality::CumulativeBank, 'Lei Municipal nº 3.000/2026', ['max_months' => 6]);
        $setInsuf = $this->creditTimeBankAndSettlement($emp, 480, 480, '2026-10-01', '2026-10', $policy);
        // Reduz saldo no ledger para 240 antes da aprovação
        $account = TimeBankAccount::where('employee_id', $emp->id)->firstOrFail();
        TimeBankTransaction::create([
            'time_bank_account_id' => $account->id,
            'type' => TimeBankTransactionType::CompensationDebit,
            'minutes' => -240,
            'reference_date' => '2026-10-02',
            'description' => 'Consumo externo',
            'created_by' => $this->admin->id,
        ]);
        $reqInsuf = $occService->request($emp->user, $emp->id, 'insuf-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-05',
            'until' => '2026-10-05',
            'source' => $setInsuf->id,
            'act' => 'ATO-INSUF',
            'reason' => 'Saldo insuficiente',
        ]);
        $this->assertContains('compensatory_insufficient_balance', $reqInsuf['warnings']);
        $this->assertThrows(
            fn () => $occService->approve($this->admin, $emp->id, $reqInsuf['id'], 1, 'insuf-app', 'Teste'),
            DomainException::class
        );
        $occService->cancel($emp->user, $emp->id, $reqInsuf['id'], 1, 'insuf-can', 'Cancelamento');

        // 3. Crédito expirado (max_months = 6: operation_date 2026-01-10 -> vencido em 2026-10-05)
        TimeBankTransaction::create([
            'time_bank_account_id' => $account->id,
            'type' => TimeBankTransactionType::OvertimeCredit,
            'minutes' => 960,
            'reference_date' => '2026-01-10',
            'description' => 'Crédito antigo',
            'created_by' => $this->admin->id,
        ]);
        $setExpired = $this->creditTimeBankAndSettlement($emp, 0, 480, '2026-01-10', '2026-01', $policy);
        $reqExp = $occService->request($emp->user, $emp->id, 'exp-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-06',
            'until' => '2026-10-06',
            'source' => $setExpired->id,
            'act' => 'ATO-EXP',
            'reason' => 'Crédito vencido',
        ]);
        $this->assertContains('compensatory_expired', $reqExp['warnings']);
        $this->assertThrows(
            fn () => $occService->approve($this->admin, $emp->id, $reqExp['id'], 1, 'exp-app', 'Teste'),
            DomainException::class
        );
        $occService->cancel($emp->user, $emp->id, $reqExp['id'], 1, 'exp-can', 'Cancelamento');

        // 4. Duplicidade de utilização do mesmo crédito + liberação após cancelamento de pendência
        $setDup = $this->creditTimeBankAndSettlement($emp, 0, 240, '2026-10-01', '2026-10', $policy);
        $reqDup1 = $occService->request($emp->user, $emp->id, 'dup-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-07',
            'until' => '2026-10-07',
            'source' => $setDup->id,
            'act' => 'ATO-DUP-1',
            'reason' => 'Primeira reserva',
        ]);
        $reqDup2 = $occService->request($emp->user, $emp->id, 'dup-2', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-08',
            'until' => '2026-10-08',
            'source' => $setDup->id,
            'act' => 'ATO-DUP-2',
            'reason' => 'Segunda reserva duplicada',
        ]);
        $this->assertContains('compensatory_duplicate', $reqDup2['warnings']);
        $this->assertThrows(
            fn () => $occService->approve($this->admin, $emp->id, $reqDup2['id'], 1, 'dup-2-app', 'Teste'),
            DomainException::class
        );
        // Cancelando a segunda, a primeira aprova normalmente e impede reutilização futura
        $occService->cancel($emp->user, $emp->id, $reqDup2['id'], 1, 'dup-2-can', 'Desistência');
        $this->assertSame('approved', $occService->approve($this->admin, $emp->id, $reqDup1['id'], 1, 'dup-1-app', 'Aprovado')['status']);

        // 5. Repouso/feriado sem jornada prevista (P=0) bloqueia consumo de crédito
        CalendarEvent::create([
            'name' => 'Feriado Municipal',
            'event_date' => '2026-10-12',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
            'created_by' => $this->admin->id,
        ]);
        $setHol = $this->creditTimeBankAndSettlement($emp, 240, 240, '2026-10-01', '2026-10', $policy);
        $reqHol = $occService->request($emp->user, $emp->id, 'hol-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-12',
            'until' => '2026-10-12',
            'source' => $setHol->id,
            'act' => 'ATO-FERIADO',
            'reason' => 'Tentativa em feriado',
        ]);
        $this->assertContains('compensatory_schedule_mismatch', $reqHol['warnings']);
        $this->assertThrows(
            fn () => $occService->approve($this->admin, $emp->id, $reqHol['id'], 1, 'hol-app', 'Teste'),
            DomainException::class
        );

        // 6. Folga de escala (schedule_rest) permanece separada e proibida em employee_occurrences
        $this->assertThrows(
            fn () => $occService->request($emp->user, $emp->id, 'sr-blocked', [
                'type' => 'schedule_rest',
                'from' => '2026-10-09',
                'until' => '2026-10-09',
                'reason' => 'Folga de escala não é ocorrência compensatória',
            ]),
            ValidationException::class
        );
    }

    public function test_compensatory_rest_on_12x36_night_shift_and_authorized_24x72_shift_without_cancelling_shifts(): void
    {
        $scheduleAction = app(ConfigureWorkScheduleAction::class);
        $shift12 = $scheduleAction->createShift12h([
            'name' => 'Plantão 12x36 Noturno Comp',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-10',
            'is_night_shift' => true,
        ], $this->admin);
        $nurse = $this->makeEmployee('Enfermeira 12x36 Comp', LegalRegime::MunicipalStatutory, $shift12);
        // Política TimeOff exclusiva (sem ledger de banco de horas -> não cria transação artificial no banco!)
        $timeOffPolicy = $this->makePolicy($nurse, SettlementModality::TimeOff, 'Lei Municipal Saúde 12x36/2026', ['max_months' => 6]);

        $shiftRow12 = ShiftAssignment::create([
            'employee_id' => $nurse->id,
            'work_schedule_id' => $shift12->id,
            'start_at_local' => '2026-10-10 19:00:00',
            'end_at_local' => '2026-10-11 07:00:00',
            'start_at_utc' => '2026-10-10 22:00:00',
            'end_at_utc' => '2026-10-11 10:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::Shift12x36,
            'status' => 'scheduled',
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 60,
            'expected_work_minutes' => 660,
        ]);

        // Crédito de 660 min proveniente de discrepância/extra anterior autorizado (TimeOff sem banco)
        $manager = app(WorkTimeSettlementManager::class);
        $set12 = $manager->createSettlement([
            'employee_id' => $nurse->id,
            'settlement_policy_id' => $timeOffPolicy->id,
            'reference_period' => '2026-10',
            'minutes' => 660,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::AdministrativeDiscrepancy,
            'origin_identifier' => 'PLANTAO-EXTRA-01',
            'operation_date' => '2026-10-01',
            'justification' => 'Plantão extra homologado para folga',
            'idempotency_key' => 'set-12-comp',
        ], $this->admin);
        $manager->approveSettlement($set12, $this->admin);

        $occService = app(EmployeeOccurrenceService::class);
        $req12 = $occService->request($nurse->user, $nurse->id, 'comp-12', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-10',
            'until' => '2026-10-10',
            'source' => $set12->id,
            'act' => 'PORTARIA-12X36',
            'reason' => 'Folga compensatória de plantão noturno',
        ]);
        $occService->approve($this->admin, $nurse->id, $req12['id'], 1, 'comp-12-app', 'Aprovado');

        $j12 = app(CalculateDailyJourneyAction::class)->execute($nurse, Carbon::parse('2026-10-10', 'America/Fortaleza'));
        $this->assertFalse($j12->occurrenceConflict);
        $this->assertSame(660, $j12->originalScheduledMinutes);
        $this->assertSame(0, $j12->scheduledMinutes);
        $this->assertSame(660, $j12->compensatedMinutes);
        $this->assertSame(0, $j12->absenceMinutes);
        $this->assertSame(0, $j12->functionalBalanceMinutes());
        $this->assertSame('scheduled', $shiftRow12->fresh()->status->value); // Plantão preservado, nunca cancelado!
        $this->assertDatabaseCount('time_bank_transactions', 0); // Política TimeOff não inventa débito no banco!

        // 24x72 autorizado com folga parcial (G=240, trabalho 07:00 -> 03:00 = 1200, S=1200)
        $shift24 = $scheduleAction->createShift24h([
            'name' => 'Plantão 24x72 Comp',
            'start_time' => '07:00',
            'anchor_date' => '2026-10-20',
            'allowed_legal_regimes' => [LegalRegime::MunicipalStatutory->value],
            'legal_authorization_reference' => 'Lei Municipal 24x72',
        ], $this->admin);
        $samu = $this->makeEmployee('Médico 24x72 Comp', LegalRegime::MunicipalStatutory, $shift24);
        $samuPolicy = $this->makePolicy($samu, SettlementModality::TimeOff, 'Lei Municipal SAMU 2026', ['max_months' => 6, 'allow_partial_time_off' => true]);
        $shiftRow24 = ShiftAssignment::create([
            'employee_id' => $samu->id,
            'work_schedule_id' => $shift24->id,
            'start_at_local' => '2026-10-20 07:00:00',
            'end_at_local' => '2026-10-21 07:00:00',
            'start_at_utc' => '2026-10-20 10:00:00',
            'end_at_utc' => '2026-10-21 10:00:00',
            'timezone' => 'America/Fortaleza',
            'shift_type' => ShiftType::Shift24x72,
            'status' => 'scheduled',
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 1440,
        ]);
        $this->recordPunch($samu, '2026-10-20 07:00:00', 'in');
        $this->recordPunch($samu, '2026-10-21 03:00:00', 'out');

        $set24 = $manager->createSettlement([
            'employee_id' => $samu->id,
            'settlement_policy_id' => $samuPolicy->id,
            'reference_period' => '2026-10',
            'minutes' => 240,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::AdministrativeDiscrepancy,
            'origin_identifier' => 'SAMU-EXTRA-01',
            'operation_date' => '2026-10-01',
            'justification' => 'Compensação parcial 4h SAMU',
            'idempotency_key' => 'set-24-comp',
        ], $this->admin);
        $manager->approveSettlement($set24, $this->admin);

        $req24 = $occService->request($samu->user, $samu->id, 'comp-24', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-20',
            'until' => '2026-10-20',
            'source' => $set24->id,
            'act' => 'PORTARIA-24X72',
            'reason' => 'Redução compensatória 4h no plantão',
        ]);
        $occService->approve($this->admin, $samu->id, $req24['id'], 1, 'comp-24-app', 'Aprovado');

        $j24 = app(CalculateDailyJourneyAction::class)->execute($samu, Carbon::parse('2026-10-20', 'America/Fortaleza'));
        $this->assertFalse($j24->occurrenceConflict);
        $this->assertSame(1440, $j24->originalScheduledMinutes);
        $this->assertSame(1200, $j24->scheduledMinutes);
        $this->assertSame(1200, $j24->workedMinutes);
        $this->assertSame(240, $j24->compensatedMinutes);
        $this->assertSame(0, $j24->functionalBalanceMinutes());
        $this->assertSame('scheduled', $shiftRow24->fresh()->status->value);
    }

    public function test_parity_across_outputs_closed_period_protection_snapshots_privacy_and_module_block(): void
    {
        $emp = $this->makeEmployee('Servidor Paridade Comp');
        $policy = $this->makePolicy($emp);
        $setOct = $this->creditTimeBankAndSettlement($emp, 960, 480, '2026-10-01', '2026-10', $policy);
        $setNov = $this->creditTimeBankAndSettlement($emp, 0, 480, '2026-10-15', '2026-10', $policy);

        // Trabalha todos os dias úteis de outubro exceto 05/10 (folga compensatória integral)
        for ($d = 1; $d <= 31; $d++) {
            $dt = Carbon::createFromDate(2026, 10, $d, 'America/Fortaleza');
            if ($dt->isWeekday() && $d !== 5) {
                $this->punchPairs($emp, $dt->format('Y-m-d'), [['08:00', '12:00'], ['13:00', '17:00']]);
            }
        }

        $occService = app(EmployeeOccurrenceService::class);
        $reqOct = $occService->request($emp->user, $emp->id, 'par-oct', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-05',
            'until' => '2026-10-05',
            'source' => $setOct->id,
            'act' => 'PORTARIA-PARIDADE',
            'reason' => 'MOTIVO-PRIVADO-1035',
        ]);
        $occService->approve($this->admin, $emp->id, $reqOct['id'], 1, 'par-oct-app', 'Aprovado');

        // 22 dias úteis em out/2026 = 10.560 min originais; 1 dia compensado (480) -> S=10.080, T=10.080, saldo=0
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$emp]), 2026, 10);
        $review = app(MonthlyAttendanceReviewService::class)->resolveEmployeeReviewData($emp, 2026, 10, $batch);
        $this->assertSame(10560, $review['original_scheduled_minutes']);
        $this->assertSame(10080, $review['scheduled_minutes']);
        $this->assertSame(480, $review['compensated_minutes']);
        $this->assertSame(10080, $review['worked_minutes']);
        $this->assertSame(0, $review['absence_minutes']);
        $this->assertSame(0, $review['balance_minutes']);
        $this->assertSame(0, $review['functional_balance_minutes']);

        $reportService = app(MonthlyAttendanceReportService::class);
        $reportOpen = $reportService->getReportData(2026, 10, $this->admin);
        $rowOpen = collect($reportOpen['rows'])->firstWhere('employee_id', $emp->id);
        $this->assertSame(10560, $rowOpen['original_scheduled_minutes']);
        $this->assertSame(10080, $rowOpen['scheduled_minutes']);
        $this->assertSame(480, $rowOpen['compensated_minutes']);
        $this->assertSame(0, $rowOpen['balance_minutes']);
        $this->assertSame(0, $rowOpen['functional_balance_minutes']);

        $tsOpen = app(TimesheetJourneyService::class)->resolveMonthData($emp->user, 2026, 10);
        $this->assertSame(480, $tsOpen['daysCalculated']['2026-10-05']['compensated_minutes']);
        $this->assertSame(0, $tsOpen['daysCalculated']['2026-10-05']['scheduled_minutes']);
        $this->assertFalse($tsOpen['daysCalculated']['2026-10-05']['is_day_off']);

        // Conferir e fechar outubro/2026
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 10, $this->admin);
        app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->admin);

        $closed = ClosedPeriod::findForPeriod(2026, 10);
        $snapshot = ClosedPeriodEmployeeSnapshot::where('closed_period_id', $closed->id)
            ->where('employee_id', $emp->id)
            ->firstOrFail();

        $this->assertCount(1, $snapshot->occurrence_snapshot);
        $this->assertTrue($snapshot->occurrence_snapshot[0]['compensatory']);
        $this->assertSame(480, $snapshot->occurrence_snapshot[0]['compensated_minutes']);
        $this->assertSame($setOct->id, $snapshot->occurrence_snapshot[0]['work_time_settlement_id']);
        $this->assertNotNull($snapshot->occurrence_snapshot[0]['discharge_id']);
        $this->assertStringNotContainsString('MOTIVO-PRIVADO-1035', json_encode($snapshot->toArray()));

        // Paridade fechado: relatório + espelho + CSV
        $reportClosed = $reportService->getReportData(2026, 10, $this->admin);
        $rowClosed = collect($reportClosed['rows'])->firstWhere('employee_id', $emp->id);
        $this->assertSame(10560, $rowClosed['original_scheduled_minutes']);
        $this->assertSame(10080, $rowClosed['scheduled_minutes']);
        $this->assertSame(480, $rowClosed['compensated_minutes']);
        $this->assertSame(0, $rowClosed['functional_balance_minutes']);

        $tsClosed = app(TimesheetJourneyService::class)->resolveMonthData($emp->user, 2026, 10);
        $this->assertSame(480, $tsClosed['daysCalculated']['2026-10-05']['compensated_minutes']);
        $this->assertFalse($tsClosed['daysCalculated']['2026-10-05']['is_day_off']);

        $csv = $this->actingAs($this->admin)->get('/admin/reports/consolidated-csv?year=2026&month=10')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('MOTIVO-PRIVADO-1035', $csv);

        // Competência fechada bloqueia revogação em out/2026
        $this->assertThrows(
            fn () => $occService->revoke($this->admin, $emp->id, $reqOct['id'], 2, 'rev-closed', 'Tentativa em fechado'),
            DomainException::class,
            'Competência fechada (10/2026)'
        );

        // Gozo em novembro (aberto) usando crédito imutável originado em outubro (fechado) É PERMITIDO sem alterar outubro!
        $reqNov = $occService->request($emp->user, $emp->id, 'par-nov', [
            'type' => 'compensatory_rest',
            'from' => '2026-11-05',
            'until' => '2026-11-05',
            'source' => $setNov->id,
            'act' => 'PORTARIA-NOV',
            'reason' => 'Gozo em novembro com crédito de outubro fechado',
        ]);
        $appNov = $occService->approve($this->admin, $emp->id, $reqNov['id'], 1, 'par-nov-app', 'Aprovado em novembro');
        $this->assertSame('approved', $appNov['status']);

        // Módulo operacional permanece bloqueado em produção até validação final (10.5)
        $this->assertFalse((bool) config('occurrences.ui_enabled'));
        $this->actingAs($this->admin)->get('/admin/occurrences')->assertNotFound();
        $this->assertFalse(Route::has('occurrences.index'));
    }
}
