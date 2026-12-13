<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Domain\PTRP\Enums\TimeBankTransactionType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\SettlementPolicyApprovalStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Http\Controllers\OccurrenceAttachmentController;
use App\Models\ClinicalAccessGrant;
use App\Models\Employee;
use App\Models\EmployeeLaborRuleProfileAssignment;
use App\Models\EmployeeOccurrence;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkTimeSettlementPolicy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class OccurrenceUiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $secondAdmin;

    private User $manager;

    private User $auditor;

    private Sector $sectorA;

    private Sector $sectorB;

    private WorkSchedule $schedule;

    private LaborRuleProfile $profile;

    private int $cpfSeq = 40000000001;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::clear();
        CurrentCompany::get();
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-10-20 12:00:00', 'America/Fortaleza'));

        $establishment = CurrentCompany::defaultEstablishment();
        $this->sectorA = Sector::create(['name' => 'Secretaria de Saúde', 'establishment_id' => $establishment->id]);
        $this->sectorB = Sector::create(['name' => 'Secretaria de Obras', 'establishment_id' => $establishment->id]);

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Admin RH']);
        $this->secondAdmin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Diretora RH']);
        $this->manager = User::factory()->create(['role' => UserRole::Manager, 'name' => 'Gestor Saúde']);
        $this->manager->managedSectors()->attach($this->sectorA->id);
        $this->auditor = User::factory()->create(['role' => UserRole::Auditor, 'name' => 'Auditor Controle']);

        $this->schedule = WorkSchedule::createDefault40h();
        $this->profile = LaborRuleProfile::createMunicipalStatutoryProfile(
            'Estatutário Municipal UI',
            'estatutario-ui-104',
            'Lei Municipal 104/2026',
            [
                'occurrence_rules' => [
                    'vacation' => 'suspend',
                    'certificate' => 'justify',
                    'partial_certificate' => 'justify',
                    'certificate_period' => 'justify',
                    'legal_leave' => 'suspend',
                    'health_leave' => 'justify',
                    'unpaid_leave' => 'preserve',
                    'compensatory_rest' => 'offset',
                ],
                'compensatory_rest_rules' => [
                    'enabled' => true,
                    'allow_partial' => true,
                    'expiration_days' => 180,
                    'normative_basis' => 'Decreto Municipal 104/2026 Art. 12',
                ],
            ],
        );
    }

    public function test_operational_gate_blocks_routes_sidebar_and_component_by_default(): void
    {
        $emp = $this->makeEmployee('Servidor Gate', $this->sectorA, 'MAT-GATE-01');
        $occ = app(EmployeeOccurrenceService::class)->request($emp->user, $emp->id, 'gate-1', [
            'type' => 'vacation',
            'from' => '2026-10-05',
            'until' => '2026-10-09',
            'reason' => 'Férias regulares',
            'act' => 'Portaria 01/2026',
        ]);

        // Desabilitado por padrão até validação final (10.5)
        $this->assertFalse((bool) config('occurrences.ui_enabled'));
        $this->actingAs($this->admin)->get('/admin/occurrences')->assertNotFound();
        $this->actingAs($this->admin)->get('/occurrences/'.$occ['id'].'/protected')->assertNotFound();
        $this->actingAs($this->admin)->get('/occurrences/'.$occ['id'].'/attachment')->assertNotFound();

        Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->assertStatus(404);

        // Sidebar não exibe link quando desabilitado e preserva Tratamento de Ponto e Escalas
        $this->actingAs($this->admin)
            ->get(route('admin.treatment-requests'))
            ->assertOk()
            ->assertDontSee(route('admin.occurrences'))
            ->assertSee(route('admin.treatment-requests'))
            ->assertSee(route('admin.shifts'));

        config(['occurrences.ui_enabled' => true]);
        $component = Livewire::actingAs($this->admin)->test('admin.occurrences')
            ->call('openDetail', $occ['id'], 'approve')
            ->set('actionMotivation', 'Conferido pelo RH');
        config(['occurrences.ui_enabled' => false]);
        $component->call('executeAction')->assertStatus(404);
        $this->assertDatabaseHas('employee_occurrences', ['id' => $occ['id'], 'version' => 1, 'status' => 'pending']);
        $this->actingAs($emp->user);
        $controller = app(OccurrenceAttachmentController::class);
        $this->assertThrows(fn () => $controller->details(request(), $occ['id']), NotFoundHttpException::class);
        $this->assertThrows(fn () => $controller->download(request(), $occ['id']), NotFoundHttpException::class);

        // Quando habilitado em ambiente controlado, sidebar exibe Ocorrências sem remover módulos existentes
        config(['occurrences.ui_enabled' => true]);
        $this->actingAs($this->admin)
            ->get(route('admin.occurrences'))
            ->assertOk()
            ->assertSee('Ocorrências')
            ->assertSee(route('admin.treatment-requests'))
            ->assertSee(route('admin.shifts'));
    }

    public function test_permissions_and_idor_enforcement_across_roles_and_sectors(): void
    {
        config(['occurrences.ui_enabled' => true]);

        $empA = $this->makeEmployee('Maria Saúde', $this->sectorA, 'SAU-001');
        $empB = $this->makeEmployee('João Obras', $this->sectorB, 'OBR-002');
        $service = app(EmployeeOccurrenceService::class);

        $occA = $service->request($empA->user, $empA->id, 'idor-a', [
            'type' => 'vacation',
            'from' => '2026-10-05',
            'until' => '2026-10-09',
            'reason' => 'Férias setor A',
            'act' => 'Portaria A',
        ]);
        $occB = $service->request($empB->user, $empB->id, 'idor-b', [
            'type' => 'vacation',
            'from' => '2026-10-12',
            'until' => '2026-10-16',
            'reason' => 'Férias setor B',
            'act' => 'Portaria B',
        ]);
        $approvedB = $service->approve($this->admin, $empB->id, $occB['id'], 1, 'idor-b-app', 'Aprovada');
        $revokedB = $service->revoke($this->admin, $empB->id, $approvedB['id'], 2, 'idor-b-rev', 'Revogada');

        // Employee e Auditor bloqueados com 403
        $this->actingAs($empA->user)->get(route('admin.occurrences'))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('admin.occurrences'))->assertForbidden();
        Livewire::actingAs($empA->user)->test('admin.occurrences')->assertForbidden();
        Livewire::actingAs($this->auditor)->test('admin.occurrences')->assertForbidden();

        // Manager vê apenas Setor A; tentativa de filtrar Setor B retorna vazio
        Livewire::actingAs($this->manager)
            ->test('admin.occurrences')
            ->assertSee('Maria Saúde')
            ->assertDontSee('João Obras')
            ->set('sectorId', (string) $this->sectorB->id)
            ->assertDontSee('João Obras')
            ->assertDontSee('Maria Saúde');

        // IDOR em ações de detalhe, edição, substituição, seleção de servidor e prévia
        Livewire::actingAs($this->manager)->test('admin.occurrences')
            ->call('openDetail', $revokedB['id'])
            ->assertForbidden();

        Livewire::actingAs($this->manager)->test('admin.occurrences')
            ->call('openReplaceModal', $revokedB['id'])
            ->assertForbidden();

        Livewire::actingAs($this->manager)->test('admin.occurrences')
            ->call('openCreateModal')
            ->call('selectEmployee', $empB->id, 'João Obras')
            ->assertForbidden();

        Livewire::actingAs($this->manager)->test('admin.occurrences')
            ->call('openCreateModal')
            ->set('selectedEmployeeId', $empB->id)
            ->set('formSubtype', 'vacation')
            ->set('formFrom', '2026-10-19')
            ->set('formUntil', '2026-10-23')
            ->call('simulatePreview')
            ->assertForbidden();

        // Endpoints protegidos também bloqueiam Manager fora do setor
        $this->actingAs($this->manager)
            ->get(route('occurrences.protected', $revokedB['id']))
            ->assertForbidden();

        // Manager consegue visualizar detalhes e simular prévia para servidor do próprio setor
        Livewire::actingAs($this->manager)->test('admin.occurrences')
            ->call('openDetail', $occA['id'])
            ->assertSet('showDetailModal', true)
            ->assertSet('detailData.employee_name', 'Maria Saúde')
            ->call('closeDetailModal')
            ->call('openCreateModal')
            ->call('selectEmployee', $empA->id, 'Maria Saúde')
            ->set('formSubtype', 'vacation')
            ->set('formFrom', '2026-10-19')
            ->set('formUntil', '2026-10-23')
            ->call('simulatePreview')
            ->assertSet('previewError', null)
            ->assertSet('previewResult.days_count', 5);
    }

    public function test_listing_prioritizes_pending_and_conflicts_paginates_filters_and_avoids_live_apuration(): void
    {
        config(['occurrences.ui_enabled' => true]);

        $empA = $this->makeEmployee('Ana Silva', $this->sectorA, 'MAT-1001');
        $empB = $this->makeEmployee('Bruno Costa', $this->sectorB, 'MAT-2002');
        $service = app(EmployeeOccurrenceService::class);

        // 14 ocorrências aprovadas em novembro (para forçar paginação > 15)
        for ($i = 1; $i <= 14; $i++) {
            $day = sprintf('2026-11-%02d', $i);
            $r = $service->request($empA->user, $empA->id, "bulk-{$i}", [
                'type' => 'certificate',
                'from' => $day,
                'until' => $day,
                'reason' => "Motivo padrão {$i}",
            ]);
            $service->approve($this->admin, $empA->id, $r['id'], 1, "bulk-app-{$i}", 'OK');
        }

        // 1 ocorrência pendente SEM alertas em outubro
        $pendingClean = $service->request($empA->user, $empA->id, 'pend-clean', [
            'type' => 'vacation',
            'from' => '2026-10-05',
            'until' => '2026-10-09',
            'reason' => 'Férias outubro',
            'act' => 'Portaria 10/2026',
        ]);

        // 1 ocorrência pendente COM alerta (sem ato em licença legal) + sentinela clínica no reason
        $pendingWarn = $service->request($empB->user, $empB->id, 'pend-warn', [
            'type' => 'health_leave',
            'from' => '2026-10-12',
            'until' => '2026-10-14',
            'reason' => 'SENTINELA-CLINICA-UI-104 CID Z00',
        ]);
        EmployeeOccurrence::where('id', $pendingWarn['id'])->update(['warnings' => json_encode(['punch'])]);

        // Medição na abertura: ZERO consultas em punch_events ou time_entries (sem apuração em massa)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component = Livewire::actingAs($this->admin)->test('admin.occurrences');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $tablesQueried = strtolower(implode(' ', array_column($queries, 'query')));
        $this->assertStringNotContainsString('punch_events', $tablesQueried);
        $this->assertStringNotContainsString('time_entries', $tablesQueried);

        // Priorização: pendente com alerta -> pendente sem alerta -> aprovadas; paginação com 15 na pág. 1 e 1 na pág. 2
        $firstPageIds = $component->viewData('occurrences')->pluck('id')->all();
        $this->assertCount(15, $firstPageIds);
        $this->assertSame($pendingWarn['id'], $firstPageIds[0]);
        $this->assertSame($pendingClean['id'], $firstPageIds[1]);

        $component->call('gotoPage', 2);
        $this->assertCount(1, $component->viewData('occurrences')->items());

        // Busca por nome e matrícula funciona; busca por texto clínico retorna zero registros
        $component->call('clearFilters')
            ->set('search', 'MAT-2002')
            ->assertSee('Bruno Costa')
            ->assertDontSee('Ana Silva')
            ->set('search', 'SENTINELA-CLINICA-UI-104');
        $this->assertSame(0, $component->viewData('occurrences')->total());

        // Filtros por competência, setor, modalidade e situação
        $component->call('clearFilters')
            ->set('competence', '2026-10')
            ->assertSet('statusFilter', 'all');
        $this->assertSame(2, $component->viewData('occurrences')->total());

        $component->set('modalityFilter', 'vacation');
        $this->assertSame(1, $component->viewData('occurrences')->total());

        $component->call('clearFilters')
            ->set('sectorId', (string) $this->sectorB->id)
            ->set('statusFilter', 'conflicts');
        $this->assertSame(1, $component->viewData('occurrences')->total());
    }

    public function test_conditional_forms_preview_and_full_administrative_lifecycle(): void
    {
        config(['occurrences.ui_enabled' => true]);

        $emp = $this->makeEmployee('Carlos Servidor', $this->sectorA, 'MAT-3003');

        // 1. Criar férias com prévia (jornada suspensa -> 00:00) e ato em opções avançadas
        $comp = Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->call('openCreateModal')
            ->call('selectEmployee', $emp->id, 'Carlos Servidor')
            ->call('selectGroup', 'vacation')
            ->set('formFrom', '2026-10-05')
            ->set('formUntil', '2026-10-09')
            ->set('formAct', 'Portaria 42/2026')
            ->set('formReason', 'Férias regulamentares 2026')
            ->call('simulatePreview')
            ->assertSet('previewError', null)
            ->assertSet('previewResult.days_count', 5)
            ->assertSet('previewResult.scheduled_formatted', '00:00')
            ->call('saveOccurrence')
            ->assertSet('formError', null)
            ->assertSet('showDetailModal', true);

        $vacationId = (string) $comp->get('detailId');
        $this->assertNotSame('', $vacationId);

        // 2. Segregação de funções: mesmo Admin que solicitou não pode aprovar própria solicitação
        $comp->call('startAction', 'approve')
            ->set('actionMotivation', 'Tentativa de autoaprovação')
            ->call('executeAction')
            ->assertSee('Segregação de funções');

        // 3. Edição de pendência (incrementa versão para 2)
        $comp->call('openEditModal', $vacationId)
            ->set('formUntil', '2026-10-08')
            ->set('editMotivation', 'Ajuste para 4 dias')
            ->call('saveOccurrence')
            ->assertSet('formError', null)
            ->assertSet('detailData.version', 2);

        // 4. Segundo Admin aprova, depois revoga, depois substitui a ocorrência revogada
        $comp2 = Livewire::actingAs($this->secondAdmin)
            ->test('admin.occurrences')
            ->call('openDetail', $vacationId, 'approve')
            ->set('actionMotivation', 'Deferido pela chefia')
            ->call('executeAction')
            ->assertSet('detailError', null)
            ->assertSet('detailData.status', 'approved')
            ->call('startAction', 'revoke')
            ->set('actionMotivation', 'Alteração de escala de férias')
            ->call('executeAction')
            ->assertSet('detailError', null)
            ->assertSet('detailData.status', 'revoked')
            ->call('openReplaceModal', $vacationId)
            ->set('formFrom', '2026-10-12')
            ->set('formUntil', '2026-10-16')
            ->set('formAct', 'Portaria Retificadora 43/2026')
            ->set('formReason', 'Reagendamento autorizado')
            ->call('saveOccurrence')
            ->assertSet('formError', null)
            ->assertSet('detailData.replaces_occurrence_id', $vacationId);

        // 5. Atestado parcial exige janela horária e exibe 02:00 justificadas na prévia
        $comp2->call('openCreateModal')
            ->call('selectEmployee', $emp->id, 'Carlos Servidor')
            ->call('selectGroup', 'certificates')
            ->set('formSubtype', 'partial_certificate')
            ->set('formFrom', '2026-10-21')
            ->set('formStart', '08:00')
            ->set('formEnd', '10:00')
            ->call('simulatePreview')
            ->assertSet('previewError', null)
            ->assertSet('previewResult.justified_formatted', '02:00');

        // 6. Folga compensatória diferencia de folga de escala, lista crédito elegível e consome na aprovação
        $policy = WorkTimeSettlementPolicy::create([
            'company_id' => CurrentCompany::get()->id,
            'employee_id' => $emp->id,
            'legal_regime' => $emp->legal_regime,
            'name' => 'Política Compensação UI 10.4',
            'modality' => SettlementModality::CumulativeBank,
            'effective_from' => '2026-01-01',
            'legal_framework' => 'Lei Municipal 104/2026 — Compensação',
            'compensation_terms' => ['max_months' => 6, 'allow_partial_time_off' => true],
            'approval_status' => SettlementPolicyApprovalStatus::Approved,
            'approved_by' => $this->admin->id,
            'approved_at' => now(),
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);
        $account = TimeBankAccount::getOrCreateForEmployee($emp);
        TimeBankTransaction::create([
            'time_bank_account_id' => $account->id,
            'type' => TimeBankTransactionType::OvertimeCredit,
            'minutes' => 480,
            'reference_date' => '2026-10-01',
            'description' => 'Crédito de banco homologado',
            'created_by' => $this->admin->id,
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
            'justification' => 'Crédito de banco de horas homologado',
            'idempotency_key' => 'ui-comp-104',
        ], $this->admin);
        $settlementManager->approveSettlement($settlement, $this->admin);
        $settlement->refresh();

        $compRest = Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->call('openCreateModal')
            ->call('selectEmployee', $emp->id, 'Carlos Servidor')
            ->call('selectGroup', 'rest')
            ->assertSee('Folga compensatória')
            ->assertSee('Folga de escala')
            ->assertSee('08:00')
            ->set('formFrom', '2026-10-22')
            ->set('formSource', $settlement->id)
            ->set('formAct', 'Portaria Comp 01/2026')
            ->set('formReason', 'Gozo de crédito compensatório')
            ->call('simulatePreview')
            ->assertSet('previewError', null)
            ->assertSet('previewResult.scheduled_formatted', '00:00')
            ->call('saveOccurrence')
            ->assertSet('formError', null);

        $restId = (string) $compRest->get('detailId');

        Livewire::actingAs($this->secondAdmin)
            ->test('admin.occurrences')
            ->call('openDetail', $restId, 'approve')
            ->set('actionMotivation', 'Compensação homologada')
            ->call('executeAction')
            ->assertSet('detailError', null)
            ->assertSet('detailData.status', 'approved');

        $settlement->refresh();
        $this->assertSame(WorkTimeSettlementStatus::Executed, $settlement->status);

        // 7. Rejeição e Cancelamento de pendências
        $occToReject = app(EmployeeOccurrenceService::class)->request($emp->user, $emp->id, 'rej-1', [
            'type' => 'vacation',
            'from' => '2026-11-02',
            'until' => '2026-11-03',
            'reason' => 'Pedido para recusar',
            'act' => 'Portaria 50',
        ]);
        Livewire::actingAs($this->admin)->test('admin.occurrences')
            ->call('openDetail', $occToReject['id'], 'reject')
            ->set('actionMotivation', 'Indisponibilidade de escala')
            ->call('executeAction')
            ->assertSet('detailData.status', 'rejected');

        $occToCancel = app(EmployeeOccurrenceService::class)->request($this->admin, $emp->id, 'can-1', [
            'type' => 'vacation',
            'from' => '2026-11-09',
            'until' => '2026-11-10',
            'reason' => 'Pedido para cancelar',
            'act' => 'Portaria 51',
        ]);
        Livewire::actingAs($this->admin)->test('admin.occurrences')
            ->call('openDetail', $occToCancel['id'], 'cancel')
            ->set('actionMotivation', 'Desistência formal')
            ->call('executeAction')
            ->assertSet('detailData.status', 'cancelled');

        // 8. Competência fechada: prévia indica fechamento e gravação exibe impedimento claro
        app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($emp, 2026, 9, $this->admin, 'Conferido para fechamento');
        app(CloseMonthlyPeriodAction::class)->execute(2026, 9, $this->admin);
        Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->call('openCreateModal')
            ->call('selectEmployee', $emp->id, 'Carlos Servidor')
            ->call('selectGroup', 'vacation')
            ->set('formFrom', '2026-09-10')
            ->set('formUntil', '2026-09-11')
            ->set('formAct', 'Portaria Retroativa')
            ->set('formReason', 'Tentativa em mês fechado')
            ->call('simulatePreview')
            ->assertSet('previewResult.closed', ['2026-09'])
            ->call('saveOccurrence')
            ->assertSee('Competência fechada');
    }

    public function test_clinical_privacy_lgpd_isolation_and_immediate_grant_revocation(): void
    {
        config(['occurrences.ui_enabled' => true]);

        $emp = $this->makeEmployee('Paciente Sigilo', $this->sectorA, 'MAT-SIG-01');
        $sentinel = 'SENTINELA-CLINICA-UI-104-CID-F32';
        $pdf = UploadedFile::fake()->create('atestado-medico.pdf', 16, 'application/pdf');

        $created = app(EmployeeOccurrenceService::class)->request($emp->user, $emp->id, 'lgpd-1', [
            'type' => 'certificate',
            'from' => '2026-10-15',
            'until' => '2026-10-15',
            'reason' => $sentinel,
        ], $pdf);

        $record = EmployeeOccurrence::findOrFail($created['id']);
        $this->assertNotNull($record->attachment_path);

        // Livewire nunca expõe texto clínico nem caminho de anexo no HTML ou snapshot (listagem e detalhe)
        $comp = Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->assertDontSee($sentinel)
            ->assertDontSee($record->attachment_path)
            ->call('openDetail', $created['id'])
            ->assertSet('detailData.can_view_details', false)
            ->assertSet('detailData.has_attachment', true)
            ->assertDontSee($sentinel)
            ->assertDontSee($record->attachment_path);

        $serializedSnapshot = json_encode($comp->snapshot);
        $this->assertStringNotContainsString($sentinel, $serializedSnapshot);
        $this->assertStringNotContainsString($record->attachment_path, $serializedSnapshot);

        // Admin SEM concessão clínica recebe 403 nos endpoints protegidos
        $this->actingAs($this->admin)->get(route('occurrences.protected', $created['id']))->assertForbidden();
        $this->actingAs($this->admin)->get(route('occurrences.attachment', $created['id']))->assertForbidden();

        // Titular mantém acesso legítimo com cabeçalhos de não-cache e download privado
        $ownerResp = $this->actingAs($emp->user)
            ->get(route('occurrences.protected', $created['id']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertJsonPath('reason', $sentinel);
        $this->assertStringContainsString('no-store', strtolower((string) $ownerResp->headers->get('Cache-Control')));

        $this->actingAs($emp->user)
            ->get(route('occurrences.attachment', $created['id']))
            ->assertOk();

        // Admin COM concessão clínica ativa acessa sob demanda; após revogação, bloqueio é imediato
        $grant = ClinicalAccessGrant::create([
            'user_id' => $this->admin->id,
            'scope_type' => ClinicalAccessScopeType::Global,
            'granted_by' => $this->secondAdmin->id,
            'granted_at' => now(),
            'expires_at' => now()->addHours(2),
            'grant_reason' => 'Perícia administrativa formal',
            'grant_channel' => 'cli',
        ]);

        $this->actingAs($this->admin)
            ->get(route('occurrences.protected', $created['id']))
            ->assertOk()
            ->assertJsonPath('reason', $sentinel);

        $this->actingAs($this->admin)
            ->get(route('occurrences.attachment', $created['id']))
            ->assertOk();

        // Revogação imediata da concessão
        $grant->update([
            'revoked_by' => $this->secondAdmin->id,
            'revoked_at' => now(),
            'revocation_reason' => 'Fim da auditoria clínica',
        ]);

        $this->actingAs($this->admin)->get(route('occurrences.protected', $created['id']))->assertForbidden();
        $this->actingAs($this->admin)->get(route('occurrences.attachment', $created['id']))->assertForbidden();
    }

    private function makeEmployee(string $name, Sector $sector, string $registration): Employee
    {
        $user = User::factory()->create([
            'name' => $name,
            'role' => UserRole::Employee,
        ]);

        $emp = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $this->schedule->id,
            'registration_number' => $registration,
            'cpf' => sprintf('%011d', $this->cpfSeq++),
            'job_title' => 'Servidor Municipal',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'daily_workload_minutes' => 480,
            'weekly_workload_minutes' => 2400,
        ]);

        EmployeeLaborRuleProfileAssignment::create([
            'employee_id' => $emp->id,
            'labor_rule_profile_id' => $this->profile->id,
            'effective_from' => '2026-01-01',
            'effective_until' => '2035-12-31',
        ]);

        return $emp;
    }
}
