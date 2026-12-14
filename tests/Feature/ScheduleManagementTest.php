<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\WorkSchedule\Actions\AssignWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\GenerateCyclicShiftsAction;
use App\Domain\WorkSchedule\Actions\SwapShiftsAction;
use App\Domain\WorkSchedule\Actions\ValidateShiftConflictsAction;
use App\Domain\WorkSchedule\Services\ShiftMidnightService;
use App\Enums\LegalRegime;
use App\Enums\ShiftOrigin;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleAssignment;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleManagementTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Establishment $establishment;

    protected Sector $sectorA;

    protected Sector $sectorB;

    protected User $adminUser;

    protected User $managerA;

    protected int $employeeSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employeeSequence = 0;
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Empresa Teste Escalas',
            'trade_name' => 'Escalas Teste',
            'cnpj' => '12345678000195',
            'rep_p_software_name' => 'PontoFacil',
            'rep_p_software_version' => '2.0.0',
        ]);

        $this->establishment = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Sede',
            'code' => 'EST-01',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '12345678000195',
        ]);

        $this->adminUser = User::create([
            'name' => 'Admin RH',
            'email' => 'admin@escalas.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $this->managerA = User::create([
            'name' => 'Gestor A',
            'email' => 'gestor.a@escalas.local',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);

        $this->sectorA = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor A',
            'manager_id' => $this->managerA->id,
        ]);

        $this->sectorB = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor B',
            'manager_id' => null,
        ]);
    }

    protected function createEmployee(string $name, Sector $sector, LegalRegime $regime = LegalRegime::CLT): Employee
    {
        $seq = ++$this->employeeSequence;

        $user = User::create([
            'name' => $name,
            'email' => sprintf('%s-%04d@escalas.local', Str::slug($name), $seq),
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'sector_id' => $sector->id,
            'registration_number' => sprintf('MAT-%05d', $seq),
            'cpf' => sprintf('%011d', 10000000000 + $seq),
            'job_title' => 'Servidor',
            'legal_regime' => $regime,
        ]);
    }

    protected function createAdministrativeSchedule(string $name = 'Administrativo Seg-Sex'): WorkSchedule
    {
        return app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => $name,
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $this->adminUser);
    }

    public function test_administrative_schedule_appears_immediately_in_schedules_tab(): void
    {
        $this->actingAs($this->adminUser);

        Livewire::test('admin.shifts-management')
            ->assertSet('activeTab', 'schedules')
            ->call('openCreateScheduleModal', 'administrative')
            ->set('sched_name', 'Administrativo RH 40h')
            ->set('admin_morning_start', '08:00')
            ->set('admin_morning_end', '12:00')
            ->set('admin_afternoon_start', '13:00')
            ->set('admin_afternoon_end', '17:00')
            ->call('saveSchedule')
            ->assertSet('showScheduleModal', false)
            ->assertSet('activeTab', 'schedules')
            ->assertHasNoErrors()
            ->assertSee('Administrativo RH 40h');

        $this->assertDatabaseHas('work_schedules', [
            'name' => 'Administrativo RH 40h',
            'expected_daily_minutes' => 480,
        ]);
    }

    public function test_continuous_shift_12h_and_24h_creation(): void
    {
        $action = app(ConfigureWorkScheduleAction::class);

        $continuous = $action->createContinuous([
            'name' => 'Corrido 30h',
            'days' => [1, 2, 3, 4, 5],
            'start_time' => '07:00',
            'end_time' => '13:00',
            'break_minutes' => 15,
            'deduct_break' => false,
        ], $this->adminUser);
        $this->assertEquals(360, $continuous->expected_daily_minutes);

        $shift12 = $action->createShift12h([
            'name' => 'Plantão 12x36 Diurno',
            'start_time' => '07:00',
            'end_time' => '19:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-01',
            'is_night_shift' => false,
        ], $this->adminUser);
        $this->assertEquals(WorkScheduleModality::TwelveByThirtySix, $shift12->modality);

        $shift24 = $action->createShift24h([
            'name' => 'Plantão 24x72',
            'start_time' => '07:00',
            'end_time' => '07:00',
            'break_minutes' => 120,
            'anchor_date' => '2026-10-01',
        ], $this->adminUser);
        $this->assertEquals(WorkScheduleModality::TwentyFourBySeventyTwo, $shift24->modality);
        $this->assertTrue($shift24->requires_legal_authorization);

        $this->actingAs($this->adminUser);
        $component = Livewire::test('admin.shifts-management');
        $component->assertSee('Corrido 30h');
        $component->assertSee('Plantão 12x36 Diurno');
        $component->assertSee('Plantão 24x72');
    }

    public function test_model_without_assignment_shows_zero_linked_and_empty_assignments(): void
    {
        $this->createAdministrativeSchedule('Modelo Sem Vínculo');

        $this->actingAs($this->adminUser);
        Livewire::test('admin.shifts-management')
            ->assertSee('Modelo Sem Vínculo')
            ->call('switchTab', 'assignments')
            ->assertSee('Nenhum servidor com horário atribuído.');

        $this->assertEquals(0, WorkScheduleAssignment::count());
    }

    public function test_model_with_assignments_shows_count_and_lists_rows(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $emp = $this->createEmployee('Servidor Vinculado', $this->sectorA);

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule,
            effectiveFrom: '2026-09-01',
            reason: 'Atribuição de teste',
            assignedBy: $this->adminUser,
        );

        $this->actingAs($this->adminUser);
        Livewire::test('admin.shifts-management')
            ->assertSee('Administrativo Seg-Sex')
            ->call('switchTab', 'assignments')
            ->assertSee('Servidor Vinculado')
            ->assertSee('Administrativo Seg-Sex')
            ->assertSee('Atual');
    }

    public function test_assign_individual_and_batch_via_modal(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $emp1 = $this->createEmployee('Servidor Um', $this->sectorA);
        $emp2 = $this->createEmployee('Servidor Dois', $this->sectorA);

        $this->actingAs($this->adminUser);

        // Individual
        Livewire::test('admin.shifts-management')
            ->call('openAssignModal', $schedule->id, $emp1->id)
            ->assertSet('showAssignModal', true)
            ->set('assign_effective_from', '2026-09-01')
            ->set('assign_reason', 'Atribuição individual')
            ->call('assignSchedule')
            ->assertSet('showAssignModal', false)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('work_schedule_assignments', [
            'employee_id' => $emp1->id,
            'work_schedule_id' => $schedule->id,
        ]);

        // Lote
        Livewire::test('admin.shifts-management')
            ->call('openAssignModal', $schedule->id)
            ->set('assign_employee_ids', [$emp1->id, $emp2->id])
            ->set('assign_effective_from', '2026-11-01')
            ->set('assign_reason', 'Atribuição em lote')
            ->call('assignSchedule')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('work_schedule_assignments', [
            'employee_id' => $emp2->id,
            'work_schedule_id' => $schedule->id,
        ]);
    }

    public function test_vigency_change_preserves_history(): void
    {
        $scheduleA = $this->createAdministrativeSchedule('Horário Antigo');
        $scheduleB = $this->createAdministrativeSchedule('Horário Novo');
        $emp = $this->createEmployee('Servidor Histórico', $this->sectorA);

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $scheduleA,
            effectiveFrom: '2026-09-01',
            assignedBy: $this->adminUser,
        );

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $scheduleB,
            effectiveFrom: '2026-11-01',
            reason: 'Troca de horário',
            assignedBy: $this->adminUser,
        );

        $rows = WorkScheduleAssignment::where('employee_id', $emp->id)->orderBy('effective_from')->get();
        $this->assertCount(2, $rows);
        // Histórico preservado: atribuição antiga encerrada no dia anterior
        $this->assertEquals('2026-10-31', $rows[0]->effective_until->format('Y-m-d'));
        $this->assertEquals('2026-11-01', $rows[1]->effective_from->format('Y-m-d'));
        $this->assertNull($rows[1]->effective_until);
    }

    public function test_end_assignment_preserves_row_with_closed_status(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $emp = $this->createEmployee('Servidor Encerrar', $this->sectorA);

        $assignment = app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule,
            effectiveFrom: '2026-09-01',
            assignedBy: $this->adminUser,
        );

        $this->actingAs($this->adminUser);
        Livewire::test('admin.shifts-management')
            ->call('openEndAssignmentModal', $assignment->id)
            ->assertSet('showEndAssignmentModal', true)
            ->set('end_effective_until', '2026-12-31')
            ->call('endAssignment')
            ->assertHasNoErrors();

        $fresh = $assignment->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals('2026-12-31', $fresh->effective_until->format('Y-m-d'));
    }

    public function test_overlapping_assignments_are_rejected(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $emp = $this->createEmployee('Servidor Conflito', $this->sectorA);

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule,
            effectiveFrom: '2026-09-01',
            effectiveUntil: '2026-09-30',
            assignedBy: $this->adminUser,
        );

        $result = app(ConfigureWorkScheduleAction::class)->applyToEmployees(
            schedule: $schedule,
            employeeIds: [$emp->id],
            effectiveFrom: '2026-09-15',
            effectiveUntil: '2026-10-15',
            actor: $this->adminUser,
        );

        $this->assertEquals(0, $result['applied_count']);
        $this->assertNotEmpty($result['errors']);
        $this->assertEquals(1, WorkScheduleAssignment::where('employee_id', $emp->id)->count());
    }

    public function test_closed_competence_blocks_new_assignments(): void
    {
        ClosedPeriod::create([
            'year' => 2026,
            'month' => 10,
            'status' => 'closed',
            'snapshot_version' => 1,
            'closed_by' => $this->adminUser->id,
            'closed_at' => now(),
        ]);

        $schedule = $this->createAdministrativeSchedule();
        $emp = $this->createEmployee('Servidor Fechado', $this->sectorA);

        $result = app(ConfigureWorkScheduleAction::class)->applyToEmployees(
            schedule: $schedule,
            employeeIds: [$emp->id],
            effectiveFrom: '2026-10-15',
            actor: $this->adminUser,
        );

        $this->assertEquals(0, $result['applied_count']);
        $this->assertNotEmpty($result['errors']);
        $this->assertDatabaseMissing('work_schedule_assignments', ['employee_id' => $emp->id]);
    }

    public function test_24h_shift_requires_legal_authorization_for_clt(): void
    {
        $shift24 = app(ConfigureWorkScheduleAction::class)->createShift24h([
            'name' => 'Plantão 24x72 Restrito',
            'start_time' => '07:00',
            'end_time' => '07:00',
            'break_minutes' => 120,
            'anchor_date' => '2026-10-01',
        ], $this->adminUser);

        $cltEmployee = $this->createEmployee('Servidor CLT', $this->sectorA, LegalRegime::CLT);

        $result = app(ConfigureWorkScheduleAction::class)->applyToEmployees(
            schedule: $shift24,
            employeeIds: [$cltEmployee->id],
            effectiveFrom: '2026-09-01',
            actor: $this->adminUser,
        );

        $this->assertEquals(0, $result['applied_count']);
        $this->assertNotEmpty($result['errors']);

        // Estatutário sem norma configurada: bloqueado sem presumir norma.
        $statutoryEmployee = $this->createEmployee('Servidor Estatutário', $this->sectorA, LegalRegime::MunicipalStatutory);

        $deniedResult = app(ConfigureWorkScheduleAction::class)->applyToEmployees(
            schedule: $shift24,
            employeeIds: [$statutoryEmployee->id],
            effectiveFrom: '2026-09-01',
            actor: $this->adminUser,
        );

        $this->assertEquals(0, $deniedResult['applied_count']);
        $this->assertNotEmpty($deniedResult['errors']);

        // Com norma municipal configurada pelo RH: permitido.
        LaborRuleProfile::createMunicipalStatutoryProfile(
            'Guarda Municipal (Lei 24x72)',
            'guarda-municipal-24x72',
            'Lei Municipal nº 2.000/2024, art. 5º (plantão 24x72 da Guarda)',
        );

        $okResult = app(ConfigureWorkScheduleAction::class)->applyToEmployees(
            schedule: $shift24,
            employeeIds: [$statutoryEmployee->id],
            effectiveFrom: '2026-09-01',
            actor: $this->adminUser,
        );

        $this->assertEquals(1, $okResult['applied_count']);
    }

    public function test_assigned_schedule_is_used_by_ptrp(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $emp = $this->createEmployee('Servidor Apurado', $this->sectorA);

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule,
            effectiveFrom: '2026-09-01',
            assignedBy: $this->adminUser,
        );

        // Segunda-feira com expediente administrativo de 8h
        $journey = app(CalculateDailyJourneyAction::class)->execute(
            employee: $emp->fresh(),
            date: Carbon::parse('2026-10-05'),
        );

        $this->assertTrue($journey->hasSchedule);
        $this->assertEquals(480, $journey->scheduledMinutes);
    }

    public function test_manager_cannot_assign_other_sector_employee(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $empB = $this->createEmployee('Servidor Outro Setor', $this->sectorB);

        $this->actingAs($this->managerA);
        Livewire::test('admin.shifts-management')
            ->call('openAssignModal', $schedule->id, $empB->id)
            ->assertForbidden();
    }

    public function test_deactivate_blocked_when_in_use_and_allowed_when_unused(): void
    {
        $schedule = $this->createAdministrativeSchedule('Horário Em Uso');
        $emp = $this->createEmployee('Servidor Ativo', $this->sectorA);

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule,
            effectiveFrom: Carbon::today()->subDays(5)->format('Y-m-d'),
            assignedBy: $this->adminUser,
        );

        $this->actingAs($this->adminUser);

        // Em uso: bloqueio
        Livewire::test('admin.shifts-management')
            ->call('openDeactivateModal', $schedule->id)
            ->call('toggleScheduleActive')
            ->assertHasErrors(['deactivating_schedule_id']);

        $this->assertTrue($schedule->fresh()->active);

        // Sem uso: permitido
        $unused = $this->createAdministrativeSchedule('Horário Livre');
        Livewire::test('admin.shifts-management')
            ->call('openDeactivateModal', $unused->id)
            ->call('toggleScheduleActive')
            ->assertHasNoErrors();

        $this->assertFalse($unused->fresh()->active);
        // Histórico preservado: nenhum vínculo foi apagado
        $this->assertEquals(1, WorkScheduleAssignment::where('employee_id', $emp->id)->count());
    }

    public function test_shift_generation_and_listing_preserved_with_specific_empty_state(): void
    {
        $schedule12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Plantão 12x36 Teste',
            'start_time' => '07:00',
            'end_time' => '19:00',
            'break_minutes' => 60,
            'anchor_date' => '2026-10-05',
            'is_night_shift' => false,
        ], $this->adminUser);

        $emp = $this->createEmployee('Plantoneiro', $this->sectorA);

        app(AssignWorkScheduleAction::class)->execute(
            employee: $emp,
            schedule: $schedule12,
            effectiveFrom: '2026-10-01',
            assignedBy: $this->adminUser,
        );

        $shifts = app(GenerateCyclicShiftsAction::class)->execute(
            employee: $emp,
            schedule: $schedule12,
            anchorDate: '2026-10-05',
            startDate: '2026-10-05',
            endDate: '2026-10-11',
            assignedBy: $this->adminUser,
        );

        $this->assertNotEmpty($shifts);

        $this->actingAs($this->adminUser);
        Livewire::test('admin.shifts-management')
            ->call('switchTab', 'shifts')
            ->assertSet('activeTab', 'shifts')
            ->assertSee('Plantoneiro');

        // Estado vazio específico quando não há plantões
        $empWithoutShifts = $this->createEmployee('Sem Plantão', $this->sectorA);
        Livewire::test('admin.shifts-management')
            ->call('switchTab', 'shifts')
            ->set('selected_employee_id', (string) $empWithoutShifts->id)
            ->assertSee('Nenhum plantão gerado nesta competência.');
    }

    public function test_admin_can_create_and_deactivate_model(): void
    {
        $this->actingAs($this->adminUser);

        Livewire::test('admin.shifts-management')
            ->call('openCreateScheduleModal', 'administrative')
            ->assertSet('showScheduleModal', true)
            ->set('sched_name', 'Modelo RH Novo')
            ->call('saveSchedule')
            ->assertSet('showScheduleModal', false)
            ->assertHasNoErrors();

        $schedule = WorkSchedule::where('name', 'Modelo RH Novo')->first();
        $this->assertNotNull($schedule);

        Livewire::test('admin.shifts-management')
            ->call('openDeactivateModal', $schedule->id)
            ->assertSet('showDeactivateModal', true)
            ->call('toggleScheduleActive')
            ->assertHasNoErrors();

        $this->assertFalse($schedule->fresh()->active);
    }

    public function test_manager_cannot_manage_global_models(): void
    {
        $schedule = $this->createAdministrativeSchedule();

        $this->actingAs($this->managerA);

        Livewire::test('admin.shifts-management')
            ->call('openCreateScheduleModal', 'administrative')
            ->assertForbidden();

        Livewire::test('admin.shifts-management')
            ->set('sched_name', 'Modelo Gestor')
            ->call('saveSchedule')
            ->assertForbidden();

        $this->assertDatabaseMissing('work_schedules', ['name' => 'Modelo Gestor']);

        Livewire::test('admin.shifts-management')
            ->call('openDeactivateModal', $schedule->id)
            ->assertForbidden();

        Livewire::test('admin.shifts-management')
            ->set('deactivating_schedule_id', $schedule->id)
            ->call('toggleScheduleActive')
            ->assertForbidden();

        $this->assertTrue($schedule->fresh()->active);
    }

    public function test_manager_views_shared_model_and_assigns_own_employees(): void
    {
        $schedule = $this->createAdministrativeSchedule('Modelo Compartilhado');
        $emp = $this->createEmployee('Servidor Gestor', $this->sectorA);

        $this->actingAs($this->managerA);

        Livewire::test('admin.shifts-management')
            ->assertSee('Modelo Compartilhado');

        Livewire::test('admin.shifts-management')
            ->call('openAssignModal', $schedule->id, $emp->id)
            ->assertSet('showAssignModal', true)
            ->set('assign_effective_from', '2026-09-01')
            ->set('assign_reason', 'Atribuição do gestor')
            ->call('assignSchedule')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('work_schedule_assignments', [
            'employee_id' => $emp->id,
            'work_schedule_id' => $schedule->id,
        ]);
    }

    public function test_clt_12x36_allowed_with_standard_profile(): void
    {
        $shift12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'P12 CLT', 'start_time' => '07:00', 'end_time' => '19:00',
            'break_minutes' => 60, 'anchor_date' => '2026-10-05', 'is_night_shift' => false,
        ], $this->adminUser);

        $emp = $this->createEmployee('CLT 12x36', $this->sectorA, LegalRegime::CLT);

        $assignment = app(AssignWorkScheduleAction::class)->execute(
            employee: $emp, schedule: $shift12,
            effectiveFrom: '2026-10-01', reason: 'CLT com norma padrão', assignedBy: $this->adminUser,
        );

        $this->assertEquals($shift12->id, $assignment->work_schedule_id);
    }

    public function test_statutory_12x36_without_norm_blocked_with_reason(): void
    {
        $shift12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'P12 Sem Norma', 'start_time' => '07:00', 'end_time' => '19:00',
            'break_minutes' => 60, 'anchor_date' => '2026-10-05', 'is_night_shift' => false,
        ], $this->adminUser);

        $emp = $this->createEmployee('Estatutário Sem Norma', $this->sectorA, LegalRegime::MunicipalStatutory);

        try {
            app(AssignWorkScheduleAction::class)->execute(
                employee: $emp, schedule: $shift12,
                effectiveFrom: '2026-10-01', reason: 'Tentativa sem norma', assignedBy: $this->adminUser,
            );
            $this->fail('Atribuição sem norma configurada deveria ser bloqueada.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('perfil normativo', $e->getMessage());
            $this->assertStringContainsString('registro de ponto segue liberado', $e->getMessage());
        }

        $this->assertDatabaseMissing('work_schedule_assignments', ['employee_id' => $emp->id]);
    }

    public function test_statutory_12x36_with_configured_norm_allowed(): void
    {
        LaborRuleProfile::createMunicipalStatutoryProfile(
            'Norma Municipal 12x36',
            'norma-municipal-12x36',
            'Lei Municipal nº 4.000/2024, art. 3º (plantão 12x36)',
        );

        $shift12 = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'P12 Com Norma', 'start_time' => '07:00', 'end_time' => '19:00',
            'break_minutes' => 60, 'anchor_date' => '2026-10-05', 'is_night_shift' => false,
        ], $this->adminUser);

        $emp = $this->createEmployee('Estatutário Com Norma', $this->sectorA, LegalRegime::MunicipalStatutory);

        $assignment = app(AssignWorkScheduleAction::class)->execute(
            employee: $emp, schedule: $shift12,
            effectiveFrom: '2026-10-01', reason: 'Com norma municipal', assignedBy: $this->adminUser,
        );

        $this->assertEquals($shift12->id, $assignment->work_schedule_id);
    }

    public function test_fixed_generation_blocked_via_livewire(): void
    {
        $schedule = $this->createAdministrativeSchedule();
        $emp = $this->createEmployee('Fixo Livewire', $this->sectorA);

        $this->actingAs($this->adminUser);
        Livewire::test('admin.shifts-management')
            ->set('gen_employee_id', (string) $emp->id)
            ->set('gen_schedule_id', (string) $schedule->id)
            ->set('gen_anchor_date', '2026-10-01')
            ->set('gen_start_date', '2026-10-01')
            ->set('gen_end_date', '2026-10-07')
            ->call('generateCyclicShifts')
            ->assertHasErrors(['gen_work_schedule_id']);

        $this->assertEquals(0, ShiftAssignment::where('employee_id', $emp->id)->count());
    }

    public function test_administrative_form_validates_hidden_tolerances_and_keeps_previous_schedule_and_dates(): void
    {
        $employee = $this->createEmployee('Servidor Administrativo', $this->sectorA);
        $old = $this->createAdministrativeSchedule();
        $assignment = app(AssignWorkScheduleAction::class)->execute($employee, $old, '2026-01-01', assignedBy: $this->adminUser);

        Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openCreateScheduleModal')
            ->assertSee('Administrativo')->assertSee('Personalizado')
            ->set('admin_days', [1, 3, 5])
            ->set('admin_afternoon_start', '11:30')
            ->call('saveSchedule')
            ->assertHasErrors('template')
            ->assertSee('O início do intervalo deve ser anterior')
            ->set('admin_afternoon_start', '13:30')
            ->assertSee('22h30')
            ->set('sched_name', 'Três dias')
            ->set('sched_tolerance', 31)
            ->call('saveSchedule')
            ->assertHasErrors('sched_tolerance')
            ->assertSee('Use de 0 a 30 minutos')
            ->set('sched_tolerance', 4)
            ->set('showApplication', true)
            ->set('apply_employee_ids', [$employee->id])
            ->set('apply_effective_from', '2026-11-01')
            ->call('saveSchedule')
            ->assertHasNoErrors()
            ->assertSet('showScheduleModal', false);

        $new = WorkSchedule::whereName('Três dias')->sole();
        $this->assertSame(450, $new->expected_daily_minutes);
        $this->assertSame(1350, $new->expected_weekly_minutes);
        $this->assertSame(4, $new->tolerance_minutes);
        $this->assertSame(90, $new->getScheduleForDay(1)['break_minutes']);
        $this->assertFalse($new->isWorkDay(2));
        $this->assertSame(480, $old->refresh()->expected_daily_minutes);
        $this->assertSame('2026-10-31', $assignment->refresh()->effective_until->toDateString());
        $this->assertSame($old->id, $assignment->work_schedule_id);
        $this->assertSame('2026-11-01', $new->assignments()->sole()->effective_from->toDateString());
    }

    public function test_custom_hours_use_existing_continuous_schedule_and_discount_option(): void
    {
        Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openCreateScheduleModal')
            ->set('template', 'continuous')
            ->set('cont_start_time', '')
            ->assertSee('Complete os horários')
            ->set('cont_start_time', '07:00')
            ->set('cont_deduct_break', true)
            ->set('cont_days', [2, 4])
            ->assertSee('11h30')
            ->call('saveSchedule')->assertHasNoErrors();

        $model = WorkSchedule::sole();
        $this->assertSame(345, $model->expected_daily_minutes);
        $this->assertSame(690, $model->expected_weekly_minutes);
        $this->assertSame(15, $model->getScheduleForDay(2)['break_minutes']);
    }

    public function test_night_preset_generation_individual_edit_and_cancellation_leave_cycle_intact(): void
    {
        $this->travelTo(Carbon::parse('2026-10-01'));
        $employee = $this->createEmployee('Plantão Norte', $this->sectorA);
        $component = Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openCreateScheduleModal', 'shift_12h')
            ->call('setShiftTurn', true)
            ->assertSet('p12_is_night', true)
            ->assertSee('19:00 às 07:00 do dia seguinte')
            ->assertSee('36h de descanso')
            ->set('apply_employee_ids', [$employee->id])
            ->call('saveSchedule')->assertHasNoErrors();

        $schedule = WorkSchedule::sole();
        $this->assertSame(WorkScheduleModality::TwelveByThirtySix, $schedule->modality);
        $component->call('openGenerateModal')
            ->set('gen_employee_id', $employee->id)
            ->set('gen_schedule_id', $schedule->id)
            ->set('gen_end_date', '2026-10-03')
            ->call('generateCyclicShifts')->assertHasNoErrors()
            ->assertSee('Dia seguinte');

        [$first, $rest, $next] = ShiftAssignment::orderBy('start_at_local')->get();
        $this->assertSame('2026-10-02 07:00', $first->end_at_local->format('Y-m-d H:i'));
        $this->assertTrue($first->is_night_shift);
        $this->assertTrue($rest->is_day_off);
        $component->call('openEditModal', $first->id)
            ->set('edit_break_minutes', 30)
            ->set('edit_reason', 'Intervalo excepcional')
            ->call('updateShift')->assertHasNoErrors();
        $this->assertSame(690, $first->refresh()->expected_work_minutes);
        $this->assertSame(660, $next->refresh()->expected_work_minutes);
        $this->assertSame(60, $schedule->refresh()->cycle_data['break_minutes']);

        $component->call('openEditModal', $next->id)
            ->call('cancelShift', $next->id)
            ->set('edit_reason', 'Tentativa após cancelamento')
            ->call('updateShift')->assertHasErrors('edit_reason');
        $this->assertSame(ShiftStatus::Cancelled, $next->refresh()->status);
        $this->assertSame('Cancelado pela gestão', $next->reason);
    }

    public function test_shift_cannot_move_to_closed_month_or_be_edited_by_another_sector(): void
    {
        $employee = $this->createEmployee('Servidor Restrito', $this->sectorB);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $shift = app(GenerateCyclicShiftsAction::class)->execute($employee, $schedule, '2026-11-01', '2026-11-01', '2026-11-01', assignedBy: $this->adminUser)->sole();
        ClosedPeriod::create([
            'year' => 2026, 'month' => 10, 'status' => 'closed',
            'snapshot_version' => 1, 'closed_by' => $this->adminUser->id, 'closed_at' => now(),
        ]);

        Livewire::actingAs($this->managerA)->test('admin.shifts-management')
            ->assertDontSee('Nova escala')->assertDontSee('Desativar')
            ->call('openAssignModal', $schedule->id)
            ->set('assign_employee_ids', [$employee->id])
            ->assertDontSee('Servidor Restrito')
            ->call('assignSchedule')->assertHasErrors('assign_employee_ids');
        Livewire::actingAs($this->managerA)->test('admin.shifts-management')
            ->call('openEditModal', $shift->id)->assertForbidden();

        Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openEditModal', $shift->id)
            ->set('edit_start_datetime', '2026-10-31T19:00')
            ->set('edit_end_datetime', '2026-11-01T07:00')
            ->set('edit_reason', 'Mudança de mês')
            ->call('updateShift')->assertHasErrors('edit_start_datetime')
            ->assertSee('A competência de destino está fechada.');
        $this->assertSame('2026-11-01', $shift->refresh()->start_at_local->toDateString());
        $this->assertDatabaseCount('work_schedule_assignments', 0);
    }

    public function test_24x72_generation_requires_authorized_regime_and_profile(): void
    {
        $this->travelTo(Carbon::parse('2026-10-01'));
        $clt = $this->createEmployee('Equipe CLT', $this->sectorA);
        $authorized = $this->createEmployee('Equipe municipal', $this->sectorA, LegalRegime::MunicipalStatutory);
        LaborRuleProfile::createMunicipalStatutoryProfile('Perfil de teste', 'municipal-teste', 'Fundamento fictício de teste 24x72');

        $component = Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openCreateScheduleModal', 'shift_24h')
            ->assertSee('72h de descanso')
            ->set('apply_employee_ids', [$clt->id, $authorized->id])
            ->assertSee('Perfil compatível')
            ->call('saveSchedule')->assertHasNoErrors();

        $model = WorkSchedule::sole();
        $this->assertSame($authorized->id, $model->assignments()->sole()->employee_id);
        $component->call('openGenerateModal')
            ->set('gen_schedule_id', $model->id)
            ->set('gen_employee_id', $clt->id)
            ->set('gen_end_date', '2026-10-01')
            ->call('generateCyclicShifts')
            ->assertHasErrors('gen_work_schedule_id')
            ->assertSee('requer autorização normativa específica');
        $this->assertDatabaseCount('shift_assignments', 0);
        $component->set('gen_employee_id', $authorized->id)
            ->call('generateCyclicShifts')->assertHasNoErrors();
        $shift = ShiftAssignment::sole();
        $this->assertSame($authorized->id, $shift->employee_id);
        $this->assertSame('2026-10-02 07:00', $shift->end_at_local->format('Y-m-d H:i'));
    }

    public function test_flexible_preview_and_shift_conflicts_do_not_query_per_employee_or_per_day(): void
    {
        $this->travelTo(Carbon::parse('2026-10-01'));
        LaborRuleProfile::createStandardCltProfile();
        $employees = collect(range(1, 10))->map(fn (int $i) => $this->createEmployee('Equipe '.$i, $this->sectorA));
        $component = Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openCreateScheduleModal', 'flexible_12h')
            ->set('flex_auto_detect', false)
            ->set('showApplication', true);

        DB::enableQueryLog();
        $component->set('apply_employee_ids', $employees->pluck('id')->all())->assertSee('Perfil compatível');
        $previewQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThan(12, count($previewQueries));
        $component->set('apply_employee_ids', [])->call('saveSchedule')->assertHasNoErrors();
        $schedule = WorkSchedule::sole();
        $this->assertFalse($schedule->cycle_data['auto_detect_turn']);
        $employee = $employees->first();
        app(GenerateCyclicShiftsAction::class)->execute($employee, $schedule, '2026-10-01', '2026-10-01', '2026-10-31', assignedBy: $this->adminUser, includeOffDays: true);
        $component->call('switchTab', 'shifts');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->set('selected_employee_id', $employee->id)->assertSee('sem escala atribuída');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThan(15, count($queries));
        $this->assertDatabaseCount('shift_assignments', 31);
    }

    private function plannedShift(Employee $employee, WorkSchedule $schedule, string $date): ShiftAssignment
    {
        return app(GenerateCyclicShiftsAction::class)->execute(
            $employee, $schedule, $date, $date, $date, assignedBy: $this->adminUser,
        )->sole();
    }

    public function test_cycle_rolls_back_when_authorization_expires_during_rest(): void
    {
        $employee = $this->createEmployee('Ciclo noturno', $this->sectorA, LegalRegime::MunicipalStatutory);
        $profile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Perfil temporário', 'ciclo-temporario', 'Fundamento fictício',
            attributes: ['effective_until' => '2026-10-05'],
        );
        $employee->update(['labor_rule_profile_id' => $profile->id]);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h(['start_time' => '19:00', 'end_time' => '07:00']);
        $generator = app(GenerateCyclicShiftsAction::class);

        try {
            $generator->execute($employee, $schedule, '2026-10-05', '2026-10-05', '2026-10-07', includeOffDays: true);
            $this->fail('O plantão sem autorização não pode ser gerado.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('07/10/2026', $exception->errors()['work_schedule_id'][0]);
        }

        $this->assertSame(0, $employee->shiftAssignments()->count());
        $shift = $generator->execute($employee, $schedule, '2026-10-05', '2026-10-05', '2026-10-06')->sole();
        $this->assertTrue($shift->crosses_midnight);
    }

    public function test_24x72_rechecks_assignment_changes_and_swap_uses_the_same_date(): void
    {
        $owner = $this->createEmployee('Titular de ciclo', $this->sectorA, LegalRegime::MunicipalStatutory);
        $replacement = $this->createEmployee('Substituto de ciclo', $this->sectorA, LegalRegime::MunicipalStatutory);
        $allowed = LaborRuleProfile::createMunicipalStatutoryProfile('Plantões', 'plantoes', 'Norma fictícia');
        $restricted = LaborRuleProfile::createMunicipalStatutoryProfile('Administrativo', 'adm', 'Norma fictícia', ['allowed_modalities' => ['standard']]);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift24h([]);
        foreach ([$owner, $replacement] as $employee) {
            $employee->assignLaborRuleProfile($allowed, '2026-10-01', '2026-10-04');
            $employee->assignLaborRuleProfile($restricted, '2026-10-05');
        }

        $generator = app(GenerateCyclicShiftsAction::class);
        try {
            $generator->execute($owner, $schedule, '2026-10-01', '2026-10-01', '2026-10-09');
            $this->fail('O segundo vínculo não permite 24×72.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('05/10/2026', $exception->getMessage());
        }
        $this->assertSame(0, $owner->shiftAssignments()->count());

        $owner->laborRuleProfileAssignments()->where('labor_rule_profile_id', $restricted->id)
            ->update(['labor_rule_profile_id' => $allowed->id]);
        $shifts = $generator->execute($owner, $schedule, '2026-10-01', '2026-10-01', '2026-10-09');
        $this->assertCount(3, $shifts);
        $this->assertSwapRejected($shifts[1], $replacement, 'não está autorizada');
    }

    public function test_cycle_does_not_write_into_a_closed_next_month(): void
    {
        $owner = $this->createEmployee('Titular da virada', $this->sectorA, LegalRegime::MunicipalStatutory);
        LaborRuleProfile::createMunicipalStatutoryProfile('Plantões', 'plantoes', 'Norma fictícia');
        ClosedPeriod::create([
            'year' => 2026, 'month' => 11, 'status' => 'closed',
            'snapshot_version' => 1, 'closed_by' => $this->adminUser->id, 'closed_at' => now(),
        ]);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift24h([]);
        try {
            $this->plannedShift($owner, $schedule, '2026-10-31');
            $this->fail('A competência seguinte está fechada.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('period', $exception->errors());
        }
        $this->assertSame(0, $owner->shiftAssignments()->count());
    }

    public function test_cycle_does_not_reuse_an_expired_standard_profile(): void
    {
        $owner = $this->createEmployee('Titular CLT temporário', $this->sectorA);
        LaborRuleProfile::createStandardCltProfile(['effective_until' => '2026-10-01']);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);

        try {
            app(GenerateCyclicShiftsAction::class)->execute($owner, $schedule, '2026-10-01', '2026-10-01', '2026-10-03');
            $this->fail('O padrão vencido não pode ser usado novamente.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('03/10/2026', $exception->getMessage());
        }

        $this->assertSame(0, $owner->shiftAssignments()->count());
    }

    public function test_cycle_reads_profiles_and_existing_shifts_in_batches(): void
    {
        $owner = $this->createEmployee('Titular mensal', $this->sectorA);
        LaborRuleProfile::createStandardCltProfile();
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        DB::enableQueryLog();
        $shifts = app(GenerateCyclicShiftsAction::class)->execute($owner, $schedule, '2026-10-01', '2026-10-01', '2026-10-31');
        $reads = collect(DB::getQueryLog())->filter(fn ($query) => str_starts_with($query['query'], 'select'));
        DB::disableQueryLog();

        $this->assertCount(16, $shifts);
        $this->assertLessThan(15, $reads->count());
    }

    public function test_swap_rechecks_both_profiles_on_the_day_of_the_12x36_shift(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05'));
        $owner = $this->createEmployee('Titular diurno', $this->sectorA, LegalRegime::MunicipalStatutory);
        $replacement = $this->createEmployee('Substituto diurno', $this->sectorA, LegalRegime::MunicipalStatutory);
        $temporary = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Perfil temporário', 'temporario', 'Fundamento fictício',
        );
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $shift = app(GenerateCyclicShiftsAction::class)->execute(
            $owner, $schedule, '2026-10-05', '2026-10-05', '2026-10-07', assignedBy: $this->adminUser,
        )->last();
        // Simula plantão já gerado antes do encerramento da vigência.
        $temporary->update(['effective_until' => '2026-10-06']);
        $this->assertSame('2026-10-07', $shift->start_at_local->toDateString());
        $this->assertNull($schedule->modalityAuthorizationErrorFor($owner, today()));
        $this->assertNotNull($schedule->modalityAuthorizationErrorFor($owner, $shift->start_at_local));
        $this->assertNull($schedule->modalityAuthorizationErrorFor($replacement, today()));
        $this->assertNotNull($schedule->modalityAuthorizationErrorFor($replacement, $shift->start_at_local));

        Livewire::actingAs($this->managerA)->test('admin.shifts-management')
            ->call('openSwapModal', $shift->id)
            ->set('swap_replacement_employee_id', $replacement->id)
            ->set('swap_reason', 'Cobertura de turno')
            ->call('executeSwap')->assertHasErrors('swap_shift')->assertSet('showSwapModal', true)
            ->assertSee('Titular diurno em 07/10/2026');

        $this->assertSame(ShiftStatus::Scheduled, $shift->refresh()->status);
        $this->assertSame(0, $replacement->shiftAssignments()->count());

        $authorized = $this->createEmployee('Titular CLT', $this->sectorA);
        $other = $this->plannedShift($authorized, $schedule, '2026-10-07');
        $this->assertSwapRejected($other, $replacement, 'Substituto diurno em 07/10/2026');
    }

    public function test_swap_rejects_24x72_for_standard_clt_before_scheduling(): void
    {
        $this->travelTo(Carbon::parse('2026-10-08'));
        $owner = $this->createEmployee('Titular municipal', $this->sectorA, LegalRegime::MunicipalStatutory);
        $replacement = $this->createEmployee('Substituto CLT', $this->sectorA);
        LaborRuleProfile::createMunicipalStatutoryProfile('Perfil de teste', 'municipal', 'Fundamento fictício');
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift24h([]);
        $shift = $this->plannedShift($owner, $schedule, '2026-10-06');
        $this->assertNotNull($schedule->modalityAuthorizationErrorFor($replacement, $shift->start_at_local));

        $this->assertSwapRejected($shift, $replacement, 'requer autorização normativa específica');
        $this->assertSame(0, $replacement->shiftAssignments()->count());
    }

    public function test_swap_preserves_manual_24x72_and_rejects_unauthorized_night_continuity(): void
    {
        $owner = $this->createEmployee('Titular manual', $this->sectorA, LegalRegime::MunicipalStatutory);
        $replacement = $this->createEmployee('Substituto manual', $this->sectorA);
        LaborRuleProfile::createMunicipalStatutoryProfile('Perfil de teste', 'municipal', 'Fundamento fictício');
        $shift = ShiftAssignment::create([
            'employee_id' => $owner->id, 'origin' => ShiftOrigin::ManualAssignment,
            'shift_type' => ShiftType::Shift24x72, 'crosses_midnight' => true,
            'start_at_local' => '2026-10-06 07:00:00', 'end_at_local' => '2026-10-07 07:00:00',
            'start_at_utc' => '2026-10-06 10:00:00', 'end_at_utc' => '2026-10-07 10:00:00',
        ]);
        $midnight = app(ShiftMidnightService::class);
        $this->assertTrue($midnight->isAuthorizedCrossMidnightShift($shift, $owner));
        $this->assertFalse($replacement->getLaborRuleProfileForDate($shift->start_at_local)->isModalityAllowed('24x72'));

        $this->assertSwapRejected($shift, $replacement, 'não está autorizada');
        $this->assertSame(0, $replacement->shiftAssignments()->count());

        $authorized = $this->createEmployee('Substituto municipal', $this->sectorA, LegalRegime::MunicipalStatutory);
        $assigned = app(SwapShiftsAction::class)->execute($shift, $authorized, 'Cobertura manual', $this->adminUser);
        $this->assertSame(ShiftType::Shift24x72, $assigned->shift_type);
        $this->assertSame(ShiftOrigin::Swap, $assigned->origin);
        $this->assertNull($assigned->work_schedule_id);
        $this->assertTrue($assigned->isOvernight24x72());
        $this->assertTrue($midnight->isAuthorizedCrossMidnightShift($assigned, $authorized));
    }

    public function test_swap_rejects_closed_start_and_end_months_of_a_night_shift(): void
    {
        $owner = $this->createEmployee('Titular noturno', $this->sectorA);
        $replacement = $this->createEmployee('Substituto noturno', $this->sectorA);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h(['start_time' => '19:00', 'end_time' => '07:00']);
        $crossing = $this->plannedShift($owner, $schedule, '2026-10-31');
        $closed = $this->plannedShift($owner, $schedule, '2026-11-02');
        ClosedPeriod::create([
            'year' => 2026, 'month' => 11, 'status' => 'closed', 'snapshot_version' => 1,
            'closed_by' => $this->adminUser->id, 'closed_at' => now(),
        ]);

        $this->assertSwapRejected($crossing, $replacement, 'competência já fechada (11/2026)');

        Livewire::actingAs($this->adminUser)->test('admin.shifts-management')
            ->call('openSwapModal', $closed->id)
            ->set('swap_replacement_employee_id', $replacement->id)
            ->set('swap_reason', 'Cobertura de novembro')
            ->call('executeSwap')->assertHasErrors('swap_shift')->assertSee('competência já fechada');
        $this->assertSame(ShiftStatus::Scheduled, $closed->refresh()->status);
        $this->assertSame(0, $replacement->shiftAssignments()->count());
    }

    public function test_swap_blocks_overlaps_and_insufficient_rest_including_previous_swaps(): void
    {
        $owner = $this->createEmployee('Titular da equipe', $this->sectorA);
        $replacement = $this->createEmployee('Substituto da equipe', $this->sectorA);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $first = $this->plannedShift($owner, $schedule, '2026-10-05');
        $prior = app(SwapShiftsAction::class)->execute($first, $replacement, 'Cobertura anterior', $this->adminUser);
        $other = $this->createEmployee('Outro titular', $this->sectorA);
        $overlap = $this->plannedShift($other, $schedule, '2026-10-05');
        $next = $this->plannedShift($other, $schedule, '2026-10-06');
        $before = $this->plannedShift($other, $schedule, '2026-10-04');

        $this->assertSwapRejected($overlap, $replacement, 'Sobreposição');
        $this->assertSwapRejected($next, $replacement, '36h exigidas');
        $this->assertSwapRejected($before, $replacement, '36h exigidas');
        $this->assertSame($prior->id, $replacement->shiftAssignments()->active()->sole()->id);
    }

    public function test_swap_rejects_a_cancelled_source_from_an_already_open_form(): void
    {
        $owner = $this->createEmployee('Titular indisponível', $this->sectorA);
        $replacement = $this->createEmployee('Substituto disponível', $this->sectorA);
        $shift = $this->plannedShift($owner, app(ConfigureWorkScheduleAction::class)->createShift12h([]), '2026-10-06');
        $form = Livewire::actingAs($this->adminUser)->test('admin.shifts-management')->call('openSwapModal', $shift->id);
        $shift->update(['status' => ShiftStatus::Cancelled]);

        $form->set('swap_replacement_employee_id', $replacement->id)
            ->set('swap_reason', 'Formulário anterior ao cancelamento')
            ->call('executeSwap')->assertHasErrors('swap_shift')->assertSee('Somente plantões ativos');

        $this->assertSame(ShiftStatus::Cancelled, $shift->refresh()->status);
        $this->assertSame(0, $replacement->shiftAssignments()->count());
    }

    public function test_conflict_review_distinguishes_assignment_gaps_and_closed_months_in_one_batch(): void
    {
        $this->travelTo(Carbon::parse('2026-09-01'));
        $employee = $this->createEmployee('Servidor com vigências', $this->sectorA);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $assign = app(AssignWorkScheduleAction::class);
        $assign->execute($employee, $schedule, '2026-10-28', '2026-10-29', assignedBy: $this->adminUser);
        $assign->execute($employee, $schedule, '2026-11-01', assignedBy: $this->adminUser);
        $this->assertNull($employee->refresh()->work_schedule_id);
        $this->plannedShift($employee, $schedule, '2026-10-29');
        $gap = $this->plannedShift($employee, $schedule, '2026-10-31');
        $closed = $this->plannedShift($employee, $schedule, '2026-11-02');
        ClosedPeriod::create([
            'year' => 2026, 'month' => 11, 'status' => 'closed', 'snapshot_version' => 1,
            'closed_by' => $this->adminUser->id, 'closed_at' => now(),
        ]);

        $report = app(ValidateShiftConflictsAction::class)->execute($employee);

        $this->assertSame(['closed_period'], array_column($report['conflicts'], 'type'));
        $this->assertSame([$closed->id], array_column($report['conflicts'], 'shift_id'));
        $this->assertSame(['out_of_assignment_period'], array_column($report['warnings'], 'type'));
        $this->assertSame([$gap->id], array_column($report['warnings'], 'shift_id'));

        $replacement = $this->createEmployee('Cobertura entre vigências', $this->sectorA);
        $this->assertSwapRejected($closed, $replacement, '11/2026');
        $assigned = app(SwapShiftsAction::class)->execute($gap, $replacement, 'Competência em aberto', $this->adminUser);
        $this->assertSame('2026-10-31', $assigned->start_at_local->toDateString());
        $this->assertSame(ShiftStatus::Scheduled, $closed->refresh()->status);
    }

    public function test_reciprocal_swap_excludes_only_outgoing_shifts_and_preserves_both_journeys(): void
    {
        $owner = $this->createEmployee('Titular A', $this->sectorA);
        $replacement = $this->createEmployee('Titular B', $this->sectorA);
        $config = app(ConfigureWorkScheduleAction::class);
        $day = $this->plannedShift($owner, $config->createShift12h([]), '2026-10-31');
        $night = $this->plannedShift($replacement, $config->createShift12h([
            'start_time' => '19:00', 'end_time' => '07:00', 'break_minutes' => 30,
        ]), '2026-10-31');

        $this->assertSwapRejected($day, $replacement, '36h exigidas');
        $receivedDay = app(SwapShiftsAction::class)->execute($day, $replacement, 'Permuta de turnos', $this->managerA, $night);
        $receivedNight = $owner->shiftAssignments()->active()->sole();

        $this->assertSame($receivedDay->id, $replacement->shiftAssignments()->active()->sole()->id);
        $this->assertSame(ShiftStatus::Swapped, $day->refresh()->status);
        $this->assertSame(ShiftStatus::Swapped, $night->refresh()->status);
        $this->assertSame($day->work_schedule_id, $receivedDay->work_schedule_id);
        $this->assertSame($night->work_schedule_id, $receivedNight->work_schedule_id);
        $this->assertSame('2026-11-01 07:00', $receivedNight->end_at_local->format('Y-m-d H:i'));
        $this->assertSame(690, $receivedNight->expected_work_minutes);
        $this->assertSame('night', $receivedNight->recognized_turn);
        $this->assertSame($this->managerA->id, $receivedNight->assigned_by);
        $this->assertSame($replacement->id, $receivedNight->swapped_with_employee_id);
        $this->assertStringContainsString($night->shift_code, $receivedNight->notes);
        $this->assertTrue(app(ShiftMidnightService::class)->isAuthorizedCrossMidnightShift($receivedNight, $owner));
    }

    public function test_reciprocal_swap_checks_the_return_leg_on_its_own_date(): void
    {
        $owner = $this->createEmployee('Servidor temporário', $this->sectorA, LegalRegime::MunicipalStatutory);
        $replacement = $this->createEmployee('Servidor permanente', $this->sectorA);
        LaborRuleProfile::createMunicipalStatutoryProfile(
            'Autorização temporária', 'temporaria', 'Fundamento fictício', attributes: ['effective_until' => '2026-10-06'],
        );
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $first = $this->plannedShift($owner, $schedule, '2026-10-05');
        $second = $this->plannedShift($replacement, $schedule, '2026-10-07');

        $this->assertSwapRejected($first, $replacement, 'Servidor temporário em 07/10/2026', $second);
    }

    public function test_reciprocal_swap_rolls_back_the_first_transfer_if_the_second_insert_fails(): void
    {
        $owner = $this->createEmployee('Servidor A', $this->sectorA);
        $replacement = $this->createEmployee('Servidor B', $this->sectorA);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $first = $this->plannedShift($owner, $schedule, '2026-10-05');
        $second = $this->plannedShift($replacement, $schedule, '2026-10-07');
        Event::listen('eloquent.creating: '.ShiftAssignment::class, function (ShiftAssignment $shift) use ($owner) {
            if ($shift->employee_id === $owner->id) {
                $this->assertDatabaseCount('shift_assignments', 3);

                return false;
            }
        });

        $this->assertSwapRejected($first, $replacement, 'A permuta não foi concluída', $second);
    }

    public function test_swap_reloads_stale_instances_and_prevents_a_second_transfer(): void
    {
        $owner = $this->createEmployee('Titular original', $this->sectorA);
        $replacement = $this->createEmployee('Primeiro substituto', $this->sectorA);
        $other = $this->createEmployee('Segundo substituto', $this->sectorA);
        $shift = $this->plannedShift($owner, app(ConfigureWorkScheduleAction::class)->createShift12h([]), '2026-10-05');
        $stale = $shift->fresh();
        $assigned = app(SwapShiftsAction::class)->execute($shift, $replacement, 'Primeira permuta', $this->adminUser);

        $this->assertSwapRejected($stale, $other, 'Somente plantões ativos');
        $this->assertSame($replacement->id, $shift->refresh()->swapped_with_employee_id);
        $this->assertSame($assigned->id, $replacement->shiftAssignments()->sole()->id);
        $this->assertSame(0, $other->shiftAssignments()->count());
    }

    public function test_swap_respects_72_hours_across_months_and_restores_the_type_from_a_legacy_schedule(): void
    {
        LaborRuleProfile::createMunicipalStatutoryProfile('Plantões', 'plantoes', 'Fundamento fictício');
        $owner = $this->createEmployee('Titular municipal', $this->sectorA, LegalRegime::MunicipalStatutory);
        $replacement = $this->createEmployee('Substituto municipal', $this->sectorA, LegalRegime::MunicipalStatutory);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift24h([]);
        $legacy = $this->plannedShift($replacement, $schedule, '2026-10-30');
        $legacy->update(['origin' => ShiftOrigin::Swap, 'shift_type' => ShiftType::Swapped]);
        $early = $this->plannedShift($owner, $schedule, '2026-11-02');
        $early->update(['origin' => ShiftOrigin::Swap, 'shift_type' => ShiftType::Swapped]);

        $this->assertSwapRejected($early, $replacement, '72h exigidas');
        $eligible = $this->plannedShift($owner, $schedule, '2026-11-03');
        $eligible->update(['origin' => ShiftOrigin::Swap, 'shift_type' => ShiftType::Swapped]);
        $assigned = app(SwapShiftsAction::class)->execute($eligible, $replacement, 'Após descanso completo', $this->adminUser);

        $this->assertSame(ShiftType::Shift24x72, $assigned->shift_type);
        $this->assertSame(ShiftType::Swapped, $legacy->refresh()->shift_type);
        $this->assertSame(72.0, $legacy->end_at_utc->diffInHours($assigned->start_at_utc));
    }

    public function test_swap_denies_a_stale_replacement_after_a_sector_transfer(): void
    {
        $owner = $this->createEmployee('Titular da equipe', $this->sectorA);
        $replacement = $this->createEmployee('Servidor transferido', $this->sectorA);
        $shift = $this->plannedShift($owner, app(ConfigureWorkScheduleAction::class)->createShift12h([]), '2026-10-06');
        $replacement->fresh()->update(['sector_id' => $this->sectorB->id]);

        try {
            app(SwapShiftsAction::class)->execute($shift, $replacement, 'Mudança de setor', $this->managerA);
            $this->fail('O gestor não pode atribuir plantão fora do setor atual.');
        } catch (AuthorizationException $e) {
            $this->assertSame('Acesso não autorizado.', $e->getMessage());
        }

        $this->assertSame(ShiftStatus::Scheduled, $shift->refresh()->status);
        $this->assertDatabaseCount('shift_assignments', 1);
    }

    public function test_reciprocal_swap_rejects_an_unrelated_or_cancelled_return_shift(): void
    {
        $owner = $this->createEmployee('Origem', $this->sectorA);
        $replacement = $this->createEmployee('Destino', $this->sectorA);
        $other = $this->createEmployee('Outro servidor', $this->sectorA);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([]);
        $first = $this->plannedShift($owner, $schedule, '2026-10-05');
        $return = $this->plannedShift($replacement, $schedule, '2026-10-07');

        $this->assertSwapRejected($first, $other, 'não pertence', $return);
        $return->fresh()->update(['status' => ShiftStatus::Cancelled]);
        $this->assertSwapRejected($first, $replacement, 'Somente plantões ativos', $return);
    }

    private function assertSwapRejected(ShiftAssignment $source, Employee $replacement, string $message, ?ShiftAssignment $returnShift = null): void
    {
        $before = ShiftAssignment::orderBy('id')->get()->toArray();

        try {
            app(SwapShiftsAction::class)->execute($source, $replacement, 'Permuta de teste', $this->adminUser, $returnShift);
            $this->fail('A permuta deveria ter sido recusada.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        $this->assertSame($before, ShiftAssignment::orderBy('id')->get()->toArray());
    }
}
