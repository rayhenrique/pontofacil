<?php

namespace Tests\MySql;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Actions\CancelTreatmentEventAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\LegalRegime;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\MonthlyAttendanceReview;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Concorrência real em MySQL/InnoDB (2 conexões) para tratamentos na virada de mês e ano
 * competindo com o fechamento formal da competência anterior.
 */
class BoundaryTreatmentConcurrencyTest extends TestCase
{
    private const CONTENDER = 'boundary_treatment_contender';

    protected function setUp(): void
    {
        parent::setUp();

        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());

        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);

        $engines = $main->select(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?, ?, ?)',
            ['companies', 'employees', 'treatment_events', 'shift_assignments', 'monthly_attendance_reviews', 'closed_periods']
        );
        $this->assertCount(6, $engines);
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

    public function test_boundary_treatments_and_month_closing_serialize_with_innodb_locks_across_month_and_year(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 12:00:00', 'America/Maceio'));
        CurrentCompany::clear();
        CurrentCompany::get();

        $establishment = CurrentCompany::defaultEstablishment();
        $establishment->update(['timezone' => 'America/Maceio']);

        $sector = Sector::create([
            'name' => 'Saúde Virada InnoDB',
            'establishment_id' => $establishment->id,
        ]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $worker = User::factory()->create(['role' => UserRole::Employee]);

        $schedule12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 InnoDB',
            'start_time' => '19:00',
            'end_time' => '07:00',
            'break_minutes' => 0,
            'anchor_date' => '2026-10-31',
            'is_night_shift' => true,
            'allowed_legal_regimes' => [LegalRegime::MunicipalStatutory->value],
        ], $admin);

        $profile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatuto InnoDB Virada',
            'est-innodb-rc021',
            'Lei Municipal 201/2026',
            ['allowed_modalities' => ['standard', '12x36']]
        );

        $employee = Employee::create([
            'user_id' => $worker->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $schedule12->id,
            'registration_number' => 'RC021-MYSQL-1',
            'cpf' => '81000000001',
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $employee->assignLaborRuleProfile($profile, '2026-01-01', null, 'Norma vigente', $admin);

        // Virada de mês: 31/10 19:00 -> 01/11 07:00
        ShiftAssignment::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule12->id,
            'start_at_local' => '2026-10-31 19:00:00',
            'end_at_local' => '2026-11-01 07:00:00',
            'start_at_utc' => '2026-10-31 22:00:00',
            'end_at_utc' => '2026-11-01 10:00:00',
            'timezone' => 'America/Maceio',
            'shift_type' => ShiftType::Shift12x36,
            'status' => ShiftStatus::Scheduled,
            'is_day_off' => false,
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 720,
        ]);

        PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $establishment->id,
            'employee_id' => $employee->id,
            'user_id' => $worker->id,
            'nsr' => 1,
            'occurred_at_local' => '2026-10-31 19:00:00',
            'occurred_at_utc' => '2026-10-31 22:00:00',
            'timezone' => 'America/Maceio',
            'direction' => 'in',
            'payload_hash' => str_repeat('a', 64),
        ]);

        $reviewAction = app(ReviewMonthlyAttendanceAction::class);
        $reviewOct = $reviewAction->reviewEmployee($employee, 2026, 10, $admin, 'Ressalva de virada');

        $boundaryTreatment = TreatmentEvent::create([
            'employee_id' => $employee->id,
            'requested_by' => $worker->id,
            'type' => TreatmentEventType::ManualPunchAdded,
            'status' => TreatmentEventStatus::Pending,
            'effective_at' => Carbon::parse('2026-11-01 07:00:00', 'America/Maceio'),
            'new_value_json' => ['direction' => 'out'],
            'reason_text' => 'Inclusão manual de saída da virada',
        ]);

        $main = DB::connection('mysql');
        $other = DB::connection(self::CONTENDER);
        $this->assertNotSame(
            $main->selectOne('SELECT CONNECTION_ID() as id')->id,
            $other->selectOne('SELECT CONNECTION_ID() as id')->id
        );

        // 1. Conexão principal segura X-lock de Company (fechamento em andamento); segunda conexão tenta aprovar tratamento em 01/11 -> timeout 1205.
        $main->beginTransaction();
        Company::query()->orderBy('id')->lockForUpdate()->first();
        $this->assertLockTimeoutOnContender(fn () => app(ApproveTreatmentEventAction::class)->execute($boundaryTreatment, $admin, 'Concorrente'));
        $main->rollBack();

        // 2. Sentido inverso: conexão principal segura S-lock em Company + X-lock em Employee (aprovação em andamento); segunda tenta fechar 10/2026 -> timeout 1205.
        $main->beginTransaction();
        Company::query()->orderBy('id')->sharedLock()->first();
        Employee::whereKey($employee->id)->lockForUpdate()->first(['id']);
        $this->assertLockTimeoutOnContender(fn () => app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $admin));
        $main->rollBack();

        // 3. Aprovação em 01/11 efetiva e invalida conferência de 10/2026 -> segunda conexão tentando fechar 10/2026 é rejeitada.
        app(ApproveTreatmentEventAction::class)->execute($boundaryTreatment, $admin, 'Aprovado');
        $reviewOct->refresh();
        $this->assertNull($reviewOct->fingerprint);
        $this->assertSame('Ressalva de virada', $reviewOct->reservation_notes);

        $this->runOnContender(function () use ($admin): void {
            $this->assertThrows(
                fn () => app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $admin),
                DomainException::class
            );
        });

        // 4. Virada de ano (31/12/2026 -> 01/01/2027): fechar 12/2026 e verificar bloqueio em 01/01/2027 na segunda conexão.
        ShiftAssignment::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule12->id,
            'start_at_local' => '2026-12-31 19:00:00',
            'end_at_local' => '2027-01-01 07:00:00',
            'start_at_utc' => '2026-12-31 22:00:00',
            'end_at_utc' => '2027-01-01 10:00:00',
            'timezone' => 'America/Maceio',
            'shift_type' => ShiftType::Shift12x36,
            'status' => ShiftStatus::Scheduled,
            'is_day_off' => false,
            'is_night_shift' => true,
            'crosses_midnight' => true,
            'break_minutes' => 0,
            'expected_work_minutes' => 720,
        ]);
        PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $establishment->id,
            'employee_id' => $employee->id,
            'user_id' => $worker->id,
            'nsr' => 2,
            'occurred_at_local' => '2026-12-31 19:00:00',
            'occurred_at_utc' => '2026-12-31 22:00:00',
            'timezone' => 'America/Maceio',
            'direction' => 'in',
            'payload_hash' => str_repeat('b', 64),
        ]);
        $exitJan1 = PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $establishment->id,
            'employee_id' => $employee->id,
            'user_id' => $worker->id,
            'nsr' => 3,
            'occurred_at_local' => '2027-01-01 07:00:00',
            'occurred_at_utc' => '2027-01-01 10:00:00',
            'timezone' => 'America/Maceio',
            'direction' => 'out',
            'payload_hash' => str_repeat('c', 64),
        ]);

        $reviewAction->reviewEmployee($employee, 2026, 12, $admin);
        $closedDec = app(CloseMonthlyPeriodAction::class)->execute(2026, 12, $admin);
        $decHash = $closedDec->snapshot_hash;

        $disregardJan1 = TreatmentEvent::create([
            'employee_id' => $employee->id,
            'requested_by' => $worker->id,
            'reference_punch_id' => $exitJan1->id,
            'reference_source' => 'punch_event',
            'type' => TreatmentEventType::PunchDisregarded,
            'status' => TreatmentEventStatus::Pending,
            'effective_at' => Carbon::parse('2027-01-01 07:00:00', 'America/Maceio'),
            'reason_text' => 'Desconsideração em virada de ano fechada',
        ]);

        $this->runOnContender(function () use ($disregardJan1, $admin): void {
            $this->assertThrows(
                fn () => app(ApproveTreatmentEventAction::class)->execute($disregardJan1, $admin, 'Concorrente ano'),
                DomainException::class,
                '12/2026'
            );
            $this->assertThrows(
                fn () => app(CancelTreatmentEventAction::class)->execute($disregardJan1, $admin, 'Cancelamento ano fechado'),
                DomainException::class,
                '12/2026'
            );
        });

        $this->assertSame($decHash, ClosedPeriod::findForPeriod(2026, 12)->snapshot_hash);
        $this->assertSame(TreatmentEventStatus::Pending, $disregardJan1->fresh()->status);
        $this->assertSame(1, MonthlyAttendanceReview::where('employee_id', $employee->id)->where('year', 2026)->where('month', 12)->count());
    }

    private function assertLockTimeoutOnContender(callable $callback): void
    {
        $this->runOnContender(function () use ($callback): void {
            try {
                $callback();
                $this->fail('Esperado timeout de trava InnoDB (1205) na segunda conexão.');
            } catch (QueryException $e) {
                $errorCode = (int) ($e->errorInfo[1] ?? 0);
                $this->assertSame(1205, $errorCode, 'Esperado erro MySQL 1205 (lock wait timeout), obtido: '.$e->getMessage());
            }
        });
    }

    private function runOnContender(callable $callback): void
    {
        DB::setDefaultConnection(self::CONTENDER);
        CurrentCompany::clear();
        try {
            $callback();
        } finally {
            if (DB::connection(self::CONTENDER)->transactionLevel() > 0) {
                DB::connection(self::CONTENDER)->rollBack();
            }
            DB::setDefaultConnection('mysql');
            CurrentCompany::clear();
        }
    }
}
