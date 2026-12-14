<?php

namespace Tests\Feature;

use App\Domain\Attendance\Services\MonthlyAttendanceReportService;
use App\Domain\Company\Services\CurrentCompany;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\ClosedPeriod;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OpenConsolidatedReportContainmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Sector $sectorA;

    private Sector $sectorB;

    /** @var array<int, Employee> */
    private array $employees = [];

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::clear();
        CurrentCompany::get();

        $establishment = CurrentCompany::defaultEstablishment();
        $this->sectorA = Sector::create(['name' => 'Setor Saúde', 'establishment_id' => $establishment->id]);
        $this->sectorB = Sector::create(['name' => 'Setor Administração', 'establishment_id' => $establishment->id]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $schedule = WorkSchedule::createDefault40h();

        // 4 servidores (2 por setor) com 10 batidas cada em 2026-10 (40 batidas no total)
        $nsr = 1;
        for ($i = 1; $i <= 4; $i++) {
            $user = User::factory()->create(['name' => "Servidor Contenção {$i}", 'role' => UserRole::Employee]);
            $emp = Employee::create([
                'user_id' => $user->id,
                'sector_id' => $i <= 2 ? $this->sectorA->id : $this->sectorB->id,
                'work_schedule_id' => $schedule->id,
                'registration_number' => sprintf('CONT-%04d', $i),
                'cpf' => sprintf('%011d', 91000000000 + $i),
                'job_title' => 'Servidor',
                'legal_regime' => LegalRegime::MunicipalStatutory,
            ]);
            $this->employees[] = $emp;

            for ($day = 1; $day <= 5; $day++) {
                foreach ([['08:00:00', 'in'], ['12:00:00', 'out']] as [$time, $dir]) {
                    $localTs = sprintf('2026-10-%02d %s', $day, $time);
                    PunchEvent::create([
                        'id' => (string) Str::ulid(),
                        'establishment_id' => $establishment->id,
                        'employee_id' => $emp->id,
                        'user_id' => $user->id,
                        'nsr' => $nsr++,
                        'occurred_at_utc' => $localTs,
                        'occurred_at_local' => $localTs,
                        'timezone' => 'America/Fortaleza',
                        'utc_offset' => '-03:00',
                        'direction' => $dir,
                        'source' => 'web',
                        'collector_type' => 'web',
                        'fiscal_hash' => hash('sha256', "cf-{$nsr}"),
                        'audit_chain_hash' => hash('sha256', "ca-{$nsr}"),
                        'payload_hash' => hash('sha256', "cp-{$nsr}"),
                        'idempotency_key' => "cont-{$nsr}",
                        'created_at' => now(),
                    ]);
                }
            }
        }
    }

    public function test_dense_unfiltered_open_consolidation_is_blocked_with_sector_guidance_while_sector_and_employee_filters_pass(): void
    {
        // Simula calibração onde 4 servidores + 40 batidas = (4*50) + (40*30) = 1.400ms > 1.000ms (1s)
        // Já 1 setor (2 servidores + 20 batidas) = (2*50) + (20*30) = 700ms <= 1.000ms
        config()->set('reports.open_consolidation', [
            'sync_budget_seconds' => 1,
            'ms_per_employee' => 50.0,
            'ms_per_punch' => 30.0,
            'min_employees_for_punch_check' => 1,
        ]);

        // 1. Exportações HTTP sem filtro bloqueadas com 422 e orientação operacional
        $this->actingAs($this->admin)
            ->get(route('admin.reports.csv', ['year' => 2026, 'month' => 10]))
            ->assertStatus(422)
            ->assertSee('Filtre por setor ou estabelecimento', false);

        $this->actingAs($this->admin)
            ->get(route('admin.reports.pdf', ['year' => 2026, 'month' => 10]))
            ->assertStatus(422)
            ->assertSee('snapshots', false);

        // 2. Interface Livewire exibe aviso operacional e impede geração global densa em aberto
        Livewire::actingAs($this->admin)
            ->test('admin.reports')
            ->set('year', 2026)
            ->set('month', 10)
            ->assertSee('Emissão por setor recomendada', false)
            ->call('generateReport')
            ->assertSet('reportRequested', false)
            ->assertSee('Filtre por setor ou estabelecimento', false);

        // 3. Filtrando por setor (2 servidores, 20 batidas -> 700ms <= 1.000ms) libera CSV, PDF e prévia Livewire
        $this->actingAs($this->admin)
            ->get(route('admin.reports.csv', ['year' => 2026, 'month' => 10, 'sector_id' => $this->sectorA->id]))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('admin.reports.pdf', ['year' => 2026, 'month' => 10, 'sector_id' => $this->sectorA->id]))
            ->assertOk()
            ->assertSee('Setor Saúde', false);

        Livewire::actingAs($this->admin)
            ->test('admin.reports')
            ->set('year', 2026)
            ->set('month', 10)
            ->set('sectorId', (string) $this->sectorA->id)
            ->call('generateReport')
            ->assertSet('reportRequested', true)
            ->assertDontSee('Emissão por setor recomendada', false);

        // 4. Consulta de servidor individual sempre é permitida
        $this->actingAs($this->admin)
            ->get(route('admin.reports.pdf', ['year' => 2026, 'month' => 10, 'employee_id' => $this->employees[0]->id]))
            ->assertOk();
    }

    public function test_closed_competence_via_snapshots_is_never_blocked_even_with_strict_open_budget(): void
    {
        config()->set('reports.open_consolidation', [
            'sync_budget_seconds' => 1,
            'ms_per_employee' => 500.0,
            'ms_per_punch' => 100.0,
            'min_employees_for_punch_check' => 1,
        ]);

        $establishment = CurrentCompany::defaultEstablishment();
        $closed = ClosedPeriod::create([
            'year' => 2026,
            'month' => 10,
            'status' => 'closed',
            'version' => 1,
            'closed_by' => $this->admin->id,
            'closed_at' => now(),
            'employees_count' => count($this->employees),
        ]);

        foreach ($this->employees as $emp) {
            ClosedPeriodEmployeeSnapshot::create([
                'id' => (string) Str::ulid(),
                'closed_period_id' => $closed->id,
                'employee_id' => $emp->id,
                'version' => 1,
                'employee_snapshot' => [
                    'name' => $emp->user->name,
                    'registration_number' => $emp->registration_number,
                    'cpf' => $emp->cpf,
                    'legal_regime' => LegalRegime::MunicipalStatutory->value,
                    'job_title' => 'Servidor',
                    'sector_id' => $emp->sector_id,
                    'department' => $emp->sector->name,
                    'establishment_id' => $establishment->id,
                    'establishment_name' => $establishment->name,
                ],
                'schedule_snapshot' => ['name' => 'Jornada 40h', 'modality' => 'fixed'],
                'shifts_snapshot' => [],
                'rule_profile_snapshot' => [],
                'journey_snapshot' => [],
                'treatment_snapshot' => [],
                'occurrence_snapshot' => [],
                'time_bank_snapshot' => [],
                'calendar_snapshot' => [],
                'snapshot_hash' => hash('sha256', "snap-{$emp->id}"),
            ]);
        }

        $assessment = app(MonthlyAttendanceReportService::class)
            ->assessOpenConsolidationScope(2026, 10, $this->admin);
        $this->assertFalse($assessment['blocked']);
        $this->assertTrue($assessment['is_closed']);

        $this->actingAs($this->admin)
            ->get(route('admin.reports.csv', ['year' => 2026, 'month' => 10]))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('admin.reports.pdf', ['year' => 2026, 'month' => 10]))
            ->assertOk();
    }

    public function test_sparse_open_competence_within_empirical_budget_is_not_arbitrarily_blocked(): void
    {
        // Em 2026-09 não há batidas: 4*50ms + 0 = 200ms <= 1.000ms (mesma calibração que bloqueou 2026-10 denso)
        config()->set('reports.open_consolidation', [
            'sync_budget_seconds' => 1,
            'ms_per_employee' => 50.0,
            'ms_per_punch' => 30.0,
            'min_employees_for_punch_check' => 1,
        ]);

        $assessment = app(MonthlyAttendanceReportService::class)
            ->assessOpenConsolidationScope(2026, 9, $this->admin);

        $this->assertFalse($assessment['blocked']);
        $this->assertSame(4, $assessment['employees_count']);
        $this->assertSame(0, $assessment['punches_count']);

        $this->actingAs($this->admin)
            ->get(route('admin.reports.csv', ['year' => 2026, 'month' => 9]))
            ->assertOk();
    }
}
