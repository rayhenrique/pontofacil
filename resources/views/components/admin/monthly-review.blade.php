<?php

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Actions\CloseMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReopenMonthlyPeriodAction;
use App\Domain\PTRP\Actions\ReviewMonthlyAttendanceAction;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Enums\AttendanceReviewStatus;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Conferência Mensal de Frequência')] class extends Component
{
    use \App\Domain\PTRP\Traits\HandlesPointAdjustment;

    #[Url]
    public int $year;

    #[Url]
    public int $month;

    #[Url(except: '')]
    public string $sectorId = '';

    #[Url(except: '')]
    public string $search = '';

    public string $sectorSearch = '';

    #[Url(except: 'all')]
    public string $statusFilter = 'all';

    // Paginação real no banco de dados (limitada entre 1 e 50)
    public int $page = 1;

    public int $perPage = 20;

    // Seleção em lote (restrita à página atual)
    public array $selectedIds = [];

    public bool $selectAll = false;

    // Modal de Conferência Individual
    public bool $showReviewModal = false;

    public ?int $reviewingEmployeeId = null;

    public ?array $reviewingData = null;

    public string $reservationNotes = '';

    // Modal de Conferência em Lote
    public bool $showBatchModal = false;

    // Modal de Fechamento de Competência (Global)
    public bool $showCloseModal = false;

    public string $closeNotes = '';

    public int $closeTotalEmployees = 0;

    // Modal de Reabertura Auditada
    public bool $showReopenModal = false;

    public string $reopenReason = '';

    /**
     * Cache em memória durante o ciclo de vida da mesma requisição Livewire
     * para evitar recomputar a página atual em múltiplas chamadas.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $cachedPageOverview = null;

    protected ?string $cachedPageKey = null;

    public function mount(?int $year = null, ?int $month = null, ?string $sectorId = null): void
    {
        $this->year = (int) ($year ?? request('year') ?? now()->year);
        $this->month = (int) ($month ?? request('month') ?? now()->month);
        $this->sectorId = trim((string) ($sectorId ?? request('sectorId') ?? ''));
        $this->search = (string) (request('search') ?? '');

        $user = Auth::user();
        app(SectorScopeService::class)->authorizeSchedules($user);

        if ($this->sectorId !== '') {
            app(MonthlyAttendanceReviewService::class)
                ->authorizeAndNormalizeSectorFilter($user, $this->sectorId);
        }
    }

    protected function invalidatePageCache(): void
    {
        $this->cachedPageOverview = null;
        $this->cachedPageKey = null;
    }

    protected function resetSelectionAndPage(): void
    {
        $this->page = 1;
        $this->selectedIds = [];
        $this->selectAll = false;
        $this->invalidatePageCache();
    }

    public function selectSector(string $sectorId): void
    {
        $this->sectorId = trim($sectorId);
        $this->resetSelectionAndPage();

        if ($this->sectorId !== '') {
            app(MonthlyAttendanceReviewService::class)
                ->authorizeAndNormalizeSectorFilter(Auth::user(), $this->sectorId);
        }
    }

    public function backToSectors(): void
    {
        $this->sectorId = '';
        $this->resetSelectionAndPage();
    }

    public function previousMonth(): void
    {
        $this->resetValidation('competence');
        $date = Carbon::createFromDate($this->year, $this->month, 1)->subMonth();
        $this->year = $date->year;
        $this->month = $date->month;
        $this->resetSelectionAndPage();
    }

    public function nextMonth(): void
    {
        $this->resetValidation('competence');
        $date = Carbon::createFromDate($this->year, $this->month, 1)->addMonth();
        $this->year = $date->year;
        $this->month = $date->month;
        $this->resetSelectionAndPage();
    }

    public function selectCompetence(string $competence): void
    {
        $this->resetValidation('competence');

        if (! preg_match('/\A([1-9][0-9]{3})-(0[1-9]|1[0-2])\z/', $competence, $parts)) {
            $this->addError('competence', 'Informe o mês e o ano no formato AAAA-MM.');

            return;
        }

        $this->year = (int) $parts[1];
        $this->month = (int) $parts[2];
        $this->resetSelectionAndPage();
    }

    public function updatedSectorId(): void
    {
        $this->sectorId = trim($this->sectorId);
        $this->resetSelectionAndPage();

        if ($this->sectorId !== '') {
            app(MonthlyAttendanceReviewService::class)
                ->authorizeAndNormalizeSectorFilter(Auth::user(), $this->sectorId);
        }
    }

    public function updatedSearch(): void
    {
        $this->resetSelectionAndPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetSelectionAndPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusFilter = 'all';
        $this->resetSelectionAndPage();
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
        $this->selectedIds = [];
        $this->selectAll = false;
        $this->invalidatePageCache();
    }

    public function nextPage(): void
    {
        $this->page = $this->page + 1;
        $this->selectedIds = [];
        $this->selectAll = false;
        $this->invalidatePageCache();
    }

    public function updatedSelectAll(bool $value): void
    {
        if (! $value || $this->sectorId === '') {
            $this->selectedIds = [];

            return;
        }

        $pageOverview = $this->getSectorPageOverview();
        $eligible = [];

        foreach ($pageOverview['items'] as $item) {
            if (! $item['is_closed'] && ! $item['has_unresolved_occurrences']) {
                $eligible[] = $item['employee_id'];
            }
        }

        $this->selectedIds = $eligible;
    }

    public function openReviewModal(int $employeeId): void
    {
        $employee = Employee::with(['user', 'sector', 'workSchedule'])->findOrFail($employeeId);
        app(SectorScopeService::class)->authorizeEmployee(Auth::user(), $employee);

        $this->reviewingEmployeeId = $employeeId;
        $service = app(MonthlyAttendanceReviewService::class);
        $this->reviewingData = $service->resolveEmployeeReviewData($employee, $this->year, $this->month);
        $this->reservationNotes = $this->reviewingData['reservation_notes'] ?? '';
        $this->showReviewModal = true;
    }

    public function onPointAdjustmentSaved(mixed $event): void
    {
        $this->invalidatePageCache();

        if ($this->showReviewModal && $this->reviewingEmployeeId) {
            $employee = Employee::with(['user', 'sector', 'workSchedule'])->find($this->reviewingEmployeeId);
            if ($employee) {
                $service = app(MonthlyAttendanceReviewService::class);
                $this->reviewingData = $service->resolveEmployeeReviewData($employee, $this->year, $this->month);
                $this->reservationNotes = $this->reviewingData['reservation_notes'] ?? '';
            }
        }
    }

    public function confirmSingleReview(): void
    {
        if (! $this->reviewingEmployeeId) {
            return;
        }

        $employee = Employee::findOrFail($this->reviewingEmployeeId);

        try {
            app(ReviewMonthlyAttendanceAction::class)->reviewEmployee(
                employee: $employee,
                year: $this->year,
                month: $this->month,
                reviewer: Auth::user(),
                reservationNotes: $this->reservationNotes,
            );

            $this->showReviewModal = false;
            $this->reviewingEmployeeId = null;
            $this->reviewingData = null;
            $this->reservationNotes = '';
            $this->invalidatePageCache();

            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Conferência Registrada',
                'message' => 'A frequência do servidor foi confirmada com sucesso para a competência selecionada.',
                'buttonText' => 'OK',
            ]);
        } catch (AuthorizationException $e) {
            $this->showReviewModal = false;
            $this->reviewingEmployeeId = null;
            $this->reviewingData = null;
            $this->reservationNotes = '';

            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Acesso Negado',
                'message' => 'Acesso não autorizado.',
                'buttonText' => 'Fechar',
            ]);
        } catch (\DomainException|\InvalidArgumentException $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Atenção na Conferência',
                'message' => $e->getMessage(),
                'buttonText' => 'Corrigir',
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Erro Inesperado',
                'message' => 'Não foi possível registrar a conferência. Tente novamente.',
                'buttonText' => 'Fechar',
            ]);
        }
    }

    public function openBatchModal(): void
    {
        if (empty($this->selectedIds)) {
            $this->dispatch('app-modal-alert', [
                'type' => 'warning',
                'title' => 'Nenhum Servidor Selecionado',
                'message' => 'Selecione ao menos um servidor na lista para executar a conferência em lote.',
                'buttonText' => 'Entendido',
            ]);

            return;
        }

        $this->showBatchModal = true;
    }

    public function confirmBatchReview(): void
    {
        try {
            $result = app(ReviewMonthlyAttendanceAction::class)->reviewBatch(
                employeeIds: array_map('intval', $this->selectedIds),
                year: $this->year,
                month: $this->month,
                reviewer: Auth::user(),
            );

            $this->showBatchModal = false;
            $this->selectedIds = [];
            $this->selectAll = false;
            $this->invalidatePageCache();

            $message = sprintf(
                'Foram conferidos %d servidor(es) elegíveis com sucesso.',
                $result['reviewed_count']
            );

            if ($result['skipped_count'] > 0) {
                $message .= sprintf(
                    ' %d servidor(es) foram desconsiderados por possuírem ocorrências pendentes e devem ser conferidos individualmente com ressalva.',
                    $result['skipped_count']
                );
            }

            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Conferência em Lote Concluída',
                'message' => $message,
                'buttonText' => 'OK',
            ]);
        } catch (AuthorizationException $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Acesso Negado',
                'message' => 'Acesso não autorizado.',
                'buttonText' => 'Fechar',
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Erro na Conferência em Lote',
                'message' => 'Não foi possível concluir a conferência em lote. Tente novamente.',
                'buttonText' => 'Fechar',
            ]);
        }
    }

    public function openCloseModal(): void
    {
        $user = Auth::user();
        if (! $user->isAdmin()) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Acesso Negado',
                'message' => 'Apenas usuários com perfil Administrador/RH podem realizar o fechamento formal da competência.',
                'buttonText' => 'Fechar',
            ]);

            return;
        }

        // Validação GLOBAL sob demanda (todos os setores da empresa), nunca no carregamento inicial da página.
        $globalOverview = app(MonthlyAttendanceReviewService::class)
            ->getCompetenceOverview($this->year, $this->month, $user, null);

        if (! empty($globalOverview['blocking_reasons'])) {
            $this->dispatch('app-modal-alert', [
                'type' => 'warning',
                'title' => 'Fechamento Bloqueado',
                'message' => "Não é possível fechar a competência ordinariamente:\n• ".implode("\n• ", $globalOverview['blocking_reasons']),
                'buttonText' => 'Revisar Pendências',
            ]);

            return;
        }

        $this->closeTotalEmployees = (int) $globalOverview['total_employees'];
        $this->closeNotes = '';
        $this->showCloseModal = true;
    }

    public function confirmClosePeriod(): void
    {
        if (! Auth::user()->isAdmin()) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Acesso Negado',
                'message' => 'Apenas usuários com perfil Administrador/RH podem realizar o fechamento formal da competência.',
                'buttonText' => 'Fechar',
            ]);

            return;
        }

        try {
            app(CloseMonthlyPeriodAction::class)->execute(
                year: $this->year,
                month: $this->month,
                closedBy: Auth::user(),
                notes: $this->closeNotes,
            );

            $this->showCloseModal = false;
            $this->invalidatePageCache();

            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Competência Fechada e Congelada!',
                'message' => sprintf('A competência %02d/%04d foi congelada com sucesso. Os snapshots imutáveis foram consolidados.', $this->month, $this->year),
                'buttonText' => 'OK',
            ]);
        } catch (\DomainException|\InvalidArgumentException $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Falha no Fechamento',
                'message' => $e->getMessage(),
                'buttonText' => 'Voltar',
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Falha no Fechamento',
                'message' => 'Não foi possível fechar a competência. Tente novamente.',
                'buttonText' => 'Voltar',
            ]);
        }
    }

    public function openReopenModal(): void
    {
        $this->reopenReason = '';
        $this->showReopenModal = true;
    }

    public function confirmReopenPeriod(): void
    {
        if (! Auth::user()->isAdmin()) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Acesso Negado',
                'message' => 'Apenas administradores podem reabrir competências.',
                'buttonText' => 'Fechar',
            ]);

            return;
        }

        try {
            app(ReopenMonthlyPeriodAction::class)->execute(
                year: $this->year,
                month: $this->month,
                reopenedBy: Auth::user(),
                reason: $this->reopenReason,
            );

            $this->showReopenModal = false;
            $this->invalidatePageCache();

            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Competência Reaberta com Auditoria',
                'message' => sprintf('A competência %02d/%04d foi reaberta formalmente para conferências e ajustes.', $this->month, $this->year),
                'buttonText' => 'OK',
            ]);
        } catch (\DomainException|\InvalidArgumentException $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Falha na Reabertura',
                'message' => $e->getMessage(),
                'buttonText' => 'Corrigir',
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Falha na Reabertura',
                'message' => 'Não foi possível reabrir a competência. Tente novamente.',
                'buttonText' => 'Corrigir',
            ]);
        }
    }

    /**
     * Retorna os dados paginados do setor selecionado com memoização por requisição.
     *
     * @return array<string, mixed>
     */
    protected function getSectorPageOverview(): array
    {
        $perPage = min(max(1, $this->perPage), 50);
        $key = implode('|', [
            $this->year,
            $this->month,
            $this->sectorId,
            $this->search,
            $this->statusFilter,
            $this->page,
            $perPage,
        ]);

        if ($this->cachedPageOverview !== null && $this->cachedPageKey === $key) {
            return $this->cachedPageOverview;
        }

        $this->cachedPageKey = $key;
        $this->cachedPageOverview = app(MonthlyAttendanceReviewService::class)
            ->getPaginatedSectorOverview(
                year: $this->year,
                month: $this->month,
                actor: Auth::user(),
                sectorFilter: $this->sectorId,
                search: $this->search,
                statusFilter: $this->statusFilter,
                page: $this->page,
                perPage: $perPage,
            );

        if ($this->page !== $this->cachedPageOverview['current_page']) {
            $this->page = (int) $this->cachedPageOverview['current_page'];
        }

        return $this->cachedPageOverview;
    }

    public function formatMinutes(int $minutes): string
    {
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);
        $h = intdiv($abs, 60);
        $m = $abs % 60;

        return sprintf('%s%02dh%02dm', $sign, $h, $m);
    }

    public function formatHours(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return sprintf('%02dh%02d', $h, $m);
    }
};
?>

<div class="space-y-6">
    @php
        $user = Auth::user();
        $hasSelectedSector = $sectorId !== '';
        $pageOverview = $hasSelectedSector ? $this->getSectorPageOverview() : null;
        $closedPeriod = $hasSelectedSector ? $pageOverview['closed_period'] : ClosedPeriod::findForPeriod($year, $month);
        $isClosed = $closedPeriod !== null && $closedPeriod->status === 'closed';
    @endphp

    <header class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-5 dark:border-gray-700 dark:bg-gray-800">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <h1 class="text-xl font-bold text-gray-900 sm:text-2xl dark:text-white">Conferência Mensal de Frequência</h1>
            <span @class([
                'rounded-full px-2.5 py-1 text-xs font-semibold',
                'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' => $isClosed,
                'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => ! $isClosed,
            ])>{{ $isClosed ? 'Competência fechada' : 'Competência aberta' }}</span>
        </div>

        <div class="flex flex-wrap items-end gap-x-5 gap-y-3">
            <div class="w-full max-w-xs sm:w-auto">
                <label for="review-competence" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Competência</label>
                <div class="flex items-center gap-1">
                    <button type="button" wire:click="previousMonth" aria-label="Mês anterior" title="Mês anterior"
                        class="size-11 shrink-0 rounded-lg border border-gray-300 text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700">
                        <span aria-hidden="true">‹</span>
                    </button>
                    <input id="review-competence" type="month" value="{{ sprintf('%04d-%02d', $year, $month) }}"
                        wire:key="review-competence-{{ $year }}-{{ $month }}"
                        wire:change="selectCompetence($event.target.value)" placeholder="AAAA-MM"
                        class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                    <button type="button" wire:click="nextMonth" aria-label="Próximo mês" title="Próximo mês"
                        class="size-11 shrink-0 rounded-lg border border-gray-300 text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700">
                        <span aria-hidden="true">›</span>
                    </button>
                </div>
            </div>
            <a href="{{ route('admin.reports.pdf', ['year' => $year, 'month' => $month, 'sector_id' => ctype_digit($sectorId) ? $sectorId : null, 'unassigned' => in_array($sectorId, ['unassigned', 'none'], true) ? 1 : null]) }}"
                target="_blank" rel="noopener"
                class="inline-flex min-h-11 items-center rounded-lg px-2 text-sm font-semibold text-indigo-700 hover:underline dark:text-indigo-300">
                {{ $hasSelectedSector ? 'Relatório do setor' : 'Relatório consolidado' }}
            </a>
        </div>
        @error('competence')
            <p role="alert" class="text-sm text-rose-700 dark:text-rose-300">{{ $message }}</p>
        @enderror
    </header>

    @if (! $hasSelectedSector)
        @php
            $sectorsInfo = app(MonthlyAttendanceReviewService::class)->getAvailableSectorsForReview($user);
            $availableSectors = $sectorsInfo['sectors'];
            $showUnassignedCard = $sectorsInfo['show_unassigned_card'];
            $unassignedEmployeesCount = $sectorsInfo['unassigned_employees_count'];
            $sectorRows = $availableSectors->map(fn ($sector) => [
                'id' => (string) $sector->id,
                'name' => $sector->name,
                'count' => $sector->employees_count,
            ]);
            if ($showUnassignedCard) {
                $sectorRows->push(['id' => 'unassigned', 'name' => 'Sem Setor', 'count' => $unassignedEmployeesCount]);
            }
            $hasSectorRows = $sectorRows->isNotEmpty();
            $sectorTerm = Str::lower(Str::ascii(trim($sectorSearch)));
            if ($sectorTerm !== '') {
                $sectorRows = $sectorRows->filter(fn (array $row) => str_contains(Str::lower(Str::ascii($row['name'])), $sectorTerm));
            }
        @endphp
        <section aria-labelledby="review-sectors" class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <h2 id="review-sectors" class="text-base font-bold text-gray-900 dark:text-white">Setores para conferência</h2>
                @if ($hasSectorRows)
                    <label for="review-sector-search" class="sr-only">Buscar setor</label>
                    <input id="review-sector-search" type="search" wire:model.live.debounce.300ms="sectorSearch" placeholder="Buscar setor"
                        class="min-h-11 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-900 sm:w-64 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                @endif
            </div>
            @if ($hasSectorRows && $sectorRows->isNotEmpty())
                <ul class="divide-y divide-gray-200 border-t border-gray-200 dark:divide-gray-700 dark:border-gray-700">
                    @foreach ($sectorRows as $row)
                        <li wire:key="review-sector-{{ $row['id'] }}"
                            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 px-4 py-2 sm:grid-cols-[minmax(0,1fr)_8rem_auto] sm:gap-x-4">
                            <span class="min-w-0 wrap-break-word text-sm font-semibold text-gray-900 dark:text-white">{{ $row['name'] }}</span>
                            <span class="col-start-1 row-start-2 text-sm tabular-nums text-gray-600 sm:col-start-2 sm:row-start-1 dark:text-gray-300">
                                {{ $row['count'] }} {{ $row['count'] === 1 ? 'servidor' : 'servidores' }}
                            </span>
                            <button type="button" wire:click="selectSector('{{ $row['id'] }}')" wire:loading.attr="disabled" wire:target="selectSector"
                                aria-label="Conferir {{ $row['name'] }}"
                                class="col-start-2 row-span-2 row-start-1 min-h-11 rounded-lg bg-indigo-600 px-3 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 sm:col-start-3 sm:row-span-1">
                                Conferir
                            </button>
                        </li>
                    @endforeach
                </ul>
            @else
                <p role="status" class="border-t border-gray-200 px-4 py-6 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-300">
                    @if ($hasSectorRows)
                        Nenhum setor encontrado.
                    @elseif ($user->isManager())
                        Você não possui setores vinculados sob sua responsabilidade.
                    @else
                        Nenhum setor cadastrado para conferência.
                    @endif
                </p>
            @endif
        </section>
    @else
        @php
            $pagedItems = collect($pageOverview['items'] ?? []);
            if (! $isClosed) {
                $pagedItems = $pagedItems->sortBy(fn (array $item) => match (true) {
                    $item['stale'] ?? false, $item['status'] === AttendanceReviewStatus::WithOccurrences => 0,
                    $item['status'] === AttendanceReviewStatus::Pending => 1,
                    default => 2,
                });
            }
            $totalFiltered = (int) $pageOverview['total_filtered'];
            $totalPages = (int) $pageOverview['total_pages'];
            $currentPage = (int) $pageOverview['current_page'];
            $controlClass = 'min-h-11 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-white';
            $actionClass = 'inline-flex min-h-11 items-center justify-center rounded-lg px-3 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 dark:text-indigo-300 dark:hover:bg-indigo-950/50';
        @endphp

        <section aria-labelledby="review-selected-sector" class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <div class="space-y-3 border-b border-gray-200 px-4 py-4 dark:border-gray-700">
                <button type="button" wire:click="backToSectors" class="{{ $actionClass }} -ml-3">
                    <span aria-hidden="true" class="mr-2">←</span> Voltar aos setores
                </button>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="review-selected-sector" class="min-w-0 wrap-break-word text-lg font-bold text-gray-900 dark:text-white">{{ $pageOverview['sector_name'] }}</h2>
                    @can('manageTreatments', App\Models\User::class)
                        @unless ($isClosed)
                            <a href="{{ route('admin.treatment-requests') }}" target="_blank" rel="noopener" class="{{ $actionClass }}">
                                Solicitações de tratamento
                            </a>
                        @endunless
                    @endcan
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <div class="w-full min-w-0 sm:w-64">
                        <label for="review-employee-search" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Servidor</label>
                        <input id="review-employee-search" type="search" wire:model.live.debounce.400ms="search"
                            placeholder="Nome, matrícula ou CPF" class="{{ $controlClass }} w-full">
                    </div>
                    <div class="w-full min-w-0 sm:w-auto">
                        <label for="review-employee-status" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Situação</label>
                        <select id="review-employee-status" wire:model.live="statusFilter" class="{{ $controlClass }} w-full">
                            <option value="all">Todas</option>
                            <option value="unreviewed">Não conferidos</option>
                            <option value="pending">Aguardando conferência</option>
                            <option value="with_occurrences">Com ocorrência pendente</option>
                            <option value="reviewed">Conferidos</option>
                            <option value="reviewed_with_reservation">Conferidos com ressalva</option>
                        </select>
                    </div>
                    @if ($statusFilter !== 'all' || $search !== '')
                        <button type="button" wire:click="clearFilters" class="{{ $actionClass }}">Limpar filtros</button>
                    @endif
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-4 py-2 dark:border-gray-700">
                <p class="text-sm text-gray-600 dark:text-gray-300" aria-live="polite">
                    {{ $totalFiltered }} {{ $totalFiltered === 1 ? 'servidor' : 'servidores' }}
                    @if ($totalFiltered !== $pageOverview['total_employees'])
                        de {{ $pageOverview['total_employees'] }}
                    @endif
                </p>
                @if (! $isClosed && $pagedItems->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                            <input type="checkbox" wire:model.live="selectAll" class="size-4 rounded border-gray-300 text-indigo-600">
                            Selecionar elegíveis da página
                        </label>
                        <button type="button" wire:click="openBatchModal" @disabled(empty($selectedIds))
                            class="{{ $actionClass }} disabled:opacity-50">Conferir em lote ({{ count($selectedIds) }})</button>
                    </div>
                @endif
            </div>

            <ul class="divide-y divide-gray-200 dark:divide-gray-700">
                @forelse ($pagedItems as $item)
                    @php
                        $status = $item['status'];
                        $historyUnavailable = $item['history_unavailable'] ?? false;
                        $stale = $item['stale'] ?? false;
                    @endphp
                    <li wire:key="review-employee-{{ $item['employee_id'] }}"
                        class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 px-4 py-3 lg:grid-cols-[minmax(0,1fr)_9rem_minmax(0,11rem)_auto]">
                        <div class="col-start-1 row-start-1 flex min-w-0 items-center gap-2">
                            @if (! $isClosed && ! $item['has_unresolved_occurrences'])
                                <input type="checkbox" wire:model.live="selectedIds" value="{{ $item['employee_id'] }}"
                                    aria-label="Selecionar {{ $item['name'] }}" class="size-4 shrink-0 rounded border-gray-300 text-indigo-600">
                            @endif
                            <div class="min-w-0 wrap-break-word">
                                <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ $item['name'] }}</p>
                                @if ($item['registration_number'])
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['registration_number'] }}</p>
                                @endif
                            </div>
                        </div>
                        <div class="col-start-1 row-start-2 text-xs tabular-nums text-gray-600 lg:col-start-2 lg:row-start-1 dark:text-gray-300">
                            @unless ($historyUnavailable)
                                <div>{{ $this->formatHours($item['worked_minutes']) }} trabalhadas</div>
                                <div>{{ $this->formatHours($item['scheduled_minutes']) }} previstas</div>
                            @endunless
                        </div>
                        <div class="col-start-1 row-start-3 min-w-0 lg:col-start-3 lg:row-start-1">
                            <span class="inline-block rounded-md border px-2 py-1 text-xs font-semibold {{ $stale ? AttendanceReviewStatus::WithOccurrences->badgeClass() : $status->badgeClass() }}">
                                {{ $historyUnavailable ? 'Histórico indisponível' : ($stale ? 'Conferência desatualizada' : $status->label()) }}
                            </span>
                            @if (! $historyUnavailable && $item['occurrences_count'] > 0)
                                <p class="mt-1 text-xs text-rose-700 dark:text-rose-300">{{ $item['occurrences_count'] }} {{ $item['occurrences_count'] === 1 ? 'ocorrência' : 'ocorrências' }}</p>
                            @endif
                        </div>
                        <div class="col-start-2 row-span-3 row-start-1 justify-self-end lg:col-start-4 lg:row-span-1">
                            @if (! $isClosed)
                                <button type="button" wire:click="openReviewModal({{ $item['employee_id'] }})"
                                    aria-label="Conferir {{ $item['name'] }}" class="{{ $actionClass }}">
                                    Conferir
                                </button>
                            @elseif ($item['user_id'])
                                <a href="{{ route('timesheet', ['userId' => $item['user_id'], 'month' => $month, 'year' => $year]) }}"
                                    target="_blank" rel="noopener" aria-label="Espelho de {{ $item['name'] }}" class="{{ $actionClass }}">Espelho</a>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 dark:text-gray-300">
                        {{ $statusFilter !== 'all' || $search !== '' ? 'Nenhum servidor corresponde aos filtros.' : 'Nenhum servidor no setor.' }}
                    </li>
                @endforelse
            </ul>
        </section>

        <!-- Paginação da listagem no banco de dados -->
        @if ($totalPages > 1)
            <div class="flex items-center justify-between gap-3 bg-white dark:bg-gray-800 px-4 py-3 rounded-xl border border-gray-200 dark:border-gray-700 shadow-sm">
                <button
                    wire:click="previousPage"
                    type="button"
                    @disabled($currentPage <= 1)
                    class="px-4 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 transition disabled:opacity-50 disabled:cursor-not-allowed min-h-[44px]"
                >
                    ← Anterior
                </button>
                <span class="text-xs font-semibold text-gray-500 dark:text-gray-400" aria-live="polite">
                    Página {{ $currentPage }} de {{ $totalPages }} ({{ $totalFiltered }} servidores)
                </span>
                <button
                    wire:click="nextPage"
                    type="button"
                    @disabled($currentPage >= $totalPages)
                    class="px-4 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 transition disabled:opacity-50 disabled:cursor-not-allowed min-h-[44px]"
                >
                    Próxima →
                </button>
            </div>
        @endif
    @endif

    @if ($user->isAdmin())
        <section aria-labelledby="review-closing" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 dark:border-amber-800 dark:bg-amber-950/30">
            <h2 id="review-closing" class="text-sm font-semibold text-amber-950 dark:text-amber-100">Fechamento mensal</h2>
            <button type="button" wire:click="{{ $isClosed ? 'openReopenModal' : 'openCloseModal' }}"
                class="min-h-11 rounded-lg border border-amber-300 bg-white px-3 text-sm font-semibold text-amber-900 hover:bg-amber-100 dark:border-amber-700 dark:bg-gray-800 dark:text-amber-200 dark:hover:bg-amber-900">
                {{ $isClosed ? 'Reabrir competência' : 'Fechar competência' }}
            </button>
        </section>
    @endif

    <!-- MODAL DE CONFERÊNCIA INDIVIDUAL -->
    @if ($showReviewModal && $reviewingData)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div class="bg-white dark:bg-gray-800 rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-gray-200 dark:border-gray-700 space-y-5">
                <div class="flex items-center justify-between border-b border-gray-100 dark:border-gray-700 pb-3">
                    <h3 class="text-lg font-bold text-gray-900 dark:text-white">Conferir Frequência do Servidor</h3>
                    <button wire:click="$set('showReviewModal', false)" type="button" class="text-gray-400 hover:text-gray-500">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="space-y-3">
                    <div class="bg-gray-50 dark:bg-gray-700/50 p-3.5 rounded-xl space-y-1">
                        <div class="font-bold text-gray-900 dark:text-white">{{ $reviewingData['name'] }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ $reviewingData['department'] }} • Escala: {{ $reviewingData['schedule_name'] }}
                        </div>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs font-mono pt-1 text-gray-700 dark:text-gray-300">
                            <span>Previsto: <strong>{{ $this->formatHours($reviewingData['scheduled_minutes']) }}</strong></span>
                            <span>Trabalhado: <strong>{{ $this->formatHours($reviewingData['worked_minutes']) }}</strong></span>
                            <span>Diferença bruta: <strong>{{ $this->formatMinutes($reviewingData['balance_minutes']) }}</strong></span>
                            @if (($reviewingData['coverage_known'] ?? false) && (($reviewingData['justified_minutes'] ?? 0) > 0 || ($reviewingData['suspended_minutes'] ?? 0) > 0))
                                @if (($reviewingData['justified_minutes'] ?? 0) > 0)
                                    <span>Justificado: <strong>{{ $this->formatHours((int) $reviewingData['justified_minutes']) }}</strong></span>
                                @endif
                                <span>Saldo funcional: <strong>{{ $this->formatMinutes((int) ($reviewingData['functional_balance_minutes'] ?? $reviewingData['balance_minutes'])) }}</strong></span>
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        @if ($reviewingData['user_id'])
                            <a href="{{ route('timesheet', ['userId' => $reviewingData['user_id'], 'year' => $year, 'month' => $month]) }}"
                                target="_blank" rel="noopener" class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-semibold text-indigo-700 hover:underline dark:text-indigo-300">
                                Espelho de ponto
                            </a>
                        @endif
                        @unless ($isClosed)
                            <button type="button"
                                wire:click="openPointAdjustmentModal({{ $reviewingData['employee_id'] }}, '{{ sprintf('%04d-%02d-01', $year, $month) }}')"
                                class="min-h-11 rounded-lg border border-indigo-200 px-3 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 dark:border-indigo-800 dark:text-indigo-300 dark:hover:bg-indigo-950">
                                Corrigir ponto
                            </button>
                        @endunless
                    </div>

                    @if ($reviewingData['occurrences_count'] > 0)
                        <div class="bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800 rounded-xl p-3.5 space-y-1 text-xs text-rose-800 dark:text-rose-300">
                            <strong class="font-semibold block">Ocorrências pendentes identificadas:</strong>
                            <ul class="list-disc pl-4 space-y-0.5">
                                @foreach ($reviewingData['occurrences'] as $occ)
                                    <li>{{ $occ }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-gray-700 dark:text-gray-300 uppercase">
                            Ressalva / Justificativa da Chefia ou RH
                            @if ($reviewingData['has_unresolved_occurrences'])
                                <span class="text-rose-500 font-bold">* (Obrigatória)</span>
                            @else
                                <span class="text-gray-400 font-normal lowercase">(opcional)</span>
                            @endif
                        </label>
                        <textarea
                            wire:model="reservationNotes"
                            rows="3"
                            placeholder="Descreva a fundamentação caso haja ocorrências ou observações normativas..."
                            class="w-full rounded-xl border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm p-3 focus:ring-indigo-500 focus:border-indigo-500"
                        ></textarea>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100 dark:border-gray-700">
                    <button
                        wire:click="$set('showReviewModal', false)"
                        type="button"
                        class="px-4 py-2 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-xl transition"
                    >
                        Cancelar
                    </button>
                    <button
                        wire:click="confirmSingleReview"
                        type="button"
                        class="px-5 py-2 text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 rounded-xl shadow-sm transition"
                    >
                        Confirmar Frequência
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL DE CONFERÊNCIA EM LOTE -->
    @if ($showBatchModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div class="bg-white dark:bg-gray-800 rounded-2xl max-w-md w-full p-6 shadow-2xl border border-gray-200 dark:border-gray-700 space-y-4">
                <h3 class="text-lg font-bold text-gray-900 dark:text-white">Confirmação de Conferência em Lote</h3>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    Você selecionou <strong>{{ count($selectedIds) }}</strong> servidor(es) desta página para homologação rápida de frequência.
                </p>
                <div class="bg-blue-50 dark:bg-blue-950/40 border border-blue-200 dark:border-blue-800 rounded-xl p-3 text-xs text-blue-800 dark:text-blue-300 space-y-1">
                    <p class="font-semibold">Regra de Segurança Operacional:</p>
                    <p>Somente servidores elegíveis sem ocorrências pendentes serão confirmados. Qualquer servidor com batidas incompletas ou pendências será ignorado do lote para análise individual.</p>
                </div>
                <div class="flex items-center justify-end gap-3 pt-3">
                    <button
                        wire:click="$set('showBatchModal', false)"
                        type="button"
                        class="px-4 py-2 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-xl transition"
                    >
                        Cancelar
                    </button>
                    <button
                        wire:click="confirmBatchReview"
                        type="button"
                        class="px-5 py-2 text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 rounded-xl shadow-sm transition"
                    >
                        Confirmar Lote Agora
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL DE FECHAMENTO DE COMPETÊNCIA -->
    @if ($showCloseModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div class="bg-white dark:bg-gray-800 rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-gray-200 dark:border-gray-700 space-y-5">
                <div class="flex items-center justify-between border-b border-gray-100 dark:border-gray-700 pb-3">
                    <h3 class="text-lg font-bold text-gray-900 dark:text-white">Concluir e Fechar Competência</h3>
                    <button wire:click="$set('showCloseModal', false)" type="button" class="text-gray-400 hover:text-gray-500">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="space-y-3 text-sm text-gray-600 dark:text-gray-300">
                    <p>
                        O fechamento formal consolida e <strong>congela a apuração</strong> e as <strong>conferências mensais</strong> de todos os {{ $closeTotalEmployees }} servidores em snapshots imutáveis com assinatura hash SHA-256.
                    </p>

                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-gray-700 dark:text-gray-300 uppercase">
                            Notas de Fechamento (Opcional)
                        </label>
                        <textarea
                            wire:model="closeNotes"
                            rows="2"
                            placeholder="Observações do RH sobre a competência fechada..."
                            class="w-full rounded-xl border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm p-3 focus:ring-indigo-500 focus:border-indigo-500"
                        ></textarea>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100 dark:border-gray-700">
                    <button
                        wire:click="$set('showCloseModal', false)"
                        type="button"
                        class="px-4 py-2 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-xl transition"
                    >
                        Cancelar
                    </button>
                    <button
                        wire:click="confirmClosePeriod"
                        type="button"
                        class="px-5 py-2 text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 rounded-xl shadow-sm transition"
                    >
                        Fechar e Congelar Mês
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL DE REABERTURA AUDITADA -->
    @if ($showReopenModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-gray-900/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div class="bg-white dark:bg-gray-800 rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-gray-200 dark:border-gray-700 space-y-5">
                <div class="flex items-center justify-between border-b border-gray-100 dark:border-gray-700 pb-3">
                    <h3 class="text-lg font-bold text-gray-900 dark:text-white">Reabertura Formal de Competência</h3>
                    <button wire:click="$set('showReopenModal', false)" type="button" class="text-gray-400 hover:text-gray-500">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="space-y-3 text-sm text-gray-600 dark:text-gray-300">
                    <p>
                        A reabertura permite novos apontamentos, tratamentos e conferências na competência fechada. Os snapshots históricos anteriores permanecem íntegros para fins de fiscalização e auditoria.
                    </p>

                    <div class="space-y-1.5">
                        <label class="block text-xs font-semibold text-gray-700 dark:text-gray-300 uppercase">
                            Justificativa Formal Obrigatória <span class="text-rose-500">* (Mínimo 10 caracteres)</span>
                        </label>
                        <textarea
                            wire:model="reopenReason"
                            rows="3"
                            placeholder="Informe a motivação jurídica/operacional para reabertura da competência..."
                            class="w-full rounded-xl border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm p-3 focus:ring-indigo-500 focus:border-indigo-500"
                        ></textarea>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100 dark:border-gray-700">
                    <button
                        wire:click="$set('showReopenModal', false)"
                        type="button"
                        class="px-4 py-2 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-xl transition"
                    >
                        Cancelar
                    </button>
                    <button
                        wire:click="confirmReopenPeriod"
                        type="button"
                        class="px-5 py-2 text-sm font-semibold text-white bg-amber-600 hover:bg-amber-700 rounded-xl shadow-sm transition"
                    >
                        Confirmar Reabertura Auditada
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- MODAL UNIFICADO: CORRIGIR PONTO (PTRP) --}}
    @include('components.ptrp.point-adjustment-modal')
</div>
