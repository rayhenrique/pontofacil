<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\OccurrencePrivacyService;
use App\Domain\PTRP\Services\OccurrenceQueryService;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\ClinicalAccessGrant;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\Establishment;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Rc02BOccurrenceQueryAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Establishment $establishment;

    private Sector $sectorA;

    private Sector $sectorB;

    private User $admin;

    private User $secondAdmin;

    private User $managerA;

    private User $managerB;

    private User $auditor;

    private WorkSchedule $schedule;

    private LaborRuleProfile $profile;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-10 12:00:00', 'America/Fortaleza'));
        CurrentCompany::clear();

        $this->company = Company::create([
            'legal_name' => 'Prefeitura RC02B',
            'trade_name' => 'PM RC02B',
            'cnpj' => '12345678000195',
            'rep_p_software_name' => 'PontoFacil',
            'rep_p_software_version' => '2.7.0',
        ]);

        $this->establishment = Establishment::create([
            'company_id' => $this->company->id,
            'code' => 'MATRIZ',
            'name' => 'Sede RC02B',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '12345678000195',
            'state' => 'CE',
            'city' => 'Fortaleza',
            'timezone' => 'America/Fortaleza',
            'nsr_next' => 1,
        ]);

        $this->admin = User::factory()->create(['name' => 'Admin RC02B', 'role' => UserRole::Admin]);
        $this->secondAdmin = User::factory()->create(['name' => 'Admin 2 RC02B', 'role' => UserRole::Admin]);
        $this->managerA = User::factory()->create(['name' => 'Gestor A', 'role' => UserRole::Manager]);
        $this->managerB = User::factory()->create(['name' => 'Gestor B', 'role' => UserRole::Manager]);
        $this->auditor = User::factory()->create(['name' => 'Auditor RC02B', 'role' => UserRole::Auditor]);

        $this->sectorA = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor A',
            'manager_id' => $this->managerA->id,
        ]);
        $this->sectorA->syncManagers([$this->managerA->id]);

        $this->sectorB = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor B',
            'manager_id' => $this->managerB->id,
        ]);
        $this->sectorB->syncManagers([$this->managerB->id]);

        $this->schedule = app(ConfigureWorkScheduleAction::class)->createAdministrative([
            'name' => 'ADM 40h RC02B',
            'days' => [1, 2, 3, 4, 5],
            'morning_start' => '08:00',
            'morning_end' => '12:00',
            'afternoon_start' => '13:00',
            'afternoon_end' => '17:00',
        ], $this->admin);

        $this->profile = LaborRuleProfile::create([
            'code' => 'MUN-RC02B-V1',
            'name' => 'Estatuto RC02B',
            'legal_regime' => LegalRegime::MunicipalStatutory,
            'legal_reference' => 'Lei Municipal 202/2026',
            'approval_status' => LaborRuleApprovalStatus::Approved,
            'effective_from' => '2026-01-01',
            'version' => 1,
            'configuration' => [
                'occurrence_rules' => [
                    'vacation' => 'suspend',
                    'certificate' => 'justify',
                    'partial_certificate' => 'justify',
                    'certificate_period' => 'justify',
                    'compensatory_rest' => 'offset',
                    'health_leave' => 'justify',
                    'administrative_leave' => 'suspend',
                    'legal_leave' => 'suspend',
                ],
                'allowed_modalities' => ['fixed_weekly', 'standard'],
            ],
        ]);
    }

    private function makeEmployee(string $name, Sector $sector): Employee
    {
        $seq = $this->seq++;
        $user = User::factory()->create(['name' => $name, 'role' => UserRole::Employee]);
        $emp = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $this->schedule->id,
            'registration_number' => 'RC02B-'.$seq,
            'cpf' => sprintf('%011d', 90000000000 + $seq),
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $emp->laborRuleProfileAssignments()->create([
            'labor_rule_profile_id' => $this->profile->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $this->admin->id,
        ]);

        return $emp->fresh(['user', 'sector.establishment', 'workSchedule']);
    }

    public function test_occurrence_query_service_handles_empty_json_warnings_accurately_for_counts_filters_and_ordering(): void
    {
        $emp = $this->makeEmployee('Servidor Consulta JSON', $this->sectorA);
        $service = app(EmployeeOccurrenceService::class);
        $queryService = app(OccurrenceQueryService::class);

        // 1. Pendente SEM conflitos (warnings = [])
        $pendingClean = $service->request($emp->user, $emp->id, 'json-clean-pending', [
            'type' => 'vacation',
            'from' => '2026-10-19',
            'until' => '2026-10-20',
            'act' => 'PORT-01',
            'reason' => 'Férias regulares sem conflito',
        ]);
        $this->assertSame([], $pendingClean['warnings']);

        // 2. Pendente COM conflito (sobreposição com a anterior -> warnings = ['overlap'])
        $pendingConflict = $service->request($emp->user, $emp->id, 'json-conflict-pending', [
            'type' => 'vacation',
            'from' => '2026-10-19',
            'until' => '2026-10-19',
            'act' => 'PORT-02',
            'reason' => 'Férias sobrepostas',
        ]);
        $this->assertNotEmpty($pendingConflict['warnings']);

        // 3. Aprovada SEM conflitos (warnings = [])
        $approvedClean = $service->request($emp->user, $emp->id, 'json-clean-approved', [
            'type' => 'vacation',
            'from' => '2026-10-26',
            'until' => '2026-10-27',
            'act' => 'PORT-03',
            'reason' => 'Férias aprovadas sem conflito',
        ]);
        $service->approve($this->admin, $emp->id, $approvedClean['id'], 1, 'json-clean-app', 'Autorizado');

        // Contadores devem acusar exatamente 1 conflito (nunca 3 por comparação JSON != '[]')
        $counts = $queryService->summaryCounts($this->admin, ['competence' => '2026-10']);
        $this->assertSame(['total' => 3, 'pending' => 2, 'conflicts' => 1, 'approved' => 1], $counts);

        // Filtro 'conflicts' deve retornar apenas o registro com warning real
        $onlyConflicts = $queryService->paginate($this->admin, ['competence' => '2026-10', 'status' => 'conflicts']);
        $this->assertSame(1, $onlyConflicts->total());
        $this->assertSame($pendingConflict['id'], $onlyConflicts->items()[0]['id']);

        // Priorização em 'all': pendente com conflito -> pendente sem conflito -> aprovada sem conflito
        $all = $queryService->paginate($this->admin, ['competence' => '2026-10', 'status' => 'all']);
        $ids = array_column($all->items(), 'id');
        $this->assertSame([$pendingConflict['id'], $pendingClean['id'], $approvedClean['id']], $ids);
    }

    public function test_occurrence_privacy_allows_non_clinical_administrative_details_within_scope_and_blocks_misclassified_clinical_data(): void
    {
        Storage::fake('local');
        $empA = $this->makeEmployee('Servidor Setor A', $this->sectorA);
        $service = app(EmployeeOccurrenceService::class);
        $privacy = app(OccurrencePrivacyService::class);

        // 1. Ocorrência estritamente administrativa não clínica (férias sem anexo)
        $vacation = $service->request($empA->user, $empA->id, 'adm-vac-1', [
            'type' => 'vacation',
            'from' => '2026-10-19',
            'until' => '2026-10-21',
            'act' => 'PORTARIA-FERIAS-2026',
            'reason' => 'Férias regulamentares exercício 2026',
        ]);

        // Admin e Gestor do setor A devem ver detalhes administrativos (sem exigir concessão clínica)
        $this->assertTrue($privacy->protectedAccessInfo($this->admin, $vacation['id'])['can_view_details']);
        $this->assertTrue($privacy->protectedAccessInfo($this->managerA, $vacation['id'])['can_view_details']);
        $this->assertFalse($privacy->protectedAccessInfo($this->admin, $vacation['id'])['has_sensitive_medical_data']);

        $adminDetails = $privacy->protectedDetails($this->admin, $vacation['id']);
        $this->assertSame('Férias regulamentares exercício 2026', $adminDetails['reason']);
        $this->assertSame('PORTARIA-FERIAS-2026', $adminDetails['act']);

        $managerDetails = $privacy->protectedDetails($this->managerA, $vacation['id']);
        $this->assertSame('Férias regulamentares exercício 2026', $managerDetails['reason']);

        // Gestor fora de escopo (setor B) e Auditor continuam bloqueados (403)
        $this->assertThrows(fn () => $privacy->protectedDetails($this->managerB, $vacation['id']), AuthorizationException::class);
        $this->assertThrows(fn () => $privacy->protectedDetails($this->auditor, $vacation['id']), AuthorizationException::class);

        // 2. Proteção fail-closed: ocorrência clínica classificada incorretamente no banco (has_sensitive_medical_data = false) continua protegida!
        $cert = $service->request($empA->user, $empA->id, 'clin-misclass-1', [
            'type' => 'certificate',
            'from' => '2026-10-22',
            'until' => '2026-10-22',
            'reason' => 'CID-M54 Lombalgia sigilosa',
        ]);
        DB::table('employee_occurrences')->where('id', $cert['id'])->update(['has_sensitive_medical_data' => false]);

        $this->assertFalse($privacy->protectedAccessInfo($this->admin, $cert['id'])['can_view_details']);
        $this->assertTrue($privacy->protectedAccessInfo($this->admin, $cert['id'])['has_sensitive_medical_data']);
        $this->assertThrows(fn () => $privacy->protectedDetails($this->admin, $cert['id']), AuthorizationException::class);
        $this->assertThrows(fn () => $privacy->protectedDetails($this->managerA, $cert['id']), AuthorizationException::class);

        // 3. Proteção fail-closed: ocorrência administrativa COM anexo (ex.: licença com PDF) mesmo com flag falsa no banco continua exigindo concessão clínica ou titularidade!
        $pdf = UploadedFile::fake()->createWithContent('documento-anexo.pdf', '%PDF-1.4 sigiloso');
        $admWithFile = $service->request($empA->user, $empA->id, 'adm-file-1', [
            'type' => 'legal_leave',
            'from' => '2026-10-28',
            'until' => '2026-10-28',
            'act' => 'ATO-LIC-01',
            'reason' => 'Licença com documento comprobatório',
        ], $pdf);
        DB::table('employee_occurrences')->where('id', $admWithFile['id'])->update(['has_sensitive_medical_data' => false]);

        $this->assertFalse($privacy->protectedAccessInfo($this->admin, $admWithFile['id'])['can_view_details']);
        $this->assertThrows(fn () => $privacy->protectedDetails($this->admin, $admWithFile['id']), AuthorizationException::class);
        $this->assertThrows(fn () => $privacy->download($this->admin, $admWithFile['id']), AuthorizationException::class);

        // Titular e Admin com concessão clínica explícita acessam normalmente
        $this->assertSame('CID-M54 Lombalgia sigilosa', $privacy->protectedDetails($empA->user, $cert['id'])['reason']);
        ClinicalAccessGrant::create([
            'user_id' => $this->admin->id,
            'scope_type' => ClinicalAccessScopeType::Sector,
            'sector_id' => $this->sectorA->id,
            'granted_by' => $this->secondAdmin->id,
            'granted_at' => now(),
            'grant_reason' => 'Auditoria clínica autorizada RC02B',
            'grant_channel' => 'web',
        ]);
        $this->assertSame('CID-M54 Lombalgia sigilosa', $privacy->protectedDetails($this->admin, $cert['id'])['reason']);
        $this->assertSame('%PDF-1.4 sigiloso', $privacy->download($this->admin, $admWithFile['id'])->getContent());

        // Garantir que nenhuma ocorrência foi alterada na listagem
        $this->assertSame(3, EmployeeOccurrence::count());
    }
}
