<?php

namespace Tests\MySql;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\GrantBreakGlassClinicalAccessAction;
use App\Domain\PTRP\Actions\GrantClinicalAccessAction;
use App\Domain\PTRP\Actions\RevokeClinicalAccessAction;
use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Enums\UserRole;
use App\Models\ClinicalAccessGrant;
use App\Models\Company;
use App\Models\Establishment;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Testes de concorrência real em MySQL/InnoDB com múltiplas conexões.
 *
 * Executar exclusivamente contra um banco MySQL descartável configurado via
 * variáveis de ambiente (sem credenciais fixas no código):
 *   DB_CONNECTION=mysql DB_URL="mysql://..." php vendor/bin/phpunit tests/MySql/TreatmentPrivacyConcurrencyTest.php
 */
class TreatmentPrivacyConcurrencyTest extends TestCase
{
    private const LOCK_CONNECTION = 'mysql_concurrency_holder';

    protected function setUp(): void
    {
        parent::setUp();

        $driver = DB::connection()->getDriverName();
        $this->assertSame('mysql', $driver, 'Este teste exige conexão MySQL/InnoDB descartável (defina DB_CONNECTION=mysql e DB_URL/DB_DATABASE).');

        $databaseName = (string) DB::connection()->getDatabaseName();
        $this->assertMatchesRegularExpression(
            '/test|disposable|descartavel|ci/i',
            $databaseName,
            "Recusado executar fora de banco descartável (banco atual: [{$databaseName}])."
        );

        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);

        $engines = DB::select(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?)',
            [$databaseName, 'users', 'clinical_access_grants', 'treatment_events']
        );

        $this->assertCount(3, $engines);
        foreach ($engines as $row) {
            $this->assertSame('INNODB', strtoupper((string) $row->ENGINE), "Tabela {$row->TABLE_NAME} deve usar engine InnoDB.");
        }

        // Clona dinamicamente a conexão MySQL configurada para simular 2 sessões independentes
        config()->set('database.connections.'.self::LOCK_CONNECTION, config('database.connections.mysql'));
        DB::purge(self::LOCK_CONNECTION);
        DB::connection()->statement('SET SESSION innodb_lock_wait_timeout = 1');
        DB::connection(self::LOCK_CONNECTION)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        try {
            $holder = DB::connection(self::LOCK_CONNECTION);
            if ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }
        } catch (\Throwable) {
            // Ignora falha caso a conexão auxiliar não tenha sido aberta
        }

        DB::purge(self::LOCK_CONNECTION);
        parent::tearDown();
    }

    public function test_concurrent_grant_and_revocation_serialize_with_innodb_row_locks(): void
    {
        $company = CurrentCompany::get() ?? Company::create([
            'name' => 'Prefeitura Concorrencia InnoDB',
            'legal_name' => 'Prefeitura Concorrencia InnoDB',
            'trade_name' => 'Prefeitura Concorrencia',
            'cnpj' => '11780685000152',
        ]);

        $establishment = Establishment::create([
            'company_id' => $company->id,
            'name' => 'Sede Concorrencia',
            'code' => 'MATRIZ-CONC',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '11780685000152',
            'timezone' => 'America/Maceio',
            'nsr_next' => 1,
        ]);

        $sector = Sector::create([
            'establishment_id' => $establishment->id,
            'name' => 'Setor Saude Concorrencia',
            'is_active' => true,
        ]);

        $adminOne = User::create([
            'name' => 'Admin Um',
            'email' => 'admin1.innodb@test.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $adminTwo = User::create([
            'name' => 'Admin Dois',
            'email' => 'admin2.innodb@test.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $auditor = User::create([
            'name' => 'Auditor Concorrencia',
            'email' => 'auditor.innodb@test.local',
            'password' => 'secret123',
            'role' => UserRole::Auditor,
        ]);

        $holder = DB::connection(self::LOCK_CONNECTION);
        $grantAction = app(GrantClinicalAccessAction::class);
        $revokeAction = app(RevokeClinicalAccessAction::class);

        // 1) Conexão 1 bloqueia o usuário alvo com FOR UPDATE; Conexão 2 aguarda e recebe timeout 1205
        $holder->beginTransaction();
        $lockedRow = $holder->selectOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [$auditor->id]);
        $this->assertSame((int) $auditor->id, (int) $lockedRow->id);

        $caughtGrantTimeout = false;
        try {
            $grantAction->execute(
                targetUser: $auditor,
                grantedBy: $adminOne,
                scopeType: ClinicalAccessScopeType::Sector,
                reason: 'Teste de bloqueio concorrente InnoDB na concessao clinica.',
                sectorId: $sector->id,
            );
        } catch (QueryException $e) {
            $caughtGrantTimeout = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        }
        $this->assertTrue($caughtGrantTimeout, 'Esperava erro InnoDB 1205 durante concessão concorrente no mesmo usuário.');

        // Conexão 1 grava a concessão e confirma; Conexão 2 retoma e deve recusar duplicidade ativa
        $grantId = $holder->table('clinical_access_grants')->insertGetId([
            'user_id' => $auditor->id,
            'scope_type' => ClinicalAccessScopeType::Sector->value,
            'establishment_id' => $establishment->id,
            'sector_id' => $sector->id,
            'granted_by' => $adminTwo->id,
            'granted_at' => now(),
            'grant_reason' => 'Concessao confirmada pela conexao concorrente 1.',
            'grant_channel' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $holder->commit();

        $caughtDuplicate = false;
        try {
            $grantAction->execute(
                targetUser: $auditor,
                grantedBy: $adminOne,
                scopeType: ClinicalAccessScopeType::Sector,
                reason: 'Segunda tentativa apos commit da primeira conexao.',
                sectorId: $sector->id,
            );
        } catch (\DomainException) {
            $caughtDuplicate = true;
        }
        $this->assertTrue($caughtDuplicate, 'Esperava DomainException ao tentar criar concessão ativa duplicada após commit.');
        $this->assertSame(1, ClinicalAccessGrant::where('user_id', $auditor->id)->active()->count());

        // 2) Conexão 1 bloqueia a linha da concessão para revogação; Conexão 2 recebe timeout 1205
        $grantModel = ClinicalAccessGrant::findOrFail($grantId);
        $holder->beginTransaction();
        $lockedGrant = $holder->selectOne('SELECT id FROM clinical_access_grants WHERE id = ? FOR UPDATE', [$grantId]);
        $this->assertSame((int) $grantId, (int) $lockedGrant->id);

        $caughtRevokeTimeout = false;
        try {
            $revokeAction->execute(
                grant: $grantModel,
                revokedBy: $adminOne,
                reason: 'Teste de bloqueio concorrente InnoDB na revogacao clinica.',
            );
        } catch (QueryException $e) {
            $caughtRevokeTimeout = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        }
        $this->assertTrue($caughtRevokeTimeout, 'Esperava erro InnoDB 1205 durante revogação concorrente.');

        $holder->table('clinical_access_grants')
            ->where('id', $grantId)
            ->update([
                'revoked_by' => $adminTwo->id,
                'revoked_at' => now(),
                'revocation_reason' => 'Revogada pela conexao concorrente 1 sob bloqueio InnoDB.',
                'updated_at' => now(),
            ]);
        $holder->commit();

        $caughtDoubleRevoke = false;
        try {
            $revokeAction->execute(
                grant: $grantModel->fresh(),
                revokedBy: $adminOne,
                reason: 'Segunda revogacao apos commit da primeira conexao.',
            );
        } catch (\DomainException) {
            $caughtDoubleRevoke = true;
        }
        $this->assertTrue($caughtDoubleRevoke, 'Esperava DomainException em tentativa de segunda revogação.');

        // 3) CLI break-glass serializa com promoção/inserção concorrente de segundo administrador
        $adminTwo->delete();

        $holder->beginTransaction();
        // Simula transação concorrente promovendo/criando um segundo administrador ainda bloqueando admins
        $holder->selectOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [$adminOne->id]);

        $breakGlassAction = app(GrantBreakGlassClinicalAccessAction::class);
        $caughtCliLockTimeout = false;
        try {
            $breakGlassAction->execute(
                soleAdmin: $adminOne,
                scopeType: ClinicalAccessScopeType::Sector,
                reason: 'Teste de serializacao InnoDB do comando CLI excepcional.',
                operator: 'operador.innodb@servidor',
                explicitConfirmation: true,
                sectorId: $sector->id,
            );
        } catch (QueryException $e) {
            $caughtCliLockTimeout = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        }
        $this->assertTrue($caughtCliLockTimeout, 'Esperava erro InnoDB 1205 ao concorrer com transação administrativa.');

        // Conexão 1 reativa/insere segundo Admin e comita; CLI deve recusar imediatamente
        $holder->table('users')->where('id', $adminTwo->id)->update(['deleted_at' => null]);
        $holder->commit();

        $caughtMultiAdminRefusal = false;
        try {
            $breakGlassAction->execute(
                soleAdmin: $adminOne,
                scopeType: ClinicalAccessScopeType::Sector,
                reason: 'Tentativa CLI apos criacao concorrente de segundo administrador.',
                operator: 'operador.innodb@servidor',
                explicitConfirmation: true,
                sectorId: $sector->id,
            );
        } catch (AuthorizationException) {
            $caughtMultiAdminRefusal = true;
        }
        $this->assertTrue($caughtMultiAdminRefusal, 'CLI excepcional deve recusar quando segundo administrador passa a existir.');
    }
}
