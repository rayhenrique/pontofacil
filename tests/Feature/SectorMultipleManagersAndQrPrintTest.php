<?php

namespace Tests\Feature;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\Sector;
use App\Models\SystemSetting;
use App\Models\TreatmentEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SectorMultipleManagersAndQrPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $managerA;

    private User $managerB;

    private User $managerC;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::updateOrCreate(['key' => 'qr_code_hash'], ['value' => 'GLOBAL_COMPANY_QR_HASH_2026']);
        SystemSetting::updateOrCreate(['key' => 'company_latitude'], ['value' => '-9.665800']);
        SystemSetting::updateOrCreate(['key' => 'company_longitude'], ['value' => '-35.735000']);
        SystemSetting::updateOrCreate(['key' => 'allowed_radius_meters'], ['value' => '100']);

        $this->admin = User::create([
            'name' => 'Administrador Geral',
            'email' => 'admin@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $this->managerA = User::create([
            'name' => 'Coordenador Alpha',
            'email' => 'alpha@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);

        $this->managerB = User::create([
            'name' => 'Coordenador Beta',
            'email' => 'beta@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);

        $this->managerC = User::create([
            'name' => 'Coordenador Gamma',
            'email' => 'gamma@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Manager,
        ]);

        $this->employeeUser = User::create([
            'name' => 'Colaborador Comum',
            'email' => 'colaborador@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);
    }

    public function test_1_can_create_sector_without_responsible_managers(): void
    {
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openCreateModal')
            ->set('name', 'Setor Sem Gestor')
            ->set('description', 'Operação autônoma')
            ->set('manager_ids', [])
            ->call('save')
            ->assertHasNoErrors();

        $sector = Sector::where('name', 'Setor Sem Gestor')->firstOrFail();
        $this->assertCount(0, $sector->managers);
        $this->assertNull($sector->manager_id);
    }

    public function test_2_can_create_sector_with_single_responsible_manager(): void
    {
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openCreateModal')
            ->set('name', 'Setor Único Gestor')
            ->set('manager_ids', [$this->managerA->id])
            ->call('save')
            ->assertHasNoErrors();

        $sector = Sector::with('managers')->where('name', 'Setor Único Gestor')->firstOrFail();
        $this->assertCount(1, $sector->managers);
        $this->assertSame([$this->managerA->id], $sector->managers->pluck('id')->all());
        $this->assertSame($this->managerA->id, $sector->manager_id);
    }

    public function test_3_can_create_sector_with_multiple_responsible_managers(): void
    {
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openCreateModal')
            ->set('name', 'Hospital Municipal')
            ->set('manager_ids', [$this->managerA->id, $this->managerB->id, $this->managerC->id])
            ->call('save')
            ->assertHasNoErrors();

        $sector = Sector::with('managers')->where('name', 'Hospital Municipal')->firstOrFail();
        $this->assertCount(3, $sector->managers);
        $this->assertEqualsCanonicalizing(
            [$this->managerA->id, $this->managerB->id, $this->managerC->id],
            $sector->managers->pluck('id')->all()
        );
    }

    public function test_4_can_edit_sector_adding_a_new_responsible_manager(): void
    {
        $sector = Sector::create(['name' => 'Secretaria de Educação']);
        $sector->syncManagers([$this->managerA->id]);

        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openEditModal', $sector->id)
            ->assertSet('manager_ids', [$this->managerA->id])
            ->call('addManager', $this->managerB->id)
            ->call('save')
            ->assertHasNoErrors();

        $sector->refresh();
        $this->assertEqualsCanonicalizing(
            [$this->managerA->id, $this->managerB->id],
            $sector->managers()->pluck('users.id')->all()
        );
    }

    public function test_5_can_edit_sector_removing_one_responsible_manager(): void
    {
        $sector = Sector::create(['name' => 'Secretaria de Saúde']);
        $sector->syncManagers([$this->managerA->id, $this->managerB->id]);

        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openEditModal', $sector->id)
            ->call('removeManager', $this->managerA->id)
            ->call('save')
            ->assertHasNoErrors();

        $sector->refresh();
        $this->assertSame([$this->managerB->id], $sector->managers()->pluck('users.id')->all());
        $this->assertSame($this->managerB->id, $sector->manager_id);
    }

    public function test_6_can_edit_sector_removing_all_responsible_managers(): void
    {
        $sector = Sector::create(['name' => 'Almoxarifado Central']);
        $sector->syncManagers([$this->managerA->id, $this->managerB->id]);

        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openEditModal', $sector->id)
            ->call('removeManager', $this->managerA->id)
            ->call('removeManager', $this->managerB->id)
            ->call('save')
            ->assertHasNoErrors();

        $sector->refresh();
        $this->assertCount(0, $sector->managers);
        $this->assertNull($sector->manager_id);
    }

    public function test_7_prevents_duplicate_responsible_manager_in_the_same_sector(): void
    {
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openCreateModal')
            ->set('name', 'Setor Sem Duplicidade')
            ->set('manager_ids', [$this->managerA->id, $this->managerA->id])
            ->call('save')
            ->assertHasNoErrors();

        $sector = Sector::where('name', 'Setor Sem Duplicidade')->firstOrFail();
        $this->assertSame(1, DB::table('sector_managers')->where('sector_id', $sector->id)->count());

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('sector_managers')->insert([
            'sector_id' => $sector->id,
            'user_id' => $this->managerA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_8_rejects_nonexistent_or_ineligible_user_as_sector_manager(): void
    {
        // Usuário comum (Employee) não é elegível como Gestor de setor
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openCreateModal')
            ->set('name', 'Setor Inelegível')
            ->set('manager_ids', [$this->employeeUser->id])
            ->call('save')
            ->assertHasErrors(['manager_ids.0']);

        // Usuário inexistente (ID 999999)
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->call('openCreateModal')
            ->set('name', 'Setor Usuário Inexistente')
            ->set('manager_ids', [999999])
            ->call('save')
            ->assertHasErrors(['manager_ids.0']);
    }

    public function test_9_and_10_all_associated_managers_have_scope_access_and_one_manager_can_manage_multiple_sectors(): void
    {
        $hospital = Sector::create(['name' => 'Hospital Geral']);
        $hospital->syncManagers([$this->managerA->id, $this->managerB->id, $this->managerC->id]);

        $urgencia = Sector::create(['name' => 'Unidade de Urgência']);
        $urgencia->syncManagers([$this->managerA->id]);

        $empHospitalUser = User::create([
            'name' => 'Enfermeira Hospital',
            'email' => 'enf.hospital@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);
        $empHospital = Employee::create([
            'user_id' => $empHospitalUser->id,
            'sector_id' => $hospital->id,
            'cpf' => '111.222.333-44',
            'job_title' => 'Enfermeira',
            'contract_type' => 'Efetivo',
            'workload' => '40h',
            'zone' => 'Urbana',
        ]);

        $empUrgenciaUser = User::create([
            'name' => 'Técnico Urgência',
            'email' => 'tec.urgencia@pontofacil.test',
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);
        $empUrgencia = Employee::create([
            'user_id' => $empUrgenciaUser->id,
            'sector_id' => $urgencia->id,
            'cpf' => '555.666.777-88',
            'job_title' => 'Técnico',
            'contract_type' => 'Efetivo',
            'workload' => '40h',
            'zone' => 'Urbana',
        ]);

        $scopeService = app(SectorScopeService::class);

        // Todos os 3 gestores gerenciam o Hospital e sua funcionária
        foreach ([$this->managerA, $this->managerB, $this->managerC] as $manager) {
            $this->assertTrue($scopeService->canManageSector($manager, $hospital->id));
            $this->assertTrue($scopeService->canManageEmployee($manager, $empHospital));

            Livewire::actingAs($manager)
                ->test('admin.employees')
                ->assertSee('Enfermeira Hospital');
        }

        // Coordenador A também gerencia Unidade de Urgência (múltiplos setores por gestor)
        $this->assertTrue($scopeService->canManageSector($this->managerA, $urgencia->id));
        $this->assertTrue($scopeService->canManageEmployee($this->managerA, $empUrgencia));
        $this->assertFalse($scopeService->canManageSector($this->managerB, $urgencia->id));

        // Segundo responsável (Coordenador B, que NÃO é o primeiro manager_id) consegue aprovar tratamento no Hospital
        $event = TreatmentEvent::create([
            'employee_id' => $empHospital->id,
            'requested_by' => $empHospitalUser->id,
            'type' => TreatmentEventType::ManualPunchAdded,
            'effective_at' => now()->subDay()->setTime(8, 0),
            'reason_code' => 'esquecimento',
            'reason_text' => 'Esquecimento na entrada do plantão',
            'status' => TreatmentEventStatus::Pending,
        ]);

        app(ApproveTreatmentEventAction::class)->execute($event, $this->managerB);
        $this->assertSame(TreatmentEventStatus::Approved, $event->fresh()->status);

        // Busca na tela administrativa de setores encontra o setor pelo nome de qualquer um dos responsáveis
        Livewire::actingAs($this->admin)
            ->test('admin.sectors')
            ->set('search', 'Coordenador Gamma')
            ->assertSee('Hospital Geral')
            ->assertDontSee('Unidade de Urgência');
    }

    public function test_11_and_12_removed_manager_or_unlinked_manager_immediately_loses_access(): void
    {
        $hospital = Sector::create([
            'name' => 'Hospital Regional',
            'qr_code_hash' => 'QR_HOSPITAL_REGIONAL_HASH',
        ]);
        $hospital->syncManagers([$this->managerA->id, $this->managerB->id]);

        $scopeService = app(SectorScopeService::class);
        $this->assertTrue($scopeService->canManageSector($this->managerA, $hospital->id));
        $this->assertTrue($scopeService->canManageSector($this->managerB, $hospital->id));
        $this->assertFalse($scopeService->canManageSector($this->managerC, $hospital->id));

        // Remove Coordenador A (que também estava em manager_id)
        $hospital->syncManagers([$this->managerB->id]);

        $this->assertFalse($scopeService->canManageSector($this->managerA, $hospital->id));
        $this->assertTrue($scopeService->canManageSector($this->managerB, $hospital->id));

        // Coordenador A perde imediatamente acesso à impressão do QR Code do setor
        $this->actingAs($this->managerA)
            ->get(route('admin.sectors.qr-print', ['sector' => $hospital->id]))
            ->assertForbidden();
    }

    public function test_13_14_15_16_17_18_sector_qr_code_access_security_and_isolated_print_view(): void
    {
        $sectorWithQr = Sector::create([
            'name' => 'Hospital Pronto Socorro',
            'description' => 'Unidade 24h',
            'qr_code_hash' => 'SECTOR_EXCLUSIVE_HASH_HPS_2026',
        ]);
        $sectorWithQr->syncManagers([$this->managerA->id, $this->managerB->id]);

        $sectorWithoutQr = Sector::create([
            'name' => 'Setor Administrativo Central',
            'qr_code_hash' => null,
        ]);
        $sectorWithoutQr->syncManagers([$this->managerA->id]);

        // 16. Usuário não autenticado é redirecionado para login
        $this->get(route('admin.sectors.qr-print', ['sector' => $sectorWithQr->id]))
            ->assertRedirect('/login');

        // 13 & 18. Administrador e todos os responsáveis autorizados acessam a visualização de impressão isolada
        foreach ([$this->admin, $this->managerA, $this->managerB] as $authorizedUser) {
            $response = $this->actingAs($authorizedUser)
                ->get(route('admin.sectors.qr-print', ['sector' => $sectorWithQr->id, 'print' => 1]));

            $response->assertOk()
                ->assertSee('PontoFácil — Registro Eletrônico de Ponto')
                ->assertSee('Hospital Pronto Socorro')
                ->assertSee('SECTOR_EXCLUSIVE_HASH_HPS_2026')
                ->assertSee('Como registrar seu ponto neste setor')
                ->assertDontSee('Gerenciar Setores')
                ->assertDontSee('Adicionar Setor');
        }

        // Tela "Meus Setores" para o Gestor mostra apenas seus setores e diferencia QR ativo vs QR global
        Livewire::actingAs($this->managerA)
            ->test('admin.my-sectors')
            ->assertSee('Hospital Pronto Socorro')
            ->assertSee('QR Code ativo')
            ->assertSee('Visualizar QR Code')
            ->assertSee('Imprimir QR Code')
            ->assertSee('Setor Administrativo Central')
            ->assertSee('Este setor utiliza o QR Code global da empresa.')
            ->call('openQrModal', $sectorWithQr->id)
            ->assertSet('showQrModal', true)
            ->assertSet('selectedQrHash', 'SECTOR_EXCLUSIVE_HASH_HPS_2026');

        // 14. Gestor não vinculado ao setor recebe 403
        $this->actingAs($this->managerC)
            ->get(route('admin.sectors.qr-print', ['sector' => $sectorWithQr->id]))
            ->assertForbidden();

        Livewire::actingAs($this->managerC)
            ->test('admin.my-sectors')
            ->assertDontSee('Hospital Pronto Socorro');

        // 15. Colaborador comum recebe 403 tanto em Meus Setores quanto na rota de impressão do QR Code
        $this->actingAs($this->employeeUser)
            ->get(route('admin.my-sectors'))
            ->assertForbidden();

        $this->actingAs($this->employeeUser)
            ->get(route('admin.sectors.qr-print', ['sector' => $sectorWithQr->id]))
            ->assertForbidden();

        // Gestor não tem acesso à tela administrativa completa de cadastro/edição/exclusão de setores
        $this->actingAs($this->managerA)
            ->get(route('admin.sectors'))
            ->assertForbidden();

        // 17. Setor sem QR exclusivo retorna 404 na rota de impressão de QR Code exclusivo
        $this->actingAs($this->admin)
            ->get(route('admin.sectors.qr-print', ['sector' => $sectorWithoutQr->id]))
            ->assertNotFound();
    }

    public function test_19_legacy_sector_manager_id_is_automatically_preserved_and_migrated(): void
    {
        // Criar setor pelo formato legado (usando manager_id diretamente)
        $legacySector = Sector::create([
            'name' => 'Setor Legado Preservado',
            'manager_id' => $this->managerA->id,
        ]);

        $this->assertDatabaseHas('sector_managers', [
            'sector_id' => $legacySector->id,
            'user_id' => $this->managerA->id,
        ]);

        $this->assertTrue(app(SectorScopeService::class)->canManageSector($this->managerA, $legacySector->id));
    }
}
