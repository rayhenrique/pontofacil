<?php

namespace Tests\Feature;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Services\OccurrencePreviewService;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TimeEntry;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkTimeSettlement;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OccurrencePreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $employee;

    private LaborRuleProfile $profile;

    private OccurrencePreviewService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));
        CurrentCompany::clear();
        CurrentCompany::get();
        $sector = Sector::create(['name' => 'Setor de teste', 'establishment_id' => CurrentCompany::defaultEstablishment()->id]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->employee = Employee::create([
            'user_id' => User::factory()->create()->id, 'sector_id' => $sector->id,
            'registration_number' => 'SIM-1031', 'cpf' => '00000000000',
            'work_schedule_id' => WorkSchedule::createDefault40h()->id,
            'legal_regime' => LegalRegime::MunicipalStatutory,
        ]);
        $this->profile = LaborRuleProfile::createMunicipalStatutoryProfile('Teste', 'sim-1', 'Ato de teste', [
            'allowed_modalities' => ['standard', '12x36'],
            'occurrence_rules' => [
                'vacation' => 'suspend', 'certificate' => 'justify', 'partial_certificate' => 'justify',
                'certificate_period' => 'justify', 'schedule_rest' => 'cycle', 'compensatory_rest' => 'offset',
                'health_leave' => 'justify', 'legal_leave' => 'suspend', 'unpaid_leave' => 'preserve',
            ],
        ]);
        $this->employee->assignLaborRuleProfile($this->profile, '2026-10-01', '2026-12-31');
        $this->service = app(OccurrencePreviewService::class);
    }

    protected function tearDown(): void
    {
        CurrentCompany::clear();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function day(string $type, string $date = '2026-10-30', ?string $start = null, ?string $end = null, ?string $source = null): array
    {
        return $this->service->preview($this->admin, $this->employee->id, $type, $date, $date, $start, $end, $source)['days'][0];
    }

    private function work(string $start, string $end): void
    {
        foreach (['in' => $start, 'out' => $end] as $type => $time) {
            TimeEntry::create(['user_id' => $this->employee->user_id, 'timestamp' => '2026-10-30 '.$time, 'type' => $type]);
        }
    }

    private function shift(string $from, string $until, bool $off = false, ?WorkSchedule $schedule = null): ShiftAssignment
    {
        return ShiftAssignment::create([
            'employee_id' => $this->employee->id, 'work_schedule_id' => $schedule?->id,
            'start_at_local' => $from, 'end_at_local' => $until,
            'start_at_utc' => Carbon::parse($from, 'America/Fortaleza')->utc(), 'end_at_utc' => Carbon::parse($until, 'America/Fortaleza')->utc(),
            'shift_type' => $off ? 'off_day' : 'shift_12x36', 'is_day_off' => $off,
            'status' => 'scheduled', 'expected_work_minutes' => $off ? 0 : 720,
        ]);
    }

    public function test_effects_are_explicit_and_gross_remains_separate_from_coverage(): void
    {
        foreach (['vacation' => [0, 0, 0, 0, 0], 'certificate' => [480, 480, 0, -480, 0],
            'legal_leave' => [0, 0, 0, 0, 0], 'health_leave' => [480, 480, 0, -480, 0],
            'unpaid_leave' => [480, 0, 480, -480, -480]] as $type => $expected) {
            $row = $this->day($type);
            $this->assertSame([], $row['warnings']);
            $this->assertSame(480, $row['before']);
            $this->assertSame($expected, [$row['scheduled'], $row['justified'], $row['absence'], $row['gross'], $row['balance']]);
        }
        $this->assertNull($this->day('certificate', '2026-12-11')['balance']);
        $this->assertSame(480, app(CalculateDailyJourneyAction::class)->execute($this->employee, Carbon::parse('2026-10-30'))->absenceMinutes);
    }

    public function test_partial_excludes_break_and_leaves_only_residual_with_no_duplicate_absence(): void
    {
        $this->work('08:00', '11:00');
        $this->work('15:00', '17:00');
        $row = $this->day('partial_certificate', start: '11:00', end: '15:00');
        $this->assertSame([], $row['warnings']);
        $this->assertSame([300, 120, 0, -60], [$row['worked'], $row['justified'], $row['absence'], $row['balance']]);
        $this->assertSame(0, $this->day('partial_certificate', start: '12:00', end: '14:00')['justified']);
        $this->assertArrayNotHasKey('balance', $this->day('partial_certificate', start: '10:00', end: '12:00'));
        $this->assertArrayNotHasKey('justified', $this->day('certificate'));
        $this->assertArrayNotHasKey('scheduled', $this->day('vacation'));
    }

    public function test_multiday_resolves_each_day_and_rejects_entire_closed_range(): void
    {
        CalendarEvent::create(['name' => 'Teste', 'event_date' => '2026-11-02', 'type' => 'holiday', 'scope' => 'national',
            'work_behavior' => 'no_work_expected', 'all_day' => true, 'active' => true]);
        $args = [$this->admin, $this->employee->id, 'certificate_period', '2026-10-30', '2026-11-02'];
        $result = $this->service->preview(...$args);
        $this->assertSame(['2026-10', '2026-11'], $result['competences']);
        $this->assertSame([480, 0, 0, 0], array_column($result['days'], 'justified'));
        $closed = ClosedPeriod::create(['year' => 2026, 'month' => 11, 'closed_at' => now(), 'closed_by' => $this->admin->id,
            'status' => 'closed', 'snapshot_hash' => str_repeat('a', 64)]);
        $result = $this->service->preview(...$args);
        $this->assertSame(['2026-11'], $result['closed']);
        $this->assertSame([], $result['days']);
        $this->assertSame(str_repeat('a', 64), $closed->fresh()->snapshot_hash);
    }

    public function test_no_fallback_on_legacy_missing_rule_expiry_or_entity_mismatch(): void
    {
        $this->assertArrayNotHasKey('balance', $this->day('assignment'));
        $result = $this->service->preview($this->admin, $this->employee->id, 'certificate_period', '2026-09-30', '2026-10-01');
        $this->assertNull($result['days'][0]['profile']);
        $this->assertSame(480, $result['days'][1]['justified']);
        $this->assertNull($this->day('certificate', '2027-01-01')['profile']);
        $this->employee->update(['normative_entity' => 'Ente A']);
        $this->profile->update(['entity_name' => 'Ente B']);
        $this->assertNull($this->day('certificate')['profile']);
        $this->employee->update(['normative_entity' => 'Ente B']);
        $this->employee->laborRuleProfileAssignments()->delete();
        $this->employee->update(['labor_rule_profile_id' => $this->profile->id]);
        $this->assertNull($this->day('certificate')['profile']);
        $this->employee->update(['labor_rule_profile_id' => $this->profile->id, 'legal_regime' => LegalRegime::CLT]);
        $this->assertNull($this->day('certificate')['profile']);
        $this->assertDatabaseCount('labor_rule_profiles', 1);
    }

    public function test_existing_treatments_are_not_exposed_or_applied_twice(): void
    {
        $event = TreatmentEvent::create(['employee_id' => $this->employee->id, 'requested_by' => $this->admin->id,
            'type' => 'absence_justified', 'status' => 'pending', 'effective_at' => '2026-10-30 08:00:00', 'reason_text' => 'SENTINELA-PRIVADA']);
        $this->assertArrayNotHasKey('balance', $this->day('certificate'));
        $event->update(['status' => 'approved']);
        $row = $this->day('certificate');
        $this->assertArrayNotHasKey('justified', $row);
        $this->assertStringNotContainsString('SENTINELA-PRIVADA', json_encode($row));
        $actual = app(CalculateDailyJourneyAction::class)->execute($this->employee, Carbon::parse('2026-10-30'));
        $this->assertSame(0, $actual->absenceMinutes);
        $this->assertSame(0, $actual->dailyDifferenceMinutes());
        $this->assertSame(-480, $actual->workedMinutes - $actual->scheduledMinutes);
    }

    public function test_active_shift_blocks_vacation_and_allows_unexpected_leave_with_warning(): void
    {
        $shift = $this->shift('2026-10-30 07:00', '2026-10-30 19:00');
        $this->assertArrayNotHasKey('scheduled', $this->day('vacation'));
        $row = $this->day('health_leave');
        $this->assertContains('Plantão ativo mantido.', $row['warnings']);
        $this->assertSame(720, $row['justified']);
        $this->assertSame('scheduled', $shift->fresh()->status->value);
        $this->assertArrayNotHasKey('scheduled', $this->day('schedule_rest'));
        $this->shift('2026-10-31 00:00', '2026-10-31 23:59', true);
        $this->assertSame(0, $this->day('schedule_rest', '2026-10-31')['scheduled']);
    }

    public function test_overnight_includes_the_next_competence_even_for_one_day(): void
    {
        $this->shift('2026-10-31 19:00', '2026-11-01 07:00');
        $result = $this->service->preview($this->admin, $this->employee->id, 'certificate', '2026-10-31', '2026-10-31');
        $this->assertSame(['2026-10', '2026-11'], $result['competences']);
        $this->assertArrayNotHasKey('balance', $result['days'][0]);
        $result = $this->service->preview($this->admin, $this->employee->id, 'certificate_period', '2026-10-31', '2026-11-01');
        $this->assertSame([720, 0], array_column($result['days'], 'justified'));
    }

    public function test_compensation_is_scoped_and_never_consumed_by_preview(): void
    {
        $this->work('08:00', '12:00');
        $this->work('14:00', '16:00');
        $settlement = WorkTimeSettlement::create(['employee_id' => $this->employee->id, 'settlement_type' => 'time_off_compensation',
            'status' => 'approved', 'minutes' => 120, 'origin_type' => 'daily_journey', 'origin_identifier' => '2026-10-01',
            'operation_date' => '2026-10-02', 'reference_period' => '2026-10', 'justification' => 'Teste']);
        $this->assertArrayNotHasKey('balance', $this->day('compensatory_rest'));
        $row = $this->day('compensatory_rest', source: $settlement->id);
        $this->assertSame([360, 0, 0, $settlement->id], [$row['scheduled'], $row['justified'], $row['balance'], $row['source']]);
        $this->assertSame($row, $this->day('compensatory_rest', source: $settlement->id));
        $this->assertNull($settlement->fresh()->discharge);
        $other = Employee::create(['user_id' => User::factory()->create()->id, 'sector_id' => $this->employee->sector_id,
            'registration_number' => 'SIM-1031-B', 'cpf' => '11111111111', 'legal_regime' => LegalRegime::MunicipalStatutory]);
        $settlement->update(['employee_id' => $other->id]);
        $this->assertArrayNotHasKey('balance', $this->day('compensatory_rest', source: $settlement->id));
        $settlement->update(['employee_id' => $this->employee->id]);
        $settlement->update(['status' => 'executed']);
        $this->assertArrayNotHasKey('balance', $this->day('compensatory_rest', source: $settlement->id));
    }

    public function test_flexible_shift_classification_and_preview_do_not_write(): void
    {
        $flex = app(ConfigureWorkScheduleAction::class)->createFlexible12h([
            'name' => 'Teste flexível', 'day_start_time' => '07:00', 'day_end_time' => '19:00',
            'night_start_time' => '19:00', 'night_end_time' => '07:00', 'break_minutes' => 0,
            'anchor_date' => '2026-10-30', 'auto_detect_turn' => true,
        ], $this->admin);
        $shift = $this->shift('2026-10-30 07:00', '2026-10-30 19:00', schedule: $flex);
        $this->work('07:00', '19:00');
        DB::enableQueryLog();
        $row = $this->day('vacation');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(720, $row['worked']);
        $this->assertNull($shift->fresh()->recognized_turn);
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query['query']);
        }
    }

    public function test_admin_can_configure_draft_and_preview_but_cannot_invent_effects(): void
    {
        config(['occurrences.ui_enabled' => true]);
        Log::spy();
        $page = Livewire::actingAs($this->admin)->test('admin.labor-rule-profiles')
            ->set('simulation.registration', 'SIM-1031')->set('simulation.from', '2026-10-30')->set('simulation.until', '2026-10-30')
            ->call('simulate')->assertHasNoErrors()->assertSet('preview.days.0.scheduled', 0)
            ->call('openCreateNextVersionModal', $this->profile->id)->assertSet('occurrenceRules', [])
            ->set('occurrenceRules.vacation', 'justify')->call('save')->assertHasErrors('occurrenceRules');
        $page->set('occurrenceRules.vacation', 'suspend')->set('occurrenceRules.health_leave', 'preserve')
            ->call('save')->assertHasNoErrors();
        $version = $this->profile->childVersions()->sole();
        $this->assertTrue($version->isDraft());
        $this->assertEquals(['vacation' => 'suspend', 'health_leave' => 'preserve'], $version->configuration['occurrence_rules']);
        $this->assertSame('justify', $this->profile->fresh()->configuration['occurrence_rules']['health_leave']);
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'labor_profile.occurrence_rules_changed'
            && $context['profile_id'] === $version->id && $context['actor_id'] === $this->admin->id
            && $context['after']['health_leave'] === 'preserve' && ! isset($context['legal_reference']))->once();
    }

    public function test_disabled_gate_blocks_profile_preview_and_preserves_rules_during_legacy_edit(): void
    {
        $draft = $this->profile->createNextVersion([
            'effective_from' => '2027-01-01',
            'configuration' => ['occurrence_rules' => ['vacation' => 'suspend']],
        ], $this->admin);

        Livewire::actingAs($this->admin)->test('admin.labor-rule-profiles')
            ->assertDontSee('Prévia de ocorrência')
            ->call('simulate')
            ->assertStatus(404);

        Livewire::actingAs($this->admin)->test('admin.labor-rule-profiles')
            ->call('openEditDraftModal', $draft->id)
            ->assertDontSee('Ocorrências para simulação')
            ->set('name', 'Perfil normativo atualizado')
            ->set('occurrenceRules.health_leave', 'justify')
            ->call('save')
            ->assertHasNoErrors();

        $draft->refresh();
        $this->assertSame('Perfil normativo atualizado', $draft->name);
        $this->assertSame(['vacation' => 'suspend'], $draft->configuration['occurrence_rules']);
    }

    public function test_partial_calendar_suspension_is_excluded_from_coverage(): void
    {
        CalendarEvent::create(['name' => 'Suspensão parcial', 'event_date' => '2026-10-30', 'type' => 'optional_day',
            'scope' => 'national', 'work_behavior' => 'optional_no_work', 'all_day' => false,
            'starts_at' => '10:00', 'ends_at' => '12:00', 'active' => true]);
        $row = $this->day('partial_certificate', start: '09:00', end: '15:00');
        $this->assertSame([360, 120, 240, -240], [$row['scheduled'], $row['justified'], $row['absence'], $row['balance']]);
    }

    public function test_unconfigured_versions_and_revoked_rules_do_not_enable_effects(): void
    {
        $version = $this->profile->createNextVersion([], $this->admin);
        $this->assertArrayNotHasKey('occurrence_rules', $version->configuration);
        $this->profile->revoke($this->admin, 'Teste de revogação');
        $this->assertNull($this->day('certificate')['profile']);
    }

    public function test_manager_cannot_preview_even_when_calling_service_directly(): void
    {
        $manager = User::factory()->create(['role' => UserRole::Manager]);
        $this->expectException(HttpException::class);
        $this->service->preview($manager, $this->employee->id, 'certificate', '2026-10-30', '2026-10-30');
    }

    public function test_invalid_interval_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->day('partial_certificate', start: '12:00', end: '10:00');
    }
}
