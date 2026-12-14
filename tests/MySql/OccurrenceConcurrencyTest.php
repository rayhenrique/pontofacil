<?php

namespace Tests\MySql;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TimeBankTransactionType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\SettlementPolicyApprovalStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\WorkSchedule\Actions\AssignWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\GenerateCyclicShiftsAction;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkTimeSettlement;
use App\Models\WorkTimeSettlementPolicy;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Duas sessões reais sobre uma instalação descartável. */
class OccurrenceConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', DB::connection()->getDatabaseName());
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]));
        CurrentCompany::clear();
    }

    public function test_competing_writes_and_month_close_serialize_without_company_contention_between_employees(): void
    {
        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());
        $engines = $main->select(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?, ?, ?)',
            ['companies', 'employees', 'employee_occurrences', 'employee_occurrence_revisions', 'closed_periods', 'closed_period_employee_snapshots']
        );
        $this->assertCount(6, $engines);
        foreach ($engines as $table) {
            $this->assertSame('InnoDB', $table->ENGINE);
        }

        CurrentCompany::clear();
        CurrentCompany::get();
        $sector = Sector::create(['name' => 'Teste de concorrência', 'establishment_id' => CurrentCompany::defaultEstablishment()->id]);
        $actorA = User::factory()->create(['role' => UserRole::Employee]);
        $actorB = User::factory()->create(['role' => UserRole::Employee]);
        $employeeA = Employee::create([
            'sector_id' => $sector->id,
            'registration_number' => 'LOCK-A-1033',
            'user_id' => $actorA->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $employeeB = Employee::create([
            'sector_id' => $sector->id,
            'registration_number' => 'LOCK-B-1033',
            'user_id' => $actorB->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $service = app(EmployeeOccurrenceService::class);
        $requestA = [$actorA, $employeeA->id, 'original-a', ['type' => 'health_leave', 'from' => '2026-10-01', 'until' => '2026-10-10', 'reason' => 'Teste A']];
        $requestB = [$actorB, $employeeB->id, 'original-b', ['type' => 'health_leave', 'from' => '2026-10-01', 'until' => '2026-10-10', 'reason' => 'Teste B']];

        config()->set('database.connections.occurrence_contender', config('database.connections.mysql'));
        $other = DB::connection('occurrence_contender');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->assertNotSame($main->selectOne('SELECT CONNECTION_ID() as id')->id, $other->selectOne('SELECT CONNECTION_ID() as id')->id);
        $this->assertSame($main->getDatabaseName(), $other->getDatabaseName());

        try {
            // 1. Trava exclusiva do fechamento (Company::lockForUpdate) bloqueia ocorrência (Company::sharedLock)
            $main->beginTransaction();
            Company::query()->orderBy('id')->lockForUpdate()->firstOrFail();
            $this->expectBlocked(fn () => $service->request(...$requestA));
            $main->rollBack();

            // 2. Trava exclusiva no mesmo vínculo serializa escritas do mesmo servidor
            $main->beginTransaction();
            $main->table('employees')->where('id', $employeeA->id)->lockForUpdate()->first();
            $this->expectBlocked(fn () => $service->request(...$requestA));
            $main->rollBack();

            // 3. Ocorrência em aberto no servidor A (Company::sharedLock + Employee A X-lock):
            //    - bloqueia segunda escrita no mesmo servidor A;
            //    - bloqueia fechamento (Company::lockForUpdate);
            //    - NÃO bloqueia escrita simultânea no servidor B (eliminação da contenção por empresa!).
            $main->beginTransaction();
            $firstA = $service->request(...$requestA);
            $this->expectBlocked(fn () => $service->request(...$requestA));
            $this->expectBlocked(fn () => DB::transaction(fn () => Company::query()->orderBy('id')->lockForUpdate()->firstOrFail()));

            DB::setDefaultConnection('occurrence_contender');
            $firstB = $service->request(...$requestB);
            DB::setDefaultConnection('mysql');
            $this->assertSame('pending', $firstB['status']);
            $main->commit();

            // 4. Replay idempotente na segunda conexão devolve mesmo protocolo
            DB::setDefaultConnection('occurrence_contender');
            $this->assertSame($firstA, $service->request(...$requestA));
            DB::setDefaultConnection('mysql');

            // 5. Edição concorrente com cancelamento serializa e rejeita versão desatualizada
            $cancel = fn () => $service->cancel($actorA, $employeeA->id, $firstA['id'], 1, 'cancel-a', 'Desistência');
            $main->beginTransaction();
            $main->table('employee_occurrences')->where('id', $firstA['id'])->lockForUpdate()->first();
            $this->expectBlocked($cancel);
            $main->rollBack();

            $main->beginTransaction();
            $service->updatePending($actorA, $employeeA->id, $firstA['id'], 1, 'edit-a', 'Retificação', $requestA[3]);
            $this->expectBlocked($cancel);
            $main->commit();

            DB::setDefaultConnection('occurrence_contender');
            $this->assertThrows($cancel, DomainException::class, 'Versão');
            $this->assertSame(1, $other->table('employee_occurrences')->where('employee_id', $employeeA->id)->count());
            $this->assertSame(2, $other->table('employee_occurrence_revisions')->where('employee_id', $employeeA->id)->count());
            $this->assertSame(1, $other->table('employee_occurrences')->where('employee_id', $employeeB->id)->count());
        } finally {
            DB::setDefaultConnection('mysql');
            if ($main->transactionLevel()) {
                $main->rollBack();
            }
            DB::purge('occurrence_contender');
            CurrentCompany::clear();
        }
    }

    public function test_schedule_and_shift_locks_are_compatible_with_company_close_and_employee_occurrences(): void
    {
        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());

        CurrentCompany::clear();
        CurrentCompany::get();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $sector = Sector::create(['name' => 'Escalas Concorrência', 'establishment_id' => CurrentCompany::defaultEstablishment()->id]);
        $userA = User::factory()->create(['role' => UserRole::Employee]);
        $userB = User::factory()->create(['role' => UserRole::Employee]);
        $empA = Employee::create([
            'sector_id' => $sector->id,
            'registration_number' => 'SCH-LOCK-A',
            'user_id' => $userA->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $empB = Employee::create([
            'sector_id' => $sector->id,
            'registration_number' => 'SCH-LOCK-B',
            'user_id' => $userB->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);

        $schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM Concorrência',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $admin);

        $shiftSchedule = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => '12x36 Concorrência',
            'start_time' => '07:00',
            'end_time' => '19:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-01',
            'is_night_shift' => false,
        ], $admin);

        $profile = LaborRuleProfile::create([
            'code' => 'MUN-CONC-1034',
            'name' => 'Estatuto Concorrência 10.3.4',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal Concorrência',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => ['allowed_modalities' => ['standard', '12x36']],
        ]);
        foreach ([$empA, $empB] as $e) {
            $e->laborRuleProfileAssignments()->create([
                'labor_rule_profile_id' => $profile->id,
                'effective_from' => '2026-01-01',
                'assigned_by' => $admin->id,
            ]);
        }

        config()->set('database.connections.occurrence_contender', config('database.connections.mysql'));
        $other = DB::connection('occurrence_contender');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            // 1. Fechamento (Company X-lock) serializa AssignWorkScheduleAction e GenerateCyclicShiftsAction
            $main->beginTransaction();
            Company::query()->orderBy('id')->lockForUpdate()->firstOrFail();
            $this->expectBlocked(fn () => app(AssignWorkScheduleAction::class)->execute(Employee::findOrFail($empA->id), WorkSchedule::findOrFail($schedule->id), '2026-10-01', null, 'Concorrência', User::findOrFail($admin->id)));
            $this->expectBlocked(fn () => app(GenerateCyclicShiftsAction::class)->execute(Employee::findOrFail($empA->id), WorkSchedule::findOrFail($shiftSchedule->id), '2026-10-01', '2026-10-01', '2026-10-05', 'America/Fortaleza', User::findOrFail($admin->id)));
            $main->rollBack();

            // 2. Ocorrência em aberto no servidor A (Company S-lock + Employee A X-lock) bloqueia escala de A,
            //    mas permite geração de escala/plantões simultânea para o servidor B sem contenção nem deadlock!
            $main->beginTransaction();
            app(EmployeeOccurrenceService::class)->request($userA, $empA->id, 'sch-occ-a', [
                'type' => 'health_leave', 'from' => '2026-10-01', 'until' => '2026-10-05', 'reason' => 'Teste trava cruzada',
            ]);
            $this->expectBlocked(fn () => app(AssignWorkScheduleAction::class)->execute(Employee::findOrFail($empA->id), WorkSchedule::findOrFail($schedule->id), '2026-10-01', null, 'Concorrência', User::findOrFail($admin->id)));

            DB::setDefaultConnection('occurrence_contender');
            $empBOther = Employee::findOrFail($empB->id);
            $adminOther = User::findOrFail($admin->id);
            $assignedB = app(AssignWorkScheduleAction::class)->execute($empBOther, WorkSchedule::findOrFail($schedule->id), '2026-10-01', null, 'Concorrência B', $adminOther);
            $shiftsB = app(GenerateCyclicShiftsAction::class)->execute($empBOther, WorkSchedule::findOrFail($shiftSchedule->id), '2026-10-01', '2026-10-01', '2026-10-03', 'America/Fortaleza', $adminOther);
            DB::setDefaultConnection('mysql');

            $this->assertNotNull($assignedB->id);
            $this->assertGreaterThan(0, $shiftsB->count());
            $main->commit();
        } finally {
            DB::setDefaultConnection('mysql');
            if ($main->transactionLevel()) {
                $main->rollBack();
            }
            DB::purge('occurrence_contender');
            CurrentCompany::clear();
        }
    }

    public function test_compensatory_rest_serializes_competing_approvals_for_same_credit_and_month_close(): void
    {
        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());

        CurrentCompany::clear();
        CurrentCompany::get();
        $adminA = User::factory()->create(['role' => UserRole::Admin]);
        $adminB = User::factory()->create(['role' => UserRole::Admin]);
        $empUser = User::factory()->create(['role' => UserRole::Employee]);
        $sector = Sector::create(['name' => 'Concorrência Folga Comp', 'establishment_id' => CurrentCompany::defaultEstablishment()->id]);

        $schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM Comp Concorrência',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $adminA);

        $emp = Employee::create([
            'sector_id' => $sector->id,
            'work_schedule_id' => $schedule->id,
            'registration_number' => 'COMP-LOCK-1035',
            'user_id' => $empUser->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);

        $profile = LaborRuleProfile::create([
            'code' => 'MUN-COMP-CONC-1035',
            'name' => 'Estatuto Comp Concorrência',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal Comp 1035',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => ['occurrence_rules' => ['compensatory_rest' => 'offset']],
        ]);
        $emp->laborRuleProfileAssignments()->create([
            'labor_rule_profile_id' => $profile->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $adminA->id,
        ]);

        $policy = WorkTimeSettlementPolicy::create([
            'company_id' => CurrentCompany::get()->id,
            'employee_id' => $emp->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'name' => 'Política Comp Concorrência',
            'modality' => SettlementModality::CumulativeBank,
            'effective_from' => '2026-01-01',
            'legal_framework' => 'Lei Municipal nº 1.035/2026',
            'compensation_terms' => ['max_months' => 6, 'allow_partial_time_off' => true],
            'approval_status' => SettlementPolicyApprovalStatus::Approved,
            'approved_by' => $adminA->id,
            'approved_at' => now(),
            'status' => 'active',
            'created_by' => $adminA->id,
        ]);

        $account = TimeBankAccount::getOrCreateForEmployee($emp);
        TimeBankTransaction::create([
            'time_bank_account_id' => $account->id,
            'type' => TimeBankTransactionType::OvertimeCredit,
            'minutes' => 480,
            'reference_date' => '2026-10-01',
            'description' => 'Crédito único 8h',
            'created_by' => $adminA->id,
        ]);

        $settlementManager = app(WorkTimeSettlementManager::class);
        $settlement = $settlementManager->createSettlement([
            'employee_id' => $emp->id,
            'settlement_policy_id' => $policy->id,
            'reference_period' => '2026-10',
            'minutes' => 480,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::TimeBankBalance,
            'operation_date' => '2026-10-01',
            'justification' => 'Crédito concorrente 8h',
            'idempotency_key' => 'comp-lock-set-1',
        ], $adminA);
        $settlementManager->approveSettlement($settlement, $adminA);

        $occService = app(EmployeeOccurrenceService::class);
        $req1 = $occService->request($empUser, $emp->id, 'comp-lock-req-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-05',
            'until' => '2026-10-05',
            'source' => $settlement->id,
            'act' => 'ATO-CONC-1',
            'reason' => 'Primeira solicitação',
        ]);

        config()->set('database.connections.occurrence_contender', config('database.connections.mysql'));
        $other = DB::connection('occurrence_contender');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            // 1. Aprovação em curso na conexão principal serializa novo pedido no mesmo crédito,
            //    execução direta concorrente no WorkTimeSettlementManager e fechamento (Company X-lock)
            $main->beginTransaction();
            $occService->approve($adminA, $emp->id, $req1['id'], 1, 'comp-lock-app-1', 'Aprovação concorrente 1');
            $this->expectBlocked(fn () => $occService->request(User::findOrFail($empUser->id), $emp->id, 'comp-lock-req-2', [
                'type' => 'compensatory_rest',
                'from' => '2026-10-06',
                'until' => '2026-10-06',
                'source' => $settlement->id,
                'act' => 'ATO-CONC-2',
                'reason' => 'Disputa pelo mesmo crédito',
            ]));
            $this->expectBlocked(fn () => $settlementManager->confirmExecution(WorkTimeSettlement::findOrFail($settlement->id), User::findOrFail($adminB->id), '2026-10-05', 'EXEC-DIRETA', dischargeFromTimeBank: true));
            $this->expectBlocked(fn () => DB::transaction(fn () => Company::query()->orderBy('id')->lockForUpdate()->firstOrFail()));
            $main->commit();

            // 2. Após commit da aprovação 1, segunda conexão não consegue aprovar uso duplicado do crédito
            DB::setDefaultConnection('occurrence_contender');
            $req2 = $occService->request(User::findOrFail($empUser->id), $emp->id, 'comp-lock-req-2-after', [
                'type' => 'compensatory_rest',
                'from' => '2026-10-06',
                'until' => '2026-10-06',
                'source' => $settlement->id,
                'act' => 'ATO-CONC-2',
                'reason' => 'Tentativa pós-commit',
            ]);
            $this->assertContains('compensatory_origin_invalid', $req2['warnings']);
            $this->assertThrows(
                fn () => $occService->approve(User::findOrFail($adminB->id), $emp->id, $req2['id'], 1, 'comp-lock-app-2-retry', 'Tentativa pós-commit'),
                DomainException::class
            );
            $this->assertSame(1, $other->table('work_time_settlement_discharges')->where('work_time_settlement_id', $settlement->id)->count());
            $this->assertSame(1, $other->table('time_bank_transactions')->where('source_id', $settlement->id)->where('minutes', '<', 0)->count());
            $this->assertSame(0, (int) $other->table('time_bank_transactions')->where('time_bank_account_id', $account->id)->sum('minutes'));
            DB::setDefaultConnection('mysql');
        } finally {
            DB::setDefaultConnection('mysql');
            if ($main->transactionLevel()) {
                $main->rollBack();
            }
            DB::purge('occurrence_contender');
            CurrentCompany::clear();
        }
    }

    private function expectBlocked(callable $write): void
    {
        DB::setDefaultConnection('occurrence_contender');
        try {
            $write();
            $this->fail('A segunda conexão deveria aguardar a primeira.');
        } catch (QueryException $exception) {
            $this->assertSame(1205, $exception->errorInfo[1]);
        } finally {
            DB::setDefaultConnection('mysql');
        }
    }
}
