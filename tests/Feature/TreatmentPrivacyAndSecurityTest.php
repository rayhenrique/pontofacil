<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\Compliance\AEJ\AejGenerator_2026_07_31;
use App\Domain\PTRP\Actions\ApproveTreatmentEventAction;
use App\Domain\PTRP\Actions\CancelTreatmentEventAction;
use App\Domain\PTRP\Actions\GrantClinicalAccessAction;
use App\Domain\PTRP\Actions\RejectTreatmentEventAction;
use App\Domain\PTRP\Actions\RequestTreatmentEventAction;
use App\Domain\PTRP\Actions\RevokeClinicalAccessAction;
use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\TreatmentAttachmentMigrationService;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Enums\UserRole;
use App\Models\ClinicalAccessGrant;
use App\Models\ClosedPeriod;
use App\Models\ClosedPeriodEmployeeSnapshot;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\PunchEvent;
use App\Models\PunchReceipt;
use App\Models\Sector;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class TreatmentPrivacyAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Establishment $establishment;

    protected Establishment $establishmentTwo;

    protected Sector $sectorA;

    protected Sector $sectorB;

    protected Sector $sectorEstTwo;

    protected WorkSchedule $schedule;

    protected User $admin;

    protected User $adminTwo;

    protected User $auditor;

    protected User $managerA;

    protected Employee $managerAEmployee;

    protected User $managerB;

    protected Employee $managerBEmployee;

    protected User $employeeAUser;

    protected Employee $employeeA;

    protected User $employeeBUser;

    protected Employee $employeeB;

    protected User $employeeCUser;

    protected Employee $employeeC;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = CurrentCompany::get() ?? Company::create([
            'name' => 'Prefeitura Teste Privacidade',
            'legal_name' => 'Prefeitura Teste Privacidade',
            'trade_name' => 'Prefeitura Teste',
            'cnpj' => '11780685000152',
        ]);

        $this->establishment = Establishment::firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'MATRIZ'],
            [
                'name' => 'Sede Administrativa',
                'identifier_type' => 'CNPJ',
                'identifier_number' => '11780685000152',
                'timezone' => 'America/Maceio',
                'nsr_next' => 1,
            ]
        );

        $this->establishmentTwo = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Unidade Hospitalar Filial',
            'code' => 'FILIAL-02',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '11780685000233',
            'timezone' => 'America/Maceio',
            'nsr_next' => 1,
        ]);

        $this->schedule = WorkSchedule::create([
            'name' => 'Administrativo 40h',
            'type' => 'fixed',
            'weekly_hours' => 40,
            'schedule_data' => [
                'monday' => ['active' => true, 'periods' => [['start' => '08:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '18:00']]],
                'tuesday' => ['active' => true, 'periods' => [['start' => '08:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '18:00']]],
                'wednesday' => ['active' => true, 'periods' => [['start' => '08:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '18:00']]],
                'thursday' => ['active' => true, 'periods' => [['start' => '08:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '18:00']]],
                'friday' => ['active' => true, 'periods' => [['start' => '08:00', 'end' => '12:00'], ['start' => '14:00', 'end' => '18:00']]],
                'saturday' => ['active' => false, 'periods' => []],
                'sunday' => ['active' => false, 'periods' => []],
            ],
        ]);

        $this->sectorA = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor Saude',
            'code' => 'SAUDE',
            'is_active' => true,
        ]);

        $this->sectorB = Sector::create([
            'establishment_id' => $this->establishment->id,
            'name' => 'Setor Obras',
            'code' => 'OBRAS',
            'is_active' => true,
        ]);

        $this->sectorEstTwo = Sector::create([
            'establishment_id' => $this->establishmentTwo->id,
            'name' => 'UTI Filial',
            'code' => 'UTI-02',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin RH',
            'email' => 'admin.privacy@test.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $this->adminTwo = User::create([
            'name' => 'Admin RH Secundario',
            'email' => 'admin2.privacy@test.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        $this->auditor = User::create([
            'name' => 'Auditor Controle',
            'email' => 'auditor.privacy@test.local',
            'password' => 'secret123',
            'role' => UserRole::Auditor,
        ]);

        [$this->managerA, $this->managerAEmployee] = $this->createEmployeeUser(
            'Gestor Setor A',
            'gestora.privacy@test.local',
            $this->sectorA,
            UserRole::Manager,
            '99988877711'
        );
        $this->sectorA->syncManagers([$this->managerA->id]);

        [$this->managerB, $this->managerBEmployee] = $this->createEmployeeUser(
            'Gestor Setor B',
            'gestorb.privacy@test.local',
            $this->sectorB,
            UserRole::Manager,
            '99988877722'
        );
        $this->sectorB->syncManagers([$this->managerB->id]);

        [$this->employeeAUser, $this->employeeA] = $this->createEmployeeUser(
            'Maria Servidora',
            'maria.privacy@test.local',
            $this->sectorA,
            UserRole::Employee,
            '12345678901'
        );

        [$this->employeeBUser, $this->employeeB] = $this->createEmployeeUser(
            'Joao Outro Setor',
            'joao.privacy@test.local',
            $this->sectorB,
            UserRole::Employee,
            '55566677788'
        );

        [$this->employeeCUser, $this->employeeC] = $this->createEmployeeUser(
            'Carla Unidade Filial',
            'carla.privacy@test.local',
            $this->sectorEstTwo,
            UserRole::Employee,
            '44433322211'
        );
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    protected function createEmployeeUser(
        string $name,
        string $email,
        Sector $sector,
        UserRole $role,
        string $cpf
    ): array {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => 'secret123',
            'role' => $role,
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'sector_id' => $sector->id,
            'work_schedule_id' => $this->schedule->id,
            'registration_number' => 'MAT-'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'cpf' => $cpf,
            'job_title' => 'Tecnico Administrativo',
        ]);

        return [$user, $employee];
    }

    protected function createTreatment(
        Employee $employee,
        User $requester,
        array $overrides = []
    ): TreatmentEvent {
        return TreatmentEvent::create(array_merge([
            'id' => (string) Str::ulid(),
            'employee_id' => $employee->id,
            'employment_id' => $employee->id,
            'type' => TreatmentEventType::AbsenceJustified,
            'status' => TreatmentEventStatus::Pending,
            'effective_at' => Carbon::create(2026, 7, 14, 8, 0, 0, 'America/Maceio'),
            'reason_code' => 'medical_certificate',
            'reason_text' => 'CID-10 J06.9 - Repouso clinico sigiloso de 24h',
            'attachment_path' => 'treatment_attachments/atestado-sigiloso.pdf',
            'attachment_disk' => 'local',
            'requested_by' => $requester->id,
        ], $overrides));
    }

    public function test_clinical_attachment_download_requires_owner_or_scoped_database_grant(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('treatment_attachments/atestado-sigiloso.pdf', '%PDF-1.4 sigiloso A');
        Storage::disk('local')->put('treatment_attachments/atestado-setor-b.pdf', '%PDF-1.4 sigiloso B');
        Storage::disk('local')->put('treatment_attachments/atestado-filial.pdf', '%PDF-1.4 sigiloso C');

        $eventA = $this->createTreatment($this->employeeA, $this->employeeAUser);
        $eventB = $this->createTreatment($this->employeeB, $this->employeeBUser, [
            'attachment_path' => 'treatment_attachments/atestado-setor-b.pdf',
        ]);
        $eventC = $this->createTreatment($this->employeeC, $this->employeeCUser, [
            'attachment_path' => 'treatment_attachments/atestado-filial.pdf',
        ]);

        // Titular tem acesso com cabeçalhos rígidos de segurança
        $ownerResponse = $this->actingAs($this->employeeAUser)
            ->get(route('treatment.attachment', $eventA->id));
        $ownerResponse->assertOk();
        $this->assertStringContainsString('no-store', (string) $ownerResponse->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $ownerResponse->headers->get('X-Content-Type-Options'));

        // Sem concessão em banco, todos os terceiros são bloqueados (inclusive Admin e Auditor)
        foreach ([$this->employeeBUser, $this->managerA, $this->managerB, $this->admin, $this->auditor] as $denied) {
            $this->actingAs($denied)
                ->get(route('treatment.attachment', $eventA->id))
                ->assertForbidden();
        }

        // Concessão por SETOR ao Auditor: acessa apenas Setor A, bloqueado em Setor B e Filial
        $this->actingAs($this->admin);
        $sectorGrant = app(GrantClinicalAccessAction::class)->execute(
            targetUser: $this->auditor,
            grantedBy: $this->admin,
            scopeType: ClinicalAccessScopeType::Sector,
            reason: 'Designacao formal de auditoria clinica exclusiva para o Setor Saude.',
            sectorId: $this->sectorA->id,
        );

        $this->actingAs($this->auditor)->get(route('treatment.attachment', $eventA->id))->assertOk();
        $this->actingAs($this->auditor)->get(route('treatment.attachment', $eventB->id))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('treatment.attachment', $eventC->id))->assertForbidden();

        // Revogação bloqueia imediatamente o acesso do Auditor
        app(RevokeClinicalAccessAction::class)->execute(
            grant: $sectorGrant,
            revokedBy: $this->admin,
            reason: 'Encerramento da auditoria clinica setorial no Setor Saude.',
        );
        $this->actingAs($this->auditor)->get(route('treatment.attachment', $eventA->id))->assertForbidden();

        // Concessão por ESTABELECIMENTO ao Admin por OUTRO Admin distinto: acessa Matriz (Setor A e B), bloqueado na Filial (C)
        $this->actingAs($this->adminTwo);
        $estGrant = app(GrantClinicalAccessAction::class)->execute(
            targetUser: $this->admin,
            grantedBy: $this->adminTwo,
            scopeType: ClinicalAccessScopeType::Establishment,
            reason: 'Pericia medica temporaria na Sede Administrativa Matriz.',
            establishmentId: $this->establishment->id,
            expiresAt: now()->addDays(5),
        );

        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventA->id))->assertOk();
        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventB->id))->assertOk();
        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventC->id))->assertForbidden();

        // Expiração encerra automaticamente a validade da concessão
        $estGrant->update(['expires_at' => now()->subMinute()]);
        app(TreatmentPrivacyService::class)->clearGrantCache($this->admin->id);
        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventA->id))->assertForbidden();
    }

    public function test_grant_and_revoke_actions_enforce_least_privilege_authorization_and_uniqueness(): void
    {
        $grantAction = app(GrantClinicalAccessAction::class);
        $revokeAction = app(RevokeClinicalAccessAction::class);

        // Gestor, Auditor e Colaborador não podem conceder acesso clínico
        foreach ([$this->managerA, $this->auditor, $this->employeeAUser] as $nonAdmin) {
            try {
                $grantAction->execute(
                    targetUser: $this->auditor,
                    grantedBy: $nonAdmin,
                    scopeType: ClinicalAccessScopeType::Global,
                    reason: 'Tentativa nao autorizada de delegacao clinica.',
                );
                $this->fail('Esperava AuthorizationException para perfil não administrador.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        // Gestor e Colaborador não são elegíveis como destinatários de concessão clínica
        foreach ([$this->managerA, $this->employeeAUser] as $ineligibleTarget) {
            try {
                $grantAction->execute(
                    targetUser: $ineligibleTarget,
                    grantedBy: $this->admin,
                    scopeType: ClinicalAccessScopeType::Sector,
                    reason: 'Tentativa indevida de conceder acesso clinico a perfil operacional.',
                    sectorId: $this->sectorA->id,
                );
                $this->fail('Esperava DomainException para destinatário não elegível.');
            } catch (\DomainException) {
                $this->assertTrue(true);
            }
        }

        // Concessão válida e bloqueio de duplicidade ativa no mesmo escopo
        $grant = $grantAction->execute(
            targetUser: $this->auditor,
            grantedBy: $this->admin,
            scopeType: ClinicalAccessScopeType::Sector,
            reason: 'Concessao inicial para pericia medica no Setor Saude.',
            sectorId: $this->sectorA->id,
        );

        $this->expectException(\DomainException::class);
        try {
            $grantAction->execute(
                targetUser: $this->auditor,
                grantedBy: $this->admin,
                scopeType: ClinicalAccessScopeType::Sector,
                reason: 'Tentativa duplicada para o mesmo usuario e setor.',
                sectorId: $this->sectorA->id,
            );
        } finally {
            // Auditor não pode revogar concessão
            try {
                $revokeAction->execute(
                    grant: $grant,
                    revokedBy: $this->auditor,
                    reason: 'Tentativa indevida de revogacao pelo proprio auditor.',
                );
                $this->fail('Esperava AuthorizationException na revogação por não Admin.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }

            // Admin revoga e segunda revogação falha
            $revokeAction->execute(
                grant: $grant,
                revokedBy: $this->admin,
                reason: 'Revogacao formal apos encerramento do atendimento.',
            );

            try {
                $revokeAction->execute(
                    grant: $grant->fresh(),
                    revokedBy: $this->admin,
                    reason: 'Tentativa de segunda revogacao no mesmo registro.',
                );
                $this->fail('Esperava DomainException em revogação duplicada.');
            } catch (\DomainException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_livewire_admin_users_manages_clinical_grants_and_blocks_unauthorized_roles(): void
    {
        foreach ([$this->employeeAUser, $this->managerA, $this->auditor] as $unauthorized) {
            Livewire::actingAs($unauthorized)
                ->test('admin.users')
                ->assertForbidden();
        }

        // Admin concede e revoga acesso clínico auditado pela tela admin.users
        $component = Livewire::actingAs($this->admin)
            ->test('admin.users')
            ->call('openClinicalAccessModal', $this->auditor->id)
            ->assertSet('showClinicalModal', true)
            ->set('clinicalScopeType', ClinicalAccessScopeType::Sector->value)
            ->set('clinicalSectorId', (string) $this->sectorA->id)
            ->set('clinicalGrantReason', 'Designacao auditada para revisao medica no Setor Saude.')
            ->call('grantClinicalAccess')
            ->assertDispatched('app-modal-alert');

        $grant = ClinicalAccessGrant::where('user_id', $this->auditor->id)->firstOrFail();
        $this->assertSame(ClinicalAccessScopeType::Sector, $grant->scope_type);
        $this->assertSame($this->sectorA->id, $grant->sector_id);
        $this->assertNull($grant->revoked_at);

        $component
            ->call('startRevokeClinicalGrant', $grant->id)
            ->set('clinicalRevocationReason', 'Termino da designacao temporaria de auditoria medica.')
            ->call('confirmRevokeClinicalGrant')
            ->assertDispatched('app-modal-alert');

        $grant->refresh();
        $this->assertNotNull($grant->revoked_at);
        $this->assertSame($this->admin->id, $grant->revoked_by);
    }

    public function test_non_clinical_attachment_download_enforces_scope_and_blocks_auditor_and_outsiders(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('treatment_attachments/intimacao-judicial.pdf', '%PDF-1.4 nao-clinico');

        $event = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'reason_code' => 'court_summons',
            'reason_text' => 'Intimacao judicial audiencia comarca local',
            'attachment_path' => 'treatment_attachments/intimacao-judicial.pdf',
        ]);

        // Titular, Gestor do setor e Admin acessam documento administrativo não clínico
        $this->actingAs($this->employeeAUser)->get(route('treatment.attachment', $event->id))->assertOk();
        $this->actingAs($this->managerA)->get(route('treatment.attachment', $event->id))->assertOk();
        $this->actingAs($this->admin)->get(route('treatment.attachment', $event->id))->assertOk();

        // Gestor de outro setor, outro servidor e Auditor bloqueados
        $this->actingAs($this->managerB)->get(route('treatment.attachment', $event->id))->assertForbidden();
        $this->actingAs($this->employeeBUser)->get(route('treatment.attachment', $event->id))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('treatment.attachment', $event->id))->assertForbidden();
    }

    public function test_public_fallback_is_removed_and_direct_public_attachment_url_is_blocked(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('public')->put('treatment_attachments/legado-publico.pdf', '%PDF-1.4 legado');

        // URL pública direta é sempre bloqueada (403)
        $this->get('/storage/treatment_attachments/legado-publico.pdf')->assertForbidden();
        $this->actingAs($this->admin)->get('/storage/treatment_attachments/legado-publico.pdf')->assertForbidden();

        // Sem migração para o disco privado, não há fallback inseguro para o disco público
        $legacyEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'reason_code' => null,
            'reason_text' => 'Atestado legado ainda nao migrado',
            'attachment_path' => 'treatment_attachments/legado-publico.pdf',
            'attachment_disk' => null,
        ]);

        $this->actingAs($this->employeeAUser)
            ->get(route('treatment.attachment', $legacyEvent->id))
            ->assertNotFound();

        // Path traversal bloqueado com 403 mesmo para o titular
        $traversalEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'attachment_path' => '../.env',
        ]);
        $this->actingAs($this->employeeAUser)
            ->get(route('treatment.attachment', $traversalEvent->id))
            ->assertForbidden();
    }

    public function test_attachment_migration_command_supports_dry_run_integrity_idempotency_resume_and_failures(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $legacyBytes = '%PDF-1.4 atestado legado integro 2026';
        $sharedBytes = '%PDF-1.4 anexo compartilhado';
        $resumeBytes = '%PDF-1.4 anexo retomada interrompida';

        Storage::disk('public')->put('treatment_attachments/legacy-1.pdf', $legacyBytes);
        Storage::disk('public')->put('treatment_attachments/shared.pdf', $sharedBytes);
        Storage::disk('public')->put('treatment_attachments/resumed.pdf', $resumeBytes);
        Storage::disk('local')->put('treatment_attachments/resumed.pdf', $resumeBytes);
        Storage::disk('local')->put('treatment_attachments/already-private.pdf', '%PDF-1.4 ja privado');
        Storage::disk('public')->put('treatment_attachments/orphan-unlinked.pdf', '%PDF-1.4 orfao');

        $legacyEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'attachment_path' => 'treatment_attachments/legacy-1.pdf',
            'attachment_disk' => null,
        ]);
        $sharedEvent1 = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'effective_at' => Carbon::create(2026, 7, 15, 8, 0, 0, 'America/Maceio'),
            'attachment_path' => 'treatment_attachments/shared.pdf',
            'attachment_disk' => null,
        ]);
        $sharedEvent2 = $this->createTreatment($this->employeeB, $this->employeeBUser, [
            'effective_at' => Carbon::create(2026, 7, 15, 8, 0, 0, 'America/Maceio'),
            'attachment_path' => 'treatment_attachments/shared.pdf',
            'attachment_disk' => null,
        ]);
        $resumedEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'effective_at' => Carbon::create(2026, 7, 16, 8, 0, 0, 'America/Maceio'),
            'attachment_path' => 'treatment_attachments/resumed.pdf',
            'attachment_disk' => null,
        ]);
        $alreadyPrivateEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'effective_at' => Carbon::create(2026, 7, 17, 8, 0, 0, 'America/Maceio'),
            'attachment_path' => 'treatment_attachments/already-private.pdf',
            'attachment_disk' => null,
        ]);

        // 1) Dry-run não copia, não remove do public e não grava metadados no banco
        $this->artisan('privacy:migrate-treatment-attachments', ['--dry-run' => true])
            ->assertExitCode(0);

        Storage::disk('public')->assertExists('treatment_attachments/legacy-1.pdf');
        Storage::disk('local')->assertMissing('treatment_attachments/legacy-1.pdf');
        $this->assertNull($legacyEvent->fresh()->attachment_disk);

        // 2) Execução real migra com SHA-256 verificado, limpa public e retoma cópia duplicada
        $this->artisan('privacy:migrate-treatment-attachments')
            ->assertExitCode(0);

        Storage::disk('local')->assertExists('treatment_attachments/legacy-1.pdf');
        Storage::disk('public')->assertMissing('treatment_attachments/legacy-1.pdf');
        Storage::disk('local')->assertExists('treatment_attachments/shared.pdf');
        Storage::disk('public')->assertMissing('treatment_attachments/shared.pdf');
        Storage::disk('local')->assertExists('treatment_attachments/resumed.pdf');
        Storage::disk('public')->assertMissing('treatment_attachments/resumed.pdf');
        // Órfão não referenciado não é apagado cegamente (apenas reportado)
        Storage::disk('public')->assertExists('treatment_attachments/orphan-unlinked.pdf');

        $legacyEvent->refresh();
        $this->assertSame('local', $legacyEvent->attachment_disk);
        $this->assertSame(hash('sha256', $legacyBytes), $legacyEvent->attachment_sha256);
        $this->assertNotNull($legacyEvent->attachment_migrated_at);

        // Ambos os vínculos que compartilhavam o mesmo caminho foram atualizados
        $this->assertSame('local', $sharedEvent1->fresh()->attachment_disk);
        $this->assertSame('local', $sharedEvent2->fresh()->attachment_disk);
        $this->assertSame(hash('sha256', $sharedBytes), $sharedEvent2->fresh()->attachment_sha256);
        $this->assertSame('local', $resumedEvent->fresh()->attachment_disk);
        $this->assertSame('local', $alreadyPrivateEvent->fresh()->attachment_disk);

        // Após migração verificada, titular baixa normalmente pelo endpoint privado
        $this->actingAs($this->employeeAUser)
            ->get(route('treatment.attachment', $legacyEvent->id))
            ->assertOk();

        // 3) Idempotência: segunda execução não altera nada e contabiliza ignorados + órfão detectado
        $secondRun = app(TreatmentAttachmentMigrationService::class)->migrate(dryRun: false);
        $this->assertSame(0, $secondRun['migrated']);
        $this->assertSame(0, $secondRun['failed']);
        $this->assertSame(4, $secondRun['skipped_already_migrated']);
        $this->assertSame(1, $secondRun['public_orphans_detected']);

        // 4) Falha de integridade / conflito de hash e path traversal não apagam arquivos e retornam falha (exit 1)
        Storage::disk('local')->put('treatment_attachments/conflict.pdf', 'conteudo-privado-A');
        Storage::disk('public')->put('treatment_attachments/conflict.pdf', 'conteudo-publico-divergente-B');
        $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'effective_at' => Carbon::create(2026, 7, 18, 8, 0, 0, 'America/Maceio'),
            'attachment_path' => 'treatment_attachments/conflict.pdf',
            'attachment_disk' => null,
        ]);
        $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'effective_at' => Carbon::create(2026, 7, 19, 8, 0, 0, 'America/Maceio'),
            'attachment_path' => '../unsafe-traversal.pdf',
            'attachment_disk' => null,
        ]);

        $this->artisan('privacy:migrate-treatment-attachments')
            ->assertExitCode(1);

        // Conflito preservou ambos os arquivos sem perda
        Storage::disk('local')->assertExists('treatment_attachments/conflict.pdf');
        Storage::disk('public')->assertExists('treatment_attachments/conflict.pdf');
    }

    public function test_new_request_treatment_event_records_private_disk_and_sha256(): void
    {
        Storage::fake('local');
        $bytes = '%PDF-1.4 novo atestado privado';
        Storage::disk('local')->put('treatment_attachments/novo.pdf', $bytes);

        $event = app(RequestTreatmentEventAction::class)->execute(
            employee: $this->employeeA,
            type: TreatmentEventType::AbsenceJustified,
            effectiveAt: Carbon::create(2026, 7, 20, 8, 0, 0, 'America/Maceio'),
            reasonText: 'Atestado medico privado',
            requestedBy: $this->employeeAUser,
            attachmentPath: 'treatment_attachments/novo.pdf',
            reasonCode: 'medical_certificate',
        );

        $this->assertSame('local', $event->attachment_disk);
        $this->assertSame(hash('sha256', $bytes), $event->attachment_sha256);
    }

    public function test_livewire_timesheet_blocks_direct_idor_on_treatment_details_and_cancel_modal(): void
    {
        $eventA = $this->createTreatment($this->employeeA, $this->employeeAUser);

        Livewire::actingAs($this->employeeBUser)
            ->test('timesheet', ['userId' => $this->employeeBUser->id, 'month' => 7, 'year' => 2026])
            ->call('viewTreatmentDetails', $eventA->id)
            ->assertForbidden();

        Livewire::actingAs($this->employeeBUser)
            ->test('timesheet', ['userId' => $this->employeeBUser->id, 'month' => 7, 'year' => 2026])
            ->call('openCancelModalFromTimesheet', $eventA->id)
            ->assertForbidden();

        Livewire::actingAs($this->managerB)
            ->test('timesheet', ['userId' => $this->managerB->id, 'month' => 7, 'year' => 2026])
            ->call('viewTreatmentDetails', $eventA->id)
            ->assertForbidden();

        Livewire::actingAs($this->managerB)
            ->test('timesheet', ['userId' => $this->managerB->id, 'month' => 7, 'year' => 2026])
            ->call('openCancelModalFromTimesheet', $eventA->id)
            ->assertForbidden();
    }

    public function test_livewire_admin_components_enforce_boot_authorization_and_sector_scope(): void
    {
        $eventA = $this->createTreatment($this->employeeA, $this->employeeAUser);

        foreach ([$this->employeeAUser, $this->auditor] as $unauthorized) {
            Livewire::actingAs($unauthorized)
                ->test('admin.treatment-requests')
                ->assertForbidden();

            Livewire::actingAs($unauthorized)
                ->test('admin.manual-adjustment')
                ->assertForbidden();
        }

        Livewire::actingAs($this->managerA)
            ->test('admin.manual-adjustment')
            ->assertForbidden();

        Livewire::actingAs($this->managerB)
            ->test('admin.treatment-requests')
            ->call('approve', $eventA->id)
            ->assertForbidden();

        Livewire::actingAs($this->managerB)
            ->test('admin.treatment-requests')
            ->call('openRejectModal', $eventA->id)
            ->assertForbidden();

        Livewire::actingAs($this->managerB)
            ->test('admin.treatment-requests')
            ->call('openCancelModal', $eventA->id)
            ->assertForbidden();
    }

    public function test_clinical_details_and_attachment_links_are_masked_in_ui_and_livewire_payloads(): void
    {
        $clinicalEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'status' => TreatmentEventStatus::Approved,
            'approved_by' => $this->admin->id,
            'decided_at' => Carbon::create(2026, 7, 14, 10, 0, 0, 'America/Maceio'),
        ]);

        foreach ([$this->managerA, $this->admin] as $viewer) {
            $component = Livewire::actingAs($viewer)
                ->test('admin.treatment-requests')
                ->set('statusFilter', 'approved')
                ->assertSee('Atestado médico (conteúdo clínico restrito — LGPD)')
                ->assertSee('Anexo clínico sob sigilo (LGPD)')
                ->assertDontSee('CID-10 J06.9')
                ->assertDontSee(route('treatment.attachment', $clinicalEvent->id));

            $component->call('openCancelModal', $clinicalEvent->id)
                ->assertSet('showCancelModal', true)
                ->assertSet('cancelEventId', $clinicalEvent->id)
                ->assertSet('cancelEventData.reason_text', 'Atestado médico (conteúdo clínico restrito — LGPD)')
                ->assertDontSee('CID-10 J06.9');
        }

        Livewire::actingAs($this->admin)
            ->test('admin.manual-adjustment')
            ->assertSee('Atestado médico (conteúdo clínico restrito — LGPD)')
            ->assertDontSee('CID-10 J06.9');

        foreach ([$this->managerA, $this->admin] as $viewer) {
            Livewire::actingAs($viewer)
                ->test('timesheet', ['userId' => $this->employeeAUser->id, 'month' => 7, 'year' => 2026])
                ->assertDontSee('CID-10 J06.9')
                ->call('viewTreatmentDetails', $clinicalEvent->id)
                ->assertSet('viewingTreatment.reason_text', 'Atestado médico (conteúdo clínico restrito — LGPD)')
                ->assertSet('viewingTreatment.can_view_attachment', false)
                ->assertDontSee('CID-10 J06.9')
                ->assertDontSee(route('treatment.attachment', $clinicalEvent->id))
                ->call('openCancelModalFromTimesheet', $clinicalEvent->id)
                ->assertSet('timesheetCancelTreatmentData.reason_text', 'Atestado médico (conteúdo clínico restrito — LGPD)')
                ->assertDontSee('CID-10 J06.9');
        }

        Livewire::actingAs($this->employeeAUser)
            ->test('timesheet', ['userId' => $this->employeeAUser->id, 'month' => 7, 'year' => 2026])
            ->call('viewTreatmentDetails', $clinicalEvent->id)
            ->assertSet('viewingTreatment.reason_text', 'CID-10 J06.9 - Repouso clinico sigiloso de 24h')
            ->assertSet('viewingTreatment.can_view_attachment', true)
            ->assertSee(route('treatment.attachment', $clinicalEvent->id));

        foreach ([$this->managerA, $this->admin] as $viewer) {
            Livewire::actingAs($viewer)
                ->test('folha-ponto', ['userId' => $this->employeeAUser->id, 'month' => 7, 'year' => 2026])
                ->assertSee('Atestado médico (conteúdo clínico restrito — LGPD)')
                ->assertDontSee('CID-10 J06.9');
        }

        Livewire::actingAs($this->employeeAUser)
            ->test('folha-ponto', ['userId' => $this->employeeAUser->id, 'month' => 7, 'year' => 2026])
            ->assertSee('CID-10 J06.9');

        // Admin com concessão clínica setorial (concedida por outro Admin distinto) vê detalhes e link apenas do setor concedido
        app(GrantClinicalAccessAction::class)->execute(
            targetUser: $this->admin,
            grantedBy: $this->adminTwo,
            scopeType: ClinicalAccessScopeType::Sector,
            reason: 'Analise medica pericial autorizada para o Setor Saude.',
            sectorId: $this->sectorA->id,
        );

        Livewire::actingAs($this->admin)
            ->test('admin.treatment-requests')
            ->set('statusFilter', 'approved')
            ->assertSee('CID-10 J06.9')
            ->assertSee(route('treatment.attachment', $clinicalEvent->id));
    }

    public function test_self_grant_is_blocked_across_ui_livewire_and_domain_action(): void
    {
        // 1) UI oculta formulário de concessão para o próprio usuário autenticado e bloqueia ação Livewire (403)
        Livewire::actingAs($this->admin)
            ->test('admin.users')
            ->call('openClinicalAccessModal', $this->admin->id)
            ->assertSet('showClinicalModal', true)
            ->assertSee('Autoconcessão bloqueada')
            ->assertDontSee('Conceder Acesso Clínico')
            ->set('clinicalScopeType', ClinicalAccessScopeType::Global->value)
            ->set('clinicalGrantReason', 'Tentativa indevida de autoconcessao clinica via Livewire.')
            ->call('grantClinicalAccess')
            ->assertForbidden();

        // 2) Ação de domínio bloqueia autoconcessão direta
        try {
            app(GrantClinicalAccessAction::class)->execute(
                targetUser: $this->admin,
                grantedBy: $this->admin,
                scopeType: ClinicalAccessScopeType::Global,
                reason: 'Tentativa direta de autoconcessao na acao de dominio.',
            );
            $this->fail('Esperava AuthorizationException para autoconcessão direta.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 3) Sessão autenticada não pode passar outro admin como grantedBy para beneficiar a si própria
        $this->actingAs($this->admin);
        try {
            app(GrantClinicalAccessAction::class)->execute(
                targetUser: $this->admin,
                grantedBy: $this->adminTwo,
                scopeType: ClinicalAccessScopeType::Global,
                reason: 'Tentativa de bypass passando outro admin em sessao propria.',
            );
            $this->fail('Esperava AuthorizationException para tentativa de bypass na sessão autenticada.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, ClinicalAccessGrant::where('user_id', $this->admin->id)->count());
    }

    public function test_livewire_revocation_validates_grant_ownership_against_target_user(): void
    {
        $auditorGrant = app(GrantClinicalAccessAction::class)->execute(
            targetUser: $this->auditor,
            grantedBy: $this->admin,
            scopeType: ClinicalAccessScopeType::Sector,
            reason: 'Concessao valida para auditor no Setor Saude.',
            sectorId: $this->sectorA->id,
        );

        $adminGrant = app(GrantClinicalAccessAction::class)->execute(
            targetUser: $this->admin,
            grantedBy: $this->adminTwo,
            scopeType: ClinicalAccessScopeType::Sector,
            reason: 'Concessao valida para admin no Setor Saude.',
            sectorId: $this->sectorA->id,
        );

        // Tentativa de manipular grantId de outro usuário no modal do auditor deve retornar 403
        Livewire::actingAs($this->adminTwo)
            ->test('admin.users')
            ->call('openClinicalAccessModal', $this->auditor->id)
            ->call('startRevokeClinicalGrant', $adminGrant->id)
            ->assertForbidden();

        Livewire::actingAs($this->adminTwo)
            ->test('admin.users')
            ->call('openClinicalAccessModal', $this->auditor->id)
            ->call('confirmRevokeClinicalGrant')
            ->assertForbidden();

        // Tentativa de abrir modal para perfil não elegível não define alvo e concessão falha com 403
        Livewire::actingAs($this->adminTwo)
            ->test('admin.users')
            ->call('openClinicalAccessModal', $this->managerA->id)
            ->assertSet('clinicalTargetUserId', null)
            ->call('grantClinicalAccess')
            ->assertForbidden();

        $this->assertNull($adminGrant->fresh()->revoked_at);
        $this->assertNull($auditorGrant->fresh()->revoked_at);
    }

    public function test_cli_break_glass_command_strictly_enforces_single_admin_confirmation_and_audit(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('treatment_attachments/atestado-cli.pdf', '%PDF-1.4 cli break-glass');
        Storage::disk('local')->put('treatment_attachments/atestado-cli-b.pdf', '%PDF-1.4 cli setor B');

        $eventA = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'attachment_path' => 'treatment_attachments/atestado-cli.pdf',
        ]);
        $eventB = $this->createTreatment($this->employeeB, $this->employeeBUser, [
            'attachment_path' => 'treatment_attachments/atestado-cli-b.pdf',
        ]);

        // 1) Com dois administradores ativos, comando CLI deve recusar (obrigatório usar admin distinto na web)
        $this->artisan('privacy:grant-clinical-access', [
            '--email' => $this->admin->email,
            '--scope' => 'sector',
            '--sector' => $this->sectorA->id,
            '--reason' => 'Tentativa com multiplos administradores ativos.',
            '--operator' => 'sysadmin-ssh',
            '--confirm-break-glass' => true,
        ])->assertExitCode(1);

        // 2) Em instalação com administrador único (adminTwo inativado)
        $this->adminTwo->delete();

        // Sem --confirm-break-glass falha (modo não interativo e modo interativo recusado)
        $this->artisan('privacy:grant-clinical-access', [
            '--email' => $this->admin->email,
            '--scope' => 'sector',
            '--sector' => $this->sectorA->id,
            '--reason' => 'Sem confirmacao explicita obrigatoria.',
            '--operator' => 'sysadmin-ssh',
            '--no-interaction' => true,
        ])->assertExitCode(1);

        $this->artisan('privacy:grant-clinical-access', [
            '--email' => $this->admin->email,
            '--scope' => 'sector',
            '--sector' => $this->sectorA->id,
            '--reason' => 'Confirmacao interativa recusada pelo operador.',
            '--operator' => 'sysadmin-ssh',
        ])->expectsConfirmation(
            sprintf('Confirmar concessão clínica excepcional [%s] para [%s] pelo operador [%s]?', 'sector', $this->admin->email, 'sysadmin-ssh'),
            'no'
        )->assertExitCode(1);

        // Usuário não administrador falha mesmo com confirmação
        $this->artisan('privacy:grant-clinical-access', [
            '--email' => $this->auditor->email,
            '--scope' => 'sector',
            '--sector' => $this->sectorA->id,
            '--reason' => 'Tentativa de escalonar auditor via CLI excepcional.',
            '--operator' => 'sysadmin-ssh',
            '--confirm-break-glass' => true,
        ])->assertExitCode(1);

        $captured = [];
        Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context = []) use (&$captured): void {
            $captured[] = ['level' => 'info', 'message' => $message, 'context' => $context];
        });
        Log::shouldReceive('warning')->andReturnUsing(function (string $message, array $context = []) use (&$captured): void {
            $captured[] = ['level' => 'warning', 'message' => $message, 'context' => $context];
        });

        // Execução válida via CLI com confirmação, justificativa, operador e abrangência setorial
        $this->artisan('privacy:grant-clinical-access', [
            '--email' => $this->admin->email,
            '--scope' => 'sector',
            '--sector' => $this->sectorA->id,
            '--days' => 3,
            '--reason' => 'Pericia urgente em instalacao com administrador unico designada por portaria.',
            '--operator' => 'operador.infra@servidor',
            '--confirm-break-glass' => true,
        ])->assertExitCode(0);

        $grant = ClinicalAccessGrant::where('user_id', $this->admin->id)->firstOrFail();
        $this->assertSame('cli_break_glass', $grant->grant_channel);
        $this->assertSame('operador.infra@servidor', $grant->cli_operator);
        $this->assertNotNull($grant->expires_at);

        // Acesso restrito apenas ao setor concedido e revogação imediata
        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventA->id))->assertOk();
        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventB->id))->assertForbidden();

        // Recria segundo admin para revogar via fluxo web e confirma revogação imediata
        $revokerAdmin = User::create([
            'name' => 'Admin Revisor',
            'email' => 'admin.revisor@test.local',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        app(RevokeClinicalAccessAction::class)->execute(
            grant: $grant,
            revokedBy: $revokerAdmin,
            reason: 'Encerramento da emergencia clinica apos inclusao de segundo administrador.',
        );

        $this->actingAs($this->admin)->get(route('treatment.attachment', $eventA->id))->assertForbidden();

        $serializedLogs = json_encode($captured, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('clinical_access.cli_break_glass_granted', $serializedLogs);
        $this->assertStringContainsString('operador.infra@servidor', $serializedLogs);
        $this->assertStringContainsString('clinical_access.revoked', $serializedLogs);
    }

    public function test_administrative_listings_mask_cpf_without_altering_fiscal_exports(): void
    {
        $rawCpf = '12345678901';
        $maskedCpf = '***.456.789-**';

        $this->createTreatment($this->employeeA, $this->employeeAUser);

        $punchTime = Carbon::create(2026, 7, 15, 8, 0, 0, 'America/Maceio');
        $punch = PunchEvent::create([
            'id' => (string) Str::ulid(),
            'establishment_id' => $this->establishment->id,
            'employee_id' => $this->employeeA->id,
            'user_id' => $this->employeeAUser->id,
            'nsr' => 1,
            'occurred_at_utc' => $punchTime->copy()->utc(),
            'occurred_at_local' => $punchTime,
            'timezone' => 'America/Maceio',
            'direction' => 'in',
            'source' => 'web',
            'fiscal_hash' => hash('sha256', 'privacy-test-fiscal-1'),
            'audit_chain_hash' => hash('sha256', 'privacy-test-chain-1'),
            'payload_hash' => hash('sha256', 'privacy-test-payload-1'),
        ]);

        PunchReceipt::create([
            'punch_event_id' => $punch->id,
            'verification_code' => 'PRV-TEST-0001',
            'receipt_hash' => hash('sha256', 'privacy-test-receipt-1'),
            'signature_status' => 'unsigned',
        ]);

        $closedPeriod = ClosedPeriod::create([
            'establishment_id' => $this->establishment->id,
            'year' => 2026,
            'month' => 6,
            'status' => 'closed',
            'closed_by' => $this->admin->id,
            'closed_at' => now(),
            'period_hash' => hash('sha256', 'closed-2026-06'),
        ]);

        ClosedPeriodEmployeeSnapshot::create([
            'closed_period_id' => $closedPeriod->id,
            'employee_id' => $this->employeeA->id,
            'employee_snapshot' => [
                'name' => $this->employeeAUser->name,
                'cpf' => $rawCpf,
                'registration_number' => $this->employeeA->registration_number,
                'job_title' => $this->employeeA->job_title,
            ],
            'schedule_snapshot' => ['name' => $this->schedule->name],
            'journey_snapshot' => [],
            'treatment_snapshot' => [],
            'time_bank_snapshot' => ['final_balance' => 0],
            'snapshot_hash' => hash('sha256', 'snap-2026-06'),
        ]);

        Livewire::actingAs($this->admin)
            ->test('admin.treatment-requests')
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        Livewire::actingAs($this->admin)
            ->test('admin.manual-adjustment')
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        Livewire::actingAs($this->admin)
            ->test('admin.reports')
            ->set('year', 2026)
            ->set('month', 7)
            ->call('generateReport')
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        Livewire::actingAs($this->admin)
            ->test('receipts-center')
            ->set('selectedMonth', '07')
            ->set('selectedYear', '2026')
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        Livewire::actingAs($this->admin)
            ->test('admin.settlement-policies')
            ->call('openCreateModal')
            ->set('scope_type', 'employee')
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        Livewire::actingAs($this->admin)
            ->test('admin.time-bank')
            ->set('showAdjustModal', true)
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        Livewire::actingAs($this->admin)
            ->test('admin.fiscalizacao')
            ->set('year', 2026)
            ->set('month', 6)
            ->assertSee($maskedCpf)
            ->assertDontSee($rawCpf);

        $aej = app(AejGenerator_2026_07_31::class)->generate(
            establishment: $this->establishment,
            year: 2026,
            month: 7,
            forcePreview: true,
        );
        $this->assertStringContainsString($rawCpf, $aej->content);
    }

    public function test_audit_logs_record_grants_revocations_and_access_without_clinical_text_or_justification_hashes(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('treatment_attachments/laudo-secreto-999.pdf', '%PDF-1.4 sigiloso');

        $capturedContexts = [];
        Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context = []) use (&$capturedContexts): void {
            $capturedContexts[] = ['level' => 'info', 'message' => $message, 'context' => $context];
        });
        Log::shouldReceive('warning')->andReturnUsing(function (string $message, array $context = []) use (&$capturedContexts): void {
            $capturedContexts[] = ['level' => 'warning', 'message' => $message, 'context' => $context];
        });

        $clinicalEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'reason_text' => 'Diagnostico CID-10 F41.1 sigiloso',
            'attachment_path' => 'treatment_attachments/laudo-secreto-999.pdf',
        ]);

        // Concessão, acesso autorizado via concessão, acesso negado e revogação
        $grant = app(GrantClinicalAccessAction::class)->execute(
            targetUser: $this->auditor,
            grantedBy: $this->admin,
            scopeType: ClinicalAccessScopeType::Sector,
            reason: 'Auditoria medica autorizada para o Setor Saude.',
            sectorId: $this->sectorA->id,
        );

        $this->actingAs($this->managerA)->get(route('treatment.attachment', $clinicalEvent->id))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('treatment.attachment', $clinicalEvent->id))->assertOk();

        app(RevokeClinicalAccessAction::class)->execute(
            grant: $grant,
            revokedBy: $this->admin,
            reason: 'Encerramento da auditoria medica no Setor Saude.',
        );

        // Aprovação, reversão e recusa sem hashes desnecessários nem texto clínico nos logs
        app(ApproveTreatmentEventAction::class)->execute(
            event: $clinicalEvent,
            approvedBy: $this->managerA,
            note: 'Observacao interna confidencial CID-10'
        );

        app(CancelTreatmentEventAction::class)->execute(
            event: $clinicalEvent->fresh(),
            actor: $this->admin,
            reason: 'Reversao confidencial CID-10 F41.1'
        );

        $pendingEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'effective_at' => Carbon::create(2026, 7, 16, 8, 0, 0, 'America/Maceio'),
        ]);
        app(RejectTreatmentEventAction::class)->execute(
            event: $pendingEvent,
            rejectedBy: $this->admin,
            rejectionReason: 'Recusa confidencial CID-10'
        );

        $serializedLogs = json_encode($capturedContexts, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('clinical_access.granted', $serializedLogs);
        $this->assertStringContainsString('clinical_access.revoked', $serializedLogs);
        $this->assertStringContainsString('treatment.attachment_access_denied', $serializedLogs);
        $this->assertStringContainsString('treatment.attachment_accessed', $serializedLogs);
        $this->assertStringContainsString('"access_basis":"clinical_grant"', $serializedLogs);
        $this->assertStringContainsString('"clinical_grant_id":'.$grant->id, $serializedLogs);

        // Nenhum texto clínico, caminho de arquivo, CPF ou hash desnecessário de justificativa
        $this->assertStringNotContainsString('CID-10', $serializedLogs);
        $this->assertStringNotContainsString('laudo-secreto-999.pdf', $serializedLogs);
        $this->assertStringNotContainsString('12345678901', $serializedLogs);
        $this->assertStringNotContainsString('note_hash', $serializedLogs);
        $this->assertStringNotContainsString('rejection_reason_hash', $serializedLogs);
        $this->assertStringNotContainsString('reason_hash', $serializedLogs);
    }

    public function test_legitimate_manager_approval_and_admin_revocation_flows_remain_operational(): void
    {
        $clinicalEvent = $this->createTreatment($this->employeeA, $this->employeeAUser);

        Livewire::actingAs($this->managerA)
            ->test('admin.treatment-requests')
            ->assertDontSee('CID-10 J06.9')
            ->call('approve', $clinicalEvent->id)
            ->assertDispatched('app-modal-alert');

        $clinicalEvent->refresh();
        $this->assertSame(TreatmentEventStatus::Approved, $clinicalEvent->status);
        $this->assertSame($this->managerA->id, $clinicalEvent->approved_by);

        Livewire::actingAs($this->admin)
            ->test('admin.treatment-requests')
            ->set('statusFilter', 'approved')
            ->call('openCancelModal', $clinicalEvent->id)
            ->set('cancellationReason', 'Lancamento em data incorreta informado pelo RH')
            ->call('confirmCancel')
            ->assertDispatched('app-modal-alert');

        $clinicalEvent->refresh();
        $this->assertSame(TreatmentEventStatus::Revoked, $clinicalEvent->status);
    }

    public function test_closed_period_snapshot_masks_clinical_reason_without_mutating_snapshot(): void
    {
        $clinicalEvent = $this->createTreatment($this->employeeA, $this->employeeAUser, [
            'status' => TreatmentEventStatus::Approved,
            'effective_at' => Carbon::create(2026, 6, 10, 8, 0, 0, 'America/Maceio'),
            'reason_code' => 'medical_certificate',
            'reason_text' => 'CID-10 M54.5 - Lombalgia aguda snapshot fechado',
            'approved_by' => $this->admin->id,
            'decided_at' => Carbon::create(2026, 6, 10, 10, 0, 0, 'America/Maceio'),
        ]);

        $closedPeriod = ClosedPeriod::create([
            'establishment_id' => $this->establishment->id,
            'year' => 2026,
            'month' => 6,
            'status' => 'closed',
            'closed_by' => $this->admin->id,
            'closed_at' => now(),
            'period_hash' => hash('sha256', 'closed-clinical-2026-06'),
        ]);

        $snapshot = ClosedPeriodEmployeeSnapshot::create([
            'closed_period_id' => $closedPeriod->id,
            'employee_id' => $this->employeeA->id,
            'employee_snapshot' => [
                'name' => $this->employeeAUser->name,
                'cpf' => $this->employeeA->cpf,
                'registration_number' => $this->employeeA->registration_number,
                'job_title' => $this->employeeA->job_title,
            ],
            'schedule_snapshot' => ['name' => $this->schedule->name],
            'journey_snapshot' => [
                [
                    'date' => '2026-06-10',
                    'worked_minutes' => 0,
                    'scheduled_minutes' => 480,
                    'difference_minutes' => 0,
                    'justified_minutes' => 480,
                    'is_incomplete' => false,
                    'treatment_notes' => ['Ausência integral abonada/justificada: CID-10 M54.5 - Lombalgia aguda snapshot fechado'],
                    'effective_punches' => [],
                ],
            ],
            'treatment_snapshot' => [
                [
                    'id' => $clinicalEvent->id,
                    'type' => TreatmentEventType::AbsenceJustified->value,
                    'effective_at' => '2026-06-10 08:00:00',
                    'reason_text' => 'CID-10 M54.5 - Lombalgia aguda snapshot fechado',
                    'reference_punch_id' => null,
                ],
            ],
            'time_bank_snapshot' => ['final_balance' => 0],
            'snapshot_hash' => hash('sha256', 'snap-clinical-2026-06'),
        ]);

        foreach ([$this->managerA, $this->admin] as $viewer) {
            Livewire::actingAs($viewer)
                ->test('timesheet', ['userId' => $this->employeeAUser->id, 'month' => 6, 'year' => 2026])
                ->assertDontSee('CID-10 M54.5');

            Livewire::actingAs($viewer)
                ->test('folha-ponto', ['userId' => $this->employeeAUser->id, 'month' => 6, 'year' => 2026])
                ->assertSee('Atestado médico (conteúdo clínico restrito — LGPD)')
                ->assertDontSee('CID-10 M54.5');
        }

        Livewire::actingAs($this->employeeAUser)
            ->test('folha-ponto', ['userId' => $this->employeeAUser->id, 'month' => 6, 'year' => 2026])
            ->assertSee('CID-10 M54.5');

        $snapshot->refresh();
        $this->assertSame('CID-10 M54.5 - Lombalgia aguda snapshot fechado', $snapshot->treatment_snapshot[0]['reason_text']);
    }
}
