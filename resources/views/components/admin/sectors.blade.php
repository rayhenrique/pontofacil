<?php

use App\Domain\Company\Services\SectorScopeService;
use App\Enums\UserRole;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Gerenciar Setores')] class extends Component
{
    public $sectorId = null;

    public $name = '';

    public $description = '';

    public $manager_id = '';

    /** @var array<int, int|string> */
    public array $manager_ids = [];

    public string $selectedManagerToAdd = '';

    public $latitude = '';

    public $longitude = '';

    public $allowed_radius_meters = '';

    public $qr_code_hash = '';

    public bool $gps_enforcement_enabled = false;

    public $showModal = false;

    public $showQrModal = false;

    public ?int $selectedSectorId = null;

    public $selectedQrHash = '';

    public $selectedSectorName = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);
    }

    public function openCreateModal(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $this->reset([
            'sectorId', 'name', 'description', 'manager_id', 'manager_ids', 'selectedManagerToAdd',
            'latitude', 'longitude', 'allowed_radius_meters', 'qr_code_hash',
            'gps_enforcement_enabled',
        ]);
        $this->showModal = true;
    }

    public function openEditModal($id): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $sector = Sector::with('managers')->findOrFail($id);
        $this->sectorId = $sector->id;
        $this->name = $sector->name;
        $this->description = $sector->description ?? '';
        $this->manager_ids = $sector->managers->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
        $this->manager_id = '';
        $this->selectedManagerToAdd = '';
        $this->latitude = $sector->latitude !== null ? (string) $sector->latitude : '';
        $this->longitude = $sector->longitude !== null ? (string) $sector->longitude : '';
        $this->allowed_radius_meters = $sector->allowed_radius_meters !== null ? (string) $sector->allowed_radius_meters : '';
        $this->qr_code_hash = $sector->qr_code_hash ?? '';
        $this->gps_enforcement_enabled = (bool) ($sector->gps_enforcement_enabled ?? false);
        $this->showModal = true;
    }

    public function addManager($userId = null): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $candidate = $userId ?? $this->selectedManagerToAdd;
        if ($candidate === '' || $candidate === null) {
            return;
        }

        $id = (int) $candidate;
        $currentIds = array_map('intval', $this->manager_ids);

        if ($id > 0 && ! in_array($id, $currentIds, true)) {
            $currentIds[] = $id;
            $this->manager_ids = array_values(array_unique($currentIds));
        }

        $this->selectedManagerToAdd = '';
    }

    public function removeManager(int $userId): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $this->manager_ids = array_values(array_filter(
            array_map('intval', $this->manager_ids),
            static fn (int $id): bool => $id !== $userId
        ));
        $this->manager_id = '';
    }

    public function toggleManager(int $userId): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $currentIds = array_map('intval', $this->manager_ids);
        if (in_array($userId, $currentIds, true)) {
            $this->removeManager($userId);
        } else {
            $this->addManager($userId);
        }
    }

    public function generateSectorQrCode(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $this->qr_code_hash = Str::random(40);
    }

    public function clearSectorQrCode(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $this->qr_code_hash = '';
    }

    public function clearSectorLocation(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        $this->latitude = '';
        $this->longitude = '';
        $this->allowed_radius_meters = '';
        $this->gps_enforcement_enabled = false;
    }

    public function openQrModal($id): void
    {
        $user = Auth::user();
        abort_unless($user !== null, 401);

        $sector = Sector::findOrFail($id);
        abort_unless(app(SectorScopeService::class)->canViewSectorQrCode($user, $sector), 403);
        abort_unless($sector->hasCustomQrCode(), 404);

        $this->selectedSectorId = (int) $sector->id;
        $this->selectedSectorName = $sector->name;
        $this->selectedQrHash = $sector->qr_code_hash ?? '';
        $this->showQrModal = true;
        $this->dispatch('render-sector-qr', hash: $this->selectedQrHash);
    }

    public function save(): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        if ($this->manager_ids === [] && $this->manager_id !== '' && $this->manager_id !== null) {
            $this->manager_ids = [(int) $this->manager_id];
        }

        $this->manager_ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $this->manager_ids),
            static fn (int $id): bool => $id > 0
        )));

        $rules = [
            'name' => ['required', 'string', 'max:255', Rule::unique('sectors', 'name')->ignore($this->sectorId)],
            'description' => 'nullable|string|max:255',
            'manager_ids' => ['nullable', 'array'],
            'manager_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->whereNull('deleted_at')
                    ->where('role', UserRole::Manager->value),
            ],
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'allowed_radius_meters' => 'nullable|integer|min:10|max:10000',
            'qr_code_hash' => 'nullable|string|max:255',
            'gps_enforcement_enabled' => 'boolean',
        ];

        if ($this->gps_enforcement_enabled) {
            $rules['latitude'] = 'required|numeric|between:-90,90';
            $rules['longitude'] = 'required|numeric|between:-180,180';
            $rules['allowed_radius_meters'] = 'required|integer|min:10|max:10000';
        }

        $this->validate($rules, [
            'manager_ids.*.exists' => 'Um ou mais usuários selecionados não existem ou não possuem perfil de Gestor elegível.',
            'latitude.required' => 'Para exigir localização (trava de GPS), é obrigatório configurar uma Latitude válida.',
            'longitude.required' => 'Para exigir localização (trava de GPS), é obrigatório configurar uma Longitude válida.',
            'allowed_radius_meters.required' => 'Para exigir localização (trava de GPS), é obrigatório configurar um Raio permitido válido (mínimo de 10 metros).',
        ]);

        $primaryManagerId = $this->manager_ids[0] ?? null;

        $data = [
            'name' => $this->name,
            'description' => $this->description,
            'manager_id' => $primaryManagerId,
            'latitude' => ($this->latitude !== '' && $this->latitude !== null) ? $this->latitude : null,
            'longitude' => ($this->longitude !== '' && $this->longitude !== null) ? $this->longitude : null,
            'allowed_radius_meters' => ($this->allowed_radius_meters !== '' && $this->allowed_radius_meters !== null) ? (int) $this->allowed_radius_meters : null,
            'qr_code_hash' => $this->qr_code_hash ?: null,
            'gps_enforcement_enabled' => (bool) $this->gps_enforcement_enabled,
        ];

        if ($this->sectorId) {
            $sector = Sector::findOrFail($this->sectorId);
            $sector->update($data);
            $sector->syncManagers($this->manager_ids);

            session()->flash('message', 'Setor atualizado com sucesso.');
            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Setor Atualizado!',
                'message' => 'As informações e regras do setor foram atualizadas com sucesso.',
            ]);
        } else {
            $sector = Sector::create($data);
            $sector->syncManagers($this->manager_ids);

            session()->flash('message', 'Setor criado com sucesso.');
            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Setor Cadastrado!',
                'message' => 'O novo setor foi registrado com sucesso.',
            ]);
        }

        $this->reset([
            'sectorId', 'name', 'description', 'manager_id', 'manager_ids', 'selectedManagerToAdd',
            'latitude', 'longitude', 'allowed_radius_meters', 'qr_code_hash',
            'gps_enforcement_enabled',
        ]);
        $this->showModal = false;
    }

    public function delete($id): void
    {
        abort_unless(Auth::user()?->isAdmin(), 403);

        Sector::findOrFail($id)->delete();
        session()->flash('message', 'Setor removido.');
        $this->dispatch('app-modal-alert', [
            'type' => 'info',
            'title' => 'Setor Removido',
            'message' => 'O setor foi excluído com sucesso.',
        ]);
    }

    public string $search = '';

    public function clearSearch(): void
    {
        $this->search = '';
    }

    public function with(): array
    {
        $query = Sector::with(['managers', 'establishment'])->orderBy('name');
        if (! empty(trim($this->search))) {
            $term = '%'.trim($this->search).'%';
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhereHas('managers', function ($mq) use ($term): void {
                        $mq->where('users.name', 'like', $term);
                    });
            });
        }

        $eligibleManagers = User::where('role', UserRole::Manager)
            ->orderBy('name')
            ->get();

        return [
            'sectors' => $query->get(),
            'eligibleManagers' => $eligibleManagers,
        ];
    }
};
?>

<div class="max-w-7xl mx-auto py-2 sm:py-6 px-1 sm:px-6 lg:px-8" x-data="sectorAdminComponent()" x-on:render-sector-qr.window="renderModalQrCode($event.detail.hash)">
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200/80 p-4 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
            <div>
                <h2 class="text-xl sm:text-2xl font-bold text-gray-900">Gerenciar Setores</h2>
                <p class="text-xs sm:text-sm text-gray-500 mt-0.5">Departamentos, áreas organizacionais, múltiplos responsáveis e regras híbridas de ponto (GPS e QR Code)</p>
            </div>
            <button wire:click="openCreateModal" class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2.5 bg-indigo-600 text-white rounded-xl hover:bg-indigo-700 text-sm font-semibold shadow-sm transition">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                Adicionar Setor
            </button>
        </div>

        @if (session()->has('message'))
            <div class="mb-4 rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-emerald-800 text-sm font-medium">
                {{ session('message') }}
            </div>
        @endif

        <!-- Barra de Busca -->
        <div class="mt-4 mb-4">
            <div class="relative max-w-md">
                <input
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Buscar setor por nome, descrição ou responsável..."
                    class="w-full pl-9 pr-9 py-2 text-sm border border-gray-300 rounded-xl focus:ring-indigo-500 focus:border-indigo-500"
                    aria-label="Buscar setor por nome, descrição ou responsável"
                />
                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-gray-400">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                    </svg>
                </div>
                @if(! empty($search))
                    <button
                        wire:click="clearSearch"
                        type="button"
                        class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600 min-h-[44px] min-w-[44px] justify-center"
                        title="Limpar busca"
                        aria-label="Limpar busca"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                @endif
            </div>
            <div wire:loading wire:target="search" class="pt-1.5 text-xs text-indigo-600 font-semibold" aria-live="polite">
                Filtrando setores…
            </div>
        </div>

        <!-- Visualização Mobile (Cards Verticais - sm:hidden) -->
        <div class="sm:hidden space-y-3 mt-4">
            @forelse($sectors as $sector)
                <div wire:key="mobile-sector-{{ $sector->id }}" class="bg-gray-50 rounded-xl p-4 border border-gray-200 space-y-3">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="font-mono text-xs text-gray-400">#{{ $sector->id }}</span>
                                <h3 class="font-bold text-gray-900 text-sm">{{ $sector->name }}</h3>
                            </div>
                            @if($sector->description)
                                <p class="text-xs text-gray-500 mt-0.5">{{ $sector->description }}</p>
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-1.5 items-center">
                        @if($sector->hasCustomQrCode())
                            <button wire:click="openQrModal({{ $sector->id }})" title="Clique para exibir ou imprimir o QR Code exclusivo" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200 hover:bg-indigo-100 transition min-h-[36px]">
                                <svg class="w-3.5 h-3.5 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 3.75 9.375v-4.5ZM3.75 14.625c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5a1.125 1.125 0 0 1-1.125-1.125v-4.5ZM13.5 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 13.5 9.375v-4.5Z" />
                                </svg>
                                QR Setor
                            </button>
                        @endif

                        @if($sector->hasCustomLocation())
                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200">
                                <svg class="w-3.5 h-3.5 text-blue-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
                                </svg>
                                GPS Setor ({{ $sector->allowed_radius_meters ? $sector->allowed_radius_meters . 'm' : 'Padrão' }})
                            </span>
                        @endif

                        @if($sector->gps_enforcement_enabled)
                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-bold bg-amber-50 text-amber-900 border border-amber-300" title="Registro de ponto permitido exclusivamente dentro do raio do setor">
                                <svg class="w-3.5 h-3.5 text-amber-700" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                                </svg>
                                GPS Obrigatório
                            </span>
                        @endif

                        @if(!$sector->hasCustomQrCode() && !$sector->hasCustomLocation())
                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-medium bg-gray-100 text-gray-600 border border-gray-200">
                                Matriz (Padrão Global)
                            </span>
                        @endif
                    </div>

                    <div class="text-xs text-gray-600">
                        <span class="font-medium text-gray-500 block mb-1">Responsáveis:</span>
                        @if($sector->managers->isNotEmpty())
                            <div class="flex flex-wrap gap-1.5">
                                @foreach($sector->managers as $manager)
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-indigo-100 text-indigo-800">
                                        {{ $manager->name }} ({{ $manager->role->label() }})
                                    </span>
                                @endforeach
                            </div>
                        @else
                            <span class="text-gray-400 italic">Não definido</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-gray-200">
                        @if($sector->hasCustomQrCode())
                            <button wire:click="openQrModal({{ $sector->id }})" type="button" class="inline-flex items-center justify-center px-3 py-2 text-xs font-semibold text-indigo-700 bg-white border border-gray-300 rounded-lg shadow-2xs hover:bg-gray-50 min-h-[44px]">
                                Ver QR
                            </button>
                            <a href="{{ route('admin.sectors.qr-print', ['sector' => $sector->id, 'print' => 1]) }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center px-3 py-2 text-xs font-semibold text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg shadow-2xs hover:bg-indigo-100 min-h-[44px]">
                                Imprimir QR
                            </a>
                        @endif
                        <button wire:click="openEditModal({{ $sector->id }})" type="button" class="inline-flex items-center justify-center px-3 py-2 text-xs font-semibold text-indigo-700 bg-white border border-gray-300 rounded-lg shadow-2xs hover:bg-gray-50 min-h-[44px]">
                            Editar
                        </button>
                        <button type="button" @click="confirmDeleteSector({{ $sector->id }}, '{{ addslashes($sector->name) }}')" class="inline-flex items-center justify-center px-3 py-2 text-xs font-semibold text-red-700 bg-white border border-red-200 rounded-lg shadow-2xs hover:bg-red-50 min-h-[44px]">
                            Excluir
                        </button>
                    </div>
                </div>
            @empty
                <div class="p-8 text-center text-sm text-gray-500 bg-gray-50 rounded-xl border border-dashed border-gray-300">
                    <p class="font-medium text-gray-700">Nenhum setor localizado.</p>
                    @if(! empty($search))
                        <button wire:click="clearSearch" type="button" class="mt-2 text-xs font-semibold text-indigo-600 hover:underline min-h-[44px] inline-flex items-center">
                            Limpar busca para ver todos
                        </button>
                    @else
                        <button wire:click="openCreateModal" class="mt-2 text-indigo-600 hover:text-indigo-900 font-semibold min-h-[44px] inline-flex items-center">
                            Clique aqui para adicionar o primeiro setor.
                        </button>
                    @endif
                </div>
            @endforelse
        </div>

        <!-- Tabela Desktop (hidden sm:block) -->
        <div class="hidden sm:block overflow-x-auto -mx-4 sm:mx-0 border border-gray-200 rounded-xl shadow-xs mt-4">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th scope="col" class="px-4 sm:px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">ID</th>
                        <th scope="col" class="px-4 sm:px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Nome</th>
                        <th scope="col" class="px-4 sm:px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Regra de Validação</th>
                        <th scope="col" class="px-4 sm:px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Responsáveis</th>
                        <th scope="col" class="px-4 sm:px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Ações</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    @forelse($sectors as $sector)
                        <tr wire:key="desktop-sector-{{ $sector->id }}" class="hover:bg-gray-50 transition">
                            <td class="px-4 sm:px-6 py-4 whitespace-nowrap text-sm text-gray-500 font-mono">{{ $sector->id }}</td>
                            <td class="px-4 sm:px-6 py-4 whitespace-nowrap">
                                <div class="text-sm font-bold text-gray-900">{{ $sector->name }}</div>
                                @if($sector->description)
                                    <div class="text-xs text-gray-500 truncate max-w-xs">{{ $sector->description }}</div>
                                @endif
                            </td>
                            <td class="px-4 sm:px-6 py-4 whitespace-nowrap">
                                <div class="flex flex-wrap gap-1.5 items-center">
                                    @if($sector->hasCustomQrCode())
                                        <button wire:click="openQrModal({{ $sector->id }})" title="Clique para exibir ou imprimir o QR Code exclusivo" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200 hover:bg-indigo-100 transition min-h-[32px]">
                                            <svg class="w-3.5 h-3.5 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 3.75 9.375v-4.5ZM3.75 14.625c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5a1.125 1.125 0 0 1-1.125-1.125v-4.5ZM13.5 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 13.5 9.375v-4.5Z" />
                                            </svg>
                                            QR Setor
                                        </button>
                                    @endif

                                    @if($sector->hasCustomLocation())
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200" title="Latitude: {{ $sector->latitude }}, Longitude: {{ $sector->longitude }} (Raio: {{ $sector->allowed_radius_meters ?? 'Global' }}m)">
                                            <svg class="w-3.5 h-3.5 text-blue-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
                                            </svg>
                                            GPS Setor ({{ $sector->allowed_radius_meters ? $sector->allowed_radius_meters . 'm' : 'Padrão' }})
                                        </span>
                                    @endif

                                    @if($sector->gps_enforcement_enabled)
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-bold bg-amber-50 text-amber-900 border border-amber-300" title="Registro de ponto permitido exclusivamente dentro do raio do setor">
                                            <svg class="w-3.5 h-3.5 text-amber-700" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                                            </svg>
                                            GPS Obrigatório
                                        </span>
                                    @endif

                                    @if(!$sector->hasCustomQrCode() && !$sector->hasCustomLocation())
                                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-medium bg-gray-100 text-gray-600 border border-gray-200">
                                            <svg class="w-3.5 h-3.5 text-gray-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" />
                                            </svg>
                                            Matriz (Padrão Global)
                                        </span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 sm:px-6 py-4 text-sm text-gray-500">
                                @if($sector->managers->isNotEmpty())
                                    <div class="flex flex-wrap gap-1.5 max-w-md">
                                        @foreach($sector->managers as $manager)
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-indigo-100 text-indigo-800">
                                                {{ $manager->name }} ({{ $manager->role->label() }})
                                            </span>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="text-gray-400 italic">Não definido</span>
                                @endif
                            </td>
                            <td class="px-4 sm:px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                @if($sector->hasCustomQrCode())
                                    <button wire:click="openQrModal({{ $sector->id }})" class="text-indigo-600 hover:text-indigo-900 font-medium mr-3 min-h-[44px] inline-flex items-center">Ver QR</button>
                                    <a href="{{ route('admin.sectors.qr-print', ['sector' => $sector->id, 'print' => 1]) }}" target="_blank" rel="noopener" class="text-indigo-600 hover:text-indigo-900 font-medium mr-3 min-h-[44px] inline-flex items-center">Imprimir QR</a>
                                @endif
                                <button wire:click="openEditModal({{ $sector->id }})" class="text-indigo-600 hover:text-indigo-900 font-medium mr-3 min-h-[44px] inline-flex items-center">Editar</button>
                                <button type="button" @click="confirmDeleteSector({{ $sector->id }}, '{{ addslashes($sector->name) }}')" class="text-red-600 hover:text-red-900 font-medium min-h-[44px] inline-flex items-center">Excluir</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 sm:px-6 py-12 text-center text-sm text-gray-500">
                                <div class="flex flex-col items-center justify-center space-y-2">
                                    <p class="font-medium text-gray-700">Nenhum setor localizado.</p>
                                    @if(! empty($search))
                                        <button wire:click="clearSearch" type="button" class="text-xs font-semibold text-indigo-600 hover:underline min-h-[44px] inline-flex items-center">
                                            Limpar busca para ver todos
                                        </button>
                                    @else
                                        <button wire:click="openCreateModal" class="mt-2 text-indigo-600 hover:text-indigo-900 font-semibold min-h-[44px] inline-flex items-center">
                                            Clique aqui para adicionar o primeiro setor.
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Modal Adicionar/Editar Setor (Mobile & Desktop Friendly) -->
    @if($showModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true" wire:transition>
        <!-- Backdrop overlay -->
        <div class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs transition-opacity" aria-hidden="true" wire:click="$set('showModal', false)"></div>

        <div class="flex min-h-screen items-center justify-center p-4 text-center sm:p-0">
            <div class="relative z-10 w-full max-w-2xl transform overflow-hidden rounded-2xl bg-white p-6 text-left shadow-2xl transition-all sm:my-8">
                <div>
                    <h3 class="text-lg leading-6 font-bold text-gray-900 border-b pb-3" id="modal-title">
                        {{ $sectorId ? 'Editar Setor' : 'Cadastrar Novo Setor' }}
                    </h3>
                    <div class="mt-4">
                        <form wire:submit="save" class="space-y-4">
                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Nome do Setor</label>
                                <input type="text" wire:model="name" class="block w-full px-3 py-2.5 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500" required placeholder="Ex: Tecnologia da Informação ou Filial Ponta Verde">
                                @error('name') <span class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                            </div>

                            <div>
                                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Descrição <span class="text-gray-400 font-normal lowercase">(opcional)</span></label>
                                <textarea wire:model="description" rows="2" class="block w-full px-3 py-2.5 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500" placeholder="Breve resumo sobre o departamento ou filial"></textarea>
                                @error('description') <span class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                            </div>

                            <!-- Seleção Múltipla de Responsáveis pelo Setor -->
                            <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 space-y-3">
                                <div>
                                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                        Responsáveis pelo setor (opcional)
                                    </label>
                                    <p class="text-[11px] text-gray-500 mt-0.5">
                                        Selecione um ou mais gestores/coordenadores que responderão por este setor.
                                    </p>
                                </div>

                                @php
                                    $selectedIdsInt = array_map('intval', $manager_ids);
                                    $selectedManagerModels = $eligibleManagers->filter(fn ($u) => in_array((int) $u->id, $selectedIdsInt, true));
                                    $availableToAdd = $eligibleManagers->reject(fn ($u) => in_array((int) $u->id, $selectedIdsInt, true));
                                @endphp

                                <!-- Lista de selecionados com botão de remoção individual -->
                                <div class="min-h-[38px] p-2.5 bg-white border border-gray-200 rounded-xl flex flex-wrap gap-2 items-center">
                                    @forelse($selectedManagerModels as $selectedManager)
                                        <span wire:key="selected-manager-{{ $selectedManager->id }}" class="inline-flex items-center gap-1.5 pl-3 pr-1.5 py-1 rounded-full text-xs font-semibold bg-indigo-100 text-indigo-800 border border-indigo-200">
                                            <span>{{ $selectedManager->name }} ({{ $selectedManager->role->label() }})</span>
                                            <button type="button"
                                                    wire:click="removeManager({{ $selectedManager->id }})"
                                                    title="Remover {{ $selectedManager->name }}"
                                                    aria-label="Remover {{ $selectedManager->name }}"
                                                    class="inline-flex items-center justify-center w-5 h-5 rounded-full text-indigo-600 hover:bg-indigo-200 hover:text-indigo-900 transition">
                                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                            </button>
                                        </span>
                                    @empty
                                        <span class="text-xs text-gray-400 italic">Nenhum responsável selecionado (setor sem responsável vinculado).</span>
                                    @endforelse
                                </div>

                                <!-- Seletor para adicionar gestores -->
                                <div class="flex flex-col sm:flex-row gap-2">
                                    <select wire:model="selectedManagerToAdd"
                                            aria-label="Selecionar gestor para adicionar ao setor"
                                            class="block w-full px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white">
                                        <option value="">Adicionar gestor responsável...</option>
                                        @foreach($availableToAdd as $managerOption)
                                            <option value="{{ $managerOption->id }}">{{ $managerOption->name }} ({{ $managerOption->role->label() }})</option>
                                        @endforeach
                                    </select>
                                    <button type="button"
                                            wire:click="addManager"
                                            class="inline-flex items-center justify-center px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-semibold whitespace-nowrap shadow-2xs transition">
                                        Adicionar Responsável
                                    </button>
                                </div>

                                @error('manager_ids') <span class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                @error('manager_ids.*') <span class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                            </div>

                            <!-- Seção de Estrutura Híbrida Inteligente (Fallback) -->
                            <div class="rounded-xl border border-indigo-100 bg-indigo-50/40 p-4 space-y-4 mt-2">
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1">
                                    <h4 class="text-sm font-bold text-gray-900 flex items-center gap-1.5">
                                        <svg class="w-4 h-4 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
                                        </svg>
                                        Regras de Ponto do Setor (Estrutura Híbrida)
                                    </h4>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-indigo-100 text-indigo-800 w-fit">Fallback Inteligente</span>
                                </div>
                                <p class="text-xs text-gray-600 leading-relaxed">
                                    Deixe em branco para usar automaticamente o <strong>QR Code e GPS globais da empresa</strong>. Caso preencha, o sistema validará este setor conforme suas coordenadas e/ou QR Code próprios.
                                </p>

                                <!-- QR Code do Setor -->
                                <div class="border-t border-indigo-100 pt-3 space-y-2">
                                    <div class="flex items-center justify-between">
                                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                            QR Code Próprio do Setor <span class="text-gray-400 font-normal lowercase">(opcional)</span>
                                        </label>
                                        @if($qr_code_hash)
                                            <span class="text-[11px] text-indigo-700 font-semibold bg-indigo-50 px-2 py-0.5 rounded border border-indigo-200">QR Code Ativo</span>
                                        @else
                                            <span class="text-[11px] text-gray-500 italic">Usando QR Code global da empresa</span>
                                        @endif
                                    </div>
                                    <div class="flex flex-col sm:flex-row gap-2 items-center">
                                        <input type="text" wire:model="qr_code_hash" readonly
                                            placeholder="Deixe em branco para usar o QR da Empresa"
                                            class="block w-full px-3 py-2 text-xs font-mono bg-white border border-gray-300 rounded-xl text-gray-700 focus:outline-hidden">
                                        <div class="flex gap-2 w-full sm:w-auto">
                                            <button type="button" wire:click="generateSectorQrCode"
                                                class="flex-1 sm:flex-initial inline-flex items-center justify-center px-3 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-semibold whitespace-nowrap shadow-2xs transition">
                                                Gerar Próprio
                                            </button>
                                            @if($qr_code_hash)
                                                <button type="button" wire:click="clearSectorQrCode"
                                                    class="flex-1 sm:flex-initial inline-flex items-center justify-center px-3 py-2 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-xl text-xs font-semibold whitespace-nowrap transition">
                                                    Usar Global
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                    @error('qr_code_hash') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                </div>

                                <!-- Coordenadas GPS do Setor -->
                                <div class="border-t border-indigo-100 pt-3 space-y-3">
                                    <div class="flex items-center justify-between">
                                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider">
                                            Geolocalização do Setor (GPS) <span class="text-gray-400 font-normal lowercase">(opcional)</span>
                                        </label>
                                        @if($latitude || $longitude || $allowed_radius_meters)
                                            <button type="button" wire:click="clearSectorLocation"
                                                class="text-xs text-indigo-600 hover:text-indigo-800 font-medium">
                                                Limpar GPS (Usar Matriz)
                                            </button>
                                        @endif
                                    </div>
                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                        <div>
                                            <label class="block text-[11px] font-medium text-gray-500 mb-0.5">Latitude</label>
                                            <input type="text" wire:model="latitude" placeholder="Ex: -9.665800"
                                                class="block w-full px-3 py-2 text-xs font-mono bg-white border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500">
                                            @error('latitude') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                        </div>
                                        <div>
                                            <label class="block text-[11px] font-medium text-gray-500 mb-0.5">Longitude</label>
                                            <input type="text" wire:model="longitude" placeholder="Ex: -35.735000"
                                                class="block w-full px-3 py-2 text-xs font-mono bg-white border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500">
                                            @error('longitude') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                        </div>
                                        <div>
                                            <label class="block text-[11px] font-medium text-gray-500 mb-0.5">Raio (metros)</label>
                                            <input type="number" wire:model="allowed_radius_meters" min="10" max="10000" placeholder="Padrão: Empresa"
                                                class="block w-full px-3 py-2 text-xs bg-white border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500">
                                            @error('allowed_radius_meters') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                        </div>
                                    </div>
                                    <button type="button" @click="detectLocation()"
                                        class="w-full inline-flex items-center justify-center px-3 py-2 bg-white hover:bg-gray-50 text-indigo-700 border border-indigo-200 rounded-xl text-xs font-semibold shadow-2xs transition">
                                        <svg class="w-3.5 h-3.5 mr-1.5 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
                                        </svg>
                                        Capturar Minha Posição GPS Atual para este Setor
                                    </button>

                                    <!-- Trava de Bloqueio Opcional por GPS -->
                                    <div class="p-3 bg-indigo-50/50 rounded-xl border border-indigo-100 space-y-1.5">
                                        <label class="flex items-start gap-2.5 cursor-pointer">
                                            <input type="checkbox" wire:model="gps_enforcement_enabled"
                                                class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 mt-0.5">
                                            <div>
                                                <span class="text-xs font-bold text-gray-900 block">
                                                    Exigir localização dentro do perímetro para registrar ponto
                                                </span>
                                                <span class="text-[11px] text-gray-500 block leading-tight">
                                                    Quando ativado, os registros de ponto dos colaboradores vinculados a este setor somente serão aceitos com localização válida dentro da área configurada.
                                                </span>
                                            </div>
                                        </label>
                                        @error('gps_enforcement_enabled') <span class="text-red-500 text-xs block">{{ $message }}</span> @enderror
                                    </div>
                                </div>
                            </div>

                            <div class="mt-5 sm:mt-6 flex flex-col-reverse sm:flex-row sm:justify-end gap-3 border-t pt-4">
                                <button type="button" wire:click="$set('showModal', false)" class="w-full sm:w-auto inline-flex justify-center rounded-xl border border-gray-300 px-4 py-2.5 bg-white text-sm font-semibold text-gray-700 hover:bg-gray-50">
                                    Cancelar
                                </button>
                                <button type="submit" class="w-full sm:w-auto inline-flex justify-center rounded-xl px-5 py-2.5 bg-indigo-600 text-sm font-semibold text-white hover:bg-indigo-700 shadow-sm">
                                    <span wire:loading.remove wire:target="save">{{ $sectorId ? 'Atualizar Setor' : 'Salvar Setor' }}</span>
                                    <span wire:loading wire:target="save">Salvando...</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endif

    <!-- Modal de Visualização e Impressão do QR Code do Setor -->
    @if($showQrModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="qr-modal-title" role="dialog" aria-modal="true" wire:transition>
        <div class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs transition-opacity" aria-hidden="true" wire:click="$set('showQrModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4 text-center sm:p-0">
            <div class="relative z-10 w-full max-w-md transform overflow-hidden rounded-2xl bg-white p-6 text-center shadow-2xl transition-all sm:my-8">
                <h3 class="text-lg font-bold text-gray-900 mb-1" id="qr-modal-title">
                    QR Code do Setor: {{ $selectedSectorName }}
                </h3>
                <p class="text-xs text-gray-500 mb-4">Fixe este QR Code no departamento ou filial para registro de ponto exclusivo deste setor.</p>

                <div id="sector-print-area" class="flex flex-col items-center p-6 bg-gray-50 border border-gray-200 rounded-2xl text-center mb-5">
                    <div class="mb-3">
                        <span class="text-sm font-bold text-gray-900 tracking-tight">PontoFácil • {{ $selectedSectorName }}</span>
                        <p class="text-xs text-gray-500">Ponto Eletrônico por Setor</p>
                    </div>

                    <canvas id="sector-qr-canvas" class="rounded-xl shadow-xs bg-white p-3 border border-gray-200"></canvas>

                    <div class="mt-4 max-w-[260px]">
                        <p class="text-xs text-gray-400 font-mono break-all">{{ $selectedQrHash }}</p>
                        <p class="text-xs text-indigo-700 font-semibold mt-2">Exclusivo para colaboradores deste setor</p>
                    </div>
                </div>

                <div class="flex flex-col sm:flex-row gap-2 justify-end">
                    <button type="button" wire:click="$set('showQrModal', false)" class="w-full sm:w-auto px-4 py-2.5 text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-xl transition">
                        Fechar
                    </button>
                    @if($selectedSectorId)
                        <a href="{{ route('admin.sectors.qr-print', ['sector' => $selectedSectorId, 'print' => 1]) }}"
                           target="_blank"
                           rel="noopener"
                           class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2.5 text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 rounded-xl shadow-xs transition">
                            <svg class="w-4 h-4 mr-1.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24-1.076-.672-2.152-1.34-3.08-1.528-2.122-4.004-3.52-6.88-3.749m12.35 15.029v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75A2.25 2.25 0 0 0 4.5 15.75v6.75m15 0v-6.75a2.25 2.25 0 0 0-2.25-2.25H16.5m3.75 9H3.75" />
                            </svg>
                            Imprimir QR Code
                        </a>
                    @endif
                </div>
            </div>
        </div>
    </div>
    @endif

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('sectorAdminComponent', () => ({
                confirmDeleteSector(id, name) {
                    window.showModalConfirm({
                        title: 'Excluir Setor',
                        message: `Tem certeza que deseja excluir o setor "${name}"? Esta ação removerá o setor do sistema.`,
                        confirmText: 'Sim, Excluir',
                        cancelText: 'Cancelar',
                        isDanger: true,
                        onConfirm: () => {
                            @this.call('delete', id);
                        }
                    });
                },

                detectLocation() {
                    if (!navigator.geolocation) {
                        window.showModalAlert('warning', 'Geolocalização Indisponível', 'Geolocalização não é suportada pelo seu navegador.');
                        return;
                    }
                    navigator.geolocation.getCurrentPosition(
                        (pos) => {
                            @this.set('latitude', pos.coords.latitude.toFixed(6));
                            @this.set('longitude', pos.coords.longitude.toFixed(6));
                            if (!@this.get('allowed_radius_meters')) {
                                @this.set('allowed_radius_meters', 100);
                            }
                            window.showModalAlert('success', 'Localização Capturada!', 'As coordenadas GPS do setor foram capturadas com sucesso.');
                        },
                        (err) => {
                            window.showModalAlert('error', 'Falha ao Obter Localização', 'Não foi possível obter a localização: ' + err.message);
                        },
                        { enableHighAccuracy: true, timeout: 10000 }
                    );
                },

                renderModalQrCode(hash) {
                    this.$nextTick(() => {
                        const canvas = document.getElementById('sector-qr-canvas');
                        if (!canvas || !window.QRCode || !hash) return;
                        window.QRCode.toCanvas(canvas, hash, {
                            width: 220,
                            margin: 1,
                            color: {
                                dark: '#1e1b4b',
                                light: '#ffffff'
                            }
                        }, (error) => {
                            if (error) console.error('Erro ao renderizar QR Code do setor:', error);
                        });
                    });
                }
            }));
        });
    </script>
</div>
