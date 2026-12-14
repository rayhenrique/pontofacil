<?php

namespace Tests\MySql;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReopenMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TimeBankTransactionType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\SettlementPolicyApprovalStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use App\Models\WorkTimeSettlementDischarge;
use App\Models\WorkTimeSettlementPolicy;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Concorrência real em MySQL/InnoDB (2 conexões) para:
 * 1) Disputa pelo mesmo crédito compensatório (consumo único sem débito duplo);
 * 2) Serialização entre reabertura, revogação/reconciliação e re-fechamento v2.
 */
class Rc023CompensatoryAndRecloseConcurrencyTest extends TestCase
{
    private const CONTENDER = 'rc023_contender';

    protected function setUp(): void
    {
        parent::setUp();

        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());

        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);

        $tables = [
            'companies', 'employees', 'employee_occurrences', 'work_time_settlements',
            'work_time_settlement_discharges', 'time_bank_accounts', 'time_bank_transactions',
            'closed_periods', 'closed_period_employee_snapshots',
        ];
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $engines = $main->select(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
            $tables
        );
        $this->assertCount(count($tables), $engines);
        foreach ($engines as $row) {
            $this->assertSame('INNODB', strtoupper((string) $row->ENGINE), "Tabela {$row->TABLE_NAME} deve ser InnoDB.");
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

    public function test_concurrent_consumption_of_same_credit_and_reopen_reclose_serialize_under_innodb(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();
        $company = CurrentCompany::get();
        $establishment = CurrentCompany::defaultEstablishment();
        $establishment->update(['timezone' => 'America/Fortaleza']);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $admin2 = User::factory()->create(['role' => UserRole::Admin]);
        $worker = User::factory()->create(['role' => UserRole::Employee]);
        $sector = Sector::create(['name' => 'Operacional RC023', 'establishment_id' => $establishment->id]);

        $schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM 40h InnoDB',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $admin);

        $profile = LaborRuleProfile::create([
            'code' => 'MUN-RC023-MYSQL',
            'name' => 'Estatuto InnoDB RC023',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 300/2026',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => [
                'occurrence_rules' => [
                    'compensatory_rest' => 'offset',
                ],
                'allowed_modalities' => ['fixed_weekly', 'standard'],
            ],
        ]);

        $employee = Employee::create([
            'user_id' => $worker->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $schedule->id,
            'registration_number' => 'RC023-INNODB-1',
            'cpf' => '82000000001',
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $employee->assignLaborRuleProfile($profile, '2026-01-01', null, 'Norma vigente', $admin);

        $policy = WorkTimeSettlementPolicy::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'name' => 'Banco Acumulativo InnoDB',
            'modality' => SettlementModality::CumulativeBank,
            'effective_from' => '2026-01-01',
            'legal_framework' => 'Lei Municipal nº 300/2026 — Banco de Horas',
            'compensation_terms' => ['max_months' => 6, 'allow_partial_time_off' => true],
            'approval_status' => SettlementPolicyApprovalStatus::Approved,
            'approved_by' => $admin->id,
            'approved_at' => now(),
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        $account = TimeBankAccount::getOrCreateForEmployee($employee);
        TimeBankTransaction::create([
            'time_bank_account_id' => $account->id,
            'type' => TimeBankTransactionType::OvertimeCredit,
            'minutes' => 480,
            'reference_date' => '2026-10-01',
            'description' => 'Crédito inicial InnoDB',
            'created_by' => $admin->id,
        ]);

        $settlementManager = app(WorkTimeSettlementManager::class);
        $settlement = $settlementManager->createSettlement([
            'employee_id' => $employee->id,
            'settlement_policy_id' => $policy->id,
            'reference_period' => '2026-10',
            'minutes' => 240,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::TimeBankBalance,
            'operation_date' => '2026-10-01',
            'justification' => 'Crédito para disputa concorrente',
            'idempotency_key' => 'rc023-innodb-set-1',
        ], $admin);
        $settlementManager->approveSettlement($settlement, $admin);

        $occService = app(EmployeeOccurrenceService::class);
        $req1 = $occService->request($worker, $employee->id, 'rc023-conc-req-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-15',
            'until' => '2026-10-15',
            'start' => '13:00',
            'end' => '17:00',
            'source' => $settlement->id,
            'act' => 'ATO-CONC-1',
            'reason' => 'Pedido 1',
        ]);

        // 1. Conexão 1 trava a linha do crédito em transação aberta; Conexão 2 tenta aprovar e bate no timeout InnoDB (1205)
        DB::connection('mysql')->beginTransaction();
        try {
            DB::connection('mysql')->table('work_time_settlements')->where('id', $settlement->id)->lockForUpdate()->first();

            $timedOut = false;
            DB::setDefaultConnection(self::CONTENDER);
            try {
                $occService->approve($admin2, $employee->id, $req1['id'], 1, 'rc023-conc-app-contender', 'Concorrente');
            } catch (QueryException $e) {
                $timedOut = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
            } finally {
                DB::setDefaultConnection('mysql');
            }
            $this->assertTrue($timedOut, 'Conexão concorrente deve aguardar trava InnoDB (1205) sobre o mesmo crédito.');
        } finally {
            DB::connection('mysql')->rollBack();
        }

        // 2. Aprovação na conexão principal consome o crédito uma única vez
        $occService->approve($admin, $employee->id, $req1['id'], 1, 'rc023-conc-app-main', 'Aprovado');
        $this->assertSame(1, WorkTimeSettlementDischarge::where('work_time_settlement_id', $settlement->id)->count());
        $this->assertSame(240, $account->currentBalance());

        // Segunda solicitação tentando consumir o mesmo crédito já quitado é rejeitada na conexão concorrente
        DB::setDefaultConnection(self::CONTENDER);
        try {
            $req2 = $occService->request($worker, $employee->id, 'rc023-conc-req-2', [
                'type' => 'compensatory_rest',
                'from' => '2026-10-16',
                'until' => '2026-10-16',
                'start' => '13:00',
                'end' => '17:00',
                'source' => $settlement->id,
                'act' => 'ATO-CONC-2',
                'reason' => 'Tentativa de consumo duplicado',
            ]);
            $blocked = false;
            try {
                $occService->approve($admin2, $employee->id, $req2['id'], 1, 'rc023-conc-app-2', 'Tentar duplicar');
            } catch (DomainException) {
                $blocked = true;
            }
            $this->assertTrue($blocked, 'Crédito já quitado não pode ser consumido novamente.');
            $occService->cancel($worker, $employee->id, $req2['id'], 1, 'rc023-conc-can-2', 'Limpar pendente');
        } finally {
            DB::setDefaultConnection('mysql');
        }

        // 3. Fechamento v1 (outubro com saldo 240), reabertura com trava exclusiva, revogação retroativa em 05/11 e re-fechamento v2 (saldo 480)
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($employee, 2026, 10, $admin, 'Conferido v1');
        $closedV1 = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $admin, 'Fechamento v1');
        $this->assertSame(1, $closedV1->snapshot_version);

        // Enquanto Conexão 1 trava Company (como na reabertura), Conexão 2 tentando fechar/operar bate em 1205
        DB::connection('mysql')->beginTransaction();
        try {
            DB::connection('mysql')->table('companies')->where('id', $company->id)->lockForUpdate()->first();
            $reopenBlocked = false;
            DB::setDefaultConnection(self::CONTENDER);
            try {
                app(ReopenMonthlyPeriodAction::class)->execute(2026, 10, $admin2, 'Reabertura concorrente bloqueada');
            } catch (QueryException $e) {
                $reopenBlocked = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
            } finally {
                DB::setDefaultConnection('mysql');
            }
            $this->assertTrue($reopenBlocked, 'Reabertura concorrente deve serializar na trava de companies (1205).');
        } finally {
            DB::connection('mysql')->rollBack();
        }

        // Reabre, revoga retroativamente (hoje 05/11 -> reference_date 15/10), re-confere e re-fecha v2
        app(ReopenMonthlyPeriodAction::class)->execute(2026, 10, $admin, 'Reabertura formal para revogação retroativa.');
        $occService->revoke($admin, $employee->id, $req1['id'], 2, 'rc023-conc-rev-1', 'Convocação extraordinária');

        $this->assertSame(480, $account->balanceUntil('2026-10-31'));
        $this->assertSame(0, $account->balanceBetween('2026-11-01', '2026-11-30'));

        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($employee, 2026, 10, $admin, 'Conferido v2');
        $closedV2 = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $admin, 'Fechamento v2');

        $this->assertSame(2, $closedV2->snapshot_version);
        $this->assertSame(2, ClosedPeriodEmployeeSnapshot::where('closed_period_id', $closedV2->id)->where('employee_id', $employee->id)->count());

        $activeCarryOvers = WorkTimeSettlement::where('employee_id', $employee->id)
            ->where('reference_period', '2026-10')
            ->where('settlement_type', WorkTimeSettlementType::CarryOver)
            ->where('status', WorkTimeSettlementStatus::Executed)
            ->whereNull('reversal_of_id')
            ->get();
        $this->assertCount(1, $activeCarryOvers);
        $this->assertSame(480, (int) $activeCarryOvers->first()->minutes);
        $this->assertSame(480, $settlementManager->getExecutedMinutes($employee, '2026-10'));
    }
}
