<?php

namespace Tests\Feature;

use App\Domain\Calendar\Services\BrazilianHolidaysService;
use App\Domain\Calendar\Services\CalendarChangeService;
use App\Domain\Calendar\Services\WorkCalendarService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\Compliance\AEJ\AejGenerator_2026_07_31;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Domain\TimeClock\Actions\RecordPunchEventAction;
use App\Domain\WorkSchedule\Actions\AssignWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\GenerateCyclicShiftsAction;
use App\Enums\CalendarEventScope;
use App\Enums\CalendarEventType;
use App\Enums\UserRole;
use App\Enums\WorkBehavior;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ReviewForClose;
use Tests\TestCase;

class CalendarLaboralTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Establishment $establishment;

    protected User $user;

    protected Employee $employee;

    protected WorkSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::clear();

        $this->company = CurrentCompany::get();
        $this->establishment = CurrentCompany::defaultEstablishment();

        // Garantir que o estabelecimento tem UF e cidade para testes territoriais
        $this->establishment->update([
            'state' => 'AL',
            'city' => 'Maceió',
        ]);

        $this->user = User::create([
            'name' => 'Maria Calendário',
            'email' => 'maria_cal@test.com',
            'password' => 'secret123',
            'role' => UserRole::Employee,
        ]);

        $this->schedule = WorkSchedule::createDefault40h();

        $this->employee = Employee::create([
            'user_id' => $this->user->id,
            'work_schedule_id' => $this->schedule->id,
            'registration_number' => 'MAT-CAL-001',
            'cpf' => '11122233344',
        ]);
    }

    // ─── 20.18.20: Feriado sem batidas → absence = 0 ──────────────

    public function test_holiday_no_work_expected_without_punches_produces_zero_absence(): void
    {
        // Segunda-feira normal = 8h, mas é feriado nacional
        $monday = Carbon::parse('2026-10-05'); // Segunda

        CalendarEvent::create([
            'name' => 'Feriado Teste Nacional',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'legal_reference' => 'Lei Federal nº 000/Teste',
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        $this->assertEquals(0, $calculated->scheduledMinutes, 'Feriado deve zerar scheduled');
        $this->assertEquals(0, $calculated->absenceMinutes, 'Feriado sem batida NÃO deve gerar falta');
        $this->assertEquals(0, $calculated->workedMinutes);
        $this->assertEquals(0, $calculated->holidayMinutes);
        $this->assertNotEmpty($calculated->treatmentNotes, 'Deve anotar o feriado nas notas');
        $this->assertNotEmpty($calculated->calendarSnapshot, 'Deve incluir calendar snapshot');
    }

    // ─── 20.18.20: Trabalho em feriado → holiday_minutes ──────────

    public function test_work_on_holiday_produces_holiday_minutes_not_overtime(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Feriado com Trabalho',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        // Registrar batidas: 08:00-12:00
        Carbon::setTestNow(Carbon::parse('2026-10-05 08:00:00'));
        $punchAction = app(RecordPunchEventAction::class);
        $punchAction->execute(user: $this->user, direction: 'in', establishment: $this->establishment);

        Carbon::setTestNow(Carbon::parse('2026-10-05 12:00:00'));
        $punchAction->execute(user: $this->user, direction: 'out', establishment: $this->establishment);

        Carbon::setTestNow(null);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        $this->assertEquals(0, $calculated->scheduledMinutes);
        $this->assertEquals(240, $calculated->workedMinutes);
        $this->assertEquals(240, $calculated->holidayMinutes, 'Trabalho em feriado deve ser holiday_minutes');
        $this->assertEquals(0, $calculated->overtimeMinutes, 'NÃO deve classificar como hora extra automaticamente');
        $this->assertEquals(0, $calculated->bankCreditMinutes, 'NÃO deve creditar banco automaticamente');
    }

    // ─── 20.18.20: Ponto facultativo com NORMAL_WORKDAY ───────────

    public function test_optional_day_normal_workday_without_punches_generates_absence(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Ponto Facultativo Teste',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        // Ponto facultativo com expediente normal: ausência deve seguir a jornada
        $this->assertEquals(480, $calculated->scheduledMinutes);
        $this->assertEquals(480, $calculated->absenceMinutes, 'Ponto fac. com expediente normal gera falta se não trabalhar');
    }

    // ─── 20.18.20: Ponto facultativo OPTIONAL_NO_WORK ─────────────

    public function test_optional_day_no_work_without_punches_produces_zero_absence(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Carnaval (Admin decidiu sem expediente)',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => true,
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        $this->assertEquals(0, $calculated->scheduledMinutes, 'Ponto fac. sem expediente deve zerar scheduled');
        $this->assertEquals(0, $calculated->absenceMinutes, 'Ponto fac. sem expediente NÃO deve gerar falta');
        $this->assertFalse($calculated->requiresCompensation);
    }

    // ─── 20.18.20: Ponto facultativo com compensação ──────────────

    public function test_optional_day_with_compensation_marks_requires_compensation(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Recesso com compensação',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalWithCompensation,
            'all_day' => true,
            'requires_compensation' => true,
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        $this->assertEquals(0, $calculated->scheduledMinutes);
        $this->assertEquals(0, $calculated->absenceMinutes);
        $this->assertTrue($calculated->requiresCompensation, 'Deve sinalizar obrigação de compensação');
    }

    // ─── 20.18.20: Ponto facultativo parcial (meio período) ───────

    public function test_partial_optional_day_reduces_scheduled_minutes(): void
    {
        $monday = Carbon::parse('2026-10-05');

        // Escala normal 08:00–12:00 e 13:00–17:00 (total 480 minutos)
        $schedule = WorkSchedule::create([
            'name' => 'Escala 08-12 / 13-17',
            'tolerance_minutes' => 5,
            'daily_tolerance_minutes' => 10,
            'schedule_data' => [
                1 => [
                    'day_name' => 'Segunda-feira',
                    'is_work_day' => true,
                    'is_day_off' => false,
                    'periods' => [
                        ['start' => '08:00', 'end' => '12:00'],
                        ['start' => '13:00', 'end' => '17:00'],
                    ],
                    'break_minutes' => 60,
                    'expected_minutes' => 480,
                ],
            ],
            'active' => true,
        ]);

        // 20.18.6: Quarta de Cinzas / Meio Período: facultativo de 00:00 até 14:00
        // Expediente normal restante: 14:00–17:00 -> 180 minutos
        CalendarEvent::create([
            'name' => 'Quarta-feira de Cinzas (até 14h)',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '00:00',
            'ends_at' => '14:00',
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $schedule);

        $this->assertEquals(180, $calculated->scheduledMinutes, 'Ponto facultativo parcial até 14:00 deve deixar expediente normal de 14:00 às 17:00 (180 min)');
    }

    // ─── 20.18.20: Evento municipal afeta apenas o estabelecimento da cidade ────

    public function test_municipal_event_applies_only_to_matching_city_establishment(): void
    {
        $monday = Carbon::parse('2026-10-05');

        // Feriado municipal de Maceió
        CalendarEvent::create([
            'name' => 'Emancipação de Maceió',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::Municipal,
            'state' => 'AL',
            'city' => 'Maceió',
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'legal_reference' => 'Lei Municipal nº ...',
        ]);

        // Estabelecimento de Maceió/AL → deve ser afetado
        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);
        $this->assertEquals(0, $calculated->scheduledMinutes, 'Feriado municipal deve afetar Maceió');
        $this->assertEquals(0, $calculated->absenceMinutes);

        // Criar outro estabelecimento em Recife/PE → NÃO deve ser afetado
        $recife = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Filial Recife',
            'code' => 'REC',
            'state' => 'PE',
            'city' => 'Recife',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '99999999000199',
        ]);

        $calendarService = app(WorkCalendarService::class);
        $resolvedForRecife = $calendarService->resolveDay($monday, $recife, 480);

        $this->assertFalse($resolvedForRecife->isHoliday, 'Feriado de Maceió NÃO deve afetar Recife');
        $this->assertEquals(480, $resolvedForRecife->expectedMinutes);
    }

    // ─── 20.18.20: Evento estadual afeta apenas UF correspondente ─

    public function test_state_event_applies_only_to_matching_state_establishment(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Emancipação Política de Alagoas',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::State,
            'state' => 'AL',
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        // Estabelecimento de AL → deve ser afetado
        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);
        $this->assertEquals(0, $calculated->scheduledMinutes, 'Feriado estadual de AL deve afetar estabelecimento de AL');

        // Estabelecimento de SP → NÃO deve ser afetado
        $sp = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Filial São Paulo',
            'code' => 'SP',
            'state' => 'SP',
            'city' => 'São Paulo',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '88888888000188',
        ]);

        $calendarService = app(WorkCalendarService::class);
        $resolvedForSP = $calendarService->resolveDay($monday, $sp, 480);

        $this->assertFalse($resolvedForSP->isHoliday, 'Feriado de AL NÃO deve afetar SP');
        $this->assertEquals(480, $resolvedForSP->expectedMinutes);
    }

    // ─── 20.18.15: Seed de feriados nacionais brasileiros ─────────

    public function test_brazilian_holidays_service_imports_national_holidays_for_year(): void
    {
        $service = new BrazilianHolidaysService;
        $count = $service->importNationalHolidays(2026);

        // 9 fixos + 1 Sexta-feira Santa = 10 feriados nacionais
        $this->assertEquals(10, $count);
        $this->assertEquals(10, CalendarEvent::where('type', CalendarEventType::Holiday)->count());

        // Verificar Sexta-feira Santa 2026 (Páscoa = 05/04/2026, Sexta = 03/04/2026)
        $goodFriday = CalendarEvent::where('name', 'Sexta-feira Santa (Paixão de Cristo)')->first();
        $this->assertNotNull($goodFriday);
        $this->assertEquals('2026-04-03', $goodFriday->event_date->format('Y-m-d'));
        $this->assertEquals(CalendarEventScope::National, $goodFriday->scope);
        $this->assertEquals(WorkBehavior::NoWorkExpected, $goodFriday->work_behavior);

        // Verificar que tem referência legal
        $this->assertNotEmpty($goodFriday->legal_reference);
    }

    public function test_brazilian_holidays_service_does_not_import_optional_days(): void
    {
        $service = new BrazilianHolidaysService;
        $service->importNationalHolidays(2026);

        // Nenhum ponto facultativo deve ser importado automaticamente
        $optionalCount = CalendarEvent::where('type', CalendarEventType::OptionalDay)->count();
        $this->assertEquals(0, $optionalCount, 'Pontos facultativos NÃO devem ser importados automaticamente');
    }

    public function test_brazilian_holidays_service_provides_suggested_optional_days(): void
    {
        $service = new BrazilianHolidaysService;
        $suggestions = $service->getSuggestedOptionalDaysForYear(2026);

        $this->assertNotEmpty($suggestions, 'Deve fornecer sugestões de pontos facultativos');
        $this->assertGreaterThanOrEqual(5, count($suggestions));

        // Verificar que Carnaval está nas sugestões
        $carnaval = collect($suggestions)->firstWhere('name', 'Carnaval (Terça-feira)');
        $this->assertNotNull($carnaval);
        $this->assertArrayHasKey('note', $carnaval);
    }

    // ─── 20.18.2: Recesso administrativo ──────────────────────────

    public function test_institutional_closure_suspends_work(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Recesso Administrativo de Fim de Ano',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::InstitutionalClosure,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        $this->assertEquals(0, $calculated->scheduledMinutes);
        $this->assertEquals(0, $calculated->absenceMinutes);
    }

    // ─── calendar_snapshot preservado no CalculatedJourney ────────

    public function test_calculated_journey_includes_calendar_snapshot(): void
    {
        $monday = Carbon::parse('2026-10-05');

        CalendarEvent::create([
            'name' => 'Feriado Snapshot Test',
            'event_date' => $monday->format('Y-m-d'),
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'legal_reference' => 'Lei Teste',
        ]);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);
        $array = $calculated->toArray();

        $this->assertArrayHasKey('calendar_snapshot', $array);
        $this->assertNotEmpty($array['calendar_snapshot']);
        $this->assertEquals('holiday', $array['calendar_snapshot'][0]['type']);
        $this->assertEquals('national', $array['calendar_snapshot'][0]['scope']);
        $this->assertEquals('no_work_expected', $array['calendar_snapshot'][0]['work_behavior']);
    }

    // ─── Dia sem evento de calendário funciona normalmente ────────

    public function test_normal_workday_without_calendar_events_works_as_before(): void
    {
        $monday = Carbon::parse('2026-10-05');

        // Registrar jornada normal sem eventos de calendário
        Carbon::setTestNow(Carbon::parse('2026-10-05 08:00:00'));
        $punchAction = app(RecordPunchEventAction::class);
        $punchAction->execute(user: $this->user, direction: 'in', establishment: $this->establishment);

        Carbon::setTestNow(Carbon::parse('2026-10-05 12:00:00'));
        $punchAction->execute(user: $this->user, direction: 'out', establishment: $this->establishment);

        Carbon::setTestNow(Carbon::parse('2026-10-05 14:00:00'));
        $punchAction->execute(user: $this->user, direction: 'in', establishment: $this->establishment);

        Carbon::setTestNow(Carbon::parse('2026-10-05 18:00:00'));
        $punchAction->execute(user: $this->user, direction: 'out', establishment: $this->establishment);

        Carbon::setTestNow(null);

        $calculated = app(CalculateDailyJourneyAction::class)->execute($this->employee, $monday, $this->schedule);

        $this->assertEquals(480, $calculated->scheduledMinutes);
        $this->assertEquals(480, $calculated->workedMinutes);
        $this->assertEquals(0, $calculated->absenceMinutes);
        $this->assertEquals(0, $calculated->holidayMinutes);
        $this->assertEmpty($calculated->calendarSnapshot);
    }

    // ─── 20.18.20: Snapshot imutabilidade: após fechar competência, alterar CalendarEvent não altera ClosedPeriod nem AEJ ───

    public function test_altering_calendar_event_after_monthly_closing_does_not_affect_closed_period_or_aej(): void
    {
        $admin = User::create([
            'name' => 'Admin RH',
            'email' => 'admin_cal@test.com',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        // 1. Cadastrar feriado em Janeiro de 2026 (01/01 Confraternização Universal)
        $holiday = CalendarEvent::create([
            'name' => 'Confraternização Universal',
            'event_date' => '2026-01-01',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        // Registrar batidas normais em 05/01/2026
        $punchAction = app(RecordPunchEventAction::class);
        Carbon::setTestNow(Carbon::parse('2026-01-05 08:00:00'));
        $punchAction->execute(user: $this->user, direction: 'in', establishment: $this->establishment);
        Carbon::setTestNow(Carbon::parse('2026-01-05 12:00:00'));
        $punchAction->execute(user: $this->user, direction: 'out', establishment: $this->establishment);
        Carbon::setTestNow(Carbon::parse('2026-01-05 13:00:00'));
        $punchAction->execute(user: $this->user, direction: 'in', establishment: $this->establishment);
        Carbon::setTestNow(Carbon::parse('2026-01-05 17:00:00'));
        $punchAction->execute(user: $this->user, direction: 'out', establishment: $this->establishment);
        Carbon::setTestNow(null);

        // 2. Conferência mensal obrigatória antes do fechamento
        ReviewForClose::reviewAll(Employee::all(), 2026, 1, $admin);

        // 3. Fechar a competência 01/2026
        $closedPeriod = app(CloseMonthlyPeriodAction::class)->execute(
            year: 2026,
            month: 1,
            closedBy: $admin
        );

        $initialHash = $closedPeriod->snapshot_hash;
        $this->assertNotNull($initialHash);

        // 3. Gerar AEJ oficial a partir do fechamento
        $generator = app(AejGenerator_2026_07_31::class);
        $genTime = Carbon::parse('2026-02-01 10:00:00');
        $initialAej = $generator->generate(
            establishment: $this->establishment,
            year: 2026,
            month: 1,
            generationTime: $genTime,
            forcePreview: false
        );

        // 4. Alterar o CalendarEvent original e adicionar novo evento retroativo no calendário
        $holiday->update([
            'work_behavior' => WorkBehavior::NormalWorkday,
            'name' => 'Feriado Modificado Retroativamente',
        ]);

        CalendarEvent::create([
            'name' => 'Falso Feriado Criado Após o Fechamento',
            'event_date' => '2026-01-05',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
        ]);

        // 5. Verificar que o ClosedPeriod mantém o snapshot e hash intactos
        $reloadedPeriod = ClosedPeriod::findForPeriod(2026, 1);
        $this->assertEquals($initialHash, $reloadedPeriod->snapshot_hash);

        // Verificar que o snapshot do funcionário gravou o calendário original
        $snapshot = $reloadedPeriod->currentSnapshots()->first();
        $this->assertNotNull($snapshot);
        $this->assertEquals('Confraternização Universal', $snapshot->calendar_snapshot[0]['name']);
        $this->assertEquals('no_work_expected', $snapshot->calendar_snapshot[0]['work_behavior']);

        // 6. Gerar novamente o AEJ: o conteúdo deve ser 100% idêntico e determinístico
        $subsequentAej = $generator->generate(
            establishment: $this->establishment,
            year: 2026,
            month: 1,
            generationTime: $genTime,
            forcePreview: false
        );

        $this->assertEquals($initialAej->content, $subsequentAej->content, 'AEJ pós-fechamento não pode ser alterado por modificações futuras no calendário');
        $this->assertEquals($initialAej->snapshotHash, $subsequentAej->snapshotHash);
    }

    public function test_calendar_component_can_open_suggestions_and_import_selected(): void
    {
        $admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin_sug@test.com',
            'password' => 'secret123',
            'role' => UserRole::Admin,
        ]);

        Livewire::actingAs($admin)
            ->test('admin.calendar')
            ->call('openSuggestionsModal')
            ->assertSet('showSuggestionsModal', true)
            ->assertCount('suggestions', 7)
            ->call('toggleSelectAllSuggestions')
            ->assertCount('selectedSuggestions', 7)
            ->call('toggleSelectAllSuggestions')
            ->assertCount('selectedSuggestions', 0)
            ->set('selectedSuggestions', ['0', '1', '3'])
            ->call('importSelectedSuggestions')
            ->assertSet('impact.changes', 3)
            ->call('confirmChange')
            ->assertSet('showSuggestionsModal', false)
            ->assertSet('selectedSuggestions', [])
            ->assertDispatched('app-modal-alert');

        $this->assertEquals(3, CalendarEvent::where('type', CalendarEventType::OptionalDay)->count());
    }

    public function test_retroactive_optional_day_updates_both_scopes_and_dates_without_overwriting_reviews(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $branch = Establishment::create([
            'company_id' => $this->company->id, 'name' => 'Filial', 'code' => 'FIL',
            'identifier_type' => 'CNPJ', 'identifier_number' => '99999999000199',
            'state' => 'PE', 'city' => 'Recife',
        ]);
        $sector = Sector::create(['name' => 'Saúde', 'establishment_id' => $branch->id]);
        $other = Employee::create([
            'user_id' => User::factory()->create(['role' => UserRole::Employee])->id, 'sector_id' => $sector->id,
            'work_schedule_id' => $this->schedule->id, 'cpf' => '00000000002', 'registration_number' => 'CAL-2',
        ]);
        $review = app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($this->employee, 2026, 10, $admin, 'Ressalva anterior');
        $service = app(MonthlyAttendanceReviewService::class);
        $page = Livewire::actingAs($admin)->test('admin.calendar')
            ->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Ponto facultativo local')->set('eventType', 'optional_day')
            ->set('eventWorkBehavior', 'optional_no_work')->set('eventScope', 'municipal')
            ->set('eventState', 'AL')->set('eventCity', 'Maceió')
            ->call('saveEvent')->assertHasNoErrors()->assertSet('impact.days.0.links', 1);
        $this->assertDatabaseCount('calendar_events', 0);
        $page->call('confirmChange')->assertHasNoErrors();
        $event = CalendarEvent::sole();
        $this->assertSame($admin->id, $event->created_by);
        $this->assertTrue($service->resolveEmployeeReviewData($this->employee, 2026, 10)['stale']);
        $this->assertSame('Ressalva anterior', $review->refresh()->reservation_notes);
        $this->assertDay($this->employee, '2026-10-05', 0);
        $this->assertDay($other, '2026-10-05', 480);

        $page->call('openEditModal', $event->id)->set('eventDate', '2026-11-09')
            ->set('eventScope', 'establishment')->set('eventEstablishmentId', (string) $branch->id)
            ->call('saveEvent')->assertSet('impact.days.0.period', '2026-10')->assertSet('impact.days.1.period', '2026-11')
            ->assertSet('impact.days.0.links', 1)->assertSet('impact.days.1.links', 1)
            ->call('confirmChange')->assertHasNoErrors();
        $this->assertDay($this->employee, '2026-10-05', 480);
        $this->assertDay($this->employee, '2026-11-09', 480);
        $this->assertDay($other, '2026-11-09', 0);

        $page->call('deleteEvent', $event->id)->assertSee('Confirmar exclusão')
            ->call('confirmChange')->assertHasNoErrors();
        $this->assertDatabaseCount('calendar_events', 0);
        $this->assertDay($other, '2026-11-09', 480);
    }

    public function test_partial_local_overlap_is_applied_once_and_can_be_deactivated(): void
    {
        $page = Livewire::actingAs(User::factory()->create(['role' => UserRole::Admin]))->test('admin.calendar')
            ->call('openCreateModal', '2026-10-05')->set('eventName', 'Feriado nacional')
            ->call('saveEvent')->call('confirmChange')->assertHasNoErrors();
        $page->call('openCreateModal', '2026-10-05')->set('eventName', 'Feriado nacional')
            ->call('saveEvent')->assertSet('impact.changes', 0)->call('cancelPreview');
        $this->assertDatabaseCount('calendar_events', 1);

        $page->set('eventName', 'Suspensão parcial')->set('eventScope', 'state')
            ->set('eventState', 'AL')->set('eventAllDay', false)->set('eventStartsAt', '08:00')
            ->set('eventEndsAt', '10:00')->call('saveEvent')->assertSet('impact.days.0.overlap', true)
            ->call('confirmChange')->assertHasNoErrors();
        $this->assertDay($this->employee, '2026-10-05', 360);
        $id = CalendarEvent::where('state', 'AL')->sole()->id;
        $page->call('toggleActive', $id)->call('confirmChange')->assertHasNoErrors();
        $this->assertDay($this->employee, '2026-10-05', 0);
        $page->call('toggleActive', $id)->call('confirmChange')->assertHasNoErrors();
        $this->assertDay($this->employee, '2026-10-05', 360);
    }

    public function test_holiday_keeps_the_scheduled_night_shift_and_original_punch(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $schedule = app(ConfigureWorkScheduleAction::class)->createShift12h([
            'name' => 'Hospital', 'start_time' => '19:00', 'end_time' => '07:00',
            'break_minutes' => 60, 'anchor_date' => '2026-10-05', 'is_night_shift' => true,
        ], $admin);
        $this->employee->update(['legal_regime' => 'clt']);
        app(AssignWorkScheduleAction::class)->execute(employee: $this->employee, schedule: $schedule,
            effectiveFrom: '2026-10-01', reason: 'Plantão noturno', assignedBy: $admin);
        app(GenerateCyclicShiftsAction::class)->execute(employee: $this->employee, schedule: $schedule,
            anchorDate: '2026-10-05', startDate: '2026-10-05', endDate: '2026-10-06', assignedBy: $admin);
        $this->travelTo(Carbon::parse('2026-10-05 19:00'));
        app(RecordPunchEventAction::class)->execute(user: $this->user, direction: 'in', establishment: $this->establishment);
        $punch = PunchEvent::sole()->getRawOriginal();
        $this->travelTo(Carbon::parse('2026-11-05'));
        Livewire::actingAs($admin)->test('admin.calendar')->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Feriado no hospital')->call('saveEvent')->call('confirmChange')->assertHasNoErrors();
        $this->assertDay($this->employee->refresh(), '2026-10-05', 660);
        $this->assertSame($punch, PunchEvent::sole()->getRawOriginal());
    }

    public function test_closing_after_preview_blocks_confirmation_and_import_skips_frozen_dates(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $page = Livewire::actingAs($admin)->test('admin.calendar')->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Feriado posterior')->call('saveEvent')->assertSet('impact.blocked', false);
        ReviewForClose::reviewAll([$this->employee], 2026, 10, $admin);
        $closed = app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $admin);
        $snapshot = $closed->currentSnapshots()->sole()->getRawOriginal();
        $page->call('confirmChange')->assertHasErrors('impact')->call('cancelPreview')
            ->call('saveEvent')->assertSet('impact.blocked', true)->assertDontSee('Confirmar alterações');
        $this->assertDatabaseCount('calendar_events', 0);

        $service = app(BrazilianHolidaysService::class);
        $this->assertSame(9, $service->importNationalHolidays(2026, $admin->id));
        $this->assertSame(0, $service->importNationalHolidays(2026, $admin->id));
        $this->assertDatabaseCount('calendar_events', 9);
        $this->assertSame('closed', $closed->refresh()->status);
        $this->assertSame($snapshot, $closed->currentSnapshots()->sole()->getRawOriginal());
    }

    public function test_concurrent_edit_cannot_overwrite_another_confirmation(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $page = Livewire::actingAs($admin)->test('admin.calendar')->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Feriado municipal')->call('saveEvent')->call('confirmChange');
        $event = CalendarEvent::sole();
        $page->call('openEditModal', $event->id)->set('eventName', 'Nova proposta')->call('saveEvent');
        Livewire::actingAs($admin)->test('admin.calendar')->call('toggleActive', $event->id)->call('confirmChange');
        $page->call('confirmChange')->assertHasErrors('impact');
        $this->assertFalse($event->refresh()->active);
        $this->assertSame('Feriado municipal', $event->name);
    }

    public function test_import_rolls_back_every_event_on_intermediate_failure(): void
    {
        $dispatcher = CalendarEvent::getEventDispatcher();
        CalendarEvent::setEventDispatcher(clone $dispatcher);
        CalendarEvent::creating(function (CalendarEvent $event) {
            if ($event->name === 'Tiradentes') {
                throw new \RuntimeException('Falha na importação');
            }
        });
        try {
            app(BrazilianHolidaysService::class)->importNationalHolidays(2026);
            $this->fail('Importação deveria falhar.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Falha na importação', $exception->getMessage());
        } finally {
            CalendarEvent::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('calendar_events', 0);
    }

    public function test_only_rh_can_access_calendar_and_incomplete_scopes_are_rejected(): void
    {
        foreach ([UserRole::Manager, UserRole::Employee, UserRole::Auditor] as $role) {
            Livewire::actingAs(User::factory()->create(['role' => $role]))->test('admin.calendar')->assertForbidden();
        }
        Livewire::actingAs(User::factory()->create(['role' => UserRole::Admin]))->test('admin.calendar')
            ->call('confirmChange')->assertHasErrors('impact')->call('openCreateModal')
            ->set('eventName', 'Facultativo')->set('eventScope', 'municipal')->call('saveEvent')
            ->assertHasErrors(['eventState', 'eventCity'])->assertSee('Informe a UF com duas letras.');
        $this->assertDatabaseCount('calendar_events', 0);
    }

    public function test_closed_origin_cannot_be_moved_or_removed_and_open_origin_cannot_enter_closed_month(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $page = Livewire::actingAs($admin)->test('admin.calendar');
        foreach (['2026-10-05', '2026-11-09'] as $date) {
            $page->call('openCreateModal', $date)->set('eventName', 'Feriado local')
                ->call('saveEvent')->call('confirmChange')->assertHasNoErrors();
        }
        [$october,$november] = CalendarEvent::orderBy('event_date')->get()->all();
        ReviewForClose::reviewAll([$this->employee], 2026, 10, $admin);
        app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $admin);
        $page->call('deleteEvent', $october->id)->assertSet('impact.blocked', true)
            ->call('confirmChange')->assertHasErrors('impact')->call('cancelPreview');
        foreach ([[$october, '2026-11-10'], [$november, '2026-10-06']] as [$event,$date]) {
            $page->call('openEditModal', $event->id)->set('eventDate', $date)->call('saveEvent')
                ->assertSet('impact.blocked', true)->call('confirmChange')->assertHasErrors('impact')
                ->call('cancelPreview');
            $this->assertSame($event->event_date->toDateString(), $event->fresh()->event_date->toDateString());
        }
    }

    public function test_audit_records_the_transition_and_preserves_original_creator(): void
    {
        $author = User::factory()->create(['role' => UserRole::Admin]);
        $editor = User::factory()->create(['role' => UserRole::Admin]);
        $event = CalendarEvent::create(['name' => 'Evento de teste', 'event_date' => '2026-10-05', 'scope' => 'national',
            'type' => 'holiday', 'work_behavior' => 'no_work_expected', 'created_by' => $author->id]);
        Log::spy();
        Livewire::actingAs($editor)->test('admin.calendar')->call('openEditModal', $event->id)
            ->set('eventScope', 'state')->set('eventState', 'AL')->set('eventNotes', 'Informação interna')
            ->call('saveEvent')->call('confirmChange')->assertHasNoErrors();
        $this->assertSame($author->id, $event->refresh()->created_by);
        Log::shouldHaveReceived('info')->once()->withArgs(fn ($key, $data) => $key === 'calendar.changed' && $data['actor_id'] === $editor->id && $data['applied'] === 1
            && $data['changes'][0]['before']['scope'] === 'national'
            && $data['changes'][0]['after']['state'] === 'AL'
            && $data['impact'][0]['period'] === '2026-10' && $data['impact'][0]['links'] === 1
            && ! str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), 'Informação interna'));
    }

    public function test_creation_blocks_incompatible_expedients_with_equal_priority_and_coincident_scope(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        CalendarEvent::create([
            'name' => 'Feriado Base Nacional',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
        ]);

        Log::spy();
        $page = Livewire::actingAs($admin)->test('admin.calendar')
            ->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Expediente Normal Conflitante')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::National->value)
            ->set('eventWorkBehavior', WorkBehavior::NormalWorkday->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->assertSet('impact.changes', 0)
            ->assertSee('Feriado Base Nacional')
            ->assertSee('Expediente Normal Conflitante')
            ->assertDontSee('Confirmar alterações');

        $page->call('confirmChange')->assertHasErrors('impact');
        $this->assertDatabaseCount('calendar_events', 1);
        Log::shouldNotHaveReceived('info');

        // Parcial com mesma janela (00:00–12:00): suspensão parcial vs expediente reduzido são opostos no resolvedor
        CalendarEvent::create([
            'name' => 'Suspensão Matutina Matriz',
            'event_date' => '2026-10-06',
            'type' => CalendarEventType::OptionalDay,
            'scope' => CalendarEventScope::Establishment,
            'establishment_id' => $this->establishment->id,
            'work_behavior' => WorkBehavior::OptionalNoWork,
            'all_day' => false,
            'starts_at' => '00:00:00',
            'ends_at' => '12:00:00',
            'active' => true,
        ]);

        $page->call('cancelPreview')
            ->call('openCreateModal', '2026-10-06')
            ->set('eventName', 'Expediente Reduzido Matutino')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::Establishment->value)
            ->set('eventEstablishmentId', (string) $this->establishment->id)
            ->set('eventWorkBehavior', WorkBehavior::ReducedWorkday->value)
            ->set('eventAllDay', false)
            ->set('eventStartsAt', '00:00')
            ->set('eventEndsAt', '12:00')
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->assertSee('Suspensão Matutina Matriz')
            ->assertSee('Expediente Reduzido Matutino')
            ->call('confirmChange')
            ->assertHasErrors('impact');

        // Intervalos parciais divergentes com mesma abrangência também conflitam
        $page->call('cancelPreview')
            ->call('openCreateModal', '2026-10-06')
            ->set('eventName', 'Suspensão Vespertina Matriz')
            ->set('eventType', CalendarEventType::OptionalDay->value)
            ->set('eventScope', CalendarEventScope::Establishment->value)
            ->set('eventEstablishmentId', (string) $this->establishment->id)
            ->set('eventWorkBehavior', WorkBehavior::OptionalNoWork->value)
            ->set('eventAllDay', false)
            ->set('eventStartsAt', '13:00')
            ->set('eventEndsAt', '17:00')
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->call('confirmChange')
            ->assertHasErrors('impact');

        $this->assertDatabaseCount('calendar_events', 2);
    }

    public function test_compatible_overlaps_different_priorities_and_distinct_territories_are_preserved(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $branchPe = Establishment::create([
            'company_id' => $this->company->id,
            'name' => 'Filial Recife',
            'code' => 'REC',
            'identifier_type' => 'CNPJ',
            'identifier_number' => '99999999000199',
            'state' => 'PE',
            'city' => 'Recife',
        ]);
        $sectorPe = Sector::create(['name' => 'Operações PE', 'establishment_id' => $branchPe->id]);
        $employeePe = Employee::create([
            'user_id' => User::factory()->create(['role' => UserRole::Employee])->id,
            'sector_id' => $sectorPe->id,
            'work_schedule_id' => $this->schedule->id,
            'cpf' => '22233344455',
            'registration_number' => 'CAL-PE-1',
        ]);

        $page = Livewire::actingAs($admin)->test('admin.calendar');

        // 1. Mesma prioridade e abrangência, porém expedientes compatíveis (ambos suspendem dia inteiro)
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Feriado Nacional Compatível')
            ->set('eventType', CalendarEventType::Holiday->value)
            ->set('eventScope', CalendarEventScope::National->value)
            ->set('eventWorkBehavior', WorkBehavior::NoWorkExpected->value)
            ->call('saveEvent')->call('confirmChange')->assertHasNoErrors();

        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Facultativo Nacional Compatível')
            ->set('eventType', CalendarEventType::OptionalDay->value)
            ->set('eventScope', CalendarEventScope::National->value)
            ->set('eventWorkBehavior', WorkBehavior::OptionalNoWork->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->assertSet('impact.days.0.overlap', true)
            ->call('confirmChange')->assertHasNoErrors();

        // 2. Prioridades distintas na mesma data: Estadual AL (Normal) > Nacional (Sem expediente)
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Expediente Estadual AL')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::State->value)
            ->set('eventState', 'AL')
            ->set('eventWorkBehavior', WorkBehavior::NormalWorkday->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->call('confirmChange')->assertHasNoErrors();

        // 3. Mesma prioridade, território distinto: Estadual PE (Expediente reduzido) não conflita com Estadual AL
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Expediente Estadual PE')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::State->value)
            ->set('eventState', 'PE')
            ->set('eventWorkBehavior', WorkBehavior::ReducedWorkday->value)
            ->set('eventAllDay', false)
            ->set('eventStartsAt', '08:00')
            ->set('eventEndsAt', '12:00')
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->call('confirmChange')->assertHasNoErrors();

        // 4. Municipal Maceió/AL (reduzido 08-12) sobrepõe Estadual AL sem conflito; Arapiraca/AL não conflita com Maceió/AL
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Expediente Maceió')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::Municipal->value)
            ->set('eventState', 'AL')
            ->set('eventCity', 'Maceió')
            ->set('eventWorkBehavior', WorkBehavior::ReducedWorkday->value)
            ->set('eventAllDay', false)
            ->set('eventStartsAt', '08:00')
            ->set('eventEndsAt', '12:00')
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->call('confirmChange')->assertHasNoErrors();

        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Feriado Arapiraca')
            ->set('eventType', CalendarEventType::Holiday->value)
            ->set('eventScope', CalendarEventScope::Municipal->value)
            ->set('eventState', 'AL')
            ->set('eventCity', 'Arapiraca')
            ->set('eventWorkBehavior', WorkBehavior::NoWorkExpected->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->call('confirmChange')->assertHasNoErrors();

        // 5. Estabelecimentos distintos na mesma data não conflitam
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Expediente Normal Filial PE')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::Establishment->value)
            ->set('eventEstablishmentId', (string) $branchPe->id)
            ->set('eventWorkBehavior', WorkBehavior::NormalWorkday->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->call('confirmChange')->assertHasNoErrors();

        // Precedência preservada em ambos os caminhos (diário e lote)
        $this->assertDay($this->employee, '2026-10-05', 240);
        $this->assertDay($employeePe, '2026-10-05', 480);
    }

    public function test_import_blocks_national_holidays_and_suggestions_that_introduce_conflicts(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        // Conflito na data de Tiradentes (21/04/2026) no mesmo escopo Nacional
        CalendarEvent::create([
            'name' => 'Plantão Administrativo 21/04',
            'event_date' => '2026-04-21',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);

        // Via Livewire: prévia bloqueada e confirmação recusada
        $page = Livewire::actingAs($admin)->test('admin.calendar')
            ->call('openImportModal')
            ->set('importYear', 2026)
            ->call('importNationalHolidays')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->assertSet('impact.changes', 0)
            ->assertSee('Tiradentes')
            ->assertSee('Plantão Administrativo 21/04')
            ->assertDontSee('Confirmar alterações');

        $page->call('confirmChange')->assertHasErrors('impact');
        $this->assertDatabaseCount('calendar_events', 1);

        // Via serviço diretamente: ValidationException transacional sem gravação parcial
        try {
            app(BrazilianHolidaysService::class)->importNationalHolidays(2026, $admin->id);
            $this->fail('Importação nacional deveria ser bloqueada por conflito.');
        } catch (ValidationException $exception) {
            $message = implode(' ', $exception->errors()['impact'] ?? []);
            $this->assertStringContainsString('Tiradentes', $message);
            $this->assertStringContainsString('Plantão Administrativo 21/04', $message);
        }
        $this->assertDatabaseCount('calendar_events', 1);

        // Sugestões de pontos facultativos também bloqueiam quando há conflito efetivo (Corpus Christi 2026 = 04/06/2026)
        $corpusChristiDate = collect((new BrazilianHolidaysService)->getSuggestedOptionalDaysForYear(2026))
            ->firstWhere('name', 'Corpus Christi')['date'];

        CalendarEvent::create([
            'name' => 'Expediente Normal Corpus Christi',
            'event_date' => $corpusChristiDate,
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);

        $page->call('cancelPreview')
            ->set('year', 2026)
            ->call('openSuggestionsModal')
            ->set('selectedSuggestions', ['3']) // Corpus Christi
            ->call('importSelectedSuggestions')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->assertSee('Corpus Christi')
            ->assertSee('Expediente Normal Corpus Christi')
            ->call('confirmChange')
            ->assertHasErrors('impact');

        $this->assertDatabaseCount('calendar_events', 2);

        // Quando o evento existente tem prioridade distinta (Estadual AL) ou o mês conflitante está fechado (pulado na importação), a importação funciona
        CalendarEvent::query()->delete();
        CalendarEvent::create([
            'name' => 'Expediente Normal Estadual AL',
            'event_date' => '2026-04-21',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::State,
            'state' => 'AL',
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);

        $this->assertSame(10, app(BrazilianHolidaysService::class)->importNationalHolidays(2026, $admin->id));
        // Idempotência mantida na reimportação
        $this->assertSame(0, app(BrazilianHolidaysService::class)->importNationalHolidays(2026, $admin->id));
        $this->assertDatabaseCount('calendar_events', 11);
    }

    public function test_edit_blocks_introducing_conflict_and_allows_eliminating_legacy_conflict_with_retroactive_parity(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        // Registrar batida original no dia 05/10/2026 para validar preservação e paridade
        $this->travelTo(Carbon::parse('2026-10-05 08:00:00'));
        $punchAction = app(RecordPunchEventAction::class);
        $punchAction->execute(user: $this->user, direction: 'in', establishment: $this->establishment);
        $this->travelTo(Carbon::parse('2026-10-05 12:00:00'));
        $punchAction->execute(user: $this->user, direction: 'out', establishment: $this->establishment);
        $originalPunches = PunchEvent::orderBy('id')->get()->map->getRawOriginal()->all();
        $this->travelTo(Carbon::parse('2026-12-10'));

        // Conflito legado inserido diretamente no banco (sem passar pelo serviço)
        $legacyHoliday = CalendarEvent::create([
            'name' => 'Feriado Legado',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
        ]);
        $legacyNormal = CalendarEvent::create([
            'name' => 'Expediente Normal Legado',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);
        $otherDayEvent = CalendarEvent::create([
            'name' => 'Expediente Normal 06/10',
            'event_date' => '2026-10-06',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);

        $rawHolidayBefore = $legacyHoliday->fresh()->getRawOriginal();
        $rawNormalBefore = $legacyNormal->fresh()->getRawOriginal();

        // Conferência anterior registrada antes da regularização
        $review = app(ReviewMonthlyAttendanceAction::class)->reviewEmployee($this->employee, 2026, 10, $admin, 'Ressalva preservada');

        // 1. Tela de calendário sinaliza conflito legado sem alterar nenhum registro
        $page = Livewire::actingAs($admin)->test('admin.calendar')
            ->set('year', 2026)
            ->set('month', 10)
            ->assertSee('Conflito legado de expediente neste mês')
            ->assertSee('Feriado Legado')
            ->assertSee('Expediente Normal Legado')
            ->assertSee('Conflito legado com:');

        // Mesmo filtrando por tipo, o evento visível ainda sinaliza o parceiro conflitante
        $page->set('filterType', CalendarEventType::Holiday->value)
            ->assertSee('Conflito legado')
            ->assertSee('Expediente Normal Legado')
            ->set('filterType', '');

        $this->assertSame($rawHolidayBefore, $legacyHoliday->fresh()->getRawOriginal());
        $this->assertSame($rawNormalBefore, $legacyNormal->fresh()->getRawOriginal());

        // 2. Criar terceiro evento que agrava o conflito legado (novo par conflitante) -> bloqueado
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Terceiro Evento Agravante')
            ->set('eventScope', CalendarEventScope::National->value)
            ->set('eventWorkBehavior', WorkBehavior::NoWorkExpected->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->call('confirmChange')->assertHasErrors('impact')
            ->call('cancelPreview');

        // 3. Editar evento legado mantendo o conflito (trocando NormalWorkday por ReducedWorkday) -> bloqueado
        $page->call('openEditModal', $legacyNormal->id)
            ->set('eventWorkBehavior', WorkBehavior::ReducedWorkday->value)
            ->set('eventAllDay', false)
            ->set('eventStartsAt', '08:00')
            ->set('eventEndsAt', '12:00')
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->call('confirmChange')->assertHasErrors('impact')
            ->call('cancelPreview');

        // 4. Mover evento de outra data para 05/10 introduzindo conflito -> bloqueado
        $page->call('openEditModal', $otherDayEvent->id)
            ->set('eventDate', '2026-10-05')
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->call('confirmChange')->assertHasErrors('impact')
            ->call('cancelPreview');

        // 5. Criar evento não relacionado (prioridade maior) no dia com conflito legado -> permitido e sinaliza legado sem alterá-lo
        $page->call('openCreateModal', '2026-10-05')
            ->set('eventName', 'Override Estadual PE')
            ->set('eventType', CalendarEventType::SpecialWorkday->value)
            ->set('eventScope', CalendarEventScope::State->value)
            ->set('eventState', 'PE')
            ->set('eventWorkBehavior', WorkBehavior::NormalWorkday->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->assertSee('Conflito legado existente (não alterado)')
            ->call('confirmChange')->assertHasNoErrors();

        $this->assertSame($rawHolidayBefore, $legacyHoliday->fresh()->getRawOriginal());
        $this->assertSame($rawNormalBefore, $legacyNormal->fresh()->getRawOriginal());

        // 6. Corrigir o evento legado mudando sua abrangência para Estadual AL (prioridade maior) -> elimina conflito!
        $page->call('openEditModal', $legacyNormal->id)
            ->set('eventScope', CalendarEventScope::State->value)
            ->set('eventState', 'AL')
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->assertSee('Elimina conflito legado')
            ->call('confirmChange')->assertHasNoErrors();

        $page->assertDontSee('Conflito legado de expediente neste mês');

        // Consultas posteriores (diário + lote mensal) refletem imediatamente a alteração retroativa com paridade total
        $day = Carbon::parse('2026-10-05');
        $daily = app(CalculateDailyJourneyAction::class)->execute($this->employee, $day);
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$this->employee]), 2026, 10)->journeyFor($this->employee, $day);

        $this->assertSame(480, $daily->scheduledMinutes);
        $this->assertSame(240, $daily->workedMinutes);
        $this->assertSame($daily->scheduledMinutes, $batch->scheduledMinutes);
        $this->assertSame($daily->workedMinutes, $batch->workedMinutes);
        $this->assertSame($daily->absenceMinutes, $batch->absenceMinutes);
        $this->assertSame($daily->holidayMinutes, $batch->holidayMinutes);

        // Marcações originais intactas e conferência sinalizada como desatualizada preservando ressalva
        $this->assertSame($originalPunches, PunchEvent::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertTrue(app(MonthlyAttendanceReviewService::class)->resolveEmployeeReviewData($this->employee, 2026, 10)['stale']);
        $this->assertSame('Ressalva preservada', $review->refresh()->reservation_notes);
    }

    public function test_deletion_and_deactivation_eliminate_legacy_conflicts_and_reactivation_reblocks(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $eventA = CalendarEvent::create([
            'name' => 'Feriado Municipal Legado',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::Municipal,
            'state' => 'AL',
            'city' => 'Maceió',
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
        ]);
        $eventB = CalendarEvent::create([
            'name' => 'Expediente Municipal Legado',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::Municipal,
            'state' => 'AL',
            'city' => 'Maceió',
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);
        $eventC = CalendarEvent::create([
            'name' => 'Reduzido Municipal Legado',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::Municipal,
            'state' => 'AL',
            'city' => 'Maceió',
            'work_behavior' => WorkBehavior::ReducedWorkday,
            'all_day' => false,
            'starts_at' => '08:00:00',
            'ends_at' => '12:00:00',
            'active' => true,
        ]);

        $page = Livewire::actingAs($admin)->test('admin.calendar');

        // 1. Excluir um de três eventos legados reduz de 3 para 1 par conflitante -> permitido
        $page->call('deleteEvent', $eventC->id)
            ->assertSet('impact.blocked', false)
            ->assertSee('Confirmar exclusão')
            ->call('confirmChange')->assertHasNoErrors();
        $this->assertNull($eventC->fresh());

        // 2. Desativar o segundo elimina o conflito restante -> permitido
        $page->call('toggleActive', $eventB->id)
            ->assertSet('impact.blocked', false)
            ->assertSee('Elimina conflito legado')
            ->call('confirmChange')->assertHasNoErrors();
        $this->assertFalse($eventB->fresh()->active);
        $this->assertDay($this->employee, '2026-10-05', 0);

        // 3. Reativar enquanto o evento conflitante está ativo -> bloqueado
        $page->call('toggleActive', $eventB->id)
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->assertSee('Feriado Municipal Legado')
            ->assertSee('Expediente Municipal Legado')
            ->call('confirmChange')->assertHasErrors('impact');
        $this->assertFalse($eventB->fresh()->active);

        // 4. Competência fechada preserva conflitos legados imutáveis (bloqueia exclusão/desativação)
        $closedLegacyA = CalendarEvent::create([
            'name' => 'Legado Fechado A',
            'event_date' => '2026-11-09',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
        ]);
        CalendarEvent::create([
            'name' => 'Legado Fechado B',
            'event_date' => '2026-11-09',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);
        ReviewForClose::reviewAll([$this->employee], 2026, 11, $admin);
        app(CloseMonthlyPeriodAction::class)->execute(2026, 11, $admin);

        $page->call('cancelPreview')
            ->call('deleteEvent', $closedLegacyA->id)
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_closed', true)
            ->call('confirmChange')->assertHasErrors('impact');
        $this->assertNotNull($closedLegacyA->fresh());
    }

    public function test_concurrent_creation_of_conflicting_events_blocks_second_confirmation_in_transaction(): void
    {
        $adminA = User::factory()->create(['role' => UserRole::Admin]);
        $adminB = User::factory()->create(['role' => UserRole::Admin]);
        $service = app(CalendarChangeService::class);

        $eventA = [[
            'name' => 'Feriado Concorrente A',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::Holiday->value,
            'scope' => CalendarEventScope::National->value,
            'work_behavior' => WorkBehavior::NoWorkExpected->value,
            'all_day' => true,
            'requires_compensation' => false,
        ]];
        $eventB = [[
            'name' => 'Expediente Concorrente B',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::SpecialWorkday->value,
            'scope' => CalendarEventScope::National->value,
            'work_behavior' => WorkBehavior::NormalWorkday->value,
            'all_day' => true,
            'requires_compensation' => false,
        ]];

        // Ambos consultam prévia antes de qualquer confirmação (ambas válidas)
        $previewA = $service->preview($eventA);
        $previewB = $service->preview($eventB);
        $this->assertFalse($previewA['blocked']);
        $this->assertFalse($previewB['blocked']);

        // Primeira confirmação persiste normalmente
        $this->assertSame(1, $service->apply($eventA, null, null, false, $previewA['token'], $adminA));

        // Segunda confirmação encontra o evento recém-gravado sob lock transacional e bloqueia com mensagem clara
        try {
            $service->apply($eventB, null, null, false, $previewB['token'], $adminB);
            $this->fail('Segunda confirmação concorrente conflitante deveria ser bloqueada.');
        } catch (ValidationException $exception) {
            $message = implode(' ', $exception->errors()['impact'] ?? []);
            $this->assertStringContainsString('Feriado Concorrente A', $message);
            $this->assertStringContainsString('Expediente Concorrente B', $message);
        }

        $this->assertDatabaseCount('calendar_events', 1);
        $this->assertSame('Feriado Concorrente A', CalendarEvent::sole()->name);
    }

    public function test_intra_batch_conflict_is_blocked_and_import_skips_closed_date_even_if_conflicting(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $service = app(CalendarChangeService::class);

        $conflictingBatch = [
            [
                'name' => 'Lote Feriado',
                'event_date' => '2026-10-05',
                'type' => CalendarEventType::Holiday->value,
                'scope' => CalendarEventScope::National->value,
                'work_behavior' => WorkBehavior::NoWorkExpected->value,
                'all_day' => true,
                'active' => true,
            ],
            [
                'name' => 'Lote Expediente Normal',
                'event_date' => '2026-10-05',
                'type' => CalendarEventType::SpecialWorkday->value,
                'scope' => CalendarEventScope::National->value,
                'work_behavior' => WorkBehavior::NormalWorkday->value,
                'all_day' => true,
                'active' => true,
            ],
        ];

        $preview = $service->preview($conflictingBatch, import: true);
        $this->assertTrue($preview['blocked']);
        $this->assertTrue($preview['blocked_by_conflict']);
        $this->assertSame(0, $preview['changes']);

        try {
            $service->apply($conflictingBatch, null, null, true, $preview['token'], $admin);
            $this->fail('Lote com conflito interno deveria ser bloqueado.');
        } catch (ValidationException $exception) {
            $message = implode(' ', $exception->errors()['impact'] ?? []);
            $this->assertStringContainsString('Lote Feriado', $message);
            $this->assertStringContainsString('Lote Expediente Normal', $message);
        }
        $this->assertDatabaseCount('calendar_events', 0);

        // Evento conflitante em abril/2026, mas abril/2026 está fechado -> importação pula abril e aplica os 9 abertos
        CalendarEvent::create([
            'name' => 'Expediente Fechado 21/04',
            'event_date' => '2026-04-21',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
        ]);
        ReviewForClose::reviewAll([$this->employee], 2026, 4, $admin);
        $closed = app(CloseMonthlyPeriodAction::class)->execute(2026, 4, $admin);
        $snapshotBefore = $closed->currentSnapshots()->sole()->getRawOriginal();

        // Abril de 2026 tem 2 feriados nacionais: Sexta-feira Santa (03/04) e Tiradentes (21/04) -> 8 abertos
        $this->assertSame(8, app(BrazilianHolidaysService::class)->importNationalHolidays(2026, $admin->id));
        $this->assertSame(0, app(BrazilianHolidaysService::class)->importNationalHolidays(2026, $admin->id));
        $this->assertSame($snapshotBefore, $closed->refresh()->currentSnapshots()->sole()->getRawOriginal());
    }

    public function test_descriptive_edits_on_legacy_conflict_are_allowed_while_functional_edits_remain_blocked(): void
    {
        $author = User::factory()->create(['role' => UserRole::Admin]);
        $editor = User::factory()->create(['role' => UserRole::Admin]);

        $legacyHoliday = CalendarEvent::create([
            'name' => 'Feriado Legado Descritivo',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::Holiday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NoWorkExpected,
            'all_day' => true,
            'active' => true,
            'created_by' => $author->id,
        ]);
        $legacyNormal = CalendarEvent::create([
            'name' => 'Expediente Legado Descritivo',
            'event_date' => '2026-10-05',
            'type' => CalendarEventType::SpecialWorkday,
            'scope' => CalendarEventScope::National,
            'work_behavior' => WorkBehavior::NormalWorkday,
            'all_day' => true,
            'active' => true,
            'created_by' => $author->id,
        ]);

        Log::spy();
        $page = Livewire::actingAs($editor)->test('admin.calendar')
            ->set('year', 2026)
            ->set('month', 10)
            ->assertSee('Conflito legado de expediente neste mês');

        // 1. Alteração estritamente descritiva (nome, referência legal e observações) -> permitida, mantendo alerta e auditoria
        $page->call('openEditModal', $legacyNormal->id)
            ->set('eventName', 'Expediente Legado Retificado')
            ->set('eventLegalReference', 'Portaria RH nº 42/2026')
            ->set('eventNotes', 'Observação confidencial de retificação')
            ->call('saveEvent')
            ->assertSet('impact.blocked', false)
            ->assertSet('impact.blocked_by_conflict', false)
            ->assertSet('impact.changes', 1)
            ->assertSee('Conflito legado existente (não alterado)')
            ->call('confirmChange')
            ->assertHasNoErrors();

        $legacyNormal->refresh();
        $this->assertSame('Expediente Legado Retificado', $legacyNormal->name);
        $this->assertSame('Portaria RH nº 42/2026', $legacyNormal->legal_reference);
        $this->assertSame('Observação confidencial de retificação', $legacyNormal->notes);
        $this->assertSame($author->id, $legacyNormal->created_by);

        $page->assertSee('Conflito legado de expediente neste mês')
            ->assertSee('Expediente Legado Retificado')
            ->assertSee('Conflito legado');

        Log::shouldHaveReceived('info')->once()->withArgs(fn ($key, $data) => $key === 'calendar.changed'
            && $data['actor_id'] === $editor->id
            && $data['changes'][0]['after']['name'] === 'Expediente Legado Retificado'
            && ! str_contains(json_encode($data, JSON_UNESCAPED_UNICODE), 'Observação confidencial de retificação'));

        // 2. Alteração funcional no mesmo evento sem eliminar conflito (ex.: exigir compensação ou mudar tipo) -> bloqueada
        $page->call('openEditModal', $legacyNormal->id)
            ->set('eventName', 'Expediente Legado Retificado 2')
            ->set('eventRequiresCompensation', true)
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->call('confirmChange')
            ->assertHasErrors('impact')
            ->call('cancelPreview');

        $page->call('openEditModal', $legacyHoliday->id)
            ->set('eventType', CalendarEventType::OptionalDay->value)
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_conflict', true)
            ->call('confirmChange')
            ->assertHasErrors('impact')
            ->call('cancelPreview');

        $this->assertFalse($legacyNormal->fresh()->requires_compensation);
        $this->assertSame(CalendarEventType::Holiday, $legacyHoliday->fresh()->type);

        // 3. Em competência fechada, até alteração estritamente descritiva permanece bloqueada
        ReviewForClose::reviewAll([$this->employee], 2026, 10, $editor);
        app(CloseMonthlyPeriodAction::class)->execute(2026, 10, $editor);

        $page->call('openEditModal', $legacyNormal->id)
            ->set('eventName', 'Tentativa Em Mês Fechado')
            ->call('saveEvent')
            ->assertSet('impact.blocked', true)
            ->assertSet('impact.blocked_by_closed', true)
            ->call('confirmChange')
            ->assertHasErrors('impact');

        $this->assertSame('Expediente Legado Retificado', $legacyNormal->fresh()->name);
    }

    private function assertDay(Employee $employee, string $date, int $minutes): void
    {
        $day = Carbon::parse($date);
        $batch = app(MonthlyJourneyBatchService::class)->forCompetence(collect([$employee]), $day->year, $day->month);
        $this->assertSame($minutes, $batch->journeyFor($employee, $day)->scheduledMinutes);
        $this->assertSame($minutes, app(CalculateDailyJourneyAction::class)->execute($employee, $day)->scheduledMinutes);
    }
}
