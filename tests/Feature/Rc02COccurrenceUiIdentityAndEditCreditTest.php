<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TimeBankTransactionType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\SettlementPolicyApprovalStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkTimeSettlementPolicy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class Rc02COccurrenceUiIdentityAndEditCreditTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Establishment $establishment;

    private Sector $sector;

    private User $admin;

    private WorkSchedule $schedule;

    private LaborRuleProfile $profile;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-10 12:00:00', 'America/Fortaleza'));
        config(['occurrences.ui_enabled' => true]);
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura RC02C',
            'trade_name' => 'PM RC02C',
            'cnpj' => '12345678000195',
            'rep_p_software_name' => 'PontoFacil',
            'rep_p_software_version' => '2.7.0',
        ]);

        $this->establishment = Establishment::create([
            'company_id' => $this->company->id,
            'code' => 'MATRIZ',
            'name' => 'Sede RC02C',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '12345678000195',
            'state' => 'CE',
            'city' => 'Fortaleza',
            'timezone' => 'America/Fortaleza',
            'nsr_next' => 1,
        ]);

        $this->admin = User::factory()->create(['name' => 'Admin RC02C', 'role' => UserRole::Admin]);
        $this->sector = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor UI RC02C',
        ]);

        $this->schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM 40h RC02C',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $this->admin);

        $this->profile = LaborRuleProfile::create([
            'code' => 'MUN-RC02C-V1',
            'name' => 'Estatuto RC02C',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 203/2026',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => [
                'occurrence_rules' => [
                    'vacation' => 'suspend',
                    'certificate' => 'justify',
                    'compensatory_rest' => 'offset',
                ],
                'allowed_modalities' => ['fixed_weekly', 'standard'],
            ],
        ]);
    }

    private function makeEmployee(string $name): Employee
    {
        $seq = $this->seq++;
        $user = User::factory()->create(['name' => $name, 'role' => UserRole::Employee]);
        $emp = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $this->sector->id,
            'work_schedule_id' => $this->schedule->id,
            'registration_number' => 'RC02C-'.$seq,
            'cpf' => sprintf('%011d', 91000000000 + $seq),
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $emp->laborRuleProfileAssignments()->create([
            'labor_rule_profile_id' => $this->profile->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $this->admin->id,
        ]);

        return $emp->fresh(['user', 'sector.establishment', 'workSchedule']);
    }

    public function test_edit_modal_displays_currently_bound_compensatory_credit_and_excludes_credits_bound_to_other_occurrences(): void
    {
        $emp = $this->makeEmployee('Servidor Credito Edicao');
        $policy = WorkTimeSettlementPolicy::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'name' => 'Banco RC02C',
            'modality' => SettlementModality::CumulativeBank,
            'effective_from' => '2026-01-01',
            'legal_framework' => 'Lei Municipal nº 203/2026',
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
            'description' => 'Crédito UI RC02C',
            'created_by' => $this->admin->id,
        ]);

        $manager = app(WorkTimeSettlementManager::class);
        $credit1 = $manager->createSettlement([
            'employee_id' => $emp->id,
            'settlement_policy_id' => $policy->id,
            'reference_period' => '2026-10',
            'minutes' => 120,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::TimeBankBalance,
            'operation_date' => '2026-10-01',
            'justification' => 'Crédito 1',
            'idempotency_key' => 'rc02c-cred-1',
        ], $this->admin);
        $manager->approveSettlement($credit1, $this->admin);

        $credit2 = $manager->createSettlement([
            'employee_id' => $emp->id,
            'settlement_policy_id' => $policy->id,
            'reference_period' => '2026-10',
            'minutes' => 120,
            'settlement_type' => WorkTimeSettlementType::TimeOffCompensation,
            'origin_type' => SettlementOriginType::TimeBankBalance,
            'operation_date' => '2026-10-02',
            'justification' => 'Crédito 2',
            'idempotency_key' => 'rc02c-cred-2',
        ], $this->admin);
        $manager->approveSettlement($credit2, $this->admin);

        $occService = app(EmployeeOccurrenceService::class);
        $occ1 = $occService->request($emp->user, $emp->id, 'rc02c-occ-1', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-15',
            'until' => '2026-10-15',
            'start' => '15:00',
            'end' => '17:00',
            'source' => $credit1->id,
            'act' => 'ATO-UI-1',
            'reason' => 'Gozo 1',
        ]);
        $occService->request($emp->user, $emp->id, 'rc02c-occ-2', [
            'type' => 'compensatory_rest',
            'from' => '2026-10-16',
            'until' => '2026-10-16',
            'start' => '15:00',
            'end' => '17:00',
            'source' => $credit2->id,
            'act' => 'ATO-UI-2',
            'reason' => 'Gozo 2',
        ]);

        // Ao editar occ1, o crédito vinculado à própria occ1 (credit1) DEVE aparecer selecionado no <select>,
        // enquanto credit2 (vinculado à occ2) continua excluído!
        Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->call('openEditModal', $occ1['id'])
            ->assertSet('formSource', $credit1->id)
            ->assertSeeHtml('value="'.$credit1->id.'"')
            ->assertDontSeeHtml('value="'.$credit2->id.'"')
            ->assertDontSee('Nenhum crédito de folga compensatória aprovado e disponível')
            ->set('formFrom', '2026-10-19')
            ->set('formUntil', '2026-10-19')
            ->set('editMotivation', 'Ajuste de data mantendo o crédito')
            ->call('saveOccurrence')
            ->assertSet('showFormModal', false)
            ->assertSet('formError', '');
    }

    public function test_alpine_and_livewire_identity_keys_isolate_detail_and_form_modals_across_records_and_render_desktop_mobile(): void
    {
        $emp = $this->makeEmployee('Servidor Identidade Alpine');
        $occService = app(EmployeeOccurrenceService::class);

        $vac = $occService->request($emp->user, $emp->id, 'id-vac-1', [
            'type' => 'vacation',
            'from' => '2026-10-19',
            'until' => '2026-10-20',
            'act' => 'PORT-A',
            'reason' => 'Férias administrativas A',
        ]);
        $cert = $occService->request($emp->user, $emp->id, 'id-cert-1', [
            'type' => 'certificate',
            'from' => '2026-10-22',
            'until' => '2026-10-22',
            'reason' => 'Atestado clínico sigiloso B',
        ]);

        // Desktop (tabela com occ-row-) e Mobile (cards com occ-card-) renderizam na rota autenticada
        $this->actingAs($this->admin)
            ->get(route('admin.occurrences'))
            ->assertOk()
            ->assertSee('occ-row-'.$vac['id'])
            ->assertSee('occ-card-'.$vac['id'])
            ->assertSee('occ-row-'.$cert['id'])
            ->assertSee('occ-card-'.$cert['id'])
            ->assertDontSee('Atestado clínico sigiloso B');

        // Drawer de detalhe e bloco x-data de conteúdo protegido possuem wire:key único por (id, version)
        Livewire::actingAs($this->admin)
            ->test('admin.occurrences')
            ->call('openDetail', $vac['id'])
            ->assertSet('detailData.can_view_details', true)
            ->assertSeeHtml('wire:key="occ-detail-'.$vac['id'].'-v1"')
            ->assertSeeHtml('wire:key="occ-protected-'.$vac['id'].'-v1"')
            ->call('openDetail', $cert['id'])
            ->assertSet('detailData.can_view_details', false)
            ->assertSeeHtml('wire:key="occ-detail-'.$cert['id'].'-v1"')
            ->assertSeeHtml('wire:key="occ-protected-'.$cert['id'].'-v1"')
            ->call('openCreateModal')
            ->assertSeeHtml('wire:key="occ-form-create-new-')
            ->assertSeeHtml('wire:key="occ-adv-create-new-')
            ->call('openEditModal', $vac['id'])
            ->assertSeeHtml('wire:key="occ-form-edit-'.$vac['id'].'-')
            ->assertSeeHtml('wire:key="occ-adv-edit-'.$vac['id'].'-');
    }
}
