<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReopenMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyBatchContext;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Enums\AttendanceReviewStatus;
use App\Enums\LegalRegime;
use App\Enums\ShiftOrigin;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\MonthlyAttendanceReview;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MonthlyAttendanceReviewTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Establishment $establishment;

    protected Sector $sectorA;

    protected Sector $sectorB;

    protected User $adminUser;

    protected User $managerA;

    protected User $managerB;

    protected WorkSchedule $standardSchedule;

    private int $employeeSequence = 0;

    private int $punchSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura Municipal Teste',
            'trade_name' => 'Prefeitura Teste',
            'cnpj' => '12345678000195',
            'rep_p_software_name' => 'PontoFacil',
            'rep_p_software_version' => '2.0.0',
        ]);

        $this->establishment = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Paço Municipal',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '12345678000195',
        ]);

        $this->adminUser = User::create([
            'name' => 'Administrador RH',
            'email' => 'admin@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $this->managerA = User::create([
            'name' => 'Gestor Saúde',
            'email' => 'gestor.saude@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);

        $this->managerB = User::create([
            'name' => 'Gestor Obras',
            'email' => 'gestor.obras@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);

        $this->sectorA = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Saúde e Vigilância',
            'manager_id' => $this->managerA->id,
        ]);

        $this->sectorB = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Infraestrutura e Obras',
            'manager_id' => $this->managerB->id,
        ]);

        $this->standardSchedule = WorkSchedule::create([
            'company_id' => $this->company->id,
            'name' => 'Administrativo Padrão',
            'code' => 'ADM-40',
            'modality' => WorkScheduleModality::FixedWeekly,
            'expected_daily_minutes' => 480,
            'expected_weekly_minutes' => 2400,
            'tolerance_minutes' => 5,
            'daily_tolerance_minutes' => 10,
            'schedule_data' => [
                'monday' => ['entry' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'exit' => '17:00'],
                'tuesday' => ['entry' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'exit' => '17:00'],
                'wednesday' => ['entry' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'exit' => '17:00'],
                'thursday' => ['entry' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'exit' => '17:00'],
                'friday' => ['entry' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'exit' => '17:00'],
            ],
        ]);
    }

    protected function createEmployee(string $name, Sector $sector, ?WorkSchedule $schedule = null): Employee
    {
        $employeeNumber = ++$this->employeeSequence;
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $schedule?->id,
            'registration_number' => sprintf('MAT-TEST-%04d', $employeeNumber),
            'cpf' => sprintf('%011d', 10000000000 + $employeeNumber),
            'job_title' => 'Servidor Público',
            'legal_regime' => LegalRegime::CLT,
            'daily_workload_minutes' => 480,
            'weekly_workload_minutes' => 2400,
            'admission_date' => '2026-01-01',
        ]);
    }

    protected function registerPunch(Employee $employee, Carbon $time, string $direction): PunchEvent
    {
        $nsr = ++$this->punchSequence;

        return PunchEvent::create([
            'id' => sprintf('01K%023d', $nsr),
            'establishment_id' => $this->establishment->id,
            'employee_id' => $employee->id,
            'user_id' => $employee->user_id,
            'nsr' => $nsr,
            'direction' => $direction,
            'occurred_at_utc' => $time->copy()->utc(),
            'occurred_at_local' => $time,
            'fiscal_hash' => hash('sha256', 'fiscal-'.$nsr),
            'audit_chain_hash' => hash('sha256', 'audit-'.$nsr),
            'payload_hash' => hash('sha256', 'payload-'.$nsr),
            'hash_type_7' => hash('sha256', $direction.'-'.$time->timestamp),
            'integrity_hash' => hash('sha256', $direction.'-'.$time->timestamp),
        ]);
    }

    /**
     * 1. Gestores conferem apenas equipes autorizadas; Admin confere qualquer servidor.
     */
    public function test_gestores_conferem_apenas_equipes_autorizadas(): void
    {
        $empA = $this->createEmployee('Servidor Setor A', $this->sectorA, $this->standardSchedule);
        $empB = $this->createEmployee('Servidor Setor B', $this->sectorB, $this->standardSchedule);

        $action = app(ReviewMonthlyAttendanceAction::class);

        // Gestor A confere servidor de sua equipe com sucesso
        $reviewA = $action->reviewEmployee(
            employee: $empA,
            year: 2026,
            month: 10,
            reviewer: $this->managerA,
        );
        $this->assertEquals(AttendanceReviewStatus::Reviewed, $reviewA->status);
        $this->assertEquals($this->managerA->id, $reviewA->reviewed_by);

        // Gestor A tenta conferir servidor do Setor B -> Proibido
        $this->expectException(AuthorizationException::class);
        $action->reviewEmployee(
            employee: $empB,
            year: 2026,
            month: 10,
            reviewer: $this->managerA,
        );
    }

    /**
     * Admin pode conferir colaboradores de qualquer setor.
     */
    public function test_admin_pode_conferir_qualquer_equipe(): void
    {
        $empB = $this->createEmployee('Servidor Setor B', $this->sectorB, $this->standardSchedule);
        $action = app(ReviewMonthlyAttendanceAction::class);

        $review = $action->reviewEmployee(
            employee: $empB,
            year: 2026,
            month: 10,
            reviewer: $this->adminUser,
        );

        $this->assertEquals(AttendanceReviewStatus::Reviewed, $review->status);
        $this->assertEquals($this->adminUser->id, $review->reviewed_by);
    }

    /**
     * 2. Idempotência e Concorrência: Atualizações sucessivas não duplicam registros.
     */
    public function test_conferencia_idempotente_e_concorrente(): void
    {
        $emp = $this->createEmployee('Servidor Idempotente', $this->sectorA, $this->standardSchedule);
        $action = app(ReviewMonthlyAttendanceAction::class);

        $review1 = $action->reviewEmployee($emp, 2026, 10, $this->managerA, 'Primeira checagem');
        $review2 = $action->reviewEmployee($emp, 2026, 10, $this->managerA, 'Segunda checagem atualizada');

        $this->assertEquals($review1->id, $review2->id);
        $this->assertEquals(1, MonthlyAttendanceReview::where('employee_id', $emp->id)->where('year', 2026)->where('month', 10)->count());
        $this->assertEquals('Segunda checagem atualizada', $review2->reservation_notes);
    }

    /**
     * 3. Ausência de escala e plantões: apuração identifica ocorrências e escala de plantão.
     */
    public function test_ausencia_de_escala_e_plantoes(): void
    {
        // Colaborador sem escala
        $empSemEscala = $this->createEmployee('Servidor Sem Escala', $this->sectorA, null);

        $service = app(MonthlyAttendanceReviewService::class);
        $dataSemEscala = $service->resolveEmployeeReviewData($empSemEscala, 2026, 10);

        $this->assertTrue($dataSemEscala['has_unresolved_occurrences']);
        $this->assertTrue(collect($dataSemEscala['occurrences'])->some(fn ($o) => str_contains($o, 'sem escala')));

        $empPlantao = $this->createEmployee('Plantoneiro Samu', $this->sectorA, $this->standardSchedule);
        $startLocal = Carbon::parse('2026-10-01 07:00:00');
        $endLocal = Carbon::parse('2026-10-01 19:00:00');
        ShiftAssignment::create([
            'employee_id' => $empPlantao->id,
            'start_at_utc' => $startLocal->copy()->utc(),
            'end_at_utc' => $endLocal->copy()->utc(),
            'start_at_local' => $startLocal,
            'end_at_local' => $endLocal,
            'timezone' => 'America/Sao_Paulo',
            'shift_type' => ShiftType::Regular,
            'origin' => ShiftOrigin::GeneratedCycle,
            'expected_work_minutes' => 720,
            'break_minutes' => 60,
        ]);

        $dataPlantao = $service->resolveEmployeeReviewData($empPlantao, 2026, 10);
        $this->assertNotNull($dataPlantao['schedule_name']);
    }

    /**
     * 4. Exigência de ressalva/justificativa fundamentada para ocorrências.
     */
    public function test_exigencia_de_ressalva_para_servidor_com_ocorrencia(): void
    {
        $emp = $this->createEmployee('Servidor Com Batida Impar', $this->sectorA, $this->standardSchedule);

        // Registra batida ímpar (incompleta) no dia 01/10/2026
        $this->registerPunch($emp, Carbon::parse('2026-10-01 08:00:00'), 'in');

        $action = app(ReviewMonthlyAttendanceAction::class);

        // Tentar confirmar sem ressalva -> Falha com InvalidArgumentException
        try {
            $action->reviewEmployee($emp, 2026, 10, $this->managerA, null);
            $this->fail('Deveria ter lançado InvalidArgumentException devido à ausência de ressalva.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('É obrigatório fornecer uma ressalva/justificativa', $e->getMessage());
        }

        // Confirmar com ressalva fundamentada -> Sucesso com ReviewedWithReservation
        $review = $action->reviewEmployee(
            employee: $emp,
            year: 2026,
            month: 10,
            reviewer: $this->managerA,
            reservationNotes: 'Esqueceu o crachá no fim do expediente, saída autorizada verbalmente.'
        );

        $this->assertEquals(AttendanceReviewStatus::ReviewedWithReservation, $review->status);
        $this->assertEquals('Esqueceu o crachá no fim do expediente, saída autorizada verbalmente.', $review->reservation_notes);
    }

    /**
     * 5. Conferência em lote apenas de registros elegíveis (sem ocorrências pendentes).
     */
    public function test_conferencia_em_lote_apenas_registros_elegiveis(): void
    {
        $empElegivel1 = $this->createEmployee('Elegível Um', $this->sectorA, $this->standardSchedule);
        $empElegivel2 = $this->createEmployee('Elegível Dois', $this->sectorA, $this->standardSchedule);

        $empComOcorrencia = $this->createEmployee('Com Batida Impar', $this->sectorA, $this->standardSchedule);
        $this->registerPunch($empComOcorrencia, Carbon::parse('2026-10-01 08:00:00'), 'in');

        $action = app(ReviewMonthlyAttendanceAction::class);

        $result = $action->reviewBatch(
            employeeIds: [$empElegivel1->id, $empElegivel2->id, $empComOcorrencia->id],
            year: 2026,
            month: 10,
            reviewer: $this->managerA,
        );

        $this->assertEquals(2, $result['reviewed_count']);
        $this->assertEquals(1, $result['skipped_count']);
        $this->assertContains($empComOcorrencia->id, $result['skipped_ids']);

        $this->assertEquals(AttendanceReviewStatus::Reviewed, MonthlyAttendanceReview::where('employee_id', $empElegivel1->id)->value('status'));
        $this->assertEquals(AttendanceReviewStatus::Reviewed, MonthlyAttendanceReview::where('employee_id', $empElegivel2->id)->value('status'));
        $this->assertNull(MonthlyAttendanceReview::where('employee_id', $empComOcorrencia->id)->first());
    }

    /**
     * 6. Bloqueio de fechamento ordinário se houver conferências obrigatórias ausentes ou ocorrências não resolvidas.
     */
    public function test_bloqueio_de_fechamento_ordinario_por_pendencias(): void
    {
        $emp = $this->createEmployee('Servidor Teste Fechamento', $this->sectorA, $this->standardSchedule);
        $closeAction = app(CloseMonthlyPeriodAction::class);

        // Tentativa de fechar sem ter conferido o servidor -> Bloqueado
        try {
            $closeAction->execute(
                year: 2026,
                month: 10,
                closedBy: $this->adminUser
            );
            $this->fail('Deveria ter bloqueado o fechamento por falta de conferência.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('sem conferência concluída', $e->getMessage());
        }

        // Realizar conferência pelo gestor
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 10, $this->managerA);

        // Agora fechar -> Sucesso!
        $closedPeriod = $closeAction->execute(
            year: 2026,
            month: 10,
            closedBy: $this->adminUser
        );

        $this->assertEquals('closed', $closedPeriod->status);

        // As reviews foram vinculadas ao closed_period_id
        $review = MonthlyAttendanceReview::where('employee_id', $emp->id)->where('year', 2026)->where('month', 10)->first();
        $this->assertEquals($closedPeriod->id, $review->closed_period_id);
    }

    /**
     * 7. Consulta da competência fechada utiliza exclusivamente snapshots, nunca recálculo ao vivo.
     */
    public function test_consulta_competencia_fechada_utiliza_exclusivamente_snapshots(): void
    {
        $emp = $this->createEmployee('Servidor Snapshot Imutavel', $this->sectorA, $this->standardSchedule);

        // Batidas no dia 01/10/2026: 08:00 - 12:00, 13:00 - 17:00 (8h = 480 min)
        $day = Carbon::parse('2026-10-01');
        $this->registerPunch($emp, $day->copy()->setTime(8, 0), 'in');
        $this->registerPunch($emp, $day->copy()->setTime(12, 0), 'out');
        $this->registerPunch($emp, $day->copy()->setTime(13, 0), 'in');
        $this->registerPunch($emp, $day->copy()->setTime(17, 0), 'out');

        // Homologar e fechar
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 10, $this->managerA);
        app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->adminUser);

        // Consulta através do serviço
        $service = app(MonthlyAttendanceReviewService::class);
        $dataBefore = $service->resolveEmployeeReviewData($emp, 2026, 10);
        $this->assertTrue($dataBefore['is_closed']);
        $this->assertTrue($dataBefore['from_snapshot']);

        // Simular alteração da escala atual no banco DEPOIS do fechamento (ex: muda escala para 20h semanais)
        $newSchedule = WorkSchedule::create([
            'company_id' => $this->company->id,
            'name' => 'Escala Reduzida Posterior',
            'code' => 'ESC-20',
            'modality' => WorkScheduleModality::FixedWeekly,
            'expected_daily_minutes' => 240,
            'expected_weekly_minutes' => 1200,
            'schedule_data' => [],
        ]);
        $emp->update(['work_schedule_id' => $newSchedule->id]);

        // A consulta da competência FECHADA deve manter os dados congelados do snapshot original
        $dataAfter = $service->resolveEmployeeReviewData($emp, 2026, 10);
        $this->assertEquals($dataBefore['scheduled_minutes'], $dataAfter['scheduled_minutes']);
        $this->assertEquals('Administrativo Padrão', $dataAfter['schedule_name']);
        $this->assertTrue($dataAfter['from_snapshot']);
    }

    /**
     * 8. Reabertura auditada desvincula as reviews e permite nova homologação e fechamento.
     */
    public function test_reabertura_auditada_desvincula_reviews_e_permite_refechamento(): void
    {
        $emp = $this->createEmployee('Servidor Reabertura', $this->sectorA, $this->standardSchedule);
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 10, $this->managerA);

        $closed = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $this->adminUser);
        $this->assertEquals('closed', $closed->status);

        // Tentativa de reabrir sem justificativa suficiente (< 10 caracteres) -> Falha
        try {
            app(ReopenMonthlyPeriodAction::class)->execute(2026, 10, $this->adminUser, 'Curta');
            $this->fail('Deveria ter lançado InvalidArgumentException por justificativa curta.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('mínimo 10 caracteres', $e->getMessage());
        }

        // Reabertura com justificativa formal válida
        $reopened = app(ReopenMonthlyPeriodAction::class)->execute(
            year: 2026,
            month: 10,
            reopenedBy: $this->adminUser,
            reason: 'Reabertura para inclusão de atestado médico retrospectivo deferido pela junta.'
        );

        $this->assertEquals('reopened', $reopened->status);

        // Closed period id foi desvinculado das reviews
        $review = MonthlyAttendanceReview::where('employee_id', $emp->id)->where('year', 2026)->where('month', 10)->first();
        $this->assertNull($review->closed_period_id);
    }

    /**
     * 9. Componente Livewire: RH consegue selecionar setor, identificar pendências, conferir e fechar mês.
     */
    public function test_componente_livewire_permite_rh_identificar_pendencias_conferir_e_fechar(): void
    {
        $emp = $this->createEmployee('Servidor Livewire', $this->sectorA, $this->standardSchedule);

        $this->actingAs($this->adminUser);

        Livewire::test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->assertSee('Conferência Mensal de Frequência')
            ->assertSee('Setores para conferência')
            ->assertSee('Saúde e Vigilância')
            ->assertDontSee('Servidor Livewire')
            ->call('selectSector', (string) $this->sectorA->id)
            ->assertSee('Servidor Livewire')
            ->assertSee('Aguardando conferência')
            ->call('openReviewModal', $emp->id)
            ->assertSet('showReviewModal', true)
            ->set('reservationNotes', 'Conferência regular aprovada pelo RH.')
            ->call('confirmSingleReview')
            ->assertSet('showReviewModal', false)
            ->call('openCloseModal')
            ->assertSet('showCloseModal', true)
            ->set('closeNotes', 'Mês homologado com sucesso pelo RH.')
            ->call('confirmClosePeriod')
            ->assertSet('showCloseModal', false);

        $period = ClosedPeriod::findForPeriod(2026, 10);
        $this->assertNotNull($period);
        $this->assertEquals('closed', $period->status);
    }

    /**
     * 10. Abrir /admin/monthly-review sem setor selecionado não executa cálculo de jornada nem consulta tabelas pesadas.
     */
    public function test_initial_open_without_sector_does_not_calculate_journeys(): void
    {
        $empA = $this->createEmployee('Servidor A', $this->sectorA, $this->standardSchedule);
        $empB = $this->createEmployee('Servidor B', $this->sectorB, $this->standardSchedule);
        $this->registerPunch($empA, Carbon::parse('2026-10-01 08:00:00'), 'in');
        $this->registerPunch($empB, Carbon::parse('2026-10-01 08:00:00'), 'in');

        $queriesExecuted = [];
        DB::listen(function ($query) use (&$queriesExecuted): void {
            $queriesExecuted[] = strtolower($query->sql);
        });

        $this->actingAs($this->adminUser);

        Livewire::test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->assertSee('Setores para conferência')
            ->assertSee('Saúde e Vigilância')
            ->assertSee('Infraestrutura e Obras')
            ->assertDontSee('Servidor A')
            ->assertDontSee('Servidor B');

        foreach ($queriesExecuted as $sql) {
            $this->assertStringNotContainsString('punch_events', $sql, 'Não deve consultar punch_events na tela inicial.');
            $this->assertStringNotContainsString('time_entries', $sql, 'Não deve consultar time_entries na tela inicial.');
            $this->assertStringNotContainsString('shift_assignments', $sql, 'Não deve consultar shift_assignments na tela inicial.');
            $this->assertStringNotContainsString('treatment_events', $sql, 'Não deve consultar treatment_events na tela inicial.');
            $this->assertStringNotContainsString('closed_period_employee_snapshots', $sql, 'Não deve consultar snapshots na tela inicial.');
        }
    }

    /**
     * 11. Administrador vê todos os setores e card "Sem Setor" quando aplicável; Gestor vê apenas seus setores (incluindo múltiplos responsáveis).
     */
    public function test_sector_visibility_for_admin_and_multiple_managers_and_unassigned_card(): void
    {
        $this->createEmployee('Servidor A', $this->sectorA, $this->standardSchedule);
        $this->createEmployee('Servidor B', $this->sectorB, $this->standardSchedule);

        // Colaborador sem setor
        $unassignedUser = User::create([
            'name' => 'Servidor Sem Lotacao',
            'email' => 'semlotacao@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);
        $empUnassigned = Employee::create([
            'user_id' => $unassignedUser->id,
            'sector_id' => null,
            'work_schedule_id' => $this->standardSchedule->id,
            'registration_number' => 'MAT-9999',
            'cpf' => '99988877766',
            'job_title' => 'Servidor Geral',
            'legal_regime' => LegalRegime::CLT,
        ]);

        // Co-gestor adicionado como segundo responsável do Setor A
        $coManagerA = User::create([
            'name' => 'Coordenador Adjunto Saúde',
            'email' => 'adjunto.saude@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);
        $this->sectorA->syncManagers([$this->managerA->id, $coManagerA->id]);

        // Admin vê Setor A, Setor B e o card "Sem Setor"
        Livewire::actingAs($this->adminUser)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->assertSee('Saúde e Vigilância')
            ->assertSee('Infraestrutura e Obras')
            ->assertSee('Sem Setor')
            ->call('selectSector', 'unassigned')
            ->assertSee('Servidor Sem Lotacao')
            ->assertDontSee('Servidor A')
            ->call('backToSectors')
            ->assertSet('sectorId', '')
            ->assertSee('Setores para conferência');

        // Segundo responsável (coManagerA) vê apenas o Setor A e NÃO vê Setor B nem "Sem Setor"
        Livewire::actingAs($coManagerA)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->assertSee('Saúde e Vigilância')
            ->assertDontSee('Infraestrutura e Obras')
            ->assertDontSee('Sem Setor')
            ->call('selectSector', (string) $this->sectorA->id)
            ->assertSee('Servidor A')
            ->assertDontSee('Servidor B');

        // Gestor sem nenhum setor vinculado vê mensagem orientativa
        $unlinkedManager = User::create([
            'name' => 'Gestor Sem Setor',
            'email' => 'gestor.vazio@pref.local',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);
        Livewire::actingAs($unlinkedManager)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->assertSee('Você não possui setores vinculados sob sua responsabilidade');

        $this->assertNotNull($empUnassigned->id);
    }

    public function test_sector_search_preserves_empty_sectors_and_uses_the_selected_competence(): void
    {
        Livewire::actingAs($this->adminUser)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->set('sectorSearch', '  SAUDE  ')
            ->assertSee('Saúde e Vigilância')
            ->assertSee('0 servidores')
            ->assertDontSee('Infraestrutura e Obras')
            ->set('sectorSearch', 'sem correspondência')
            ->assertSee('Nenhum setor encontrado.')
            ->call('selectCompetence', '2025-13')
            ->assertHasErrors('competence')
            ->assertSet('month', 10)
            ->call('selectCompetence', '2025-09')
            ->assertHasNoErrors('competence')
            ->assertSet('year', 2025)
            ->assertSet('month', 9)
            ->assertSee(route('admin.reports.pdf', ['year' => 2025, 'month' => 9]));
    }

    /**
     * 12. Gestor não consegue consultar setor não autorizado nem 'unassigned' manipulando sectorId.
     */
    public function test_manager_cannot_access_unauthorized_sector_or_unassigned(): void
    {
        Livewire::actingAs($this->managerA)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->call('selectSector', (string) $this->sectorB->id)
            ->assertForbidden();

        Livewire::actingAs($this->managerA)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->set('sectorId', 'unassigned')
            ->assertForbidden();
    }

    public function test_manager_cannot_open_review_details_outside_authorized_sectors(): void
    {
        $employee = $this->createEmployee('Servidor de outro setor', $this->sectorB, $this->standardSchedule);

        Livewire::actingAs($this->managerA)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10, 'sectorId' => (string) $this->sectorA->id])
            ->call('openReviewModal', $employee->id)
            ->assertForbidden();
    }

    /**
     * 13. Busca SQL por nome, CPF e matrícula, filtro por status e seleção em lote apenas da página atual.
     */
    public function test_sql_search_status_filter_and_current_page_batch_selection(): void
    {
        // Criar 25 colaboradores elegíveis no Setor A (Página 1 = 20, Página 2 = 5)
        $created = [];
        for ($i = 1; $i <= 25; $i++) {
            $created[] = $this->createEmployee(sprintf('Colaborador Paginado %02d', $i), $this->sectorA, $this->standardSchedule);
        }

        // Criar 1 colaborador com batida ímpar (com ocorrência)
        $empOccurrence = $this->createEmployee('Valdemar Ocorrencia Especial', $this->sectorA, $this->standardSchedule);
        $empOccurrence->update(['cpf' => '11122233399', 'registration_number' => 'MAT-ESP-777']);
        $this->registerPunch($empOccurrence, Carbon::parse('2026-10-01 08:00:00'), 'in');

        // Conferir 1 colaborador sem ressalva e 1 com ressalva
        $action = app(ReviewMonthlyAttendanceAction::class);
        $action->reviewEmployee($created[0], 2026, 10, $this->managerA);
        $action->reviewEmployee($created[1], 2026, 10, $this->managerA, 'Ressalva de teste registrada.');

        $component = Livewire::actingAs($this->managerA)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->call('selectSector', (string) $this->sectorA->id);

        // Na página 1 existem 20 itens (19 elegíveis + 1 com ocorrência, pois ordena por id desc)
        $component->set('selectAll', true);
        $selectedOnPage1 = $component->get('selectedIds');
        $this->assertCount(19, $selectedOnPage1, 'Deve selecionar apenas os 19 elegíveis da página 1 (de 20 itens na página).');
        $this->assertNotContains($empOccurrence->id, $selectedOnPage1);

        // Ir para página 2 deve limpar a seleção e permitir selecionar apenas os 6 restantes da página 2
        $component->call('nextPage')
            ->assertSet('page', 2)
            ->assertSet('selectedIds', [])
            ->set('selectAll', true);
        $this->assertCount(6, $component->get('selectedIds'));

        // Busca SQL por nome, CPF e matrícula
        $component->set('search', 'Valdemar')
            ->assertSet('page', 1)
            ->assertSee('Valdemar Ocorrencia Especial')
            ->assertDontSee('Colaborador Paginado 01');

        $component->set('search', '11122233399')
            ->assertSee('Valdemar Ocorrencia Especial');

        $component->set('search', 'MAT-ESP-777')
            ->assertSee('Valdemar Ocorrencia Especial');

        // Filtro por status
        $component->call('clearFilters')
            ->set('statusFilter', AttendanceReviewStatus::Reviewed->value)
            ->assertSee($created[0]->user->name)
            ->assertDontSee($created[1]->user->name);

        $component->set('statusFilter', AttendanceReviewStatus::ReviewedWithReservation->value)
            ->assertSee($created[1]->user->name)
            ->assertDontSee($created[0]->user->name);

        $component->set('statusFilter', AttendanceReviewStatus::WithOccurrences->value)
            ->assertSee('Valdemar Ocorrencia Especial')
            ->assertDontSee($created[0]->user->name);

        $component->set('statusFilter', 'unreviewed')
            ->set('search', 'MAT-ESP-777')
            ->assertSee('Valdemar Ocorrencia Especial')
            ->assertSee('1 ocorrência')
            ->assertSee(route('admin.reports.pdf', ['year' => 2026, 'month' => 10, 'sector_id' => $this->sectorA->id]))
            ->call('backToSectors')
            ->call('selectSector', (string) $this->sectorA->id)
            ->assertSet('search', 'MAT-ESP-777')
            ->assertSet('statusFilter', 'unreviewed')
            ->assertSee('Valdemar Ocorrencia Especial');
    }

    public function test_exact_occurrence_count_clamps_page_and_keeps_daily_details(): void
    {
        $notScheduled = $this->createEmployee('Filtro sem escala', $this->sectorA);
        $incomplete = $this->createEmployee('Filtro com batida ímpar', $this->sectorA, $this->standardSchedule);
        $this->registerPunch($incomplete, Carbon::parse('2026-10-01 08:00:00'), 'in');
        $pending = $this->createEmployee('Filtro aguardando conferência', $this->sectorA, $this->standardSchedule);
        $outside = $this->createEmployee('Filtro de outro setor', $this->sectorB);

        $service = app(MonthlyAttendanceReviewService::class);
        $first = $service->getPaginatedSectorOverview(2026, 10, $this->managerA, $this->sectorA->id,
            'Filtro', AttendanceReviewStatus::WithOccurrences->value, 1, 1);
        $last = $service->getPaginatedSectorOverview(2026, 10, $this->managerA, $this->sectorA->id,
            'Filtro', AttendanceReviewStatus::WithOccurrences->value, 99, 1);
        $waiting = $service->getPaginatedSectorOverview(2026, 10, $this->managerA, $this->sectorA->id,
            'Filtro', AttendanceReviewStatus::Pending->value);

        $this->assertSame(2, $first['total_filtered']);
        $this->assertSame($incomplete->id, $first['items'][0]['employee_id']);
        $this->assertNotEmpty($first['items'][0]['occurrences']);
        $this->assertSame(2, $last['current_page']);
        $this->assertSame($notScheduled->id, $last['items'][0]['employee_id']);
        $this->assertSame([$pending->id], array_column($waiting['items'], 'employee_id'));
        $this->assertNotContains($outside->id, array_column($waiting['items'], 'employee_id'));
    }

    /**
     * 14. Validação global no fechamento: setor aberto 100% conferido não permite fechar se outro setor tiver pendência.
     */
    public function test_global_closing_validation_blocks_close_when_another_sector_has_pending_employees(): void
    {
        $empA = $this->createEmployee('Servidor Setor A Conferido', $this->sectorA, $this->standardSchedule);
        $empB = $this->createEmployee('Servidor Setor B Pendente', $this->sectorB, $this->standardSchedule);

        // Conferir todos do Setor A, deixando o Setor B pendente
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($empA, 2026, 10, $this->adminUser);

        // Admin abre o Setor A (que está 100% conferido) e tenta fechar a competência
        Livewire::actingAs($this->adminUser)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->call('selectSector', (string) $this->sectorA->id)
            ->call('openCloseModal')
            ->assertSet('showCloseModal', false)
            ->assertDispatched('app-modal-alert');

        // Após conferir também o Setor B, o fechamento global é liberado
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($empB, 2026, 10, $this->adminUser);

        Livewire::actingAs($this->adminUser)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->call('selectSector', (string) $this->sectorA->id)
            ->call('openCloseModal')
            ->assertSet('showCloseModal', true)
            ->call('confirmClosePeriod')
            ->assertSet('showCloseModal', false);

        $this->assertTrue(ClosedPeriod::isClosed(2026, 10));
    }

    /**
     * 15. Teste de carga/escala (1.000 funcionários em 5 setores, 200 por setor):
     * - Acesso inicial processa 0 funcionários.
     * - Seleção de 1 setor com paginação de 20 processa exatamente 20 funcionários (nunca 200 nem 1.000).
     */
    public function test_load_scale_1000_employees_across_5_sectors_processes_only_current_page(): void
    {
        $sectors = [$this->sectorA, $this->sectorB];
        for ($s = 3; $s <= 5; $s++) {
            $sectors[] = Sector::create([
                'establishment_id' => $this->establishment->id,
                'name' => "Setor Escala {$s}",
            ]);
        }

        $now = now()->toDateTimeString();
        $seq = 1;

        foreach ($sectors as $sector) {
            $userRows = [];
            for ($i = 1; $i <= 200; $i++) {
                $userRows[] = [
                    'name' => "Servidor Lote {$seq}",
                    'email' => "lote.{$seq}@pref.local",
                    'password' => 'x',
                    'role' => UserRole::Employee->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $seq++;
            }
            DB::table('users')->insert($userRows);
        }

        $insertedUserIds = User::where('email', 'like', 'lote.%@pref.local')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->assertCount(1000, $insertedUserIds);

        $empRows = [];
        foreach ($insertedUserIds as $idx => $uid) {
            $sectorIdx = intdiv($idx, 200);
            $empRows[] = [
                'user_id' => $uid,
                'sector_id' => $sectors[$sectorIdx]->id,
                'work_schedule_id' => $this->standardSchedule->id,
                'registration_number' => sprintf('LOTE-%05d', $idx + 1),
                'cpf' => sprintf('%011d', 50000000000 + $idx),
                'job_title' => 'Servidor Escala',
                'legal_regime' => LegalRegime::CLT->value,
                'daily_workload_minutes' => 480,
                'weekly_workload_minutes' => 2400,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($empRows) === 250) {
                DB::table('employees')->insert($empRows);
                $empRows = [];
            }
        }

        $this->assertEquals(1000, Employee::count());

        // Instrumentar MonthlyJourneyBatchService para medir quantos colaboradores têm jornada processada
        $processedEmployeesCount = 0;
        $batchCallsCount = 0;
        $originalService = new MonthlyJourneyBatchService;

        $this->app->bind(
            MonthlyJourneyBatchService::class,
            function () use (&$processedEmployeesCount, &$batchCallsCount, $originalService) {
                return new class($processedEmployeesCount, $batchCallsCount, $originalService) extends MonthlyJourneyBatchService
                {
                    public function __construct(
                        private int &$processedCount,
                        private int &$callsCount,
                        private MonthlyJourneyBatchService $delegate,
                    ) {}

                    public function forCompetence(Collection $employees, int $year, int $month): MonthlyBatchContext
                    {
                        $this->callsCount++;
                        $this->processedCount += $employees->count();

                        return $this->delegate->forCompetence($employees, $year, $month);
                    }
                };
            }
        );

        // 1. Acesso inicial a /admin/monthly-review sem setor selecionado -> 0 funcionários processados!
        $initialQueries = 0;
        DB::listen(function () use (&$initialQueries): void {
            $initialQueries++;
        });

        $component = Livewire::actingAs($this->adminUser)
            ->test('admin.monthly-review', ['year' => 2026, 'month' => 10])
            ->assertSee('Setores para conferência')
            ->assertSee('200 servidores');

        $this->assertSame(0, $batchCallsCount, 'Nenhum lote mensal deve ser construído na abertura inicial.');
        $this->assertSame(0, $processedEmployeesCount, 'Zero funcionários devem ter jornada processada na abertura inicial.');
        $this->assertLessThan(15, $initialQueries, "Abertura inicial deve executar pouquíssimas queries (executou {$initialQueries}).");

        // 2. Selecionar 1 setor (com 200 funcionários) e paginação de 20 -> exatamente 20 funcionários processados!
        $queriesBeforeSelect = $initialQueries;
        $memBefore = memory_get_usage(true);

        $component->call('selectSector', (string) $this->sectorA->id)
            ->assertSee('Saúde e Vigilância')
            ->assertSee('Página 1 de 10 (200 servidores)');

        $sectorSelectQueries = $initialQueries - $queriesBeforeSelect;
        $memDeltaMb = (memory_get_usage(true) - $memBefore) / (1024 * 1024);

        $this->assertSame(1, $batchCallsCount, 'Deve construir apenas 1 lote mensal para a página atual.');
        $this->assertSame(20, $processedEmployeesCount, 'Deve processar estritamente os 20 funcionários da página atual (nunca 200 ou 1.000).');
        $this->assertLessThan(40, $sectorSelectQueries, "Seleção do setor deve manter queries controladas (executou {$sectorSelectQueries}).");
        $this->assertLessThan(32, $memDeltaMb, 'Consumo de memória da página de 20 servidores deve ser baixo e estável.');

        // 3. Navegar para a página 2 -> processa apenas mais 20 funcionários
        $component->call('nextPage')
            ->assertSee('Página 2 de 10 (200 servidores)');

        $this->assertSame(2, $batchCallsCount);
        $this->assertSame(40, $processedEmployeesCount);

        $queriesBeforeFilter = $initialQueries;
        $component->set('statusFilter', 'unreviewed')
            ->assertSet('page', 1)
            ->assertSee('Página 1 de 10 (200 servidores)');

        $this->assertSame(3, $batchCallsCount);
        $this->assertSame(60, $processedEmployeesCount);
        $this->assertLessThan(40, $initialQueries - $queriesBeforeFilter, 'O filtro deve consultar apenas a página selecionada.');
    }
}
