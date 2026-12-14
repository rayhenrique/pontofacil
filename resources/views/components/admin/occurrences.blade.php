<?php

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\DTOs\CalculatedJourney;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\OccurrencePreviewService;
use App\Domain\PTRP\Services\OccurrenceQueryService;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

new #[Layout('layouts.app')] #[Title('Ocorrências Administrativas')] class extends Component
{
    use WithFileUploads;
    use WithPagination;

    // Filtros da listagem
    public string $search = '';

    public string $competence = '';

    public string $sectorId = '';

    public string $modalityFilter = 'all';

    public string $statusFilter = 'all';

    // Drawer de cadastro / edição / substituição (sem modais aninhados)
    public bool $showFormModal = false;

    #[Locked]
    public string $formMode = 'create';

    #[Locked]
    public ?string $editingId = null;

    #[Locked]
    public ?int $editingVersion = null;

    #[Locked]
    public ?string $replacesId = null;

    #[Locked]
    public bool $canEditContent = true;

    #[Locked]
    public string $commandKey = '';

    public string $employeeSearch = '';

    public ?int $selectedEmployeeId = null;

    public string $selectedEmployeeLabel = '';

    public string $formGroup = 'vacation';

    public string $formSubtype = 'vacation';

    public string $formFrom = '';

    public string $formUntil = '';

    public string $formStart = '';

    public string $formEnd = '';

    public string $formSource = '';

    public string $formReason = '';

    public string $formAct = '';

    public string $editMotivation = '';

    public $formAttachment = null;

    public ?array $previewResult = null;

    public ?string $previewError = null;

    public ?string $formError = null;

    // Drawer de detalhes e transições administrativas
    public bool $showDetailModal = false;

    #[Locked]
    public ?string $detailId = null;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $detailData = null;

    public string $pendingAction = '';

    public string $actionMotivation = '';

    #[Locked]
    public string $actionCommandKey = '';

    public ?string $detailError = null;

    public ?string $flashSuccess = null;

    public function boot(): void
    {
        abort_unless((bool) config('occurrences.ui_enabled', false), 404);
        $this->authorize('manageTreatments', User::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCompetence(): void
    {
        $this->resetPage();
    }

    public function updatedSectorId(): void
    {
        $this->resetPage();
    }

    public function updatedModalityFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function setQuickStatus(string $status): void
    {
        $this->statusFilter = $status;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->competence = '';
        $this->sectorId = '';
        $this->modalityFilter = 'all';
        $this->statusFilter = 'all';
        $this->resetPage();
    }

    public function openCreateModal(): void
    {
        $this->resetFormState();
        $this->formMode = 'create';
        $this->commandKey = (string) Str::ulid();
        $this->showDetailModal = false;
        $this->showFormModal = true;
    }

    public function openEditModal(string $id): void
    {
        $this->resetFormState();
        try {
            $detail = app(OccurrenceQueryService::class)->inspectDetail(Auth::user(), $id);
        } catch (AuthorizationException) {
            abort(403, 'Acesso não autorizado a esta ocorrência.');
        }

        if (! $detail['can_edit']) {
            $this->detailError = 'Apenas ocorrências pendentes podem ser editadas.';

            return;
        }

        $this->formMode = 'edit';
        $this->editingId = $detail['id'];
        $this->editingVersion = (int) $detail['version'];
        $this->canEditContent = (bool) $detail['can_edit_content'];
        $this->selectedEmployeeId = (int) $detail['employee_id'];
        $this->selectedEmployeeLabel = sprintf('%s (%s)', $detail['employee_name'], $detail['registration_number']);
        $this->formGroup = (string) $detail['group'];
        $this->formSubtype = (string) $detail['subtype'];
        $this->formFrom = (string) $detail['start_date'];
        $this->formUntil = (string) $detail['end_date'];
        $this->formStart = (string) ($detail['starts_at_time'] ?? '');
        $this->formEnd = (string) ($detail['ends_at_time'] ?? '');
        $this->formSource = (string) ($detail['work_time_settlement_id'] ?? '');
        $this->commandKey = (string) Str::ulid();

        $this->showDetailModal = false;
        $this->showFormModal = true;
    }

    public function openReplaceModal(string $id): void
    {
        $this->resetFormState();
        try {
            $detail = app(OccurrenceQueryService::class)->inspectDetail(Auth::user(), $id);
        } catch (AuthorizationException) {
            abort(403, 'Acesso não autorizado a esta ocorrência.');
        }

        if (! $detail['can_replace']) {
            $this->detailError = 'Apenas ocorrências revogadas sem substituição podem ser substituídas.';

            return;
        }

        $this->formMode = 'replace';
        $this->replacesId = $detail['id'];
        $this->selectedEmployeeId = (int) $detail['employee_id'];
        $this->selectedEmployeeLabel = sprintf('%s (%s)', $detail['employee_name'], $detail['registration_number']);
        $this->formGroup = (string) $detail['group'];
        $this->formSubtype = (string) $detail['subtype'];
        $this->formFrom = (string) $detail['start_date'];
        $this->formUntil = (string) $detail['end_date'];
        $this->formStart = (string) ($detail['starts_at_time'] ?? '');
        $this->formEnd = (string) ($detail['ends_at_time'] ?? '');
        $this->commandKey = (string) Str::ulid();

        $this->showDetailModal = false;
        $this->showFormModal = true;
    }

    public function closeFormModal(): void
    {
        $this->showFormModal = false;
        $this->resetFormState();
    }

    public function selectEmployee(int $employeeId, string $label): void
    {
        if ($this->formMode !== 'create') {
            return;
        }
        $employee = Employee::with(['user:id,name', 'sector:id,name'])->findOrFail($employeeId);
        if (! app(SectorScopeService::class)->canManageEmployee(Auth::user(), $employee)) {
            abort(403, 'Acesso não autorizado a este servidor.');
        }

        $this->selectedEmployeeId = (int) $employee->id;
        $this->selectedEmployeeLabel = sprintf(
            '%s (%s)',
            $employee->user?->name ?? $label,
            $employee->registration_number ?? '—'
        );
        $this->employeeSearch = '';
        $this->formSource = '';
        $this->previewResult = null;
        $this->previewError = null;
    }

    public function clearSelectedEmployee(): void
    {
        if ($this->formMode !== 'create') {
            return;
        }
        $this->selectedEmployeeId = null;
        $this->selectedEmployeeLabel = '';
        $this->formSource = '';
        $this->previewResult = null;
        $this->previewError = null;
    }

    public function selectGroup(string $group): void
    {
        if ($this->formMode === 'edit') {
            return;
        }
        if (! isset(OccurrenceQueryService::GROUPS[$group])) {
            return;
        }
        $this->formGroup = $group;
        $this->formSubtype = OccurrenceQueryService::GROUPS[$group][0];
        $this->syncConditionalFields();
    }

    public function updatedFormSubtype(): void
    {
        $this->formGroup = OccurrenceQueryService::groupForSubtype($this->formSubtype);
        $this->syncConditionalFields();
    }

    public function updatedFormFrom(): void
    {
        if ($this->isSingleDaySubtype()) {
            $this->formUntil = $this->formFrom;
        }
        $this->previewResult = null;
    }

    public function updatedFormUntil(): void
    {
        $this->previewResult = null;
    }

    public function updatedFormStart(): void
    {
        $this->previewResult = null;
    }

    public function updatedFormEnd(): void
    {
        $this->previewResult = null;
    }

    public function updatedFormSource(): void
    {
        $this->previewResult = null;
    }

    public function simulatePreview(): void
    {
        $this->previewError = null;
        $this->previewResult = null;

        if (! $this->selectedEmployeeId) {
            $this->previewError = 'Selecione um servidor antes de simular o impacto.';

            return;
        }
        if ($this->formFrom === '') {
            $this->previewError = 'Informe a data inicial para simular o impacto.';

            return;
        }

        $until = $this->isSingleDaySubtype() ? $this->formFrom : ($this->formUntil ?: $this->formFrom);
        $start = ($this->formSubtype === 'partial_certificate' || ($this->formSubtype === 'compensatory_rest' && $this->formStart !== '' && $this->formEnd !== ''))
            ? $this->formStart
            : null;
        $end = $start !== null ? $this->formEnd : null;
        $source = $this->formSubtype === 'compensatory_rest' && $this->formSource !== '' ? $this->formSource : null;

        try {
            $raw = app(OccurrencePreviewService::class)->preview(
                actor: Auth::user(),
                employeeId: $this->selectedEmployeeId,
                type: $this->formSubtype,
                from: $this->formFrom,
                until: $until,
                start: $start,
                end: $end,
                source: $source,
            );

            $beforeTotal = 0;
            $scheduledTotal = 0;
            $workedTotal = 0;
            $justifiedTotal = 0;
            $balanceTotal = 0;
            $hasBalance = false;
            $warnings = [];
            foreach ($raw['days'] as $day) {
                $beforeTotal += (int) ($day['before'] ?? 0);
                $scheduledTotal += (int) ($day['scheduled'] ?? ($day['before'] ?? 0));
                $workedTotal += (int) ($day['worked'] ?? 0);
                $justifiedTotal += (int) ($day['justified'] ?? 0);
                if (array_key_exists('balance', $day) && $day['balance'] !== null) {
                    $balanceTotal += (int) $day['balance'];
                    $hasBalance = true;
                }
                foreach ($day['warnings'] ?? [] as $w) {
                    $warnings[$w] = true;
                }
            }

            $this->previewResult = [
                'competences' => $raw['competences'],
                'closed' => $raw['closed'],
                'days_count' => count($raw['days']),
                'days_sample' => array_slice($raw['days'], 0, 8),
                'before_formatted' => CalculatedJourney::formatMinutes($beforeTotal),
                'scheduled_formatted' => CalculatedJourney::formatMinutes($scheduledTotal),
                'worked_formatted' => CalculatedJourney::formatMinutes($workedTotal),
                'justified_formatted' => CalculatedJourney::formatMinutes($justifiedTotal),
                'balance_formatted' => $hasBalance ? CalculatedJourney::formatMinutes($balanceTotal, true) : 'Pendente',
                'warnings' => array_keys($warnings),
            ];
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (AuthorizationException) {
            abort(403, 'Acesso não autorizado para simular ocorrência deste servidor.');
        } catch (ValidationException $e) {
            $this->previewError = collect($e->errors())->flatten()->first() ?? 'Verifique os parâmetros informados.';
        } catch (\Throwable $e) {
            $this->previewError = $e->getMessage() ?: 'Não foi possível gerar a prévia de impacto.';
        }
    }

    public function saveOccurrence(): void
    {
        $this->formError = null;
        $this->flashSuccess = null;

        if (! $this->selectedEmployeeId) {
            $this->formError = 'Selecione um servidor para registrar a ocorrência.';

            return;
        }

        $until = $this->isSingleDaySubtype() ? $this->formFrom : $this->formUntil;
        $payload = [
            'type' => $this->formSubtype,
            'from' => $this->formFrom,
            'until' => $until,
        ];

        if ($this->formSubtype === 'partial_certificate') {
            $payload['start'] = $this->formStart;
            $payload['end'] = $this->formEnd;
        } elseif ($this->formSubtype === 'compensatory_rest') {
            $payload['source'] = $this->formSource;
            if ($this->formStart !== '' || $this->formEnd !== '') {
                $payload['start'] = $this->formStart;
                $payload['end'] = $this->formEnd;
            }
        }

        if ($this->formMode !== 'edit' || ($this->canEditContent && trim($this->formReason) !== '')) {
            $payload['reason'] = trim($this->formReason);
        }
        if (trim($this->formAct) !== '') {
            $payload['act'] = trim($this->formAct);
        }
        if ($this->formMode === 'replace' && $this->replacesId !== null) {
            $payload['replaces'] = $this->replacesId;
        }

        $attachment = ($this->formMode !== 'edit' || $this->canEditContent) ? $this->formAttachment : null;

        try {
            $service = app(EmployeeOccurrenceService::class);
            if ($this->formMode === 'edit' && $this->editingId !== null && $this->editingVersion !== null) {
                $saved = $service->updatePending(
                    actor: Auth::user(),
                    employeeId: $this->selectedEmployeeId,
                    id: $this->editingId,
                    version: $this->editingVersion,
                    key: $this->commandKey ?: (string) Str::ulid(),
                    motivation: trim($this->editMotivation),
                    data: $payload,
                    attachment: $attachment,
                );
                $this->flashSuccess = 'Ocorrência pendente atualizada com sucesso (versão '.$saved['version'].').';
            } else {
                $saved = $service->request(
                    actor: Auth::user(),
                    employeeId: $this->selectedEmployeeId,
                    key: $this->commandKey ?: (string) Str::ulid(),
                    data: $payload,
                    attachment: $attachment,
                );
                $this->flashSuccess = $this->formMode === 'replace'
                    ? 'Substituição registrada em pendência para análise.'
                    : 'Solicitação de ocorrência registrada em pendência.';
            }

            $this->showFormModal = false;
            $this->resetFormState();
            $this->openDetail($saved['id']);
        } catch (ValidationException $e) {
            $this->formError = collect($e->errors())->flatten()->first() ?? 'Confira os campos obrigatórios.';
        } catch (AuthorizationException) {
            $this->formError = 'Você não possui autorização para executar esta operação para o servidor selecionado.';
        } catch (\DomainException $e) {
            $this->formError = $e->getMessage();
        }
    }

    public function openDetail(string $id, string $initialAction = ''): void
    {
        $this->detailError = null;
        $this->pendingAction = '';
        $this->actionMotivation = '';
        $this->actionCommandKey = '';

        try {
            $this->detailData = app(OccurrenceQueryService::class)->inspectDetail(Auth::user(), $id);
        } catch (AuthorizationException) {
            abort(403, 'Acesso não autorizado a esta ocorrência.');
        }

        $this->detailId = $id;
        $this->showFormModal = false;
        $this->showDetailModal = true;

        if ($initialAction !== '') {
            $this->startAction($initialAction);
        }
    }

    public function closeDetailModal(): void
    {
        $this->showDetailModal = false;
        $this->detailId = null;
        $this->detailData = null;
        $this->pendingAction = '';
        $this->actionMotivation = '';
        $this->detailError = null;
    }

    public function startAction(string $action): void
    {
        if (! in_array($action, ['approve', 'reject', 'cancel', 'revoke'], true)) {
            return;
        }
        $this->detailError = null;
        $this->pendingAction = $action;
        $this->actionMotivation = '';
        $this->actionCommandKey = (string) Str::ulid();
    }

    public function cancelAction(): void
    {
        $this->pendingAction = '';
        $this->actionMotivation = '';
        $this->detailError = null;
    }

    public function executeAction(): void
    {
        $this->detailError = null;
        $this->flashSuccess = null;

        if (! $this->detailId || ! $this->detailData || ! in_array($this->pendingAction, ['approve', 'reject', 'cancel', 'revoke'], true)) {
            return;
        }

        $motivation = trim($this->actionMotivation);
        if ($motivation === '') {
            $this->detailError = 'Informe a motivação administrativa para confirmar a ação.';

            return;
        }

        try {
            $service = app(EmployeeOccurrenceService::class);
            $actor = Auth::user();
            $employeeId = (int) $this->detailData['employee_id'];
            $version = (int) $this->detailData['version'];
            $key = $this->actionCommandKey ?: (string) Str::ulid();

            match ($this->pendingAction) {
                'approve' => $service->approve($actor, $employeeId, $this->detailId, $version, $key, $motivation),
                'reject' => $service->reject($actor, $employeeId, $this->detailId, $version, $key, $motivation),
                'cancel' => $service->cancel($actor, $employeeId, $this->detailId, $version, $key, $motivation),
                'revoke' => $service->revoke($actor, $employeeId, $this->detailId, $version, $key, $motivation),
            };

            $this->flashSuccess = match ($this->pendingAction) {
                'approve' => 'Ocorrência aprovada e integrada à apuração.',
                'reject' => 'Solicitação recusada com registro auditado.',
                'cancel' => 'Solicitação pendente cancelada.',
                'revoke' => 'Ocorrência revogada com histórico preservado.',
            };

            $this->pendingAction = '';
            $this->actionMotivation = '';
            $this->detailData = app(OccurrenceQueryService::class)->inspectDetail($actor, $this->detailId);
        } catch (ValidationException $e) {
            $this->detailError = collect($e->errors())->flatten()->first() ?? 'Dados inválidos.';
        } catch (AuthorizationException) {
            $this->detailError = 'Segregação de funções ou escopo: você não tem autorização para concluir esta transição.';
        } catch (\DomainException $e) {
            $this->detailError = $e->getMessage();
        }
    }

    private function isSingleDaySubtype(): bool
    {
        return in_array($this->formSubtype, ['certificate', 'partial_certificate', 'compensatory_rest'], true);
    }

    private function syncConditionalFields(): void
    {
        if ($this->isSingleDaySubtype() && $this->formFrom !== '') {
            $this->formUntil = $this->formFrom;
        }
        if (! in_array($this->formSubtype, ['partial_certificate', 'compensatory_rest'], true)) {
            $this->formStart = '';
            $this->formEnd = '';
        }
        if ($this->formSubtype !== 'compensatory_rest') {
            $this->formSource = '';
        }
        $this->previewResult = null;
        $this->previewError = null;
    }

    private function resetFormState(): void
    {
        $this->formMode = 'create';
        $this->editingId = null;
        $this->editingVersion = null;
        $this->replacesId = null;
        $this->canEditContent = true;
        $this->commandKey = '';
        $this->employeeSearch = '';
        $this->selectedEmployeeId = null;
        $this->selectedEmployeeLabel = '';
        $this->formGroup = 'vacation';
        $this->formSubtype = 'vacation';
        $this->formFrom = '';
        $this->formUntil = '';
        $this->formStart = '';
        $this->formEnd = '';
        $this->formSource = '';
        $this->formReason = '';
        $this->formAct = '';
        $this->editMotivation = '';
        $this->formAttachment = null;
        $this->previewResult = null;
        $this->previewError = null;
        $this->formError = null;
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $actor = Auth::user();
        $queryService = app(OccurrenceQueryService::class);
        $filters = [
            'search' => $this->search,
            'competence' => $this->competence,
            'sector_id' => $this->sectorId,
            'modality' => $this->modalityFilter,
            'status' => $this->statusFilter,
        ];

        $occurrences = $queryService->paginate($actor, $filters, 15);
        $counts = $queryService->summaryCounts($actor, $filters);
        $sectors = $queryService->availableSectors($actor);

        $employeeCandidates = ($this->showFormModal && $this->formMode === 'create' && ! $this->selectedEmployeeId)
            ? $queryService->searchEmployees($actor, $this->employeeSearch, 15)
            : [];

        $compensatoryCredits = ($this->showFormModal && $this->formSubtype === 'compensatory_rest' && $this->selectedEmployeeId)
            ? $queryService->eligibleCompensatoryCredits(
                $actor,
                $this->selectedEmployeeId,
                $this->formMode === 'edit' ? $this->editingId : null
            )
            : [];

        return [
            'occurrences' => $occurrences,
            'counts' => $counts,
            'sectors' => $sectors,
            'employeeCandidates' => $employeeCandidates,
            'compensatoryCredits' => $compensatoryCredits,
            'isSingleDay' => $this->isSingleDaySubtype(),
            'hasActiveFilters' => $this->search !== '' || $this->competence !== '' || $this->sectorId !== '' || $this->modalityFilter !== 'all' || $this->statusFilter !== 'all',
        ];
    }
};
?>

<div class="space-y-4">
    {{-- Cabeçalho compacto --}}
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-xl font-bold tracking-tight text-gray-900 sm:text-2xl">Ocorrências</h1>
            <p class="mt-0.5 text-sm text-gray-600">
                Férias, folgas compensatórias, atestados, licenças e afastamentos.
                <span class="hidden sm:inline text-gray-400">·</span>
                <a href="{{ route('admin.treatment-requests') }}" class="text-indigo-700 hover:text-indigo-900 font-medium underline-offset-2 hover:underline">Tratamentos de ponto</a>
                <span class="text-gray-400">·</span>
                <a href="{{ route('admin.shifts') }}" class="text-indigo-700 hover:text-indigo-900 font-medium underline-offset-2 hover:underline">Escalas e folgas de ciclo</a>
            </p>
        </div>

        <button type="button"
                wire:click="openCreateModal"
                class="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-indigo-700 cursor-pointer shrink-0">
            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg>
            Nova ocorrência
        </button>
    </div>

    {{-- Feedback de operação --}}
    @if($flashSuccess)
        <div class="flex items-center justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
            <span>{{ $flashSuccess }}</span>
            <button type="button" wire:click="$set('flashSuccess', null)" class="text-xs font-semibold text-emerald-700 hover:text-emerald-900 cursor-pointer">Fechar</button>
        </div>
    @endif

    {{-- Faixa compacta de prioridade (sem excesso de cartões) --}}
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" wire:click="setQuickStatus('all')"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition cursor-pointer {{ $statusFilter === 'all' ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50' }}">
            Todas <span class="opacity-80">{{ $counts['total'] }}</span>
        </button>
        <button type="button" wire:click="setQuickStatus('pending')"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition cursor-pointer {{ $statusFilter === 'pending' ? 'border-amber-600 bg-amber-600 text-white' : 'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100' }}">
            Pendentes <span>{{ $counts['pending'] }}</span>
        </button>
        <button type="button" wire:click="setQuickStatus('conflicts')"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition cursor-pointer {{ $statusFilter === 'conflicts' ? 'border-rose-600 bg-rose-600 text-white' : 'border-rose-200 bg-rose-50 text-rose-900 hover:bg-rose-100' }}">
            Conflitos e alertas <span>{{ $counts['conflicts'] }}</span>
        </button>
        <button type="button" wire:click="setQuickStatus('approved')"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition cursor-pointer {{ $statusFilter === 'approved' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-emerald-200 bg-emerald-50 text-emerald-900 hover:bg-emerald-100' }}">
            Aprovadas <span>{{ $counts['approved'] }}</span>
        </button>
    </div>

    {{-- Barra de busca e filtros compacta --}}
    <div class="rounded-xl border border-gray-200 bg-white p-3 shadow-xs">
        <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-12">
            <div class="lg:col-span-4">
                <label for="occ-search" class="sr-only">Buscar por nome ou matrícula</label>
                <input id="occ-search"
                       type="search"
                       wire:model.live.debounce.300ms="search"
                       placeholder="Buscar servidor por nome ou matrícula..."
                       class="w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 placeholder:text-gray-400 focus:border-indigo-500 focus:ring-indigo-500">
            </div>

            <div class="lg:col-span-2">
                <label for="occ-competence" class="sr-only">Competência</label>
                <input id="occ-competence"
                       type="month"
                       wire:model.live="competence"
                       aria-label="Filtrar por competência"
                       class="w-full min-h-[40px] rounded-lg border border-gray-300 px-2.5 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
            </div>

            <div class="lg:col-span-2">
                <label for="occ-sector" class="sr-only">Setor</label>
                <select id="occ-sector"
                        wire:model.live="sectorId"
                        class="w-full min-h-[40px] rounded-lg border border-gray-300 px-2.5 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                    <option value="">Todos os setores</option>
                    @foreach($sectors as $sector)
                        <option value="{{ $sector->id }}">{{ $sector->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="lg:col-span-2">
                <label for="occ-modality" class="sr-only">Modalidade</label>
                <select id="occ-modality"
                        wire:model.live="modalityFilter"
                        class="w-full min-h-[40px] rounded-lg border border-gray-300 px-2.5 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                    <option value="all">Todas modalidades</option>
                    @foreach(\App\Domain\PTRP\Services\OccurrenceQueryService::GROUP_LABELS as $groupKey => $groupLabel)
                        <option value="{{ $groupKey }}">{{ $groupLabel }}</option>
                    @endforeach
                </select>
            </div>

            <div class="flex items-center gap-2 lg:col-span-2">
                <label for="occ-status" class="sr-only">Situação</label>
                <select id="occ-status"
                        wire:model.live="statusFilter"
                        class="w-full min-h-[40px] rounded-lg border border-gray-300 px-2.5 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                    <option value="all">Todas situações</option>
                    <option value="pending">Pendentes</option>
                    <option value="conflicts">Com alertas/conflitos</option>
                    <option value="approved">Aprovadas</option>
                    <option value="rejected">Recusadas</option>
                    <option value="cancelled">Canceladas</option>
                    <option value="revoked">Revogadas</option>
                </select>
                @if($hasActiveFilters)
                    <button type="button"
                            wire:click="clearFilters"
                            title="Limpar filtros"
                            class="min-h-[40px] rounded-lg border border-gray-300 px-2.5 text-xs font-medium text-gray-600 hover:bg-gray-50 cursor-pointer shrink-0">
                        Limpar
                    </button>
                @endif
            </div>
        </div>
    </div>

    {{-- Listagem paginada responsiva (tabela desktop + cards compactos mobile 390px) --}}
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs">
        @if($occurrences->isEmpty())
            <div class="px-6 py-10 text-center">
                <p class="text-sm font-semibold text-gray-900">Nenhuma ocorrência encontrada para os filtros selecionados.</p>
                <p class="mt-1 text-xs text-gray-500">Utilize "Nova ocorrência" para registrar férias, folga compensatória, atestado, licença ou afastamento.</p>
            </div>
        @else
            {{-- Desktop table --}}
            <div class="hidden md:block overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left">Servidor</th>
                            <th scope="col" class="px-4 py-3 text-left">Modalidade</th>
                            <th scope="col" class="px-4 py-3 text-left">Período</th>
                            <th scope="col" class="px-4 py-3 text-left">Situação</th>
                            <th scope="col" class="px-4 py-3 text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        @foreach($occurrences as $item)
                            <tr wire:key="occ-row-{{ $item['id'] }}" class="hover:bg-gray-50/70 transition">
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-gray-900">{{ $item['employee_name'] }}</div>
                                    <div class="text-xs text-gray-500">Mat. {{ $item['registration_number'] }} · {{ $item['sector_name'] }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-medium text-gray-900">{{ $item['subtype_label'] }}</div>
                                    <div class="text-xs text-gray-500">{{ $item['public_summary'] }}</div>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <div class="font-medium text-gray-900">{{ $item['period_label'] }}</div>
                                    <div class="text-xs text-gray-500">
                                        @if($item['window_label'])
                                            {{ $item['window_label'] }}
                                        @elseif($item['compensated_minutes'])
                                            {{ \App\Domain\PTRP\DTOs\CalculatedJourney::formatMinutes((int) $item['compensated_minutes']) }} compensados
                                        @else
                                            {{ $item['days_count'] }} {{ $item['days_count'] === 1 ? 'dia' : 'dias' }}
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold {{ match($item['status']) {
                                            'pending' => 'bg-amber-100 text-amber-900',
                                            'approved' => 'bg-emerald-100 text-emerald-900',
                                            'rejected' => 'bg-rose-100 text-rose-900',
                                            'cancelled' => 'bg-gray-100 text-gray-700',
                                            'revoked' => 'bg-slate-200 text-slate-800',
                                            default => 'bg-gray-100 text-gray-700',
                                        } }}">
                                            {{ $item['status_label'] }}
                                        </span>
                                        @if($item['has_warnings'])
                                            <span class="inline-flex items-center rounded-full bg-rose-50 px-2 py-0.5 text-[11px] font-semibold text-rose-700 ring-1 ring-inset ring-rose-200"
                                                  title="{{ implode(' | ', $item['warning_labels']) }}">
                                                {{ count($item['warnings']) }} {{ count($item['warnings']) === 1 ? 'alerta' : 'alertas' }}
                                            </span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center justify-end gap-1.5">
                                        <button type="button" wire:click="openDetail('{{ $item['id'] }}')"
                                                class="rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">
                                            Ver
                                        </button>
                                        @if($item['can_approve'])
                                            <button type="button" wire:click="openDetail('{{ $item['id'] }}', 'approve')"
                                                    class="rounded-md bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 cursor-pointer">
                                                Aprovar
                                            </button>
                                        @endif
                                        @if($item['can_edit'])
                                            <button type="button" wire:click="openEditModal('{{ $item['id'] }}')"
                                                    class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 cursor-pointer">
                                                Editar
                                            </button>
                                        @endif
                                        @if($item['can_replace'])
                                            <button type="button" wire:click="openReplaceModal('{{ $item['id'] }}')"
                                                    class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 cursor-pointer">
                                                Substituir
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Mobile cards (390px sem rolagem horizontal) --}}
            <div class="divide-y divide-gray-100 md:hidden">
                @foreach($occurrences as $item)
                    <div wire:key="occ-card-{{ $item['id'] }}" class="p-3.5 space-y-2">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-gray-900">{{ $item['employee_name'] }}</p>
                                <p class="truncate text-xs text-gray-500">Mat. {{ $item['registration_number'] }} · {{ $item['sector_name'] }}</p>
                            </div>
                            <span class="shrink-0 inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold {{ match($item['status']) {
                                'pending' => 'bg-amber-100 text-amber-900',
                                'approved' => 'bg-emerald-100 text-emerald-900',
                                'rejected' => 'bg-rose-100 text-rose-900',
                                default => 'bg-gray-100 text-gray-700',
                            } }}">
                                {{ $item['status_label'] }}
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-700">
                            <span class="font-medium">{{ $item['subtype_label'] }}</span>
                            <span>{{ $item['period_label'] }}@if($item['window_label']) ({{ $item['window_label'] }})@endif</span>
                        </div>
                        @if($item['has_warnings'])
                            <p class="text-[11px] font-medium text-rose-700">
                                {{ count($item['warnings']) }} {{ count($item['warnings']) === 1 ? 'alerta exige análise' : 'alertas exigem análise' }}
                            </p>
                        @endif
                        <div class="flex flex-wrap gap-2 pt-1">
                            <button type="button" wire:click="openDetail('{{ $item['id'] }}')"
                                    class="min-h-[40px] flex-1 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700">
                                Detalhes
                            </button>
                            @if($item['can_approve'])
                                <button type="button" wire:click="openDetail('{{ $item['id'] }}', 'approve')"
                                        class="min-h-[40px] flex-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white">
                                    Aprovar
                                </button>
                            @endif
                            @if($item['can_edit'])
                                <button type="button" wire:click="openEditModal('{{ $item['id'] }}')"
                                        class="min-h-[40px] flex-1 rounded-lg bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700">
                                    Editar
                                </button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            @if($occurrences->hasPages())
                <div class="border-t border-gray-200 px-4 py-3">
                    {{ $occurrences->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- Drawer único: Nova ocorrência / Edição de pendência / Substituição --}}
    @if($showFormModal)
        <div wire:key="occ-form-{{ $formMode }}-{{ $editingId ?: ($replacesId ?: 'new') }}-{{ $commandKey }}"
             class="fixed inset-0 z-50 flex justify-end bg-gray-900/60" role="dialog" aria-modal="true" aria-labelledby="occ-form-title">
            <div class="flex h-full w-full max-w-xl flex-col bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b border-gray-200 px-5 py-4">
                    <div>
                        <h2 id="occ-form-title" class="text-base font-bold text-gray-900">
                            @if($formMode === 'edit') Editar ocorrência pendente (v{{ $editingVersion }})
                            @elseif($formMode === 'replace') Substituir ocorrência revogada
                            @else Nova ocorrência
                            @endif
                        </h2>
                        <p class="text-xs text-gray-500">Simule o impacto antes de confirmar o registro.</p>
                    </div>
                    <button type="button" wire:click="closeFormModal" class="min-h-[40px] min-w-[40px] rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 flex items-center justify-center cursor-pointer">
                        <span class="sr-only">Fechar</span>
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto px-5 py-4 space-y-4">
                    @if($formError)
                        <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-800">{{ $formError }}</div>
                    @endif

                    {{-- 1. Seleção pesquisável de servidor --}}
                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-gray-700">Servidor</label>
                        @if($selectedEmployeeId)
                            <div class="flex items-center justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm">
                                <span class="font-medium text-indigo-950 truncate">{{ $selectedEmployeeLabel }}</span>
                                @if($formMode === 'create')
                                    <button type="button" wire:click="clearSelectedEmployee" class="text-xs font-semibold text-indigo-700 hover:underline cursor-pointer shrink-0">Trocar</button>
                                @endif
                            </div>
                        @else
                            <input type="search"
                                   wire:model.live.debounce.250ms="employeeSearch"
                                   placeholder="Digite nome ou matrícula do servidor..."
                                   class="w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                            <div class="max-h-44 overflow-y-auto divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white">
                                @forelse($employeeCandidates as $cand)
                                    <button type="button"
                                            wire:key="emp-cand-{{ $cand['id'] }}"
                                            wire:click="selectEmployee({{ $cand['id'] }}, '{{ addslashes($cand['name'].' ('.$cand['registration_number'].')') }}')"
                                            class="w-full px-3 py-2 text-left hover:bg-indigo-50 transition cursor-pointer">
                                        <div class="text-sm font-medium text-gray-900">{{ $cand['name'] }}</div>
                                        <div class="text-xs text-gray-500">Mat. {{ $cand['registration_number'] }} · {{ $cand['sector_name'] }} · {{ $cand['legal_regime'] }}</div>
                                    </button>
                                @empty
                                    <p class="px-3 py-2.5 text-xs text-gray-500">Nenhum servidor encontrado no seu escopo.</p>
                                @endforelse
                            </div>
                        @endif
                    </div>

                    {{-- 2. Modalidade organizada em 5 grupos --}}
                    <div class="space-y-2">
                        <label class="block text-xs font-semibold text-gray-700">Modalidade</label>
                        <div class="grid grid-cols-2 gap-1.5 sm:grid-cols-5">
                            @foreach(\App\Domain\PTRP\Services\OccurrenceQueryService::GROUP_LABELS as $gKey => $gLabel)
                                <button type="button"
                                        wire:click="selectGroup('{{ $gKey }}')"
                                        @disabled($formMode === 'edit')
                                        class="min-h-[38px] rounded-lg border px-2 py-1.5 text-xs font-semibold transition cursor-pointer disabled:opacity-60 {{ $formGroup === $gKey ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50' }}">
                                    {{ $gKey === 'rest' ? 'Folgas' : $gLabel }}
                                </button>
                            @endforeach
                        </div>

                        @if(count(\App\Domain\PTRP\Services\OccurrenceQueryService::GROUPS[$formGroup] ?? []) > 1)
                            <select wire:model.live="formSubtype"
                                    @disabled($formMode === 'edit')
                                    class="w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500 disabled:bg-gray-100">
                                @foreach(\App\Domain\PTRP\Services\OccurrenceQueryService::GROUPS[$formGroup] as $sub)
                                    <option value="{{ $sub }}">{{ \App\Domain\PTRP\Services\OccurrenceQueryService::subtypeLabel($sub) }}</option>
                                @endforeach
                            </select>
                        @endif

                        {{-- Diferenciação explícita entre folga de escala e folga compensatória --}}
                        @if($formGroup === 'rest')
                            <div class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900">
                                <span class="font-semibold">Folga compensatória</span> consome saldo autorizado de horas.
                                <span class="font-semibold">Folga de escala</span> pertence ao ciclo de plantões e continua em
                                <a href="{{ route('admin.shifts') }}" class="font-semibold underline">Horários & Escalas</a>.
                            </div>
                        @endif
                    </div>

                    {{-- 3. Período e campos condicionais --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label for="occ-from" class="block text-xs font-semibold text-gray-700">{{ $isSingleDay ? 'Data' : 'Data inicial' }}</label>
                            <input id="occ-from" type="date" wire:model.live="formFrom"
                                   class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                        </div>
                        @if(! $isSingleDay)
                            <div>
                                <label for="occ-until" class="block text-xs font-semibold text-gray-700">Data final</label>
                                <input id="occ-until" type="date" wire:model.live="formUntil"
                                       class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                            </div>
                        @endif
                    </div>

                    @if($formSubtype === 'partial_certificate' || $formSubtype === 'compensatory_rest')
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="occ-start" class="block text-xs font-semibold text-gray-700">
                                    Hora inicial {{ $formSubtype === 'compensatory_rest' ? '(opcional)' : '' }}
                                </label>
                                <input id="occ-start" type="time" wire:model.live="formStart"
                                       class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                            </div>
                            <div>
                                <label for="occ-end" class="block text-xs font-semibold text-gray-700">
                                    Hora final {{ $formSubtype === 'compensatory_rest' ? '(opcional)' : '' }}
                                </label>
                                <input id="occ-end" type="time" wire:model.live="formEnd"
                                       class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                            </div>
                        </div>
                    @endif

                    @if($formSubtype === 'compensatory_rest')
                        <div>
                            <label for="occ-source" class="block text-xs font-semibold text-gray-700">Origem compensatória autorizada</label>
                            <select id="occ-source" wire:model.live="formSource"
                                    class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">Selecione um crédito aprovado...</option>
                                @foreach($compensatoryCredits as $credit)
                                    <option wire:key="comp-credit-{{ $credit['id'] }}" value="{{ $credit['id'] }}">
                                        {{ $credit['formatted_minutes'] }} · Comp. {{ $credit['reference_period'] }} ({{ $credit['operation_date'] }} — {{ $credit['origin_label'] }})
                                    </option>
                                @endforeach
                            </select>
                            @if($selectedEmployeeId && empty($compensatoryCredits))
                                <p class="mt-1 text-xs text-amber-700">Nenhum crédito de folga compensatória aprovado e disponível para este vínculo.</p>
                            @endif
                        </div>
                    @endif

                    {{-- 4. Justificativa e anexo privado --}}
                    @if($formMode !== 'edit' || $canEditContent)
                        <div>
                            <label for="occ-reason" class="block text-xs font-semibold text-gray-700">
                                Justificativa {{ $formMode === 'edit' ? '(opcional para manter a anterior)' : '' }}
                            </label>
                            <textarea id="occ-reason" rows="2" wire:model="formReason"
                                      placeholder="Descreva o fundamento operacional ou observação administrativa..."
                                      class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                        </div>

                        @if(in_array($formGroup, ['certificates', 'leaves', 'absences'], true))
                            <div>
                                <label for="occ-attachment" class="block text-xs font-semibold text-gray-700">Documento comprobatório (armazenamento privado — PDF, JPG ou PNG, até 5 MB)</label>
                                <input id="occ-attachment" type="file" wire:model="formAttachment" accept=".pdf,.jpg,.jpeg,.png"
                                       class="mt-1 block w-full text-xs text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100">
                            </div>
                        @endif
                    @else
                        <p class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600">
                            Apenas o solicitante original pode alterar justificativa ou anexo. Você pode ajustar datas ou ato administrativo.
                        </p>
                    @endif

                    @if($formMode === 'edit')
                        <div>
                            <label for="occ-edit-motivation" class="block text-xs font-semibold text-gray-700">Motivo da edição (obrigatório para auditoria)</label>
                            <input id="occ-edit-motivation" type="text" wire:model="editMotivation" placeholder="Ex.: Correção de data inicial conforme portaria"
                                   class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                        </div>
                    @endif

                    {{-- 5. Configurações avançadas recolhidas por padrão --}}
                    <div wire:key="occ-adv-{{ $formMode }}-{{ $editingId ?: ($replacesId ?: 'new') }}-{{ $commandKey }}"
                         x-data="{ open: {{ $formAct !== '' ? 'true' : 'false' }} }" class="rounded-lg border border-gray-200">
                        <button type="button" @click="open = !open"
                                class="flex w-full items-center justify-between px-3.5 py-2.5 text-left text-xs font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">
                            <span>Configurações avançadas (ato administrativo / portaria)</span>
                            <svg class="h-4 w-4 text-gray-400 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" /></svg>
                        </button>
                        <div x-show="open" x-cloak class="border-t border-gray-200 px-3.5 py-3 space-y-2.5">
                            <div>
                                <label for="occ-act" class="block text-xs font-semibold text-gray-700">Ato administrativo / Portaria / Processo</label>
                                <input id="occ-act" type="text" wire:model="formAct" placeholder="Ex.: Portaria RH nº 142/2026"
                                       class="mt-1 w-full min-h-[40px] rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500">
                                <p class="mt-1 text-[11px] text-gray-500">Obrigatório para aprovação de férias e registros retroativos.</p>
                            </div>
                        </div>
                    </div>

                    {{-- 6. Prévia de impacto antes da confirmação --}}
                    <div class="rounded-lg border border-indigo-200 bg-indigo-50/40 p-3.5 space-y-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold uppercase tracking-wide text-indigo-900">Prévia de impacto</span>
                            <button type="button" wire:click="simulatePreview"
                                    class="rounded-md bg-white px-3 py-1.5 text-xs font-semibold text-indigo-700 ring-1 ring-inset ring-indigo-300 hover:bg-indigo-50 cursor-pointer">
                                <span wire:loading.remove wire:target="simulatePreview">Simular impacto</span>
                                <span wire:loading wire:target="simulatePreview">Simulando...</span>
                            </button>
                        </div>

                        @if($previewError)
                            <p class="text-xs font-medium text-rose-700">{{ $previewError }}</p>
                        @endif

                        @if($previewResult)
                            <div class="space-y-2 text-xs">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-semibold text-gray-700">Competências:</span>
                                    @foreach($previewResult['competences'] as $comp)
                                        @php $isClosedComp = in_array($comp, $previewResult['closed'], true); @endphp
                                        <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $isClosedComp ? 'bg-rose-100 text-rose-800' : 'bg-emerald-100 text-emerald-800' }}">
                                            {{ $comp }} ({{ $isClosedComp ? 'Fechada' : 'Aberta' }})
                                        </span>
                                    @endforeach
                                </div>

                                @if(! empty($previewResult['closed']))
                                    <p class="rounded-md bg-rose-100 px-2.5 py-1.5 font-semibold text-rose-900">
                                        Competência fechada detectada: reabertura formal necessária antes de registrar.
                                    </p>
                                @else
                                    <div class="grid grid-cols-2 gap-2 rounded-lg bg-white p-2.5 ring-1 ring-indigo-100 sm:grid-cols-4">
                                        <div>
                                            <span class="block text-[11px] text-gray-500">Prev. original</span>
                                            <span class="font-semibold text-gray-900">{{ $previewResult['before_formatted'] }}</span>
                                        </div>
                                        <div>
                                            <span class="block text-[11px] text-gray-500">Prev. exigível</span>
                                            <span class="font-semibold text-gray-900">{{ $previewResult['scheduled_formatted'] }}</span>
                                        </div>
                                        <div>
                                            <span class="block text-[11px] text-gray-500">Justificado</span>
                                            <span class="font-semibold text-indigo-700">{{ $previewResult['justified_formatted'] }}</span>
                                        </div>
                                        <div>
                                            <span class="block text-[11px] text-gray-500">Saldo funcional</span>
                                            <span class="font-semibold text-gray-900">{{ $previewResult['balance_formatted'] }}</span>
                                        </div>
                                    </div>

                                    @if(! empty($previewResult['warnings']))
                                        <ul class="list-disc pl-4 space-y-0.5 text-amber-900">
                                            @foreach($previewResult['warnings'] as $pw)
                                                <li>{{ $pw }}</li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <p class="font-medium text-emerald-800">Sem conflitos impeditivos identificados na simulação ({{ $previewResult['days_count'] }} {{ $previewResult['days_count'] === 1 ? 'dia' : 'dias' }}).</p>
                                    @endif
                                @endif
                            </div>
                        @else
                            <p class="text-xs text-indigo-800/80">Clique em "Simular impacto" para conferir jornada, justificativas, saldo funcional, conflitos e competências afetadas.</p>
                        @endif
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                    <button type="button" wire:click="closeFormModal"
                            class="min-h-[42px] rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">
                        Cancelar
                    </button>
                    <button type="button" wire:click="saveOccurrence"
                            class="min-h-[42px] rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 cursor-pointer">
                        <span wire:loading.remove wire:target="saveOccurrence">
                            @if($formMode === 'edit') Salvar alterações
                            @elseif($formMode === 'replace') Registrar substituição
                            @else Registrar solicitação
                            @endif
                        </span>
                        <span wire:loading wire:target="saveOccurrence">Gravando...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Drawer único: Detalhes, histórico auditável, acesso protegido (LGPD) e transições inline --}}
    @if($showDetailModal && $detailData)
        <div wire:key="occ-detail-{{ $detailData['id'] }}-v{{ $detailData['version'] }}"
             class="fixed inset-0 z-50 flex justify-end bg-gray-900/60" role="dialog" aria-modal="true" aria-labelledby="occ-detail-title">
            <div class="flex h-full w-full max-w-xl flex-col bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b border-gray-200 px-5 py-4">
                    <div class="min-w-0">
                        <h2 id="occ-detail-title" class="truncate text-base font-bold text-gray-900">{{ $detailData['subtype_label'] }}</h2>
                        <p class="truncate text-xs text-gray-500">{{ $detailData['employee_name'] }} · Mat. {{ $detailData['registration_number'] }} · v{{ $detailData['version'] }}</p>
                    </div>
                    <button type="button" wire:click="closeDetailModal" class="min-h-[40px] min-w-[40px] rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 flex items-center justify-center cursor-pointer">
                        <span class="sr-only">Fechar</span>
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto px-5 py-4 space-y-4">
                    @if($detailError)
                        <div class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-800">{{ $detailError }}</div>
                    @endif

                    {{-- Resumo administrativo --}}
                    <dl class="grid grid-cols-2 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3.5 text-xs">
                        <div>
                            <dt class="text-gray-500">Situação</dt>
                            <dd class="mt-0.5 font-bold text-gray-900">{{ $detailData['status_label'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Período</dt>
                            <dd class="mt-0.5 font-semibold text-gray-900">{{ $detailData['period_label'] }}@if($detailData['window_label']) ({{ $detailData['window_label'] }})@endif</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Setor / Regime</dt>
                            <dd class="mt-0.5 font-medium text-gray-900">{{ $detailData['sector_name'] }} · {{ $detailData['legal_regime'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Resumo público</dt>
                            <dd class="mt-0.5 font-medium text-gray-900">{{ $detailData['public_summary'] }}</dd>
                        </div>
                        @if($detailData['work_time_settlement_id'])
                            <div class="col-span-2">
                                <dt class="text-gray-500">Origem compensatória</dt>
                                <dd class="mt-0.5 font-mono text-[11px] text-gray-800">{{ $detailData['work_time_settlement_id'] }} ({{ \App\Domain\PTRP\DTOs\CalculatedJourney::formatMinutes((int) $detailData['compensated_minutes']) }})</dd>
                            </div>
                        @endif
                    </dl>

                    {{-- Alertas e impedimentos --}}
                    @if($detailData['has_warnings'])
                        <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-900 space-y-1">
                            <p class="font-bold">Alertas registrados na análise</p>
                            <ul class="list-disc pl-4 space-y-0.5">
                                @foreach($detailData['warning_labels'] as $label)
                                    <li>{{ $label }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    {{-- Conteúdo protegido sob demanda via HTTP (LGPD: nunca carregado no estado Livewire) --}}
                    <div wire:key="occ-protected-{{ $detailData['id'] }}-v{{ $detailData['version'] }}"
                         class="rounded-lg border border-gray-200 p-3.5 text-xs space-y-2"
                         x-data="{
                             loaded: false,
                             loading: false,
                             error: '',
                             reason: '',
                             act: '',
                             motivation: '',
                             async loadProtected() {
                                 this.loading = true;
                                 this.error = '';
                                 try {
                                     const res = await fetch('{{ route('occurrences.protected', $detailData['id']) }}', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
                                     if (!res.ok) { throw new Error('Acesso negado ou concessão clínica revogada.'); }
                                     const data = await res.json();
                                     this.reason = data.reason ?? '';
                                     this.act = data.act ?? '';
                                     this.motivation = data.motivation ?? '';
                                     this.loaded = true;
                                 } catch (e) {
                                     this.error = e.message;
                                 } finally {
                                     this.loading = false;
                                 }
                             }
                         }">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-gray-800">Conteúdo restrito e anexos (LGPD)</span>
                            @if($detailData['can_view_details'])
                                <button type="button" @click="loadProtected()" x-show="!loaded"
                                        class="rounded-md bg-indigo-50 px-2.5 py-1 font-semibold text-indigo-700 hover:bg-indigo-100 cursor-pointer">
                                    Consultar sob auditoria
                                </button>
                            @endif
                        </div>

                        @if($detailData['can_view_details'])
                            <p x-show="loading" class="text-gray-500">Validando autorização clínica...</p>
                            <p x-show="error" x-text="error" class="font-medium text-rose-700"></p>
                            <div x-show="loaded" x-cloak class="space-y-1.5 rounded-md bg-gray-50 p-2.5 text-gray-800">
                                <div><span class="font-semibold">Justificativa:</span> <span x-text="reason || '—'"></span></div>
                                <div x-show="act"><span class="font-semibold">Ato/Portaria:</span> <span x-text="act"></span></div>
                                <div x-show="motivation"><span class="font-semibold">Última motivação:</span> <span x-text="motivation"></span></div>
                            </div>
                            @if($detailData['has_attachment'])
                                <a href="{{ route('occurrences.attachment', $detailData['id']) }}" target="_blank" rel="noopener"
                                   class="inline-flex items-center gap-1.5 font-semibold text-indigo-700 hover:underline">
                                    Baixar documento privado
                                </a>
                            @endif
                        @else
                            <p class="text-gray-600">
                                Detalhes documentais e anexos são protegidos pela LGPD. A visualização exige titularidade ou concessão clínica vigente.
                            </p>
                        @endif
                    </div>

                    {{-- Confirmação inline de transição administrativa (sem modal aninhado) --}}
                    @if($pendingAction !== '')
                        <div class="rounded-lg border border-indigo-300 bg-indigo-50/70 p-3.5 space-y-2.5">
                            <p class="text-xs font-bold text-indigo-950">
                                {{ match($pendingAction) {
                                    'approve' => 'Confirmar aprovação da ocorrência',
                                    'reject' => 'Confirmar recusa da solicitação',
                                    'cancel' => 'Confirmar cancelamento da pendência',
                                    'revoke' => 'Confirmar revogação da ocorrência aprovada',
                                    default => 'Confirmar ação',
                                } }}
                            </p>
                            <textarea rows="2" wire:model="actionMotivation"
                                      placeholder="Informe a motivação administrativa (obrigatória)..."
                                      class="w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm text-gray-900 focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                            <div class="flex items-center justify-end gap-2">
                                <button type="button" wire:click="cancelAction"
                                        class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 cursor-pointer">
                                    Voltar
                                </button>
                                <button type="button" wire:click="executeAction"
                                        class="min-h-[38px] rounded-lg px-3.5 py-1.5 text-xs font-semibold text-white cursor-pointer {{ $pendingAction === 'approve' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700' }}">
                                    Confirmar
                                </button>
                            </div>
                        </div>
                    @endif

                    {{-- Histórico auditável --}}
                    <div class="space-y-2">
                        <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500">Histórico auditável</h3>
                        <ol class="divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white text-xs">
                            @foreach($detailData['history'] as $rev)
                                <li wire:key="rev-{{ $detailData['id'] }}-{{ $rev['version'] }}" class="flex items-center justify-between gap-2 px-3 py-2">
                                    <div>
                                        <span class="font-semibold text-gray-900">v{{ $rev['version'] }} · {{ $rev['action_label'] }}</span>
                                        <span class="text-gray-500"> por {{ $rev['actor_name'] }}</span>
                                    </div>
                                    <span class="shrink-0 text-gray-400">{{ $rev['created_at'] }}</span>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                </div>

                {{-- Barra de ações permitidas --}}
                <div class="flex flex-wrap items-center justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3.5">
                    @if($detailData['can_edit'])
                        <button type="button" wire:click="openEditModal('{{ $detailData['id'] }}')"
                                class="min-h-[40px] rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 cursor-pointer">
                            Editar
                        </button>
                    @endif
                    @if($detailData['can_cancel'])
                        <button type="button" wire:click="startAction('cancel')"
                                class="min-h-[40px] rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-100 cursor-pointer">
                            Cancelar
                        </button>
                    @endif
                    @if($detailData['can_reject'])
                        <button type="button" wire:click="startAction('reject')"
                                class="min-h-[40px] rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-100 cursor-pointer">
                            Recusar
                        </button>
                    @endif
                    @if($detailData['can_approve'])
                        <button type="button" wire:click="startAction('approve')"
                                class="min-h-[40px] rounded-lg bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-emerald-700 cursor-pointer">
                            Aprovar
                        </button>
                    @endif
                    @if($detailData['can_revoke'])
                        <button type="button" wire:click="startAction('revoke')"
                                class="min-h-[40px] rounded-lg bg-rose-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-rose-700 cursor-pointer">
                            Revogar
                        </button>
                    @endif
                    @if($detailData['can_replace'])
                        <button type="button" wire:click="openReplaceModal('{{ $detailData['id'] }}')"
                                class="min-h-[40px] rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer">
                            Substituir
                        </button>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
