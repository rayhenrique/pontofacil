<?php

use App\Domain\Company\Services\SectorScopeService;
use App\Models\Sector;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Meus Setores')] class extends Component
{
    public bool $showQrModal = false;

    public ?int $selectedSectorId = null;

    public string $selectedSectorName = '';

    public string $selectedQrHash = '';

    public string $search = '';

    public function mount(): void
    {
        $user = Auth::user();
        abort_unless($user && ($user->isAdmin() || $user->isManager()), 403);
    }

    public function clearSearch(): void
    {
        $this->search = '';
    }

    public function openQrModal(int $id): void
    {
        $user = Auth::user();
        abort_unless($user !== null, 401);

        $sector = Sector::find($id);
        abort_unless($sector !== null, 404, 'Setor não encontrado.');

        $scopeService = app(SectorScopeService::class);
        abort_unless(
            $scopeService->canViewSectorQrCode($user, $sector),
            403,
            'Você não tem permissão para visualizar o QR Code deste setor.'
        );

        abort_unless(
            $sector->hasCustomQrCode(),
            404,
            'Este setor utiliza o QR Code global da empresa.'
        );

        $this->selectedSectorId = (int) $sector->id;
        $this->selectedSectorName = (string) $sector->name;
        $this->selectedQrHash = (string) $sector->qr_code_hash;
        $this->showQrModal = true;
        $this->dispatch('render-sector-qr', hash: $this->selectedQrHash);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = Auth::user();
        abort_unless($user !== null, 401);

        $scopeService = app(SectorScopeService::class);
        $query = $scopeService->managedSectorsQuery($user)
            ->with(['establishment', 'managers'])
            ->orderBy('name');

        if (! empty(trim($this->search))) {
            $term = '%'.trim($this->search).'%';
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        return [
            'sectors' => $query->get(),
        ];
    }
};
?>

<div class="max-w-7xl mx-auto py-2 sm:py-6 px-1 sm:px-6 lg:px-8"
     x-data="mySectorsComponent()"
     x-on:render-sector-qr.window="renderModalQrCode($event.detail.hash)">
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200/80 p-4 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
            <div>
                <h2 class="text-xl sm:text-2xl font-bold text-gray-900">Meus Setores</h2>
                <p class="text-xs sm:text-sm text-gray-500 mt-0.5">
                    Consulte e imprima o QR Code exclusivo dos setores sob sua responsabilidade gerencial.
                </p>
            </div>
        </div>

        <!-- Barra de Busca -->
        <div class="mt-4 mb-6">
            <div class="relative max-w-md">
                <input
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Filtrar setor por nome ou descrição..."
                    class="w-full pl-9 pr-9 py-2 text-sm border border-gray-300 rounded-xl focus:ring-indigo-500 focus:border-indigo-500"
                    aria-label="Filtrar setor por nome ou descrição"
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
        </div>

        <!-- Listagem dos Setores Responsáveis -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @forelse($sectors as $sector)
                <div wire:key="my-sector-{{ $sector->id }}" class="rounded-2xl border border-gray-200 bg-gray-50/60 p-5 flex flex-col justify-between gap-4 hover:border-indigo-200 transition">
                    <div class="space-y-2">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-base sm:text-lg font-bold text-gray-900">{{ $sector->name }}</h3>
                                @if($sector->establishment)
                                    <p class="text-xs font-medium text-gray-600 mt-0.5">
                                        Estabelecimento: <span class="font-semibold text-gray-800">{{ $sector->establishment->name }}</span>
                                    </p>
                                @endif
                            </div>

                            @if($sector->hasCustomQrCode())
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-100 text-emerald-800 border border-emerald-200 shrink-0">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-600"></span>
                                    QR Code ativo
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-700 border border-gray-200 shrink-0">
                                    QR Global
                                </span>
                            @endif
                        </div>

                        @if($sector->description)
                            <p class="text-xs text-gray-500">{{ $sector->description }}</p>
                        @endif

                        @if($sector->managers->isNotEmpty())
                            <div class="pt-1">
                                <span class="text-[11px] font-semibold uppercase tracking-wider text-gray-400 block mb-1">Responsáveis vinculados</span>
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach($sector->managers as $manager)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-100">
                                            {{ $manager->name }}
                                        </span>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>

                    <div class="pt-3 border-t border-gray-200/80">
                        @if($sector->hasCustomQrCode())
                            <div class="flex flex-wrap items-center gap-2">
                                <button type="button"
                                        wire:click="openQrModal({{ $sector->id }})"
                                        class="inline-flex items-center justify-center px-3.5 py-2 text-xs sm:text-sm font-semibold text-indigo-700 bg-white border border-indigo-200 rounded-xl hover:bg-indigo-50 transition shadow-2xs min-h-[40px]">
                                    <svg class="w-4 h-4 mr-1.5 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 3.75 9.375v-4.5ZM3.75 14.625c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5a1.125 1.125 0 0 1-1.125-1.125v-4.5ZM13.5 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0 1 13.5 9.375v-4.5Z" />
                                    </svg>
                                    Visualizar QR Code
                                </button>

                                <a href="{{ route('admin.sectors.qr-print', ['sector' => $sector->id, 'print' => 1]) }}"
                                   target="_blank"
                                   rel="noopener"
                                   class="inline-flex items-center justify-center px-3.5 py-2 text-xs sm:text-sm font-semibold text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-2xs min-h-[40px]">
                                    <svg class="w-4 h-4 mr-1.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24-1.076-.672-2.152-1.34-3.08-1.528-2.122-4.004-3.52-6.88-3.749m12.35 15.029v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75A2.25 2.25 0 0 0 4.5 15.75v6.75m15 0v-6.75a2.25 2.25 0 0 0-2.25-2.25H16.5m3.75 9H3.75" />
                                    </svg>
                                    Imprimir QR Code
                                </a>
                            </div>
                        @else
                            <div class="flex items-center gap-2 text-xs text-gray-600 bg-white border border-gray-200 rounded-xl px-3 py-2.5">
                                <svg class="w-4 h-4 text-gray-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span class="font-medium">Este setor utiliza o QR Code global da empresa.</span>
                            </div>
                        @endif
                    </div>
                </div>
            @empty
                <div class="col-span-full p-8 text-center text-sm text-gray-500 bg-gray-50 rounded-2xl border border-dashed border-gray-300">
                    <p class="font-semibold text-gray-700">Nenhum setor vinculado à sua conta no momento.</p>
                    <p class="text-xs text-gray-500 mt-1">Solicite ao Administrador a associação da sua conta aos setores sob sua responsabilidade.</p>
                </div>
            @endforelse
        </div>
    </div>

    <!-- Modal de Visualização e Impressão do QR Code -->
    @if($showQrModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="qr-modal-title" role="dialog" aria-modal="true" wire:transition>
        <div class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs transition-opacity" aria-hidden="true" wire:click="$set('showQrModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4 text-center sm:p-0">
            <div class="relative z-10 w-full max-w-md transform overflow-hidden rounded-2xl bg-white p-6 text-center shadow-2xl transition-all sm:my-8">
                <h3 class="text-lg font-bold text-gray-900 mb-1" id="qr-modal-title">
                    QR Code do Setor: {{ $selectedSectorName }}
                </h3>
                <p class="text-xs text-gray-500 mb-4">Fixe este QR Code no departamento ou filial para registro de ponto exclusivo deste setor.</p>

                <div class="flex flex-col items-center p-6 bg-gray-50 border border-gray-200 rounded-2xl text-center mb-5">
                    <div class="mb-3">
                        <span class="text-sm font-bold text-gray-900 tracking-tight">PontoFácil • {{ $selectedSectorName }}</span>
                        <p class="text-xs text-gray-500">Ponto Eletrônico por Setor</p>
                    </div>

                    <canvas id="my-sector-qr-canvas" class="rounded-xl shadow-xs bg-white p-3 border border-gray-200"></canvas>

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
            Alpine.data('mySectorsComponent', () => ({
                renderModalQrCode(hash) {
                    this.$nextTick(() => {
                        const canvas = document.getElementById('my-sector-qr-canvas');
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

