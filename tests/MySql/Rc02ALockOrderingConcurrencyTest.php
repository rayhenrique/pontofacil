<?php

namespace Tests\MySql;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TimeBankTransactionType;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\SettlementPolicyApprovalStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkTimeSettlementPolicy;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Concorrência real em MySQL/InnoDB (2 conexões) para a hierarquia padronizada de travas (RC.02A Grupo A):
 * Company (X global / S por servidor) → ClosedPeriod → LaborRuleProfile (id ASC) → Employee (id ASC) → TimeBankAccount → WorkTimeSettlement.
 */
class Rc02ALockOrderingConcurrencyTest extends TestCase
{
    private const CONTENDER = 'rc02a_lock_contender';

    protected function setUp(): void
    {
        parent::setUp();

        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());

        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);

        $tables = ['companies', 'closed_periods', 'labor_rule_profiles', 'employees', 'time_bank_accounts', 'work_time_settlements'];
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $engines = $main->select(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
            $tables
        );
        $this->assertCount(count($tables), $engines);
        foreach ($engines as $row) {
            $this->assertSame('INNODB', strtoupper((string) $row->ENGINE));
        }

        config()->set('database.connections.'.self::CONTENDER, config('database.connections.mysql'));
        DB::purge(self::CONTENDER);
        DB::connection(self::CONTENDER)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('mysql');
        if (DB::connection()->transactionLevel() > 0) {
            DB::connection()->rollBack();
        }
        DB::purge(self::CONTENDER);
        CurrentCompany::clear();
        parent::tearDown();
    }

    public function test_lock_hierarchy_serializes_profiles_and_settlements_with_company_and_employee_while_preserving_parallelism(): void
    {
        $this->travelTo(Carbon::parse('2026-10-20 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();
        $company = CurrentCompany::get();
        $establishment = CurrentCompany::defaultEstablishment();
        $sector = Sector::create(['name' => 'Setor Travas RC02A', 'establishment_id' => $establishment->id]);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $userA = User::factory()->create(['role' => UserRole::Employee]);
        $userB = User::factory()->create(['role' => UserRole::Employee]);

        $schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM 40h RC02A',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $admin);

        $empA = Employee::create([
            'user_id' => $userA->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $schedule->id,
            'registration_number' => 'RC02A-A',
            'cpf' => '83000000001',
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $empB = Employee::create([
            'user_id' => $userB->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $schedule->id,
            'registration_number' => 'RC02A-B',
            'cpf' => '83000000002',
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);

        foreach ([$empA, $empB] as $idx => $emp) {
            WorkTimeSettlementPolicy::create([
                'company_id' => $company->id,
                'employee_id' => $emp->id,
                'legal_regime' => LegalRegime::MunicipalStatutory,
                'name' => 'Banco RC02A '.$idx,
                'modality' => SettlementModality::CumulativeBank,
                'effective_from' => '2026-01-01',
                'legal_framework' => 'Lei Municipal nº 400/2026',
                'compensation_terms' => ['max_months' => 6, 'allow_partial_time_off' => true],
                'approval_status' => SettlementPolicyApprovalStatus::Approved,
                'approved_by' => $admin->id,
                'approved_at' => now(),
                'status' => 'active',
                'created_by' => $admin->id,
            ]);
            $acc = TimeBankAccount::getOrCreateForEmployee($emp);
            TimeBankTransaction::create([
                'time_bank_account_id' => $acc->id,
                'type' => TimeBankTransactionType::OvertimeCredit,
                'minutes' => 480,
                'reference_date' => '2026-10-01',
                'description' => 'Crédito RC02A',
                'created_by' => $admin->id,
            ]);
        }

        $draftProfile = LaborRuleProfile::create([
            'code' => 'RC02A-DRAFT-1',
            'name' => 'Perfil Rascunho RC02A',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 400/2026',
            'approval_status' => LaborRuleApprovalStatus::Draft,
            'effective_from' => '2026-11-01',
            'version' => 1,
            'configuration' => ['allowed_modalities' => ['standard']],
        ]);

        $manager = app(WorkTimeSettlementManager::class);
        $settlementA = $manager->createSettlement([
            'employee_id' => $empA->id,
            'reference_period' => '2026-10',
            'minutes' => 120,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::TimeBankBalance,
            'operation_date' => '2026-10-05',
            'justification' => 'Crédito A',
            'idempotency_key' => 'rc02a-set-a-1',
        ], $admin);
        $manager->approveSettlement($settlementA, $admin);

        // 1. Company (X) bloqueia labor-rule-profiles::confirmApproval na Conexão 2 (1205)
        DB::connection('mysql')->beginTransaction();
        try {
            DB::connection('mysql')->table('companies')->where('id', $company->id)->lockForUpdate()->first();

            $profileBlocked = false;
            DB::setDefaultConnection(self::CONTENDER);
            try {
                $this->actingAs($admin);
                Livewire::test('admin.labor-rule-profiles')
                    ->call('openApproveModal', $draftProfile->id)
                    ->call('confirmApproval');
            } catch (QueryException $e) {
                $profileBlocked = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
            } finally {
                DB::setDefaultConnection('mysql');
            }
            $this->assertTrue($profileBlocked, 'confirmApproval deve adquirir Company::lockForUpdate() antes de LaborRuleProfile/ClosedPeriod.');
            $this->assertSame(LaborRuleApprovalStatus::Draft, $draftProfile->fresh()->approval_status);
        } finally {
            DB::connection('mysql')->rollBack();
        }

        // 2. Company (X) bloqueia WorkTimeSettlementManager::confirmExecution na Conexão 2 (1205)
        DB::connection('mysql')->beginTransaction();
        try {
            DB::connection('mysql')->table('companies')->where('id', $company->id)->lockForUpdate()->first();

            $settlementBlockedByCompany = false;
            DB::setDefaultConnection(self::CONTENDER);
            try {
                $manager->confirmExecution($settlementA, $admin, '2026-10-15', 'DOC-RC02A-1', 'Quitação', true);
            } catch (QueryException $e) {
                $settlementBlockedByCompany = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
            } finally {
                DB::setDefaultConnection('mysql');
            }
            $this->assertTrue($settlementBlockedByCompany, 'WorkTimeSettlementManager::confirmExecution deve respeitar Company::sharedLock().');
        } finally {
            DB::connection('mysql')->rollBack();
        }

        // 3. Employee A (X) sob Company (S) bloqueia confirmExecution de A na Conexão 2 (1205), MAS permite paralelismo total para Employee B!
        DB::connection('mysql')->beginTransaction();
        try {
            DB::connection('mysql')->table('companies')->where('id', $company->id)->sharedLock()->first();
            DB::connection('mysql')->table('employees')->where('id', $empA->id)->lockForUpdate()->first();

            $empABlocked = false;
            DB::setDefaultConnection(self::CONTENDER);
            try {
                $manager->confirmExecution($settlementA, $admin, '2026-10-15', 'DOC-RC02A-2', 'Quitação concorrente A', true);
            } catch (QueryException $e) {
                $empABlocked = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
            } finally {
                DB::setDefaultConnection('mysql');
            }
            $this->assertTrue($empABlocked, 'confirmExecution do mesmo servidor deve aguardar Employee::lockForUpdate() antes de WorkTimeSettlement/TimeBankAccount.');

            // Paralelismo legítimo: servidor B executa sem bloqueio enquanto A está travado!
            DB::setDefaultConnection(self::CONTENDER);
            try {
                $settlementB = $manager->createSettlement([
                    'employee_id' => $empB->id,
                    'reference_period' => '2026-10',
                    'minutes' => 120,
                    'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
                    'origin_type' => SettlementOriginType::TimeBankBalance,
                    'operation_date' => '2026-10-05',
                    'justification' => 'Crédito paralelo B',
                    'idempotency_key' => 'rc02a-set-b-1',
                ], $admin);
                $this->assertSame($empB->id, $settlementB->employee_id);
            } finally {
                DB::setDefaultConnection('mysql');
            }
        } finally {
            DB::connection('mysql')->rollBack();
        }

        // 4. Após liberar travas, aprovação do perfil e quitação + estorno do servidor A concluem normalmente
        $this->actingAs($admin);
        Livewire::test('admin.labor-rule-profiles')
            ->call('openApproveModal', $draftProfile->id)
            ->call('confirmApproval')
            ->assertHasNoErrors();
        $this->assertSame(LaborRuleApprovalStatus::Approved, $draftProfile->fresh()->approval_status);

        $executed = $manager->confirmExecution($settlementA, $admin, '2026-10-15', 'DOC-RC02A-OK', 'Quitação', true);
        $this->assertSame(360, TimeBankAccount::where('employee_id', $empA->id)->firstOrFail()->currentBalance());
        $manager->reverseSettlement($executed, $admin, 'Estorno ordenado RC02A', null, true);
        $this->assertSame(480, TimeBankAccount::where('employee_id', $empA->id)->firstOrFail()->currentBalance());
    }
}
