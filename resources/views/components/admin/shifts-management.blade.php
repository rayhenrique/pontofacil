<?php

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\WorkSchedule\Actions\ConfigureWorkScheduleAction;
use App\Domain\WorkSchedule\Actions\GenerateCyclicShiftsAction;
use App\Domain\WorkSchedule\Actions\SwapShiftsAction;
use App\Domain\WorkSchedule\Actions\ValidateShiftConflictsAction;
use App\Domain\WorkSchedule\Services\FlexibleShiftService;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\ShiftAssignment;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleAssignment;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Gestão de Escalas e Plantões')] class extends Component
{
    private const CYCLIC_MODALITIES = [
        WorkScheduleModality::TwelveByThirtySix,
        WorkScheduleModality::FlexibleTwelveByThirtySix,
        WorkScheduleModality::TwentyFourBySeventyTwo,
        WorkScheduleModality::SixByOne,
        WorkScheduleModality::CustomCycle,
        WorkScheduleModality::VariableShifts,
    ];

    public $selected_sector_id = '';

    public $selected_employee_id = '';

    public $year;

    public $month;

    // Organização em três visões: horários cadastrados, servidores/atribuições e plantões do mês
    public string $activeTab = 'schedules'; // 'schedules' | 'assignments' | 'shifts'

    public string $scheduleSearch = '';

    // Modal de Nova Escala / Configuração por Modelos
    public $showScheduleModal = false;
    public $template = 'administrative';

    public bool $showApplication = false;

    public $sched_name = 'Jornada Administrativa 40h';
    public $sched_description = '';
    public $sched_active = true;
    public $sched_tolerance = 5;
    public $sched_daily_tolerance = 10;

    // Administrativo
    public $admin_days = [1, 2, 3, 4, 5];
    public $admin_morning_start = '08:00';
    public $admin_morning_end = '12:00';
    public $admin_afternoon_start = '13:00';
    public $admin_afternoon_end = '17:00';

    // Corrido
    public $cont_days = [1, 2, 3, 4, 5];
    public $cont_start_time = '07:00';
    public $cont_end_time = '13:00';
    public $cont_break_minutes = 15;
    public $cont_deduct_break = false;

    // Plantão 12h
    public $p12_start_time = '07:00';
    public $p12_end_time = '19:00';
    public $p12_break_minutes = 60;
    public $p12_anchor_date = '';
    public $p12_is_night = false;

    // Plantão 24h
    public $p24_start_time = '07:00';
    public $p24_end_time = '07:00';
    public $p24_break_minutes = 120;
    public $p24_anchor_date = '';

    // Plantonista Flexível 12x36
    public $flex_day_start = '07:00';
    public $flex_day_end = '19:00';
    public $flex_night_start = '19:00';
    public $flex_night_end = '07:00';
    public $flex_break_minutes = 60;
    public $flex_anchor_date = '';
    public $flex_auto_detect = true;

    // Aplicação a Colaboradores
    public array $apply_employee_ids = [];
    public $apply_effective_from = '';
    public $apply_effective_until = '';
    public $apply_reason = 'Atribuição cadastral de modelo de escala';

    // Modal de Geração
    public $showGenerateModal = false;

    public $gen_employee_id = '';

    public $gen_schedule_id = '';

    public $gen_anchor_date = '';

    public $gen_start_date = '';

    public $gen_end_date = '';

    public $gen_include_off_days = true;

    // Modal de Edição
    public $showEditModal = false;

    public $edit_shift_id = null;

    public $edit_start_datetime = '';

    public $edit_end_datetime = '';

    public $edit_break_minutes = 60;

    public $edit_reason = '';
    public $edit_recognized_turn = null;
    public $is_editing_flexible = false;

    // Modal de Permuta / Troca
    public $showSwapModal = false;

    public $swap_shift_id = null;

    public $swap_replacement_employee_id = '';

    public $swap_reason = '';

    // Modal de Visualização de Horário
    public bool $showViewScheduleModal = false;

    public ?int $viewing_schedule_id = null;

    // Modal de Atribuição de Horário a Servidores
    public bool $showAssignModal = false;

    public string $assign_schedule_id = '';

    public array $assign_employee_ids = [];

    public string $assign_effective_from = '';

    public string $assign_effective_until = '';

    public string $assign_reason = 'Atribuição de escala';

    // Modal de Desativação de Horário
    public bool $showDeactivateModal = false;

    public ?int $deactivating_schedule_id = null;

    // Modal de Encerramento de Vigência
    public bool $showEndAssignmentModal = false;

    public ?int $ending_assignment_id = null;

    public string $end_effective_until = '';

    public function mount()
    {
        $today = Carbon::today();
        $this->year = (int) $today->format('Y');
        $this->month = (int) $today->format('n');

        $user = Auth::user();
        if ($user->role === UserRole::Manager) {
            $firstSector = $this->scopeService()->managedSectorsQuery($user)->orderBy('name')->first();
            if ($firstSector) {
                $this->selected_sector_id = (string) $firstSector->id;
            }
        }
    }

    public function previousMonth()
    {
        $date = Carbon::createFromDate($this->year, $this->month, 1)->subMonth();
        $this->year = (int) $date->format('Y');
        $this->month = (int) $date->format('n');
    }

    protected function scopeService(): SectorScopeService
    {
        return app(SectorScopeService::class);
    }

    protected function selectedSectorIdOrNull(): ?int
    {
        return $this->selected_sector_id !== '' && $this->selected_sector_id !== null
            ? (int) $this->selected_sector_id
            : null;
    }

    protected function selectedEmployeeIdOrNull(): ?int
    {
        return $this->selected_employee_id !== '' && $this->selected_employee_id !== null
            ? (int) $this->selected_employee_id
            : null;
    }

    public function nextMonth()
    {
        $date = Carbon::createFromDate($this->year, $this->month, 1)->addMonth();
        $this->year = (int) $date->format('Y');
        $this->month = (int) $date->format('n');
    }

    public function updatedSelectedSectorId(): void
    {
        $this->selected_employee_id = '';
    }

    public function switchTab(string $tab): void
    {
        if (in_array($tab, ['schedules', 'assignments', 'shifts'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function openViewSchedule($scheduleId): void
    {
        $schedule = WorkSchedule::findOrFail($scheduleId);
        $this->viewing_schedule_id = $schedule->id;
        $this->showViewScheduleModal = true;
    }

    public function openAssignModal($scheduleId = null, $employeeId = null): void
    {
        $user = Auth::user();
        $this->scopeService()->authorizeSchedules($user);

        if ($scheduleId) {
            $schedule = WorkSchedule::findOrFail($scheduleId);
            if (! $schedule->active) {
                $this->addError('assign_schedule_id', 'Este horário está desativado. Reative-o antes de atribuir.');

                return;
            }
            $this->assign_schedule_id = (string) $schedule->id;
        } elseif ($this->assign_schedule_id === '') {
            $firstActive = WorkSchedule::where('active', true)->orderBy('name')->first();
            $this->assign_schedule_id = $firstActive ? (string) $firstActive->id : '';
        }

        if ($employeeId) {
            $employee = Employee::findOrFail($employeeId);
            $this->scopeService()->authorizeEmployee($user, $employee);
            $this->assign_employee_ids = [(int) $employee->id];
        } elseif (empty($this->assign_employee_ids)) {
            $this->assign_employee_ids = $this->selectedEmployeeIdOrNull()
                ? [$this->selectedEmployeeIdOrNull()]
                : [];
        }

        $this->assign_effective_from = Carbon::today()->format('Y-m-d');
        $this->assign_effective_until = '';
        $this->assign_reason = 'Atribuição de escala';
        $this->resetValidation();
        $this->showViewScheduleModal = false;
        $this->showAssignModal = true;
    }

    public function assignSchedule(): void
    {
        $this->validate([
            'assign_schedule_id' => 'required|exists:work_schedules,id',
            'assign_employee_ids' => 'required|array|min:1|exists:employees,id',
            'assign_employee_ids.*' => 'integer',
            'assign_effective_from' => 'required|date',
            'assign_effective_until' => 'nullable|date|after_or_equal:assign_effective_from',
            'assign_reason' => 'required|string|min:4|max:255',
        ]);

        try {
            $user = Auth::user();
            $this->scopeService()->authorizeSchedules($user);

            $schedule = WorkSchedule::findOrFail($this->assign_schedule_id);
            if (! $schedule->active) {
                $this->addError('assign_schedule_id', 'Este horário está desativado. Reative-o antes de atribuir.');

                return;
            }

            $employeeIds = array_map('intval', (array) $this->assign_employee_ids);
            if ($user->isManager()) {
                $selected = Employee::whereKey($employeeIds)->get()->keyBy('id');
                foreach ($employeeIds as $employeeId) {
                    $this->scopeService()->authorizeEmployee($user, $selected->get($employeeId));
                }
            }

            $result = app(ConfigureWorkScheduleAction::class)->applyToEmployees(
                schedule: $schedule,
                employeeIds: $employeeIds,
                effectiveFrom: $this->assign_effective_from,
                effectiveUntil: $this->assign_effective_until ?: null,
                reason: $this->assign_reason,
                actor: $user,
            );

            $this->showAssignModal = false;
            $this->assign_employee_ids = [];
            $this->activeTab = 'assignments';

            $message = sprintf('Horário atribuído com sucesso a %d servidor(es).', $result['applied_count']);
            if (! empty($result['errors'])) {
                $message .= ' Avisos: '.implode('; ', $result['errors']);
            }
            session()->flash('message', $message);
        } catch (AuthorizationException $e) {
            $this->addError('assign_employee_ids', 'Acesso não autorizado.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('assign_'.str_replace('.', '_', $key), $messages[0] ?? 'Erro ao atribuir horário.');
            }
        }
    }

    public function openDeactivateModal($scheduleId): void
    {
        $this->scopeService()->authorizeScheduleModels(Auth::user());
        $schedule = WorkSchedule::findOrFail($scheduleId);
        $this->deactivating_schedule_id = $schedule->id;
        $this->showDeactivateModal = true;
    }

    public function toggleScheduleActive(): void
    {
        if (! $this->deactivating_schedule_id) {
            return;
        }

        $schedule = WorkSchedule::findOrFail($this->deactivating_schedule_id);
        $this->scopeService()->authorizeScheduleModels(Auth::user());

        if ($schedule->active) {
            $hasCurrentAssignments = WorkScheduleAssignment::where('work_schedule_id', $schedule->id)
                ->activeAt(Carbon::today())
                ->exists();

            if ($hasCurrentAssignments) {
                $this->addError('deactivating_schedule_id', 'Este horário possui servidores com vigência atual. Atribua outro horário a eles antes de desativar.');

                return;
            }

            $schedule->update(['active' => false]);
            session()->flash('message', "Horário '{$schedule->name}' desativado. O histórico de atribuições foi preservado.");
        } else {
            $schedule->update(['active' => true]);
            session()->flash('message', "Horário '{$schedule->name}' reativado e disponível para atribuição.");
        }

        $this->showDeactivateModal = false;
        $this->deactivating_schedule_id = null;
    }

    public function openEndAssignmentModal($assignmentId): void
    {
        $assignment = WorkScheduleAssignment::with('employee')->findOrFail($assignmentId);
        $this->scopeService()->authorizeEmployee(Auth::user(), $assignment->employee);
        $this->ending_assignment_id = $assignment->id;
        $this->end_effective_until = Carbon::today()->format('Y-m-d');
        $this->showEndAssignmentModal = true;
    }

    public function endAssignment(): void
    {
        $this->validate([
            'end_effective_until' => 'required|date',
        ]);

        if (! $this->ending_assignment_id) {
            return;
        }

        $assignment = WorkScheduleAssignment::with('employee')->findOrFail($this->ending_assignment_id);
        $this->scopeService()->authorizeEmployee(Auth::user(), $assignment->employee);

        $until = Carbon::parse($this->end_effective_until)->startOfDay();
        $from = Carbon::parse($assignment->effective_from)->startOfDay();

        if ($until->lt($from)) {
            $this->addError('end_effective_until', 'A data de encerramento não pode ser anterior ao início da vigência.');

            return;
        }

        if (ClosedPeriod::isClosed((int) $from->format('Y'), (int) $from->format('n'))) {
            $this->addError('end_effective_until', sprintf('Não é permitido alterar vigência iniciada em competência já fechada (%s).', $from->format('m/Y')));

            return;
        }

        if (ClosedPeriod::isClosed((int) $until->format('Y'), (int) $until->format('n'))) {
            $this->addError('end_effective_until', sprintf('Não é permitido encerrar vigência em competência já fechada (%s).', $until->format('m/Y')));

            return;
        }

        $assignment->update(['effective_until' => $until->format('Y-m-d')]);

        $this->showEndAssignmentModal = false;
        $this->ending_assignment_id = null;
        session()->flash('message', 'Vigência encerrada. O registro histórico foi preservado.');
    }

    public function scheduleDaysSummary(WorkSchedule $schedule): string
    {
        $modality = $schedule->modality;

        if ($modality === WorkScheduleModality::TwelveByThirtySix) {
            $isNight = ! empty($schedule->cycle_data['is_night_shift']);
            $start = $schedule->cycle_data['start_time'] ?? ($isNight ? '19:00' : '07:00');
            $end = $schedule->cycle_data['end_time'] ?? ($isNight ? '07:00' : '19:00');

            return sprintf('12×36 %s · %s às %s%s · 36h de descanso', $isNight ? 'noturno' : 'diurno', $start, $end, $isNight || $end <= $start ? ' do dia seguinte' : '');
        }

        if ($modality === WorkScheduleModality::FlexibleTwelveByThirtySix) {
            return sprintf(
                '12×36 flexível · %s às %s ou %s às %s do dia seguinte · 36h de descanso',
                $schedule->cycle_data['day_start_time'] ?? '07:00',
                $schedule->cycle_data['day_end_time'] ?? '19:00',
                $schedule->cycle_data['night_start_time'] ?? '19:00',
                $schedule->cycle_data['night_end_time'] ?? '07:00'
            );
        }

        if ($modality === WorkScheduleModality::TwentyFourBySeventyTwo) {
            $start = $schedule->cycle_data['start_time'] ?? '07:00';
            $end = $schedule->cycle_data['end_time'] ?? '07:00';

            return sprintf('24×72 · %s às %s do dia seguinte · 72h de descanso', $start, $end);
        }

        if (in_array($modality, self::CYCLIC_MODALITIES, true) && ! $schedule->schedule_data) {
            return $modality->label();
        }

        $dayNames = [0 => 'Dom', 1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb'];
        $workDays = [];
        for ($i = 0; $i <= 6; $i++) {
            if ($schedule->isWorkDay($i)) {
                $workDays[] = $dayNames[$i];
            }
        }

        if (empty($workDays)) {
            return 'Sem dias de trabalho';
        }

        $periods = [];
        for ($i = 0; $i <= 6; $i++) {
            $day = $schedule->getScheduleForDay($i);
            if (! empty($day['is_work_day']) && ! empty($day['periods'])) {
                foreach ($day['periods'] as $period) {
                    $periods[] = ($period['start'] ?? '?').' às '.($period['end'] ?? '?');
                }

                break;
            }
        }

        $days = implode(', ', $workDays);

        return $periods ? sprintf('%s (%s)', $days, implode(' / ', array_unique($periods))) : $days;
    }

    public function formatShortMinutes(?int $minutes): string
    {
        $minutes = (int) ($minutes ?? 0);
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        return sprintf('%02dh%02d', $hours, $mins);
    }

    public function assignmentStatus(WorkScheduleAssignment $assignment): string
    {
        $today = Carbon::today()->format('Y-m-d');
        $from = Carbon::parse($assignment->effective_from)->format('Y-m-d');
        $until = $assignment->effective_until ? Carbon::parse($assignment->effective_until)->format('Y-m-d') : null;

        if ($from > $today) {
            return 'Futura';
        }

        if ($until !== null && $until < $today) {
            return 'Encerrada';
        }

        return 'Atual';
    }

    /**
     * @return array<int, array{name: string, error: ?string}>
     */
    protected function authorizationPreview(Collection $employees, ?WorkSchedule $schedule, array $ids, string $date): array
    {
        if (! $ids || ! $schedule?->modality?->requiresSpecialAuthorization() || ! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            return [];
        }

        $target = Carbon::parse($date);
        $selected = $employees->only($ids);
        $selected->load([
            'laborRuleProfile',
            'laborRuleProfileAssignments' => fn ($query) => $query->activeAt($target)->with('laborRuleProfile'),
        ]);

        $checks = [];
        $results = [];
        foreach ($selected as $employee) {
            // Somente na prévia, reutilizar a consulta de perfis com os mesmos critérios nesta data.
            $key = json_encode([
                $employee->legal_regime, $employee->normative_entity, $employee->labor_rule_profile_id,
                $employee->laborRuleProfileAssignments->first()?->labor_rule_profile_id,
            ], JSON_THROW_ON_ERROR);
            if (! array_key_exists($key, $checks)) {
                $checks[$key] = $schedule->modalityAuthorizationErrorFor($employee, $target);
            }
            $results[$employee->id] = ['name' => $employee->user?->name ?? 'Servidor #'.$employee->id, 'error' => $checks[$key]];
        }

        return $results;
    }

    public function openGenerateModal()
    {
        $startOfMonth = Carbon::createFromDate($this->year, $this->month, 1);
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        $this->resetValidation();
        $this->gen_schedule_id = '';
        $this->gen_employee_id = $this->selected_employee_id;
        $this->gen_anchor_date = $startOfMonth->format('Y-m-d');
        $this->gen_start_date = $startOfMonth->format('Y-m-d');
        $this->gen_end_date = $endOfMonth->format('Y-m-d');
        $this->gen_include_off_days = true;

        if ($this->gen_employee_id) {
            $employee = Employee::findOrFail($this->gen_employee_id);
            $this->scopeService()->authorizeEmployee(Auth::user(), $employee);
            $schedule = $employee?->getWorkScheduleForDate($startOfMonth);
            $isCyclic = $schedule && in_array($schedule->modality, self::CYCLIC_MODALITIES, true);
            $this->gen_schedule_id = $isCyclic ? (string) $schedule->id : '';
        }

        $this->showGenerateModal = true;
    }

    public function generateCyclicShifts()
    {
        $this->validate([
            'gen_employee_id' => 'required|exists:employees,id',
            'gen_schedule_id' => 'required|exists:work_schedules,id',
            'gen_anchor_date' => 'required|date',
            'gen_start_date' => 'required|date',
            'gen_end_date' => 'required|date|after_or_equal:gen_start_date',
        ]);

        $employee = Employee::findOrFail($this->gen_employee_id);
        $schedule = WorkSchedule::findOrFail($this->gen_schedule_id);

        try {
            $this->scopeService()->authorizeEmployee(Auth::user(), $employee);

            $generated = app(GenerateCyclicShiftsAction::class)->execute(
                employee: $employee,
                schedule: $schedule,
                anchorDate: $this->gen_anchor_date,
                startDate: $this->gen_start_date,
                endDate: $this->gen_end_date,
                assignedBy: Auth::user(),
                includeOffDays: (bool) $this->gen_include_off_days,
            );

            $this->showGenerateModal = false;
            $this->activeTab = 'shifts';
            $this->selected_employee_id = (string) $employee->id;

            $count = $generated->count();
            session()->flash('message', "Escala gerada com sucesso! {$count} jornadas/folgas programadas para o período.");
        } catch (AuthorizationException $e) {
            $this->addError('gen_employee_id', 'Acesso não autorizado.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('gen_' . $key, $messages[0] ?? 'Erro ao gerar plantões.');
            }
        }
    }

    public function openEditModal($shiftId)
    {
        $shift = ShiftAssignment::with('employee')->findOrFail($shiftId);
        $this->scopeService()->authorizeShift(Auth::user(), $shift);
        $this->resetValidation();
        $this->edit_shift_id = $shift->id;
        $this->edit_start_datetime = $shift->start_at_local->format('Y-m-d\TH:i');
        $this->edit_end_datetime = $shift->end_at_local->format('Y-m-d\TH:i');
        $this->edit_break_minutes = $shift->break_minutes;
        $this->edit_reason = $shift->reason ?? '';
        $this->is_editing_flexible = $shift->isFlexible();
        $this->edit_recognized_turn = $shift->recognized_turn;
        $this->showEditModal = true;
    }

    public function updateShift()
    {
        $this->validate([
            'edit_start_datetime' => 'required|date',
            'edit_end_datetime' => 'required|date|after:edit_start_datetime',
            'edit_break_minutes' => 'required|integer|min:0',
            'edit_reason' => 'required|string|min:4',
        ]);

        $shift = ShiftAssignment::with('employee')->findOrFail($this->edit_shift_id);
        $this->scopeService()->authorizeShift(Auth::user(), $shift);

        $closedYear = (int) $shift->start_at_local->format('Y');
        $closedMonth = (int) $shift->start_at_local->format('n');
        if (ClosedPeriod::isClosed($closedYear, $closedMonth)) {
            $this->addError('edit_reason', sprintf('Não é permitido alterar plantão em competência já fechada (%02d/%04d).', $closedMonth, $closedYear));

            return;
        }

        $startLocal = Carbon::parse($this->edit_start_datetime, $shift->timezone);
        $endLocal = Carbon::parse($this->edit_end_datetime, $shift->timezone);

        if (! $shift->status->isActive() || $shift->is_day_off) {
            $this->addError('edit_reason', 'Este registro não é um plantão ativo.');

            return;
        }

        if (! $startLocal->isSameMonth($shift->start_at_local) && ClosedPeriod::isClosed($startLocal->year, $startLocal->month)) {
            $this->addError('edit_start_datetime', 'A competência de destino está fechada.');

            return;
        }

        $updateData = [
            'start_at_local' => $startLocal,
            'end_at_local' => $endLocal,
            'start_at_utc' => $startLocal->copy()->setTimezone('UTC'),
            'end_at_utc' => $endLocal->copy()->setTimezone('UTC'),
            'break_minutes' => (int) $this->edit_break_minutes,
            'expected_work_minutes' => max(0, (int) $startLocal->diffInMinutes($endLocal) - (int) $this->edit_break_minutes),
            'crosses_midnight' => $startLocal->format('Y-m-d') !== $endLocal->format('Y-m-d'),
            'reason' => $this->edit_reason,
            'assigned_by' => Auth::id(),
        ];

        if ($shift->isFlexible() && in_array($this->edit_recognized_turn, ['day', 'night', 'pending', 'undefined'], true)) {
            $updateData['recognized_turn'] = $this->edit_recognized_turn;
            if ($this->edit_recognized_turn === 'night') {
                $updateData['is_night_shift'] = true;
                $updateData['crosses_midnight'] = true;
            } elseif ($this->edit_recognized_turn === 'day') {
                $updateData['is_night_shift'] = false;
                $updateData['crosses_midnight'] = false;
            }
        }

        $shift->update($updateData);

        $this->showEditModal = false;
        session()->flash('message', 'Plantão atualizado com sucesso.');
    }

    public function openSwapModal($shiftId)
    {
        $shift = ShiftAssignment::with('employee')->findOrFail($shiftId);
        $this->scopeService()->authorizeShift(Auth::user(), $shift);
        $this->swap_shift_id = $shift->id;
        $this->swap_replacement_employee_id = '';
        $this->swap_reason = '';
        $this->resetValidation();
        $this->showSwapModal = true;
    }

    public function executeSwap()
    {
        $this->validate([
            'swap_replacement_employee_id' => 'required|exists:employees,id',
            'swap_reason' => 'required|string|min:4',
        ]);

        $shift = ShiftAssignment::with('employee')->findOrFail($this->swap_shift_id);
        $replacement = Employee::findOrFail($this->swap_replacement_employee_id);

        try {
            $this->scopeService()->authorizeShift(Auth::user(), $shift);
            $this->scopeService()->authorizeEmployee(Auth::user(), $replacement);

            app(SwapShiftsAction::class)->execute(
                originalShift: $shift,
                replacementEmployee: $replacement,
                reason: $this->swap_reason,
                assignedBy: Auth::user(),
            );

            $this->showSwapModal = false;
            session()->flash('message', 'Troca de plantão registrada e autorizada com sucesso.');
        } catch (AuthorizationException $e) {
            $this->addError('swap_replacement_employee_id', 'Acesso não autorizado.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('swap_' . $key, $messages[0]);
            }
        }
    }

    public function cancelShift($shiftId)
    {
        $shift = ShiftAssignment::with('employee')->findOrFail($shiftId);
        $this->scopeService()->authorizeShift(Auth::user(), $shift);

        $closedYear = (int) $shift->start_at_local->format('Y');
        $closedMonth = (int) $shift->start_at_local->format('n');
        if (ClosedPeriod::isClosed($closedYear, $closedMonth)) {
            session()->flash('message', sprintf('Não é permitido cancelar plantão em competência já fechada (%02d/%04d).', $closedMonth, $closedYear));

            return;
        }

        $shift->update([
            'status' => ShiftStatus::Cancelled,
            'reason' => 'Cancelado pela gestão',
        ]);
        session()->flash('message', 'Plantão cancelado.');
    }

    public function openCreateScheduleModal($initialTemplate = 'administrative')
    {
        $this->scopeService()->authorizeScheduleModels(Auth::user());
        $this->resetValidation();
        $this->reset('sched_description', 'sched_active', 'sched_tolerance', 'sched_daily_tolerance', 'apply_reason');
        $this->showApplication = (bool) $this->selected_employee_id;
        $this->template = $initialTemplate;
        $this->updateTemplateDefaults();
        $this->apply_effective_from = Carbon::today()->format('Y-m-d');
        $this->apply_effective_until = '';
        $this->apply_employee_ids = $this->selected_employee_id ? [(int) $this->selected_employee_id] : [];
        $this->showScheduleModal = true;
    }

    public function setShiftTurn(bool $night): void
    {
        $this->p12_is_night = $night;
        $this->p12_start_time = $night ? '19:00' : '07:00';
        $this->p12_end_time = $night ? '07:00' : '19:00';
        if (in_array($this->sched_name, ['Plantão 12x36 Diurno', 'Plantão 12x36 Noturno'], true)) {
            $this->sched_name = $night ? 'Plantão 12x36 Noturno' : 'Plantão 12x36 Diurno';
        }
    }

    public function updatedTemplate(): void
    {
        $this->resetValidation();
        $this->updateTemplateDefaults();
    }

    protected function updateTemplateDefaults()
    {
        $today = Carbon::today()->format('Y-m-d');
        match ($this->template) {
            'administrative' => (function () {
                $this->sched_name = 'Jornada Administrativa 40h';
                $this->admin_days = [1, 2, 3, 4, 5];
                $this->admin_morning_start = '08:00';
                $this->admin_morning_end = '12:00';
                $this->admin_afternoon_start = '13:00';
                $this->admin_afternoon_end = '17:00';
            })(),
            'continuous' => (function () {
                $this->sched_name = 'Horário Corrido 30h';
                $this->cont_days = [1, 2, 3, 4, 5];
                $this->cont_start_time = '07:00';
                $this->cont_end_time = '13:00';
                $this->cont_break_minutes = 15;
                $this->cont_deduct_break = false;
            })(),
            'shift_12h' => (function () use ($today) {
                $this->sched_name = 'Plantão 12x36 Diurno';
                $this->p12_start_time = '07:00';
                $this->p12_end_time = '19:00';
                $this->p12_break_minutes = 60;
                $this->p12_anchor_date = $today;
                $this->p12_is_night = false;
            })(),
            'shift_24h' => (function () use ($today) {
                $this->sched_name = 'Plantão 24x72';
                $this->p24_start_time = '07:00';
                $this->p24_end_time = '07:00';
                $this->p24_break_minutes = 120;
                $this->p24_anchor_date = $today;
            })(),
            'flexible_12h' => (function () use ($today) {
                $this->sched_name = 'Plantonista Flexível 12x36';
                $this->flex_day_start = '07:00';
                $this->flex_day_end = '19:00';
                $this->flex_night_start = '19:00';
                $this->flex_night_end = '07:00';
                $this->flex_break_minutes = 60;
                $this->flex_anchor_date = $today;
                $this->flex_auto_detect = true;
            })(),
            default => null,
        };
    }

    protected function templateData(): array
    {
        return match ($this->template) {
            'administrative' => [
                'days' => array_map('intval', (array) $this->admin_days),
                'morning_start' => $this->admin_morning_start,
                'morning_end' => $this->admin_morning_end,
                'afternoon_start' => $this->admin_afternoon_start,
                'afternoon_end' => $this->admin_afternoon_end,
            ],
            'continuous' => [
                'days' => array_map('intval', (array) $this->cont_days),
                'start_time' => $this->cont_start_time,
                'end_time' => $this->cont_end_time,
                'break_minutes' => (int) $this->cont_break_minutes,
                'deduct_break' => (bool) $this->cont_deduct_break,
            ],
            'shift_12h' => [
                'start_time' => $this->p12_start_time,
                'end_time' => $this->p12_end_time,
                'break_minutes' => (int) $this->p12_break_minutes,
                'is_night_shift' => (bool) $this->p12_is_night,
                'anchor_date' => $this->p12_anchor_date ?: Carbon::today()->format('Y-m-d'),
            ],
            'shift_24h' => [
                'start_time' => $this->p24_start_time,
                'end_time' => $this->p24_end_time,
                'break_minutes' => (int) $this->p24_break_minutes,
                'anchor_date' => $this->p24_anchor_date ?: Carbon::today()->format('Y-m-d'),
            ],
            'flexible_12h' => [
                'day_start_time' => $this->flex_day_start,
                'day_end_time' => $this->flex_day_end,
                'night_start_time' => $this->flex_night_start,
                'night_end_time' => $this->flex_night_end,
                'break_minutes' => (int) $this->flex_break_minutes,
                'anchor_date' => $this->flex_anchor_date ?: Carbon::today()->format('Y-m-d'),
                'auto_detect_turn' => (bool) $this->flex_auto_detect,
            ],
            default => [],
        };

    }

    public function getPreviewDataProperty(): ?array
    {
        $data = $this->templateData();
        foreach ($data as $key => $value) {
            if (str_contains($key, 'start') || str_contains($key, 'end')) {
                if (! is_string($value) || ! preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d$/', $value)) {
                    return null;
                }
            }
        }
        if (isset($data['anchor_date']) && ! Carbon::canBeCreatedFromFormat($data['anchor_date'], 'Y-m-d')) {
            return null;
        }

        return app(ConfigureWorkScheduleAction::class)->preview($this->template, $data, (int) $this->year, (int) $this->month);
    }

    public function saveSchedule(): void
    {
        $this->scopeService()->authorizeScheduleModels(Auth::user());
        $this->validate([
            'template' => 'required|in:administrative,continuous,shift_12h,shift_24h,flexible_12h',
            'sched_name' => 'required|string|min:3|max:150',
            'sched_tolerance' => 'nullable|integer|between:0,30',
            'sched_daily_tolerance' => 'nullable|integer|between:0,60',
            'apply_employee_ids' => 'array|exists:employees,id',
            'apply_employee_ids.*' => 'integer',
            'apply_effective_from' => 'nullable|date',
            'apply_effective_until' => 'nullable|date|after_or_equal:apply_effective_from',
        ], [
            'sched_tolerance.*' => 'Use de 0 a 30 minutos por marcação.',
            'sched_daily_tolerance.*' => 'Use de 0 a 60 minutos por dia.',
            'apply_effective_until.after_or_equal' => 'O fim deve ser igual ou posterior ao início da vigência.',
        ]);

        $rules = match ($this->template) {
            'administrative' => ['admin_days.*' => 'integer|between:0,6|distinct'],
            'continuous' => ['cont_days.*' => 'integer|between:0,6|distinct', 'cont_break_minutes' => 'nullable|integer|between:0,120'],
            'shift_12h' => ['p12_break_minutes' => 'required|integer|between:0,120', 'p12_anchor_date' => 'required|date'],
            'shift_24h' => ['p24_break_minutes' => 'required|integer|between:0,240', 'p24_anchor_date' => 'required|date'],
            'flexible_12h' => ['flex_break_minutes' => 'required|integer|between:0,120', 'flex_anchor_date' => 'required|date'],
        };
        $this->validate($rules);

        if (! $this->previewData) {
            $this->addError('template', 'Confira os horários e a data do ciclo.');

            return;
        }

        $action = app(ConfigureWorkScheduleAction::class);
        $data = $this->templateData() + [
            'name' => $this->sched_name,
            'description' => $this->sched_description ?: null,
            'active' => (bool) $this->sched_active,
            'tolerance_minutes' => (int) $this->sched_tolerance,
            'daily_tolerance_minutes' => (int) $this->sched_daily_tolerance,
        ];
        $actor = Auth::user();

        try {
            $schedule = match ($this->template) {
                'administrative' => $action->createAdministrative($data, $actor),
                'continuous' => $action->createContinuous($data, $actor),
                'shift_12h' => $action->createShift12h($data, $actor),
                'shift_24h' => $action->createShift24h($data, $actor),
                'flexible_12h' => $action->createFlexible12h($data, $actor),
            };

            // Aplicação opcional a colaboradores
            $appliedInfo = '';
            if (! empty($this->apply_employee_ids) && ! empty($this->apply_effective_from)) {
                $res = $action->applyToEmployees(
                    schedule: $schedule,
                    employeeIds: array_map('intval', (array) $this->apply_employee_ids),
                    effectiveFrom: $this->apply_effective_from,
                    effectiveUntil: $this->apply_effective_until ?: null,
                    reason: $this->apply_reason ?: 'Atribuição cadastral de escala',
                    actor: Auth::user(),
                );

                $appliedInfo = sprintf(' Escala atribuída com sucesso a %d colaborador(es).', $res['applied_count']);
                if (! empty($res['errors'])) {
                    $appliedInfo .= ' Avisos: ' . implode('; ', $res['errors']);
                }
            }

            $this->showScheduleModal = false;
            $this->activeTab = 'schedules';
            session()->flash('message', "Escala '{$schedule->name}' configurada com sucesso!{$appliedInfo}");
        } catch (AuthorizationException $e) {
            $this->addError('sched_name', 'Acesso não autorizado.');
        } catch (ValidationException $e) {
            $this->addError('template', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            report($e);
            $this->addError('sched_name', 'Não foi possível salvar a escala. Tente novamente.');
        }
    }

    public function with(): array
    {
        $user = Auth::user();
        $isManager = $user->role === UserRole::Manager;

        $this->scopeService()->authorizeSchedules($user);
        $this->scopeService()->validateShiftFilters($user, $this->selectedSectorIdOrNull(), $this->selectedEmployeeIdOrNull());

        $canManageModels = $this->scopeService()->canManageScheduleModels($user);
        $sectors = $this->activeTab !== 'schedules'
            ? $this->scopeService()->managedSectorsQuery($user)->orderBy('name')->get()
            : collect();

        $employees = new Collection;
        $applying = $this->showScheduleModal && $canManageModels && ($this->showApplication || $this->apply_employee_ids);
        if ($this->activeTab !== 'schedules' || $this->showAssignModal || $this->showGenerateModal || $applying) {
            $employeesQuery = Employee::with('user:id,name')->orderByDesc('id');
            if ($this->selected_sector_id) {
                $employeesQuery->where('sector_id', $this->selected_sector_id);
            } elseif ($isManager) {
                $employeesQuery->whereIn('sector_id', $this->scopeService()->managedSectorIds($user));
            }
            if ($this->showAssignModal) {
                $employeesQuery->with('sector:id,name');
            }
            $employees = $employeesQuery->get()->keyBy('id');
        }

        $startOfMonth = Carbon::createFromDate($this->year, $this->month, 1)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        // Modelos ativos para os modais (lista pequena e global).
        $workSchedules = collect();

        $shifts = collect();
        $conflictReport = null;
        $schedules = collect();
        $linkedCounts = collect();
        $assignments = collect();

        if ($this->activeTab === 'shifts') {
            // Carregar plantões do período
            $shiftsQuery = ShiftAssignment::with(['employee.user:id,name', 'workSchedule'])
                ->forPeriod($startOfMonth, $endOfMonth)
                ->orderBy('start_at_local', 'asc');

            if ($this->selected_employee_id) {
                $shiftsQuery->where('employee_id', $this->selected_employee_id);
            } elseif ($this->selected_sector_id || $isManager) {
                $shiftsQuery->whereIn('employee_id', $employees->pluck('id'));
            }

            $shifts = $isManager && $employees->isEmpty() ? collect() : $shiftsQuery->get();

            $priorRests = [];
            $shiftAlerts = [];
            $shiftsByEmployee = $shifts->groupBy('employee_id');
            foreach ($shiftsByEmployee as $empId => $empShifts) {
                $sorted = $empShifts->where('is_day_off', false)->sortBy('start_at_utc')->values();
                for ($i = 0; $i < $sorted->count(); $i++) {
                    $curr = $sorted[$i];
                    if ($i > 0) {
                        $prev = $sorted[$i - 1];
                        $diffH = round($prev->end_at_utc->diffInMinutes($curr->start_at_utc, false) / 60, 1);
                        $priorRests[$curr->id] = $diffH;
                        if ($diffH < 0) {
                            $shiftAlerts[$curr->id][] = 'Sobreposição com plantão anterior';
                        } elseif ($diffH < 36 && ($curr->isFlexible() || $curr->shift_type === ShiftType::Shift12x36)) {
                            $shiftAlerts[$curr->id][] = sprintf('Descanso insuficiente (%sh < 36h)', $diffH);
                        }
                    }
                    if ($curr->isFlexible() && $curr->recognized_turn === FlexibleShiftService::TURN_PENDING) {
                        $shiftAlerts[$curr->id][] = 'Turno pendente de conferência';
                    }
                }
            }

            // Validação de conflitos quando um colaborador específico está selecionado
            if ($this->selected_employee_id) {
                $selectedEmp = $employees->get($this->selected_employee_id);
                if ($selectedEmp) {
                    $this->scopeService()->authorizeEmployee($user, $selectedEmp);
                    $conflictReport = app(ValidateShiftConflictsAction::class)->execute($selectedEmp, $shifts);
                }
            }
        } else {
            $priorRests = [];
            $shiftAlerts = [];
        }

        if ($this->activeTab === 'schedules') {
            // Visão 1: horários cadastrados (todos os modelos, inclusive sem atribuição)
            $schedulesQuery = WorkSchedule::orderBy('name');
            if (trim($this->scheduleSearch) !== '') {
                $schedulesQuery->where('name', 'like', '%'.trim($this->scheduleSearch).'%');
            }
            $schedules = $schedulesQuery->get();

            $linkedCounts = WorkScheduleAssignment::query()
                ->selectRaw('work_schedule_id, COUNT(DISTINCT employee_id) as total')
                ->whereIn('work_schedule_id', $schedules->pluck('id'))
                ->groupBy('work_schedule_id')
                ->pluck('total', 'work_schedule_id');
        }

        if ($this->activeTab === 'assignments') {
            // Visão 2: servidores e jornadas (atribuições versionadas com escopo)
            $assignmentsQuery = WorkScheduleAssignment::with(['employee.user:id,name', 'employee.sector:id,name', 'workSchedule'])
                ->orderBy('effective_from', 'desc');

            if ($this->selected_employee_id) {
                $assignmentsQuery->where('employee_id', $this->selected_employee_id);
            } elseif ($this->selected_sector_id) {
                $assignmentsQuery->whereHas('employee', function ($q) {
                    $q->where('sector_id', $this->selected_sector_id);
                });
            } elseif ($isManager) {
                $managedIds = $sectors->pluck('id');
                $assignmentsQuery->whereHas('employee', function ($q) use ($managedIds) {
                    $q->whereIn('sector_id', $managedIds);
                });
            }

            $assignments = $isManager && $sectors->isEmpty() ? collect() : $assignmentsQuery->get();
        }

        if ($this->showAssignModal || $this->showGenerateModal) {
            $workSchedules = $this->activeTab === 'schedules' && trim($this->scheduleSearch) === ''
                ? $schedules->where('active', true)
                : WorkSchedule::where('active', true)->orderBy('name')->get();
        }

        $cyclicSchedules = $this->showGenerateModal
            ? $workSchedules->filter(fn ($schedule) => in_array($schedule->modality, self::CYCLIC_MODALITIES, true))
            : collect();

        $checks = [];
        if ($this->showAssignModal) {
            $checks = $this->authorizationPreview($employees, $workSchedules->find($this->assign_schedule_id), $this->assign_employee_ids, $this->assign_effective_from);
        } elseif ($applying) {
            $modality = match ($this->template) {
                'shift_12h' => WorkScheduleModality::TwelveByThirtySix,
                'flexible_12h' => WorkScheduleModality::FlexibleTwelveByThirtySix,
                'shift_24h' => WorkScheduleModality::TwentyFourBySeventyTwo,
                default => null,
            };
            $draft = new WorkSchedule(['name' => $this->sched_name, 'modality' => $modality]);
            $checks = $this->authorizationPreview($employees, $draft, $this->apply_employee_ids, $this->apply_effective_from);
        }

        return [
            'checks' => $checks,
            'canManageModels' => $canManageModels,
            'applying' => $applying,
            'sectors' => $sectors,
            'employees' => $employees,
            'shifts' => $shifts,
            'conflictReport' => $conflictReport,
            'workSchedules' => $workSchedules,
            'cyclicSchedules' => $cyclicSchedules,
            'schedules' => $schedules,
            'linkedCounts' => $linkedCounts,
            'assignments' => $assignments,
            'monthName' => $startOfMonth->translatedFormat('F'),
            'priorRests' => $priorRests,
            'shiftAlerts' => $shiftAlerts,
        ];
    }
};
?>

<div class="max-w-7xl mx-auto py-2 sm:py-6 px-2 sm:px-6 lg:px-8 space-y-6">
    <!-- CABEÇALHO -->
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <h2 class="text-xl sm:text-2xl font-bold text-slate-900">Escalas e plantões</h2>
                <p class="text-xs sm:text-sm text-slate-500 mt-0.5">Crie modelos, atribua vigências e programe plantões.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if($canManageModels)
                <button wire:click="openCreateScheduleModal" class="inline-flex items-center justify-center px-4 py-2 bg-slate-900 text-white rounded-xl hover:bg-slate-800 text-sm font-semibold shadow-sm transition min-h-[44px]">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" /></svg>
                    Nova escala
                </button>
                @endif
                <button wire:click="openGenerateModal" class="inline-flex items-center justify-center px-4 py-2 bg-indigo-600 text-white rounded-xl hover:bg-indigo-700 text-sm font-semibold shadow-sm transition min-h-[44px]">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
                    Gerar plantões
                </button>
            </div>
        </div>

        @if (session()->has('message'))
            <div class="mt-4 rounded-xl bg-emerald-50 border border-emerald-200 p-3 text-emerald-800 text-sm font-medium">
                {{ session('message') }}
            </div>
        @endif

        <!-- ABAS DO MÓDULO -->
        <div class="mt-6 pt-5 border-t border-slate-100">
            <div role="tablist" aria-label="Visões de escalas" class="grid grid-cols-3 gap-2 p-1 bg-slate-100 rounded-xl">
                <button type="button" role="tab" aria-selected="{{ $activeTab === 'schedules' ? 'true' : 'false' }}" wire:click="switchTab('schedules')" class="min-h-[44px] px-2 py-2 rounded-lg text-xs sm:text-sm font-bold transition {{ $activeTab === 'schedules' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    Horários
                </button>
                <button type="button" role="tab" aria-selected="{{ $activeTab === 'assignments' ? 'true' : 'false' }}" wire:click="switchTab('assignments')" class="min-h-[44px] px-2 py-2 rounded-lg text-xs sm:text-sm font-bold transition {{ $activeTab === 'assignments' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    Servidores
                </button>
                <button type="button" role="tab" aria-selected="{{ $activeTab === 'shifts' ? 'true' : 'false' }}" wire:click="switchTab('shifts')" class="min-h-[44px] px-2 py-2 rounded-lg text-xs sm:text-sm font-bold transition {{ $activeTab === 'shifts' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    Plantões
                </button>
            </div>
        </div>

        @if($activeTab === 'schedules')
        <!-- BUSCA DE HORÁRIOS -->
        <div class="mt-4">
            <label class="block text-xs font-semibold text-slate-600 uppercase mb-1" for="schedule-search">Buscar horário</label>
            <input id="schedule-search" type="text" wire:model.live.debounce.300ms="scheduleSearch" placeholder="Buscar por nome do horário..." class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500">
        </div>
        @else
        <!-- BARRA DE FILTROS E COMPETÊNCIA -->
        <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-4 gap-3 items-end">
            <div>
                <label class="block text-xs font-semibold text-slate-600 uppercase mb-1">Setor</label>
                <select wire:model.live="selected_sector_id" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500">
                    <option value="">Todos os Setores</option>
                    @foreach($sectors as $sec)
                        <option value="{{ $sec->id }}">{{ $sec->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-600 uppercase mb-1">Servidor</label>
                <select wire:model.live="selected_employee_id" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500">
                    <option value="">Todos da equipe</option>
                    @foreach($employees as $emp)
                        <option value="{{ $emp->id }}">{{ $emp->user->name ?? 'Colaborador #'.$emp->id }}</option>
                    @endforeach
                </select>
            </div>

            @if($activeTab === 'shifts')
            <div class="sm:col-span-1 lg:col-span-2 flex items-center justify-between sm:justify-end gap-2">
                <button wire:click="previousMonth" class="px-3 py-2 border border-slate-300 rounded-xl hover:bg-slate-50 text-xs font-semibold text-slate-700 min-h-[44px]">
                    ← Anterior
                </button>
                <span class="text-sm font-bold text-slate-800 capitalize font-mono">
                    {{ $monthName }} / {{ $year }}
                </span>
                <button wire:click="nextMonth" class="px-3 py-2 border border-slate-300 rounded-xl hover:bg-slate-50 text-xs font-semibold text-slate-700 min-h-[44px]">
                    Próximo →
                </button>
            </div>
            @endif
        </div>
        @endif
    </div>

    <!-- RELATÓRIO DE CONFLITOS E AUDITORIA (QUANDO HOUVER) -->
    @if($conflictReport && ($conflictReport['has_critical_conflicts'] || count($conflictReport['warnings']) > 0))
        <div class="rounded-2xl border p-4 space-y-2 {{ $conflictReport['has_critical_conflicts'] ? 'bg-rose-50 border-rose-200 text-rose-900' : 'bg-amber-50 border-amber-200 text-amber-900' }}">
            <h4 class="text-xs font-bold uppercase tracking-wider flex items-center gap-1.5">
                <svg class="w-4 h-4 {{ $conflictReport['has_critical_conflicts'] ? 'text-rose-600' : 'text-amber-600' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
                Auditoria de Escalas e Conflitos Detectados
            </h4>
            @foreach($conflictReport['conflicts'] as $c)
                <p class="text-xs text-rose-800 font-medium">• <strong>Conflito Crítico:</strong> {{ $c['message'] }}</p>
            @endforeach
            @foreach($conflictReport['warnings'] as $w)
                <p class="text-xs text-amber-800">• <strong>Alerta:</strong> {{ $w['message'] }}</p>
            @endforeach
        </div>
    @endif

    <!-- VISÃO 1: HORÁRIOS CADASTRADOS -->
    @if($activeTab === 'schedules')
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-4 sm:px-6 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
            <h3 class="text-sm font-bold text-slate-800">
                Horários Cadastrados ({{ $schedules->count() }})
            </h3>
        </div>

        <!-- Desktop: tabela compacta -->
        <div class="overflow-x-auto hidden md:block">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-bold text-slate-500 uppercase tracking-wider">Horário / Modalidade</th>
                        <th class="px-4 py-3 text-left text-xs font-bold text-slate-500 uppercase tracking-wider">Dias e Horários</th>
                        <th class="px-4 py-3 text-right text-xs font-bold text-slate-500 uppercase tracking-wider">Carga Diária</th>
                        <th class="px-4 py-3 text-right text-xs font-bold text-slate-500 uppercase tracking-wider">Carga Semanal</th>
                        <th class="px-4 py-3 text-center text-xs font-bold text-slate-500 uppercase tracking-wider">Servidores</th>
                        <th class="px-4 py-3 text-center text-xs font-bold text-slate-500 uppercase tracking-wider">Situação</th>
                        <th class="px-4 py-3 text-right text-xs font-bold text-slate-500 uppercase tracking-wider">Ações</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-slate-100">
                    @forelse($schedules as $schedule)
                        <tr wire:key="schedule-{{ $schedule->id }}" class="hover:bg-slate-50/80 transition">
                            <td class="px-4 py-3">
                                <div class="text-sm font-bold text-slate-900">{{ $schedule->name }}</div>
                                <div class="text-xs text-slate-500">{{ $schedule->modality?->label() ?? 'Semanal' }}</div>
                            </td>
                            <td class="px-4 py-3 text-xs text-slate-600">{{ $this->scheduleDaysSummary($schedule) }}</td>
                            <td class="px-4 py-3 text-right text-xs font-mono font-bold text-slate-800">{{ $this->formatShortMinutes($schedule->expected_daily_minutes) }}</td>
                            <td class="px-4 py-3 text-right text-xs font-mono font-bold text-slate-800">{{ $this->formatShortMinutes($schedule->calculateWeeklyMinutes()) }}</td>
                            <td class="px-4 py-3 text-center text-xs font-bold text-slate-700">{{ $linkedCounts[$schedule->id] ?? 0 }}</td>
                            <td class="px-4 py-3 text-center">
                                @if($schedule->active)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">Ativo</span>
                                @else
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-slate-100 text-slate-600 border border-slate-200">Inativo</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right text-xs font-medium space-x-2">
                                <button wire:click="openViewSchedule({{ $schedule->id }})" class="text-slate-600 hover:text-slate-900 font-semibold cursor-pointer min-h-[44px]">Ver</button>
                                @if($schedule->active)
                                    <button wire:click="openAssignModal({{ $schedule->id }})" class="text-indigo-600 hover:text-indigo-900 font-semibold cursor-pointer min-h-[44px]">Atribuir</button>
                                @endif
                                @if($canManageModels)
                                    <button wire:click="openDeactivateModal({{ $schedule->id }})" class="text-rose-600 hover:text-rose-900 cursor-pointer min-h-[44px]">{{ $schedule->active ? 'Desativar' : 'Reativar' }}</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-12 text-center text-sm text-slate-500">
                                Nenhum horário cadastrado.<br>
                                @if($canManageModels)
                                    <button wire:click="openCreateScheduleModal" class="mt-2 text-indigo-600 hover:text-indigo-800 font-semibold">Cadastrar o primeiro horário.</button>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Mobile: lista de cartões -->
        <div class="md:hidden divide-y divide-slate-100">
            @forelse($schedules as $schedule)
                <div wire:key="schedule-card-{{ $schedule->id }}" class="p-4 space-y-2">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="text-sm font-bold text-slate-900">{{ $schedule->name }}</div>
                            <div class="text-xs text-slate-500">{{ $schedule->modality?->label() ?? 'Semanal' }}</div>
                        </div>
                        @if($schedule->active)
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">Ativo</span>
                        @else
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-slate-100 text-slate-600 border border-slate-200">Inativo</span>
                        @endif
                    </div>
                    <div class="text-xs text-slate-600">{{ $this->scheduleDaysSummary($schedule) }}</div>
                    <div class="flex flex-wrap items-center gap-3 text-xs text-slate-500">
                        <span>Diária: <strong class="font-mono text-slate-800">{{ $this->formatShortMinutes($schedule->expected_daily_minutes) }}</strong></span>
                        <span>Semanal: <strong class="font-mono text-slate-800">{{ $this->formatShortMinutes($schedule->calculateWeeklyMinutes()) }}</strong></span>
                        <span>Servidores: <strong class="text-slate-800">{{ $linkedCounts[$schedule->id] ?? 0 }}</strong></span>
                    </div>
                    <div class="flex flex-wrap gap-2 pt-1">
                        <button wire:click="openViewSchedule({{ $schedule->id }})" class="px-3 py-2 border border-slate-300 rounded-xl text-xs font-semibold text-slate-700 min-h-[44px]">Ver</button>
                        @if($schedule->active)
                            <button wire:click="openAssignModal({{ $schedule->id }})" class="px-3 py-2 bg-indigo-600 text-white rounded-xl text-xs font-semibold min-h-[44px]">Atribuir</button>
                        @endif
                        @if($canManageModels)
                            <button wire:click="openDeactivateModal({{ $schedule->id }})" class="px-3 py-2 border border-rose-300 text-rose-700 rounded-xl text-xs font-semibold min-h-[44px]">{{ $schedule->active ? 'Desativar' : 'Reativar' }}</button>
                        @endif
                    </div>
                </div>
            @empty
                <div class="p-8 text-center text-sm text-slate-500">
                    <svg class="w-8 h-8 mx-auto text-slate-300" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    <p class="mt-2 font-semibold text-slate-700">Nenhum horário cadastrado.</p>
                    <p class="text-xs mt-1">Cadastre o primeiro horário para começar a organizar as jornadas.</p>
                    @if($canManageModels)
                        <button wire:click="openCreateScheduleModal" class="mt-3 px-4 py-2 bg-indigo-600 text-white rounded-xl text-xs font-semibold min-h-[44px]">Cadastrar horário</button>
                    @endif
                </div>
            @endforelse
        </div>
    </div>
    @endif

    <!-- VISÃO 2: SERVIDORES E JORNADAS -->
    @if($activeTab === 'assignments')
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-4 sm:px-6 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
            <h3 class="text-sm font-bold text-slate-800">
                Servidores e Jornadas ({{ $assignments->count() }} vínculos)
            </h3>
            <button wire:click="openAssignModal" class="inline-flex items-center justify-center px-3 py-2 bg-indigo-600 text-white rounded-xl hover:bg-indigo-700 text-xs font-semibold min-h-[44px]">
                Atribuir Horário
            </button>
        </div>

        <!-- Desktop: tabela compacta -->
        <div class="overflow-x-auto hidden md:block">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-bold text-slate-500 uppercase tracking-wider">Servidor / Setor</th>
                        <th class="px-4 py-3 text-left text-xs font-bold text-slate-500 uppercase tracking-wider">Horário Atribuído</th>
                        <th class="px-4 py-3 text-left text-xs font-bold text-slate-500 uppercase tracking-wider">Vigência</th>
                        <th class="px-4 py-3 text-center text-xs font-bold text-slate-500 uppercase tracking-wider">Situação</th>
                        <th class="px-4 py-3 text-right text-xs font-bold text-slate-500 uppercase tracking-wider">Ações</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-slate-100">
                    @forelse($assignments as $assignment)
                        <tr wire:key="assignment-{{ $assignment->id }}" class="hover:bg-slate-50/80 transition">
                            <td class="px-4 py-3">
                                <div class="text-sm font-bold text-slate-900">{{ $assignment->employee->user->name ?? 'Colaborador #'.$assignment->employee_id }}</div>
                                <div class="text-xs text-slate-500">{{ $assignment->employee->sector->name ?? 'Sem setor' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="text-sm font-semibold text-slate-800">{{ $assignment->workSchedule?->name ?? 'Horário removido' }}</div>
                                <div class="text-xs text-slate-500">{{ $assignment->workSchedule?->modality?->label() ?? '' }}</div>
                            </td>
                            <td class="px-4 py-3 text-xs font-mono text-slate-700 whitespace-nowrap">
                                {{ $assignment->effective_from->format('d/m/Y') }} → {{ $assignment->effective_until?->format('d/m/Y') ?? 'em aberto' }}
                            </td>
                            <td class="px-4 py-3 text-center">
                                @php $assignmentStatus = $this->assignmentStatus($assignment); @endphp
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold {{ $assignmentStatus === 'Atual' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : ($assignmentStatus === 'Futura' ? 'bg-sky-50 text-sky-700 border border-sky-200' : 'bg-slate-100 text-slate-600 border border-slate-200') }}">{{ $assignmentStatus }}</span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right text-xs font-medium space-x-2">
                                <button wire:click="openAssignModal(null, {{ $assignment->employee_id }})" class="text-indigo-600 hover:text-indigo-900 font-semibold cursor-pointer min-h-[44px]">Nova vigência</button>
                                @if($this->assignmentStatus($assignment) !== 'Encerrada')
                                    <button wire:click="openEndAssignmentModal({{ $assignment->id }})" class="text-rose-600 hover:text-rose-900 cursor-pointer min-h-[44px]">Encerrar</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-12 text-center text-sm text-slate-500">
                                Nenhum servidor com horário atribuído para o filtro.<br>
                                <button wire:click="openAssignModal" class="mt-2 text-indigo-600 hover:text-indigo-800 font-semibold">Atribuir o primeiro horário.</button>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Mobile: lista de cartões -->
        <div class="md:hidden divide-y divide-slate-100">
            @forelse($assignments as $assignment)
                <div wire:key="assignment-card-{{ $assignment->id }}" class="p-4 space-y-2">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="text-sm font-bold text-slate-900">{{ $assignment->employee->user->name ?? 'Colaborador #'.$assignment->employee_id }}</div>
                            <div class="text-xs text-slate-500">{{ $assignment->employee->sector->name ?? 'Sem setor' }}</div>
                        </div>
                        @php $assignmentStatus = $this->assignmentStatus($assignment); @endphp
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold {{ $assignmentStatus === 'Atual' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : ($assignmentStatus === 'Futura' ? 'bg-sky-50 text-sky-700 border border-sky-200' : 'bg-slate-100 text-slate-600 border border-slate-200') }}">{{ $assignmentStatus }}</span>
                    </div>
                    <div class="text-xs text-slate-700"><strong>{{ $assignment->workSchedule?->name ?? 'Horário removido' }}</strong></div>
                    <div class="text-xs font-mono text-slate-500">{{ $assignment->effective_from->format('d/m/Y') }} → {{ $assignment->effective_until?->format('d/m/Y') ?? 'em aberto' }}</div>
                    <div class="flex flex-wrap gap-2 pt-1">
                        <button wire:click="openAssignModal(null, {{ $assignment->employee_id }})" class="px-3 py-2 bg-indigo-600 text-white rounded-xl text-xs font-semibold min-h-[44px]">Nova vigência</button>
                        @if($assignmentStatus !== 'Encerrada')
                            <button wire:click="openEndAssignmentModal({{ $assignment->id }})" class="px-3 py-2 border border-rose-300 text-rose-700 rounded-xl text-xs font-semibold min-h-[44px]">Encerrar</button>
                        @endif
                    </div>
                </div>
            @empty
                <div class="p-8 text-center text-sm text-slate-500">
                    <svg class="w-8 h-8 mx-auto text-slate-300" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-8 0m8 0a4 4 0 01-8 0m8 0v.01" /></svg>
                    <p class="mt-2 font-semibold text-slate-700">Nenhum servidor com horário atribuído.</p>
                    <p class="text-xs mt-1">Atribua um horário cadastrado para organizar a jornada de cada servidor.</p>
                    <button wire:click="openAssignModal" class="mt-3 px-4 py-2 bg-indigo-600 text-white rounded-xl text-xs font-semibold min-h-[44px]">Atribuir horário</button>
                </div>
            @endforelse
        </div>
    </div>
    @endif

    <!-- VISÃO 3: PLANTÕES DO MÊS -->
    @if($activeTab === 'shifts')
    <!-- LISTAGEM OPERACIONAL DE PLANTÕES (DESKTOP E MOBILE) -->
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-4 sm:px-6 py-4 border-b border-slate-100 flex items-center justify-between">
            <h3 class="text-sm font-bold text-slate-800">
                Plantões e folgas ({{ $shifts->count() }} registros)
            </h3>
            <span class="text-xs text-slate-400">Horários locais</span>
        </div>

        <div class="overflow-x-auto">
            <table class="block w-full lg:table divide-y divide-slate-200">
                <thead class="hidden lg:table-header-group bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Servidor</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Período Programado</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Tipo & Escala</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Status & Origem</th>
                        <th class="px-4 py-3 text-right text-xs font-semibold text-slate-500 uppercase tracking-wider">Ações</th>
                    </tr>
                </thead>
                <tbody class="block lg:table-row-group bg-white divide-y divide-slate-100">
                    @forelse($shifts as $shift)
                        <tr wire:key="shift-{{ $shift->id }}" class="block lg:table-row p-3 lg:p-0 hover:bg-slate-50/80 transition {{ $shift->is_day_off ? 'bg-slate-50/40 text-slate-400' : '' }}">
                            <td class="block lg:table-cell py-1 lg:px-3 lg:py-3 wrap-anywhere">
                                <div class="text-sm font-bold text-slate-900">{{ $shift->employee->user->name ?? 'Colaborador #'.$shift->employee_id }}</div>
                                <div class="text-xs text-slate-500">{{ $shift->employee->job_title ?? 'Servidor Público' }}</div>
                            </td>
                            <td class="block lg:table-cell py-1 lg:px-3 lg:py-3 wrap-anywhere">
                                @if($shift->is_day_off)
                                    <div class="text-xs font-semibold text-slate-500">{{ $shift->start_at_local->format('d/m/Y') }} — Folga</div>
                                @else
                                    <div class="text-sm font-bold text-slate-800 font-mono">
                                        {{ $shift->start_at_local->format('d/m H:i') }} → {{ $shift->end_at_local->format('d/m H:i') }}
                                    </div>
                                    <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500 mt-0.5">
                                        <span class="font-mono">{{ $shift->durationInHours() }}h totais</span>
                                        <span>· Carga {{ $this->formatShortMinutes($shift->expected_work_minutes) }}</span>
                                        @if($shift->is_night_shift)
                                            <span class="inline-flex items-center px-1.5 py-0.2 rounded text-[10px] font-semibold bg-slate-800 text-slate-100">Noturno</span>
                                        @endif
                                        @if($shift->crosses_midnight)
                                            <span class="inline-flex items-center px-1.5 py-0.2 rounded text-[10px] font-semibold bg-indigo-50 text-indigo-700">Dia seguinte</span>
                                        @endif
                                        @if($shift->isFlexible())
                                            <span class="inline-flex items-center px-1.5 py-0.2 rounded text-[10px] font-semibold {{ $shift->turnBadgeClasses() }}">
                                                Turno: {{ $shift->recognizedTurnLabel() }}
                                            </span>
                                        @endif
                                    </div>
                                    @if(isset($priorRests[$shift->id]))
                                        <div class="text-[10px] text-slate-500 mt-0.5 font-mono">
                                            Descanso anterior: <strong>{{ $priorRests[$shift->id] }}h</strong>
                                        </div>
                                    @endif
                                    @if(!empty($shiftAlerts[$shift->id]))
                                        <div class="mt-1 flex flex-wrap gap-1">
                                            @foreach($shiftAlerts[$shift->id] as $alertMsg)
                                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-rose-50 text-rose-700 border border-rose-200">
                                                    ⚠️ {{ $alertMsg }}
                                                </span>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if($shift->notes)
                                        <div class="text-[10px] text-slate-400 truncate max-w-xs mt-0.5" title="{{ $shift->notes }}">{{ $shift->notes }}</div>
                                    @endif
                                @endif
                            </td>
                            <td class="block lg:table-cell py-1 lg:px-3 lg:py-3 wrap-anywhere">
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $shift->is_day_off ? 'bg-slate-100 text-slate-600' : 'bg-indigo-50 text-indigo-700 border border-indigo-200' }}">
                                    {{ $shift->shift_type->label() }}
                                </span>
                                <div class="text-xs text-slate-500 mt-0.5">{{ $shift->workSchedule?->name ?? 'Escala não vinculada' }}</div>
                            </td>
                            <td class="block lg:table-cell py-1 lg:px-3 lg:py-3 wrap-anywhere">
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold {{ match($shift->status) {
                                    ShiftStatus::Scheduled => 'bg-sky-50 text-sky-700 border border-sky-200',
                                    ShiftStatus::Confirmed => 'bg-emerald-50 text-emerald-700 border border-emerald-200',
                                    ShiftStatus::Swapped => 'bg-purple-50 text-purple-700 border border-purple-200',
                                    ShiftStatus::Cancelled => 'bg-rose-50 text-rose-700 border border-rose-200',
                                    default => 'bg-slate-100 text-slate-700'
                                } }}">
                                    {{ $shift->status->label() }}
                                </span>
                                <div class="text-[11px] text-slate-400 mt-0.5">{{ $shift->origin->label() }}</div>
                            </td>
                            <td class="block lg:table-cell py-1 lg:px-3 lg:py-3 wrap-anywhere lg:text-right text-xs font-medium space-x-3">
                                @if(!$shift->is_day_off && $shift->status->isActive())
                                    <button wire:click="openEditModal({{ $shift->id }})" class="text-indigo-600 hover:text-indigo-900 font-semibold min-h-10 cursor-pointer">Editar</button>
                                    <button wire:click="openSwapModal({{ $shift->id }})" class="text-purple-600 hover:text-purple-900 font-semibold min-h-10 cursor-pointer">Permutar</button>
                                    <button wire:confirm="Cancelar este plantão?" wire:click="cancelShift({{ $shift->id }})" class="text-rose-600 hover:text-rose-900 min-h-10 cursor-pointer">Cancelar</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-12 text-center text-sm text-slate-500">
                                <p class="font-semibold text-slate-700">Nenhum plantão gerado nesta competência.</p>
                                <p class="text-xs mt-1">Horários fixos (administrativo e corrido) são apurados pela atribuição vigente e não precisam de plantões. Gere ciclos apenas para escalas 12×36, 24×72 ou 6×1.</p>
                                <button wire:click="openGenerateModal" class="mt-2 text-indigo-600 hover:text-indigo-800 font-semibold min-h-[44px]">Gerar ciclo de plantões.</button>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @endif

    <!-- MODAL DE GERAÇÃO DE CICLO -->
    @if($showGenerateModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showGenerateModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-xl bg-white rounded-2xl p-6 shadow-2xl text-left space-y-4">
                <h3 class="text-lg font-bold text-slate-900 border-b pb-2">Gerar plantões</h3>
                <form wire:submit="generateCyclicShifts" class="space-y-4">
                    @if($errors->any())
                        <p role="alert" class="text-sm text-rose-700">{{ $errors->first() }}</p>
                    @endif
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Servidor</label>
                        <select wire:model="gen_employee_id" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white" required>
                            <option value="">Selecione um servidor</option>
                            @foreach($employees as $emp)
                                <option value="{{ $emp->id }}">{{ $emp->user->name ?? 'Colaborador #'.$emp->id }} ({{ $emp->job_title }})</option>
                            @endforeach
                        </select>
                        @error('gen_employee_id') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Modelo de Escala</label>
                        <select wire:model.live="gen_schedule_id" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white" required>
                            <option value="">Selecione a escala</option>
                            @foreach($cyclicSchedules as $ws)
                                <option value="{{ $ws->id }}">{{ $ws->name }} ({{ $ws->modality?->label() ?? 'Semanal' }})</option>
                            @endforeach
                        </select>
                        @error('gen_schedule_id') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                        @if($cycle = $cyclicSchedules->firstWhere('id', $gen_schedule_id))
                            <div class="mt-2 rounded-xl bg-indigo-50 p-3 text-sm text-indigo-950">
                                <p class="font-semibold">{{ $this->scheduleDaysSummary($cycle) }}</p>
                                <p class="text-xs mt-1">Carga diária de {{ $this->formatShortMinutes($cycle->expected_daily_minutes) }} · {{ $this->formatShortMinutes($cycle->calculateWeeklyMinutes()) }} por semana em média</p>
                                @if($cycle->modality?->requiresSpecialAuthorization())
                                    <p class="text-xs mt-1">A geração depende de autorização normativa vigente.</p>
                                @endif
                                @if(!empty($cycle->cycle_data['anchor_date']))
                                    <button type="button" wire:click="$set('gen_anchor_date', @js($cycle->cycle_data['anchor_date']))" class="mt-2 text-xs text-indigo-700 font-semibold">Usar referência do modelo · {{ $cycle->cycle_data['anchor_date'] }}</button>
                                @endif
                            </div>
                        @else
                            <p class="text-xs mt-1 text-slate-500">Horários fixos usam a vigência atribuída.</p>
                        @endif
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Dia de referência</label>
                            <input type="date" wire:model="gen_anchor_date" class="block w-full px-2.5 py-2 text-xs border border-slate-300 rounded-xl font-mono" required>
                            @error('gen_anchor_date') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Gerar de</label>
                            <input type="date" wire:model="gen_start_date" class="block w-full px-2.5 py-2 text-xs border border-slate-300 rounded-xl font-mono" required>
                            @error('gen_start_date') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Até</label>
                            <input type="date" wire:model="gen_end_date" class="block w-full px-2.5 py-2 text-xs border border-slate-300 rounded-xl font-mono" required>
                            @error('gen_end_date') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <p class="text-xs text-slate-600">Use como referência um dia de trabalho do ciclo. Para um único dia, use a mesma data nos dois limites.</p>
                    <div class="flex items-center gap-2 pt-1">
                        <input type="checkbox" id="gen_off" wire:model="gen_include_off_days" class="rounded text-indigo-600 focus:ring-indigo-500">
                        <label for="gen_off" class="text-xs text-slate-700">Registrar folgas no calendário</label>
                    </div>

                    <div class="pt-4 border-t flex justify-end gap-2">
                        <button type="button" wire:click="$set('showGenerateModal', false)" class="px-4 py-2 border rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancelar</button>
                        <button type="submit" class="px-4 py-2 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700 shadow-sm">Gerar plantões</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    <!-- MODAL DE EDIÇÃO DE PLANTÃO -->
    @if($showEditModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showEditModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-lg bg-white rounded-2xl p-6 shadow-2xl text-left space-y-4">
                <h3 class="text-lg font-bold text-slate-900 border-b pb-2">Editar plantão previsto</h3>
                <form wire:submit="updateShift" class="space-y-4">
                    <p class="text-sm text-slate-600">A alteração vale apenas para este plantão. Para a virada de dia, informe a data da saída.</p>
                    @if($errors->any())
                        <p role="alert" class="text-sm text-rose-700">{{ $errors->first() }}</p>
                    @endif
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Início Local</label>
                            <input type="datetime-local" wire:model="edit_start_datetime" class="block w-full px-2.5 py-2 text-xs border border-slate-300 rounded-xl font-mono" required>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Término Local</label>
                            <input type="datetime-local" wire:model="edit_end_datetime" class="block w-full px-2.5 py-2 text-xs border border-slate-300 rounded-xl font-mono" required>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Intervalo Previsto (minutos)</label>
                        <input type="number" wire:model="edit_break_minutes" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl font-mono" required>
                    </div>
                    @if($is_editing_flexible)
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Turno Reconhecido / Classificação</label>
                        <select wire:model="edit_recognized_turn" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white">
                            <option value="undefined">A definir (Projeção do Ciclo)</option>
                            <option value="day">Diurno (07:00 às 19:00)</option>
                            <option value="night">Noturno (19:00 às 07:00 do dia seguinte)</option>
                            <option value="pending">Pendente de Classificação</option>
                        </select>
                        <span class="text-[10px] text-slate-500 mt-1 block">Permite à gestão de RH resolver ambiguidades e registrar alterações autorizadas com auditoria.</span>
                    </div>
                    @endif
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Justificativa da Alteração</label>
                        <textarea wire:model="edit_reason" rows="3" placeholder="Informe o motivo administrativo da mudança de horário" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl" required></textarea>
                    </div>
                    <div class="pt-4 border-t flex justify-end gap-2">
                        <button type="button" wire:click="$set('showEditModal', false)" class="px-4 py-2 border rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancelar</button>
                        <button type="submit" class="px-4 py-2 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700">Salvar Alteração</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    <!-- MODAL DE PERMUTA / TROCA -->
    @if($showSwapModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showSwapModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-lg bg-white rounded-2xl p-6 shadow-2xl text-left space-y-4">
                <h3 class="text-lg font-bold text-slate-900 border-b pb-2">Permutar plantão</h3>
                <form wire:submit="executeSwap" class="space-y-4">
                    @if($errors->any())
                        <p role="alert" class="text-sm text-rose-700">{{ $errors->first() }}</p>
                    @endif
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Servidor substituto</label>
                        <select wire:model="swap_replacement_employee_id" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white" required>
                            <option value="">Selecione o substituto</option>
                            @foreach($employees as $emp)
                                <option value="{{ $emp->id }}">{{ $emp->user->name ?? 'Colaborador #'.$emp->id }}</option>
                            @endforeach
                        </select>
                        @error('swap_replacement_employee_id') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 uppercase mb-1">Motivo da permuta</label>
                        <textarea wire:model="swap_reason" rows="3" placeholder="Descreva o requerimento formal de permuta assinado entre os colaboradores" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl" required></textarea>
                        @error('swap_reason') <span class="text-rose-500 text-xs">{{ $message }}</span> @enderror
                    </div>
                    <div class="pt-4 border-t flex justify-end gap-2">
                        <button type="button" wire:click="$set('showSwapModal', false)" class="px-4 py-2 border rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancelar</button>
                        <button type="submit" class="px-4 py-2 bg-purple-600 text-white rounded-xl text-sm font-semibold hover:bg-purple-700">Autorizar Troca</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    @if($showScheduleModal && $canManageModels)
    @php
        $plantao = in_array($template, ['shift_12h', 'shift_24h', 'flexible_12h'], true);
        $group = $plantao ? 'shift_12h' : $template;
        $prefix = match ($template) {
            'shift_12h' => 'p12', 'shift_24h' => 'p24', 'flexible_12h' => 'flex',
            'continuous' => 'cont', default => 'admin',
        };
        $days = $template === 'continuous' ? $cont_days : $admin_days;
        $week = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 0 => 'Dom'];
        $times = match ($template) {
            'administrative' => ['admin_morning_start' => 'Entrada', 'admin_morning_end' => 'Pausa', 'admin_afternoon_start' => 'Retorno', 'admin_afternoon_end' => 'Saída'],
            'flexible_12h' => ['flex_day_start' => 'Entrada diurna', 'flex_day_end' => 'Saída diurna', 'flex_night_start' => 'Entrada noturna', 'flex_night_end' => 'Saída noturna'],
            default => [$prefix.'_start_time' => 'Entrada', $prefix.'_end_time' => 'Saída'],
        };
        $preview = $this->previewData;
        $advancedError = $errors->hasAny(['sched_description', 'sched_tolerance', 'sched_daily_tolerance', 'sched_active', 'flex_auto_detect']);
    @endphp
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="schedule-heading">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showScheduleModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-2 sm:p-4">
            <form wire:submit="saveSchedule" novalidate class="relative w-full min-w-0 max-w-2xl rounded-2xl bg-white shadow-2xl text-sm text-slate-700">
                <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3 sm:px-6">
                    <h3 id="schedule-heading" class="font-bold text-lg text-slate-900">Nova escala</h3>
                    <button type="button" wire:click="$set('showScheduleModal', false)" class="size-10 rounded-xl text-xl hover:bg-slate-100" aria-label="Fechar">×</button>
                </div>
                <div class="space-y-4 p-4 sm:px-6">
                    <div role="group" aria-label="Modalidade" class="grid grid-cols-3 gap-1 rounded-xl bg-slate-100 p-1">
                        @foreach(['administrative' => 'Administrativo', 'shift_12h' => 'Plantão', 'continuous' => 'Personalizado'] as $option => $label)
                            <button type="button" aria-pressed="{{ $group === $option ? 'true' : 'false' }}"
                                @if($group !== $option) wire:click="$set('template', '{{ $option }}')" @endif
                                class="min-h-11 rounded-lg text-xs sm:text-sm font-semibold wrap-anywhere {{ $group === $option ? 'bg-white text-indigo-700 shadow-xs' : 'text-slate-600 hover:bg-slate-50' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    @if($plantao)
                        <label class="block font-semibold">Ciclo e turno
                            <select wire:model.live="template" class="block w-full mt-1 rounded-xl border border-slate-300 p-2.5 font-normal">
                                <option value="shift_12h">12×36 fixo</option>
                                <option value="flexible_12h">12×36 flexível · diurno e noturno</option>
                                <option value="shift_24h">24×72 · autorização específica</option>
                            </select>
                        </label>
                        @if($template === 'shift_24h')
                            <p class="rounded-xl bg-amber-50 p-3 text-xs text-amber-900">Atribuir e gerar plantões 24×72 exige regime compatível e perfil vigente que autorize esse ciclo. O perfil CLT padrão não autoriza 24×72.</p>
                        @elseif($template === 'shift_12h')
                            <div class="flex flex-wrap gap-2">
                                <button type="button" wire:click="setShiftTurn(false)" class="min-h-10 flex-1 rounded-xl border border-indigo-200 text-xs font-semibold text-indigo-700 hover:bg-indigo-50">Diurno · 07h–19h</button>
                                <button type="button" wire:click="setShiftTurn(true)" class="min-h-10 flex-1 rounded-xl border border-indigo-200 text-xs font-semibold text-indigo-700 hover:bg-indigo-50">Noturno · 19h–07h</button>
                            </div>
                        @endif
                    @else
                        <fieldset wire:key="week-{{ $prefix }}">
                            <legend class="font-semibold">{{ $template === 'continuous' ? 'Horário corrido' : 'Dois períodos' }}</legend>
                            <div class="flex items-center justify-between text-xs">
                                <span>Dias de trabalho</span>
                                <button type="button" wire:click="$set('{{ $prefix }}_days', [1,2,3,4,5])" class="min-h-9 font-semibold text-indigo-700">Segunda a sexta</button>
                            </div>
                            <div class="grid grid-cols-7 gap-1">
                                @foreach($week as $number => $day)
                                    <label class="cursor-pointer">
                                        <input class="peer sr-only" type="checkbox" wire:model.live="{{ $prefix }}_days" value="{{ $number }}">
                                        <span class="grid min-h-11 place-items-center rounded-lg border border-slate-200 text-xs font-semibold peer-focus-visible:ring-2 peer-checked:bg-indigo-600 peer-checked:text-white">{{ $day }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif
                    <div wire:key="hours-{{ $template }}" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        @foreach($times as $field => $label)
                            <label class="min-w-0 text-xs font-semibold {{ count($times) === 2 ? 'sm:col-span-2' : '' }}">{{ $label }}
                                <input type="time" wire:model.live="{{ $field }}" required class="mt-1 block w-full min-w-0 rounded-xl border border-slate-300 px-2 py-2 text-sm font-normal">
                            </label>
                        @endforeach
                        @if($template !== 'administrative')
                            <label class="min-w-0 text-xs font-semibold sm:col-span-2">Intervalo (min)
                                <input type="number" wire:model.live.debounce.300ms="{{ $prefix }}_break_minutes" min="0" max="{{ $template === 'shift_24h' ? 240 : 120 }}" class="mt-1 block w-full rounded-xl border border-slate-300 p-2 text-sm font-normal">
                            </label>
                            @if($plantao)
                                <label class="min-w-0 text-xs font-semibold sm:col-span-2">Primeiro plantão
                                    <input type="date" wire:model.live="{{ $prefix }}_anchor_date" required class="mt-1 block w-full min-w-0 rounded-xl border border-slate-300 p-2 text-sm font-normal">
                                </label>
                                @if($template === 'shift_12h')
                                    <label class="col-span-full flex items-center gap-2"><input type="checkbox" wire:model.live="p12_is_night"> Turno noturno com saída no dia seguinte</label>
                                @endif
                            @else
                                <label class="flex items-center gap-2 text-xs sm:col-span-2"><input type="checkbox" wire:model.live="cont_deduct_break"> Descontar intervalo da carga</label>
                            @endif
                        @endif
                    </div>
                    @foreach(['template', 'admin_days.*', 'cont_days.*', $prefix.'_break_minutes', $prefix.'_anchor_date'] as $field)
                        @error($field) <p role="alert" class="text-sm text-rose-700">{{ $message }}</p> @enderror
                    @endforeach
                    @if($preview)
                        <section aria-live="polite" class="rounded-xl bg-indigo-50 p-3 text-xs text-indigo-950 space-y-2">
                            <p class="font-semibold">
                                @if($plantao)
                                    {{ $template === 'shift_24h' ? '24×72 · 72h de descanso' : '12×36 · 36h de descanso' }}
                                    @if($template === 'flexible_12h')
                                        · {{ $flex_day_start }} às {{ $flex_day_end }} ou {{ $flex_night_start }} às {{ $flex_night_end }} do dia seguinte
                                    @else
                                        · {{ $template === 'shift_24h' ? $p24_start_time : $p12_start_time }} às {{ $template === 'shift_24h' ? $p24_end_time : $p12_end_time }} {{ $preview['crosses_midnight'] ? 'do dia seguinte' : '' }}
                                    @endif
                                @else
                                    {{ implode(', ', array_intersect_key($week, array_flip($days))) ?: 'Sem dias selecionados' }} ·
                                    {{ $template === 'administrative' ? "$admin_morning_start às $admin_morning_end e $admin_afternoon_start às $admin_afternoon_end" : "$cont_start_time às $cont_end_time" }}
                                @endif
                            </p>
                            <dl class="grid grid-cols-3 gap-2">
                                <div><dt>Carga Diária</dt><dd class="text-base font-bold">{{ $preview['daily_formatted'] }}</dd></div>
                                <div><dt>Carga Semanal{{ $plantao ? ' média' : '' }}</dt><dd class="text-base font-bold">{{ $preview['weekly_formatted'] }}</dd></div>
                                <div><dt>Previsto no Mês Real</dt><dd class="text-base font-bold">{{ $preview['monthly_expected_formatted'] }}</dd></div>
                            </dl>
                            <p>{{ sprintf('%02d/%04d', $month, $year) }} · {{ $preview['work_days_count'] }} dias previstos{{ $plantao ? ' · Carga nominal menos o intervalo' : '' }}</p>
                        </section>
                    @else
                        <p class="text-xs text-slate-500">Complete os horários para calcular a carga.</p>
                    @endif
                    <label class="block font-semibold">Nome da escala
                        <input type="text" wire:model="sched_name" class="mt-1 block w-full rounded-xl border border-slate-300 p-2 font-normal" required>
                    </label>
                    @error('sched_name') <p role="alert" class="text-rose-700">{{ $message }}</p> @enderror
                    <details wire:key="advanced-{{ (int) $advancedError }}" wire:ignore.self @if($advancedError) open @endif class="rounded-xl border border-slate-200 p-3">
                        <summary class="cursor-pointer font-semibold">Configurações avançadas{{ ! $sched_active ? ' · Inativa' : '' }}</summary>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <label class="sm:col-span-2">Descrição
                                <input type="text" wire:model="sched_description" class="mt-1 block w-full rounded-xl border border-slate-300 p-2">
                            </label>
                            <label>Tolerância por marcação (min)
                                <input type="number" wire:model="sched_tolerance" min="0" max="30" class="mt-1 block w-full rounded-xl border border-slate-300 p-2">
                                @error('sched_tolerance') <span class="text-xs text-rose-700">{{ $message }}</span> @enderror
                            </label>
                            <label>Tolerância diária (min)
                                <input type="number" wire:model="sched_daily_tolerance" min="0" max="60" class="mt-1 block w-full rounded-xl border border-slate-300 p-2">
                                @error('sched_daily_tolerance') <span class="text-xs text-rose-700">{{ $message }}</span> @enderror
                            </label>
                            <label class="flex items-center gap-2"><input type="checkbox" wire:model.live="sched_active"> Escala ativa</label>
                            @if($template === 'flexible_12h')
                                <label class="flex items-center gap-2"><input type="checkbox" wire:model="flex_auto_detect"> Reconhecer turno pelas marcações</label>
                            @endif
                        </div>
                    </details>
                    @if(!$applying)
                        <button type="button" wire:click="$set('showApplication', true)" class="font-semibold text-indigo-700 min-h-10">+ Atribuir a servidores agora (opcional)</button>
                    @else
                        <fieldset class="space-y-3">
                            <legend class="font-semibold">Atribuir a servidores ({{ count($apply_employee_ids) }})</legend>
                            <p class="text-xs">Deixe a lista sem seleção para criar apenas o modelo. Uma nova vigência mantém o histórico da anterior.</p>
                            <div class="max-h-40 overflow-y-auto rounded-xl border border-slate-200 divide-y divide-slate-100">
                                @forelse($employees as $emp)
                                    <label class="flex items-center gap-2 p-2 text-xs min-h-10 wrap-anywhere">
                                        <input type="checkbox" wire:model.live="apply_employee_ids" value="{{ $emp->id }}">
                                        {{ $emp->user?->name }} · {{ $emp->registration_number }}
                                    </label>
                                @empty
                                    <p class="p-2">Nenhum servidor encontrado.</p>
                                @endforelse
                            </div>
                            @error('apply_employee_ids') <span class="text-xs text-rose-700">{{ $message }}</span> @enderror
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label>Início da vigência
                                    <input type="date" wire:model.live="apply_effective_from" class="block w-full rounded-xl border border-slate-300 p-2">
                                    @error('apply_effective_from') <span class="text-xs text-rose-700">{{ $message }}</span> @enderror
                                </label>
                                <label>Fim (opcional)
                                    <input type="date" wire:model="apply_effective_until" class="block w-full rounded-xl border border-slate-300 p-2">
                                    @error('apply_effective_until') <span class="text-xs text-rose-700">{{ $message }}</span> @enderror
                                </label>
                            </div>
                            <x-admin.schedule-authorization :checks="$checks" />
                        </fieldset>
                    @endif
                </div>
                <div class="flex justify-end gap-2 border-t border-slate-100 p-4">
                    <button type="button" wire:click="$set('showScheduleModal', false)" class="min-h-11 rounded-xl border px-4 font-semibold">Cancelar</button>
                    <button type="submit" class="min-h-11 rounded-xl bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700">{{ $apply_employee_ids ? 'Criar e atribuir' : 'Criar escala' }}</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    <!-- MODAL DE VISUALIZAÇÃO DE HORÁRIO -->
    @if($showViewScheduleModal)
    @php $viewingSchedule = $schedules->firstWhere('id', $viewing_schedule_id); @endphp
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Detalhes do horário">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showViewScheduleModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-lg bg-white rounded-2xl p-4 sm:p-6 shadow-xl text-left space-y-4 max-h-[92vh] overflow-y-auto">
                <h3 class="text-lg font-bold text-slate-900 border-b pb-2">Detalhes do Horário</h3>
                @if($viewingSchedule)
                    <div class="space-y-3 text-sm">
                        <div>
                            <div class="text-xs font-bold text-slate-500 uppercase">Nome</div>
                            <div class="font-bold text-slate-900">{{ $viewingSchedule->name }}</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-slate-500 uppercase">Modalidade</div>
                            <div class="text-slate-700">{{ $viewingSchedule->modality?->label() ?? 'Semanal' }}</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-slate-500 uppercase">Dias e horários</div>
                            <div class="text-slate-700">{{ $this->scheduleDaysSummary($viewingSchedule) }}</div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div class="bg-slate-50 rounded-xl p-3 border border-slate-200">
                                <div class="text-[11px] text-slate-500 uppercase font-semibold">Carga diária</div>
                                <div class="font-mono font-bold text-slate-900">{{ $this->formatShortMinutes($viewingSchedule->expected_daily_minutes) }}</div>
                            </div>
                            <div class="bg-slate-50 rounded-xl p-3 border border-slate-200">
                                <div class="text-[11px] text-slate-500 uppercase font-semibold">Carga semanal</div>
                                <div class="font-mono font-bold text-slate-900">{{ $this->formatShortMinutes($viewingSchedule->calculateWeeklyMinutes()) }}</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 text-xs">
                            <span class="font-bold text-slate-500 uppercase">Situação:</span>
                            @if($viewingSchedule->active)
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">Ativo</span>
                            @else
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-slate-100 text-slate-600 border border-slate-200">Inativo</span>
                            @endif
                            <span class="text-slate-500">{{ $linkedCounts[$viewingSchedule->id] ?? 0 }} servidor(es) vinculado(s)</span>
                        </div>
                    </div>
                    <div class="pt-4 border-t flex flex-wrap justify-end gap-2">
                        <button type="button" wire:click="$set('showViewScheduleModal', false)" class="px-4 py-2 border border-slate-300 rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50 min-h-[44px]">Fechar</button>
                        @if($viewingSchedule->active)
                            <button type="button" wire:click="openAssignModal({{ $viewingSchedule->id }})" class="px-4 py-2 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700 min-h-[44px]">Atribuir a servidores</button>
                        @endif
                    </div>
                @else
                    <p class="text-sm text-slate-500">Horário não encontrado.</p>
                @endif
            </div>
        </div>
    </div>
    @endif

    <!-- MODAL DE ATRIBUIÇÃO DE HORÁRIO -->
    @if($showAssignModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Atribuir horário">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showAssignModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-lg bg-white rounded-2xl p-4 sm:p-6 shadow-xl text-left space-y-4 max-h-[92vh] overflow-y-auto">
                <h3 class="text-lg font-bold text-slate-900 border-b pb-2">Atribuir Horário</h3>
                <form wire:submit="assignSchedule" class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1" for="assign-schedule">Horário *</label>
                        <select id="assign-schedule" wire:model.live="assign_schedule_id" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500" required>
                            <option value="">Selecione o horário</option>
                            @foreach($workSchedules as $ws)
                                <option value="{{ $ws->id }}">{{ $ws->name }} ({{ $ws->modality?->label() ?? 'Semanal' }})</option>
                            @endforeach
                        </select>
                        @error('assign_schedule_id') <span class="text-xs font-semibold text-rose-600 mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <span class="block text-xs font-bold text-slate-700 mb-1">Servidores *</span>
                        <div class="max-h-40 overflow-y-auto border border-slate-200 rounded-xl bg-white p-2 divide-y divide-slate-100">
                            @forelse($employees as $emp)
                            <label class="flex items-center gap-2 py-1.5 px-1.5 hover:bg-slate-50 rounded-lg text-xs cursor-pointer min-h-[44px]">
                                <input type="checkbox" wire:model.live="assign_employee_ids" value="{{ $emp->id }}" class="rounded text-indigo-600 focus:ring-indigo-500">
                                <span class="font-medium text-slate-800">{{ $emp->user->name ?? 'Colaborador #'.$emp->id }}</span>
                                <span class="text-[10px] text-slate-400">{{ $emp->sector->name ?? '' }}</span>
                            </label>
                            @empty
                            <div class="text-xs text-slate-400 p-2">Nenhum servidor encontrado para o filtro.</div>
                            @endforelse
                        </div>
                        @error('assign_employee_ids') <span class="text-xs font-semibold text-rose-600 mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <x-admin.schedule-authorization :checks="$checks" />
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1" for="assign-from">Início da vigência *</label>
                            <input id="assign-from" type="date" wire:model.live="assign_effective_from" class="block w-full px-2.5 py-2 text-xs font-mono border border-slate-300 rounded-xl focus:ring-2 focus:ring-indigo-500" required>
                            @error('assign_effective_from') <span class="text-xs font-semibold text-rose-600 mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1" for="assign-until">Fim da vigência</label>
                            <input id="assign-until" type="date" wire:model="assign_effective_until" class="block w-full px-2.5 py-2 text-xs font-mono border border-slate-300 rounded-xl focus:ring-2 focus:ring-indigo-500">
                            @error('assign_effective_until') <span class="text-xs font-semibold text-rose-600 mt-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1" for="assign-reason">Motivo *</label>
                        <input id="assign-reason" type="text" wire:model="assign_reason" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl focus:ring-2 focus:ring-indigo-500" required>
                        @error('assign_reason') <span class="text-xs font-semibold text-rose-600 mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div class="pt-4 border-t flex justify-end gap-2">
                        <button type="button" wire:click="$set('showAssignModal', false)" class="px-4 py-2 border border-slate-300 rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50 min-h-[44px]">Cancelar</button>
                        <button type="submit" class="px-4 py-2 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700 min-h-[44px]">Atribuir</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    <!-- MODAL DE DESATIVAÇÃO / REATIVAÇÃO -->
    @if($showDeactivateModal)
    @php $deactivatingSchedule = $schedules->firstWhere('id', $deactivating_schedule_id); @endphp
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Confirmar alteração de situação">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showDeactivateModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-md bg-white rounded-2xl p-4 sm:p-6 shadow-xl text-left space-y-4 max-h-[92vh] overflow-y-auto">
                <h3 class="text-lg font-bold text-slate-900">{{ $deactivatingSchedule?->active ? 'Desativar horário' : 'Reativar horário' }}</h3>
                @if($deactivatingSchedule)
                    <p class="text-sm text-slate-600">Deseja {{ $deactivatingSchedule->active ? 'desativar' : 'reativar' }} o horário <strong>{{ $deactivatingSchedule->name }}</strong>? O histórico de atribuições será preservado.</p>
                    @error('deactivating_schedule_id') <span class="text-xs font-semibold text-rose-600 block">{{ $message }}</span> @enderror
                    <div class="pt-2 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showDeactivateModal', false)" class="px-4 py-2 border border-slate-300 rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50 min-h-[44px]">Cancelar</button>
                        <button type="button" wire:click="toggleScheduleActive" class="px-4 py-2 {{ $deactivatingSchedule->active ? 'bg-red-600 hover:bg-red-700' : 'bg-emerald-600 hover:bg-emerald-700' }} text-white rounded-xl text-sm font-semibold min-h-[44px]">Confirmar</button>
                    </div>
                @endif
            </div>
        </div>
    </div>
    @endif

    <!-- MODAL DE ENCERRAMENTO DE VIGÊNCIA -->
    @if($showEndAssignmentModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Encerrar vigência">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showEndAssignmentModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-md bg-white rounded-2xl p-4 sm:p-6 shadow-xl text-left space-y-4 max-h-[92vh] overflow-y-auto">
                <h3 class="text-lg font-bold text-slate-900 border-b pb-2">Encerrar Vigência</h3>
                <form wire:submit="endAssignment" class="space-y-4">
                    <p class="text-sm text-slate-600">Informe a data final da vigência. O registro histórico será preservado e novas atribuições poderão ser criadas em seguida.</p>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1" for="end-until">Data final *</label>
                        <input id="end-until" type="date" wire:model="end_effective_until" class="block w-full px-2.5 py-2 text-xs font-mono border border-slate-300 rounded-xl focus:ring-2 focus:ring-indigo-500" required>
                        @error('end_effective_until') <span class="text-xs font-semibold text-rose-600 mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div class="pt-4 border-t flex justify-end gap-2">
                        <button type="button" wire:click="$set('showEndAssignmentModal', false)" class="px-4 py-2 border border-slate-300 rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50 min-h-[44px]">Cancelar</button>
                        <button type="submit" class="px-4 py-2 bg-red-600 text-white rounded-xl text-sm font-semibold hover:bg-red-700 min-h-[44px]">Encerrar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif
</div>
