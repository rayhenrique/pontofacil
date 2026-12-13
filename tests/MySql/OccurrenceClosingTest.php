<?php

namespace Tests\MySql;

use App\Domain\Calendar\Services\CalendarChangeService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReopenMonthlyPeriodAction;
use App\Domain\PTRP\Actions\RequestTreatmentEventAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Enums\CalendarEventScope;
use App\Enums\CalendarEventType;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Enums\WorkBehavior;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Concorrência real em MySQL/InnoDB (2 conexões) entre aprovação, revogação,
 * substituição, aprovação de tratamento legado, reabertura e fechamento mensal.
 */
class OccurrenceClosingTest extends TestCase
{
    private const CONTENDER = 'occurrence_closing_contender';

    protected function setUp(): void
    {
        parent::setUp();

        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());

        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);

        $engines = $main->select(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?, ?, ?, ?)',
            ['companies', 'employees', 'employee_occurrences', 'employee_occurrence_revisions', 'treatment_events', 'closed_periods', 'closed_period_employee_snapshots']
        );
        $this->assertCount(7, $engines);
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

    public function test_atomicity_between_approval_revocation_replacement_treatment_reopen_and_closing(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();
        CurrentCompany::get();

        $sector = Sector::create([
            'name' => 'Setor Concorrência Fechamento',
            'establishment_id' => CurrentCompany::defaultEstablishment()->id,
        ]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $worker = User::factory()->create(['role' => UserRole::Employee]);
        $sector->syncManagers([$manager->id]);

        $employee = Employee::create([
            'user_id' => $worker->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => WorkSchedule::createDefault40h()->id,
            'registration_number' => 'CLOSE-1033',
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $profile = LaborRuleProfile::createMunicipalStatutoryProfile('Perfil InnoDB', 'innodb-1033', 'Lei Municipal 1033/2026', [
            'occurrence_rules' => ['vacation' => 'suspend', 'certificate' => 'justify'],
        ]);
        $employee->assignLaborRuleProfile($profile, '2026-01-01', '2035-12-31');

        $occService = app(EmployeeOccurrenceService::class);
        $closeAction = app(CloseMonthlyPeriodAction::class);
        $reopenAction = app(ReopenMonthlyPeriodAction::class);
        $reviewAction = app(ReviewMonthlyAttendanceAction::class);
        $approveTrAction = app(ApproveTreatmentEventAction::class);

        $main = DB::connection('mysql');
        $other = DB::connection(self::CONTENDER);
        $this->assertNotSame($main->selectOne('SELECT CONNECTION_ID() as id')->id, $other->selectOne('SELECT CONNECTION_ID() as id')->id);

        // 1. Disputa entre aprovação de ocorrência e aprovação de TreatmentEvent no mesmo dia/servidor
        $occ = $occService->request($worker, $employee->id, 'occ-1', [
            'type' => 'certificate', 'from' => '2026-10-05', 'until' => '2026-10-05',
            'reason' => 'Atestado integral', 'act' => 'Protocolo 1',
        ]);
        $legacyTr = app(RequestTreatmentEventAction::class)->execute(
            employee: $employee,
            type: TreatmentEventType::AbsenceJustified,
            effectiveAt: Carbon::parse('2026-10-05 08:00:00'),
            reasonText: 'Abono concorrente',
            requestedBy: $worker,
        );

        // Cancela temporariamente o tratamento pendente para testar disputa limpa, ou mantém pendente?
        // Nota: OccurrenceConflictService bloqueia aprovação se existir TreatmentEvent pendente no mesmo dia.
        // Testamos o sentido inverso: aprova ocorrência em transação aberta, enquanto segunda conexão tenta aprovar TreatmentEvent em outro dia ou no mesmo vínculo!
        $legacyTr->update(['effective_at' => Carbon::parse('2026-10-06 08:00:00')]);

        $calendar = app(CalendarChangeService::class);
        $events = [[
            'name' => 'Feriado concorrente', 'event_date' => '2026-10-05',
            'type' => CalendarEventType::Holiday->value, 'scope' => CalendarEventScope::National->value,
            'work_behavior' => WorkBehavior::NoWorkExpected->value,
            'all_day' => true, 'requires_compensation' => false,
        ]];
        $impact = $calendar->preview($events);
        $main->beginTransaction();
        $approvedOcc = $occService->approve($admin, $employee->id, $occ['id'], 1, 'occ-app-1', 'Aprovação concorrente');
        $this->expectBlocked(fn () => $calendar->apply($events, null, null, false, $impact['token'], $admin));
        $this->assertSame('approved', $approvedOcc['status']);
        // Segunda conexão tentando aprovar tratamento para o mesmo servidor bloqueia no Employee X-lock (erro 1205)
        $this->expectBlocked(fn () => $approveTrAction->execute($legacyTr, $admin));
        // Segunda conexão tentando fechar competência bloqueia no Company X-lock (erro 1205)
        $this->expectBlocked(fn () => $closeAction->execute(2026, 10, $admin));
        $main->commit();

        // Após commit da ocorrência, tentar aprovar tratamento no mesmo dia 05/10 falha por regra de conciliação
        $trSameDay = app(RequestTreatmentEventAction::class)->execute(
            employee: $employee,
            type: TreatmentEventType::AbsenceJustified,
            effectiveAt: Carbon::parse('2026-10-05 08:00:00'),
            reasonText: 'Tentativa dupla cobertura',
            requestedBy: $worker,
        );
        DB::setDefaultConnection(self::CONTENDER);
        $this->assertThrows(fn () => $approveTrAction->execute($trSameDay, $admin), DomainException::class, 'Concilie');
        DB::setDefaultConnection('mysql');

        // Aprovar o tratamento de 06/10 e cancelar o de 05/10 para permitir fechamento
        $approveTrAction->execute($legacyTr, $admin);
        $trSameDay->update(['status' => 'cancelled']);
        $reviewAction->reviewEmployee($employee, 2026, 10, $manager);

        // 2. Disputa entre revogação (conexão principal em aberto) e fechamento (segunda conexão)
        $main->beginTransaction();
        $revoked = $occService->revoke($admin, $employee->id, $occ['id'], 2, 'occ-rev-1', 'Revogação concorrente');
        $this->assertSame('revoked', $revoked['status']);
        $this->expectBlocked(fn () => $closeAction->execute(2026, 10, $admin));
        $main->commit();

        // Após revogação commitada, conferência foi invalidada -> fechamento na segunda conexão é recusado!
        DB::setDefaultConnection(self::CONTENDER);
        $this->assertThrows(fn () => $closeAction->execute(2026, 10, $admin), DomainException::class);
        DB::setDefaultConnection('mysql');

        // 3. Substituição vinculada concorrente com fechamento
        $reviewAction->reviewEmployee($employee, 2026, 10, $manager, 'Reanálise após revogação');
        $main->beginTransaction();
        $closed = $closeAction->execute(2026, 10, $admin, 'Fechamento concorrente');
        $this->expectBlocked(fn () => $occService->request($worker, $employee->id, 'occ-rep-1', [
            'type' => 'certificate', 'from' => '2026-10-05', 'until' => '2026-10-05',
            'reason' => 'Substituição concorrente', 'act' => 'Protocolo 2', 'replaces' => $occ['id'],
        ]));
        $main->commit();

        // Após commit do fechamento, substituição na segunda conexão falha por competência fechada!
        DB::setDefaultConnection(self::CONTENDER);
        $this->assertThrows(fn () => $occService->request($worker, $employee->id, 'occ-rep-2', [
            'type' => 'certificate', 'from' => '2026-10-05', 'until' => '2026-10-05',
            'reason' => 'Substituição pós-fechamento', 'act' => 'Protocolo 3', 'replaces' => $occ['id'],
        ]), DomainException::class, 'Competência fechada');
        DB::setDefaultConnection('mysql');

        // 4. Reabertura concorrente com escrita de ocorrência serializa no Company X-lock
        $main->beginTransaction();
        $reopenAction->execute(2026, 10, $admin, 'Reabertura formal para substituição');
        $this->expectBlocked(fn () => $occService->request($worker, $employee->id, 'occ-rep-3', [
            'type' => 'certificate', 'from' => '2026-10-05', 'until' => '2026-10-05',
            'reason' => 'Substituição durante reabertura', 'act' => 'Protocolo 4', 'replaces' => $occ['id'],
        ]));
        $main->commit();

        // Após commit da reabertura, substituição + aprovação + reconferência + fechamento v2 concluem atomicamente
        DB::setDefaultConnection(self::CONTENDER);
        $rep = $occService->request($worker, $employee->id, 'occ-rep-4', [
            'type' => 'certificate', 'from' => '2026-10-05', 'until' => '2026-10-05',
            'reason' => 'Substituição após reabertura', 'act' => 'Protocolo 4', 'replaces' => $occ['id'],
        ]);
        $occService->approve($admin, $employee->id, $rep['id'], 1, 'occ-rep-app-4', 'Aprovação v2');
        DB::setDefaultConnection('mysql');

        $reviewAction->reviewEmployee($employee, 2026, 10, $manager, 'Reanálise para fechamento v2');
        $v2 = $closeAction->execute(2026, 10, $admin, 'Fechamento v2');

        $this->assertSame(2, $v2->snapshot_version);
        $this->assertNotSame($closed->snapshot_hash, $v2->snapshot_hash);
        $this->assertSame(1, ClosedPeriod::where('year', 2026)->where('month', 10)->count());

        foreach (glob(database_path('migrations/*occurrence*.php')) as $path) {
            $migration = require $path;
            $this->assertThrows(fn () => $migration->down(), \RuntimeException::class, 'Rollback bloqueado');
        }
        $this->assertSame(2, DB::table('closed_period_employee_snapshots')->whereNotNull('occurrence_snapshot')->count());
        $this->assertDatabaseHas('employee_occurrences', ['id' => $rep['id'], 'status' => 'approved']);
    }

    private function expectBlocked(callable $operation): void
    {
        DB::setDefaultConnection(self::CONTENDER);
        try {
            $operation();
            $this->fail('A segunda conexão deveria aguardar a trava InnoDB.');
        } catch (QueryException $exception) {
            $this->assertSame(1205, $exception->errorInfo[1]);
        } finally {
            DB::setDefaultConnection('mysql');
        }
    }
}
