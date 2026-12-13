<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TreatmentEventStatus as Status;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\OccurrenceCoverageService;
use App\Domain\PTRP\Services\OccurrencePreviewService;
use App\Domain\PTRP\Services\OccurrencePrivacyService;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\ClinicalAccessGrant;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\EmployeeOccurrenceRevision;
use App\Models\LaborRuleProfile;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TimeEntry;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EmployeeOccurrenceTest extends TestCase
{
    use RefreshDatabase;

    private EmployeeOccurrenceService $service;

    private OccurrencePrivacyService $privacy;

    private User $owner;

    private User $admin;

    private User $manager;

    private Employee $employee;

    private Sector $sector;

    private int $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-10 12:00:00'));
        CurrentCompany::clear();
        CurrentCompany::get();
        $this->sector = Sector::create(['name' => 'Simulação', 'establishment_id' => CurrentCompany::defaultEstablishment()->id]);
        $this->owner = User::factory()->create(['role' => UserRole::Employee]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->manager = User::factory()->create(['role' => UserRole::Manager]);
        $this->sector->syncManagers([$this->manager->id]);
        $this->employee = Employee::create([
            'user_id' => $this->owner->id, 'sector_id' => $this->sector->id, 'registration_number' => 'TEST-1032',
            'work_schedule_id' => WorkSchedule::createDefault40h()->id, 'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $this->link = $this->employee->id;
        $profile = LaborRuleProfile::createMunicipalStatutoryProfile('Perfil', 'test-1032', 'Norma de teste', [
            'occurrence_rules' => [
                'vacation' => 'suspend', 'certificate' => 'justify', 'partial_certificate' => 'justify',
                'certificate_period' => 'justify', 'health_leave' => 'justify', 'legal_leave' => 'suspend',
            ],
        ]);
        $this->employee->assignLaborRuleProfile($profile, '2026-01-01', '2035-12-31');
        $this->service = app(EmployeeOccurrenceService::class);
        $this->privacy = app(OccurrencePrivacyService::class);
    }

    protected function tearDown(): void
    {
        CurrentCompany::clear();
        parent::tearDown();
    }

    /** @return array<string,string> */
    private function input(string $type = 'certificate', string $from = '2026-10-05', ?string $until = null): array
    {
        return ['type' => $type, 'from' => $from, 'until' => $until ?? $from, 'reason' => 'SENTINELA-SIGILOSA', 'act' => 'Processo de teste'];
    }

    public function test_replays_return_one_protocol_and_pending_edits_require_the_current_version(): void
    {
        $data = $this->input();
        $first = $this->service->request($this->owner, $this->link, 'pedido', $data);
        $id = $first['id'];
        $this->assertTrue(Str::isUlid($id));
        $this->assertSame('pending', $first['status']);
        $this->assertSame([], $first['warnings']);
        $this->assertSame($first, $this->service->request($this->owner, $this->link, 'pedido', array_reverse($data, true)));
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'pedido', $this->input('vacation')), DomainException::class, 'Chave já utilizada');
        $data['reason'] = 'Retificação privada';
        $args = [$this->owner, $this->link, $id, 1, 'edicao', 'Motivo protegido', $data];
        $updated = $this->service->updatePending(...$args);
        $this->assertSame(2, $updated['version']);
        $this->assertSame($updated, $this->service->updatePending(...$args));
        $this->assertThrows(fn () => $this->service->cancel($this->owner, $this->link, $id, 1, 'velha', 'Desistência'), DomainException::class);
        $this->assertSame('SENTINELA-SIGILOSA', $this->privacy->protectedDetails($this->owner, $id, 1)['reason']);
        $this->assertSame('Retificação privada', $this->privacy->protectedDetails($this->owner, $id)['reason']);
        $this->assertSame('cancelled', $this->service->cancel($this->owner, $this->link, $id, 2, 'cancelar', 'Desistência')['status']);
        $this->assertThrows(fn () => $this->service->reject($this->admin, $this->link, $id, 3, 'recusa', 'Motivo'), DomainException::class);
        $this->assertSame(['request', 'edit', 'cancel'], array_column($this->privacy->history($this->owner, $id), 'action'));
        $this->assertDatabaseCount('employee_occurrences', 1);
        $this->assertDatabaseCount('employee_occurrence_revisions', 3);
        $this->assertThrows(fn () => EmployeeOccurrenceRevision::first()->delete(), DomainException::class);
    }

    public function test_rechecks_role_sector_author_and_employee_on_every_action(): void
    {
        $outsider = User::factory()->create(['role' => UserRole::Employee]);
        $auditor = User::factory()->create(['role' => UserRole::Auditor]);
        $record = $this->service->request($this->manager, $this->link, 'pedido', $this->input());
        $id = $record['id'];
        foreach ([$this->owner, $this->manager, $outsider, $auditor] as $actor) {
            $this->assertThrows(fn () => $this->service->approve($actor, $this->link, $id, 1, 'aprovar', 'Teste'), AuthorizationException::class);
        }
        foreach ([$outsider, $auditor] as $actor) {
            $this->assertThrows(fn () => $this->service->request($actor, $this->link, 'pedido2', $this->input()), AuthorizationException::class);
            $this->assertThrows(fn () => $this->privacy->summary($actor, $id), AuthorizationException::class);
            $this->assertThrows(fn () => $this->privacy->history($actor, $id), AuthorizationException::class);
        }
        $this->assertThrows(fn () => $this->service->cancel($this->owner, $this->link, $id, 1, 'cancelar', 'Teste'), AuthorizationException::class);
        $this->sector->syncManagers([]);
        $this->assertThrows(fn () => $this->privacy->summary($this->manager, $id), AuthorizationException::class);
        $this->assertThrows(fn () => $this->service->cancel($this->manager, $this->link, $id, 1, 'cancelar', 'Teste'), AuthorizationException::class);
        $other = Employee::create(['user_id' => $outsider->id, 'sector_id' => $this->sector->id, 'registration_number' => 'TEST-1032-B']);
        $this->assertThrows(fn () => $this->service->reject($this->admin, $other->id, $id, 1, 'recusar', 'Teste'), ModelNotFoundException::class);
        $this->assertSame('rejected', $this->service->reject($this->admin, $this->link, $id, 1, 'recusar', 'Teste')['status']);
        $this->assertThrows(fn () => $this->service->updatePending($this->manager, $this->link, $id, 2, 'editar', 'Teste', $this->input()), AuthorizationException::class);
    }

    public function test_approval_is_unavailable_for_incomplete_modalities_even_with_valid_rules_and_no_conflicts(): void
    {
        $this->assertTrue(OccurrenceCoverageService::supports('compensatory_rest', '2026-10-05', '2026-10-05'));
        $this->assertFalse(OccurrenceCoverageService::supports('schedule_rest', '2026-10-05', '2026-10-05'));
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'sr1', $this->input('schedule_rest')), ValidationException::class);
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'cr-no-src', $this->input('compensatory_rest')), ValidationException::class);

        $multiLeave = $this->service->request($this->owner, $this->link, 'p3', $this->input('health_leave', '2026-10-05', '2026-10-07'));
        $this->employee->laborRuleProfileAssignments()->delete();
        $this->assertThrows(fn () => $this->service->approve($this->admin, $this->link, $multiLeave['id'], 1, 'ap4', 'Teste'), DomainException::class, 'Pendência normativa');
        $this->assertDatabaseHas('employee_occurrences', ['id' => $multiLeave['id'], 'status' => 'pending', 'version' => 1, 'approved_by' => null]);
        $this->assertDatabaseCount('treatment_events', 0);
    }

    public function test_revoke_and_replace_preserve_the_original_decision(): void
    {
        $id = $this->service->request($this->owner, $this->link, 'a', $this->input())['id'];
        $approved = $this->service->approve($this->manager, $this->link, $id, 1, 'b', 'Ato de teste');
        $this->assertSame('approved', $approved['status']);
        $this->assertThrows(fn () => $this->service->updatePending($this->owner, $this->link, $id, 2, 'c', 'Teste', $this->input()), DomainException::class);
        $this->assertThrows(fn () => $this->service->revoke($this->owner, $this->link, $id, 2, 'd', 'Teste'), AuthorizationException::class);
        $args = [$this->admin, $this->link, $id, 2, 'd', 'Correção do ato'];
        $this->assertSame('revoked', $this->service->revoke(...$args)['status']);
        $this->assertSame(3, $this->service->revoke(...$args)['version']);
        $this->assertDatabaseHas('employee_occurrences', ['id' => $id, 'approved_by' => $this->manager->id, 'revoked_by' => $this->admin->id]);
        $replacement = $this->input() + ['replaces' => $id];
        $new = $this->service->request($this->owner, $this->link, 'e', $replacement);
        $this->assertSame([], $new['warnings']);
        $this->assertDatabaseHas('employee_occurrences', ['id' => $new['id'], 'replaces_occurrence_id' => $id]);
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'f', $replacement), DomainException::class);
    }

    public function test_partial_windows_are_half_open_and_pending_coverage_never_enters_attendance(): void
    {
        $data = $this->input('partial_certificate');
        $first = $this->service->request($this->owner, $this->link, 'a', $data + ['start' => '08:00', 'end' => '10:00']);
        $second = $this->service->request($this->owner, $this->link, 'b', $data + ['start' => '10:00', 'end' => '11:00']);
        $this->assertSame([], $second['warnings']);
        $third = $this->service->request($this->owner, $this->link, 'c', $data + ['start' => '09:30', 'end' => '10:30']);
        $this->assertContains('overlap', $third['warnings']);
        $this->assertThrows(fn () => $this->service->approve($this->manager, $this->link, $first['id'], 1, 'decidir', 'Teste'), DomainException::class, 'Regularize');
        $preview = app(OccurrencePreviewService::class)->preview($this->admin, $this->link, 'certificate', '2026-10-05', '2026-10-05');
        $this->assertArrayNotHasKey('justified', $preview['days'][0]);
        $this->assertDatabaseCount('treatment_events', 0);
        $this->assertDatabaseCount('time_entries', 0);
    }

    public function test_conflicting_shift_punch_and_treatment_are_preserved_for_urgent_leave_and_block_vacation(): void
    {
        $this->nightShift();
        $vacation = $this->service->request($this->owner, $this->link, 'a', $this->input('vacation', '2026-11-01'));
        $this->assertSame(['active_shift'], $vacation['warnings']);
        $this->assertThrows(fn () => $this->service->approve($this->admin, $this->link, $vacation['id'], 1, 'b', 'Ato'), DomainException::class, 'Regularize');
        $this->service->cancel($this->owner, $this->link, $vacation['id'], 1, 'cancelar', 'Revisão');
        PunchEvent::create(['id' => (string) Str::ulid(), 'establishment_id' => $this->sector->establishment_id,
            'employee_id' => $this->link, 'user_id' => $this->owner->id, 'nsr' => 1, 'occurred_at_utc' => '2026-11-01 10:00:00',
            'occurred_at_local' => '2026-11-01 07:00:00', 'direction' => 'out', 'payload_hash' => str_repeat('1', 64)]);
        TreatmentEvent::create(['employee_id' => $this->link, 'requested_by' => $this->owner->id, 'type' => 'absence_justified',
            'status' => 'approved', 'effective_at' => '2026-11-01 00:00:00', 'reason_text' => 'SENTINELA-SIGILOSA']);
        $leave = $this->service->request($this->owner, $this->link, 'c', $this->input('health_leave', '2026-11-01'));
        $this->assertSame(['active_shift', 'punch', 'treatment'], $leave['warnings']);
        $this->assertDatabaseHas('shift_assignments', ['status' => 'scheduled']);
        $this->assertDatabaseCount('punch_events', 1);
        $this->assertDatabaseCount('treatment_events', 1);
    }

    public function test_legacy_pair_enclosing_the_partial_interval_is_a_conflict(): void
    {
        foreach (['in' => '08:00', 'out' => '12:00'] as $type => $time) {
            TimeEntry::create(['user_id' => $this->owner->id, 'timestamp' => '2026-10-05 '.$time, 'type' => $type]);
        }
        $result = $this->service->request($this->owner, $this->link, 'entrada', $this->input('partial_certificate') + ['start' => '09:00', 'end' => '10:00']);
        $this->assertContains('punch', $result['warnings']);
        $after = $this->service->request($this->owner, $this->link, 'saida', $this->input('partial_certificate') + ['start' => '12:00', 'end' => '13:00']);
        $this->assertSame([], $after['warnings']);
    }

    public function test_closed_month_blocks_old_and_new_dates_and_the_previous_overnight_shift(): void
    {
        $this->nightShift();
        $id = $this->service->request($this->owner, $this->link, 'pedido', $this->input('vacation'))['id'];
        $closed = ClosedPeriod::create(['year' => 2026, 'month' => 10, 'closed_at' => now(), 'closed_by' => $this->admin->id,
            'status' => 'closed', 'snapshot_hash' => str_repeat('a', 64)]);
        $this->assertThrows(fn () => $this->service->updatePending($this->owner, $this->link, $id, 1, 'mudar', 'Teste', $this->input('vacation', '2026-12-01')), DomainException::class);
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'virada', $this->input('health_leave', '2026-11-01')), DomainException::class);
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'meio', $this->input('certificate_period', '2026-09-30', '2026-12-01')), DomainException::class);
        $this->assertSame(str_repeat('a', 64), $closed->fresh()->snapshot_hash);
        $this->assertDatabaseCount('employee_occurrence_revisions', 1);
    }

    public function test_long_leave_does_not_expand_into_days_or_remove_the_preview_limit(): void
    {
        DB::enableQueryLog();
        $long = $this->service->request($this->owner, $this->link, 'longo', $this->input('health_leave', '2026-10-01', '2034-12-31'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThan(40, count($queries));
        $this->assertSame([], $long['warnings']);
        $this->assertGreaterThan(3000, EmployeeOccurrence::sole()->days_count);
        $this->assertThrows(fn () => app(OccurrencePreviewService::class)->preview($this->admin, $this->link, 'health_leave', '2026-10-01', '2027-10-02'), ValidationException::class);
        $outside = $this->service->request($this->owner, $this->link, 'vigencia', $this->input('certificate_period', '2035-12-30', '2036-01-02'));
        $this->assertContains('normative_pending', $outside['warnings']);
    }

    public function test_private_history_document_and_grants_are_rechecked_without_exposing_medical_content(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Log::spy();
        $file = UploadedFile::fake()->createWithContent('SENTINELA-SIGILOSA.pdf', '%PDF-1.4 teste');
        $result = $this->service->request($this->owner, $this->link, 'saude', $this->input(), $file);
        $id = $result['id'];
        $record = EmployeeOccurrence::findOrFail($id);
        Storage::disk('local')->assertExists($record->attachment_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('%PDF-1.4 teste', $this->privacy->download($this->owner, $id)->getContent());
        $this->assertSame('SENTINELA-SIGILOSA', $this->privacy->protectedDetails($this->owner, $id)['reason']);
        foreach ([$this->manager, $this->admin] as $actor) {
            $this->assertThrows(fn () => $this->privacy->download($actor, $id), AuthorizationException::class);
            $this->assertThrows(fn () => $this->privacy->protectedDetails($actor, $id, 1), AuthorizationException::class);
            $safe = json_encode([$result, $record, $record->revisions, $this->privacy->summary($actor, $id), $this->privacy->history($actor, $id)]);
            foreach (['SENTINELA', 'attachment', 'sha256', 'reason', 'certificate', 'occurrences/'] as $text) {
                $this->assertStringNotContainsString($text, $safe);
            }
        }
        $this->assertStringNotContainsString('SENTINELA', $record->getRawOriginal('reason_text'));
        $this->assertStringNotContainsString('SENTINELA', EmployeeOccurrenceRevision::sole()->getRawOriginal('snapshot'));
        $grant = ClinicalAccessGrant::factory()->forSector($this->sector)->create(['user_id' => $this->admin->id]);
        $response = $this->privacy->download($this->admin, $id);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $grant->update(['revoked_at' => now(), 'revoked_by' => $this->manager->id]);
        $this->assertThrows(fn () => $this->privacy->download($this->admin, $id, 1), AuthorizationException::class);
        Storage::disk('local')->put($record->attachment_path, 'alterado');
        $this->assertThrows(fn () => $this->privacy->download($this->owner, $id), HttpException::class);
        Log::shouldNotHaveReceived('info', fn (...$args) => str_contains(json_encode($args), 'SENTINELA'));
    }

    public function test_rollback_removes_the_new_file_and_keeps_the_previous_version(): void
    {
        Storage::fake('local');
        $id = $this->service->request($this->owner, $this->link, 'a', $this->input())['id'];
        DB::beginTransaction();
        $this->service->updatePending($this->owner, $this->link, $id, 1, 'b', 'Teste', $this->input(), UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'));
        $this->assertCount(1, Storage::disk('local')->allFiles('occurrences'));
        DB::rollBack();
        $this->assertSame([], Storage::disk('local')->allFiles('occurrences'));
        $this->assertSame(1, EmployeeOccurrence::sole()->version);
        $this->assertDatabaseCount('employee_occurrence_revisions', 1);
    }

    public function test_editor_cannot_decide_after_another_edit_and_retroactive_leave_requires_an_act(): void
    {
        $data = $this->input('legal_leave');
        unset($data['act']);
        $pending = $this->service->request($this->owner, $this->link, 'pedido', $data);
        $this->assertContains('act_required', $pending['warnings']);
        $id = $pending['id'];
        $this->assertThrows(fn () => $this->service->approve($this->admin, $this->link, $id, 1, 'ato', 'Teste'), DomainException::class, 'Regularize');
        unset($data['reason']);
        $edited = $this->service->updatePending($this->manager, $this->link, $id, 1, 'ed1', 'Conferência', $data + ['act' => 'Teste']);
        $this->assertSame([], $edited['warnings']);
        $this->service->updatePending($this->owner, $this->link, $id, 2, 'ed2', 'Conferência', $data);
        $this->assertThrows(fn () => $this->service->reject($this->manager, $this->link, $id, 3, 'recusa', 'Teste'), AuthorizationException::class);
        $this->assertSame('rejected', $this->service->reject($this->admin, $this->link, $id, 3, 'recusa', 'Teste')['status']);
    }

    public function test_scoped_grant_does_not_follow_another_sector_and_owner_retains_historical_document(): void
    {
        Storage::fake('local');
        $other = Sector::create(['name' => 'Outro setor', 'establishment_id' => $this->sector->establishment_id]);
        $auditor = User::factory()->create(['role' => UserRole::Auditor]);
        $file = UploadedFile::fake()->createWithContent('teste.pdf', '%PDF-1.4 original');
        $id = $this->service->request($this->owner, $this->link, 'a', $this->input(), $file)['id'];
        $this->service->updatePending($this->owner, $this->link, $id, 1, 'b', 'Retificação', $this->input(),
            UploadedFile::fake()->createWithContent('novo.pdf', '%PDF-1.4 novo'));
        ClinicalAccessGrant::factory()->forSector($this->sector)->create(['user_id' => $auditor->id]);
        $this->assertSame('%PDF-1.4 novo', $this->privacy->download($auditor, $id)->getContent());
        $this->employee->update(['sector_id' => $other->id]);
        $this->assertThrows(fn () => $this->privacy->download($auditor, $id, 1), AuthorizationException::class);
        $this->assertSame('%PDF-1.4 original', $this->privacy->download($this->owner, $id, 1)->getContent());
        $this->assertThrows(fn () => $this->privacy->download($this->manager, $id, 1), AuthorizationException::class);
        $this->assertThrows(fn () => $this->privacy->protectedDetails($this->owner, $id, 3), ModelNotFoundException::class);
    }

    public function test_preexisting_approved_interval_blocks_a_new_request_from_becoming_coverage(): void
    {
        EmployeeOccurrence::factory()->for($this->employee)->create(['status' => Status::Approved]);
        $pending = $this->service->request($this->owner, $this->link, 'novo', $this->input('certificate_period', '2026-10-04', '2026-10-07'));
        $this->assertContains('overlap', $pending['warnings']);
        $this->assertThrows(fn () => $this->service->approve($this->admin, $this->link, $pending['id'], 1, 'ato', 'Teste'), DomainException::class, 'Regularize');
    }

    public function test_reserved_types_injected_attributes_and_invalid_files_are_rejected(): void
    {
        foreach (['schedule_rest', 'compensatory_rest', 'unknown', 'partial_certificate', 'certificate_period'] as $type) {
            $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'a', $this->input($type)), ValidationException::class);
        }
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'b', $this->input() + ['status' => 'approved', 'attachment_path' => 'forjado']), ValidationException::class);
        $this->assertThrows(fn () => $this->service->request($this->owner, $this->link, 'c', $this->input(), UploadedFile::fake()->create('bad.exe', 10, 'application/octet-stream')), ValidationException::class);
        $this->assertDatabaseCount('employee_occurrences', 0);
    }

    private function nightShift(): void
    {
        ShiftAssignment::create(['employee_id' => $this->link, 'start_at_local' => '2026-10-31 19:00', 'end_at_local' => '2026-11-01 07:00',
            'start_at_utc' => '2026-10-31 22:00', 'end_at_utc' => '2026-11-01 10:00', 'shift_type' => 'shift_12x36',
            'status' => 'scheduled', 'expected_work_minutes' => 720]);
    }
}
