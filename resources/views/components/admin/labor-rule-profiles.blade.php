<?php

use App\Domain\LaborRules\OccurrenceRules;
use App\Domain\PTRP\Services\OccurrencePreviewService;
use App\Enums\LaborRuleApprovalStatus;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\LaborRuleProfile;
use App\Enums\WorkScheduleModality;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Perfis Normativos - RH')] class extends Component
{
    use WithPagination;

    // Filtros de busca
    public string $search = '';
    public string $regimeFilter = '';
    public string $statusFilter = '';
    public string $validityFilter = '';

    // Modais de Controle
    public bool $showFormModal = false;
    public bool $showViewModal = false;
    public bool $showApproveModal = false;
    public bool $showRevokeModal = false;
    public bool $showReview = false;

    private const MODALITIES = [
        'standard' => 'Administrativa',
        'continuous' => 'Horário corrido',
        '6x1' => 'Escala 6×1',
        '12x36' => '12×36 · 36 h de descanso',
        '24x72' => '24×72 · 72 h de descanso',
        'shift_turn' => 'Turnos especiais',
    ];

    // Identificadores de Contexto
    #[Locked]
    public ?int $selectedProfileId = null;
    #[Locked]
    public ?int $editingProfileId = null;
    #[Locked]
    public ?int $parentProfileId = null;
    #[Locked]
    public bool $isCreatingVersion = false;

    // Campos do Formulário
    public string $name = '';
    public string $code = '';
    public string $legal_regime = 'municipal_statutory';
    public string $jurisdiction = 'municipal';
    public string $entity_name = '';
    public string $legal_reference = '';
    public string $description = '';
    public string $effective_from = '';
    public ?string $effective_until = null;
    public string $change_reason = '';

    // Modalidades autorizadas
    public array $allowed_modalities = ['standard'];

    // Parâmetros de apuração (configuration)
    public string $night_start_time = '22:00';
    public string $night_end_time = '05:00';
    public ?float $additional_percentage = 20.0;
    public ?int $reduced_hour_seconds = 3150;
    public bool $apply_reduced_hour = true;
    public bool $apply_extension = true;
    public bool $scale_12x36_compensates_extension = false;
    public bool $scale_12x36_compensates_holidays = false;
    #[Locked]
    public string $holiday_treatment = 'normal';
    public bool $deduct_break_from_night = true;

    #[Locked]
    public array $originalConfig = [];

    public array $occurrenceRules = [];

    public array $simulation = ['registration' => '', 'type' => 'vacation', 'from' => '', 'until' => '', 'start' => '', 'end' => '', 'source' => ''];

    #[Locked]
    public ?array $preview = null;

    public function updatedSimulation(): void
    {
        $this->preview = null;
    }

    public function simulate(OccurrencePreviewService $service): void
    {
        abort_unless(config('occurrences.ui_enabled', false), 404);

        $this->preview = null;
        $data = $this->validate([
            'simulation' => ['required', 'array:registration,type,from,until,start,end,source'],
            'simulation.registration' => ['required', 'string', 'max:100'],
            'simulation.type' => ['required', 'string'],
            'simulation.from' => ['required', 'string'],
            'simulation.until' => ['required', 'string'],
            'simulation.start' => ['nullable', 'string'],
            'simulation.end' => ['nullable', 'string'],
            'simulation.source' => ['nullable', 'string'],
        ])['simulation'];
        $id = Employee::where('registration_number', trim($data['registration']))->value('id');
        if (! $id) {
            $this->addError('simulation.registration', 'Matrícula não encontrada.');

            return;
        }

        $this->preview = $service->preview(
            Auth::user(), $id, $data['type'], $data['from'], $data['until'],
            $data['type'] === 'partial_certificate' ? ($data['start'] ?? null) : null,
            $data['type'] === 'partial_certificate' ? ($data['end'] ?? null) : null,
            $data['type'] === 'compensatory_rest' ? ($data['source'] ?? null) : null,
        );
    }

    // Revogação
    public string $revocation_reason = '';

    public function boot(): void
    {
        abort_unless(Auth::user()?->role === UserRole::Admin, 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedRegimeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedValidityFilter(): void
    {
        $this->resetPage();
    }

    public function updatedLegalRegime(string $value): void
    {
        $this->occurrenceRules = [];
        $regime = LegalRegime::tryFrom($value);
        if ($regime) {
            $this->jurisdiction = $regime->defaultJurisdiction() ?? 'municipal';
            if ($regime === LegalRegime::CLT) {
                $this->additional_percentage = max(20.0, $this->additional_percentage);
                $this->scale_12x36_compensates_extension = true;
                $this->scale_12x36_compensates_holidays = true;
                $this->holiday_treatment = 'scale_offset';
            } elseif ($regime === LegalRegime::FederalStatutory) {
                $this->additional_percentage = max(25.0, $this->additional_percentage);
                $this->scale_12x36_compensates_extension = false;
                $this->scale_12x36_compensates_holidays = false;
                $this->holiday_treatment = 'normal';
            }
        }
    }

    public function openCreateModal(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    public function openEditDraftModal(int $id): void
    {
        $profile = LaborRuleProfile::findOrFail($id);

        if (! $profile->isDraft()) {
            $this->dispatch('app-modal-alert', [
                'type' => 'error',
                'title' => 'Perfil Já Aprovado',
                'message' => 'Perfis já aprovados e vigentes não podem ser editados retroativamente. Crie uma nova versão para manter a integridade histórica.',
            ]);

            return;
        }

        $this->resetForm();
        $this->editingProfileId = $profile->id;
        $this->parentProfileId = $profile->parent_profile_id;
        $this->change_reason = $profile->change_reason ?? '';
        $this->isCreatingVersion = false;
        $this->populateFromProfile($profile);
        $this->showFormModal = true;
    }

    public function openCreateNextVersionModal(int $id): void
    {
        $profile = LaborRuleProfile::approved()->findOrFail($id);
        $this->resetForm();
        $this->parentProfileId = $profile->id;
        $this->isCreatingVersion = true;
        $this->populateFromProfile($profile);
        $this->code = '';
        $this->occurrenceRules = [];
        $this->allowed_modalities = array_values(array_intersect($this->allowed_modalities, ['standard']));
        $this->name = $profile->name . ' (Nova Versão)';
        $this->effective_from = Carbon::today()->startOfMonth()->addMonth()->format('Y-m-d');
        $this->effective_until = null;
        $this->change_reason = "Revisão normativa baseada na versão {$profile->version}.";
        $this->showFormModal = true;
    }

    public function openViewModal(int $id): void
    {
        $this->resetErrorBag();
        $this->selectedProfileId = $id;
        $this->resetPage('linkedPage');
        $this->showViewModal = true;
    }

    public function openApproveModal(int $id): void
    {
        $profile = LaborRuleProfile::findOrFail($id);
        if (! $profile->isDraft()) {
            return;
        }
        $this->selectedProfileId = $id;
        $this->resetErrorBag();
        $this->showViewModal = false;
        $this->showApproveModal = true;
    }

    public function confirmApproval(): void
    {
        if (! $this->selectedProfileId) {
            return;
        }

        DB::transaction(function () {
            // Hierarquia global de travas: Company (X) -> ClosedPeriod (year/month ASC) -> LaborRuleProfile (id ASC)
            Company::query()->orderBy('id')->lockForUpdate()->first();

            $preview = LaborRuleProfile::select(['id', 'parent_profile_id', 'effective_from', 'effective_until'])
                ->findOrFail($this->selectedProfileId);

            $lockIds = array_values(array_unique(array_filter([$preview->id, $preview->parent_profile_id])));
            sort($lockIds);

            $closed = ClosedPeriod::where('status', 'closed')
                ->whereRaw('year * 100 + month >= ?', [(int) $preview->effective_from->format('Ym')])
                ->when($preview->effective_until && ! $preview->parent_profile_id, fn ($query) =>
                    $query->whereRaw('year * 100 + month <= ?', [(int) $preview->effective_until->format('Ym')]))
                ->orderBy('year')
                ->orderBy('month')
                ->lockForUpdate()
                ->first();

            $lockedProfiles = LaborRuleProfile::whereIn('id', $lockIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $profile = $lockedProfiles->get($this->selectedProfileId) ?? LaborRuleProfile::lockForUpdate()->findOrFail($this->selectedProfileId);
            $this->ensureDraft($profile);
            $from = $profile->effective_from;
            $until = $profile->effective_until;
            $parent = $profile->parent_profile_id
                ? ($lockedProfiles->get($profile->parent_profile_id) ?? $profile->parentProfile()->lockForUpdate()->firstOrFail())
                : null;

            if ($parent && (! $parent->isApproved() || $from->lt(today()) || $from->lte($parent->effective_from)
                || ($parent->effective_until && $from->lte($parent->effective_until)))) {
                throw ValidationException::withMessages([
                    'approval' => 'Revise a versão de origem e o início da vigência. Evite retroatividade ou sobreposição com uma vigência já delimitada.',
                ]);
            }

            if (! $closed) {
                $closed = ClosedPeriod::where('status', 'closed')
                    ->whereRaw('year * 100 + month >= ?', [(int) $from->format('Ym')])
                    ->when($until && (! $parent || $parent->effective_until), fn ($query) =>
                        $query->whereRaw('year * 100 + month <= ?', [(int) $until->format('Ym')]))
                    ->orderBy('year')
                    ->orderBy('month')
                    ->sharedLock()
                    ->first();
            }

            if ($closed) {
                throw ValidationException::withMessages(['approval' => 'A alteração alcança uma competência fechada. Revise a vigência.']);
            }

            if ($parent && $parent->childVersions()->approved()->orderBy('id')->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['approval' => 'Já existe uma revisão aprovada. Crie a próxima versão a partir dela.']);
            }

            $profile->approve(Auth::user());
            if ($parent && ! $parent->effective_until) {
                $parent->update(['effective_until' => $from->copy()->subDay()]);
            }
        });

        $this->showApproveModal = false;
        $this->selectedProfileId = null;
        session()->flash('message', 'Perfil aprovado. Confira as vigências dos vínculos antes de gerar plantões.');
    }

    private function ensureDraft(LaborRuleProfile $profile): void
    {
        if (! $profile->isDraft()) {
            throw ValidationException::withMessages(['approval' => 'O perfil deixou de ser rascunho. Atualize a lista.']);
        }
    }

    public function openRevokeModal(int $id): void
    {
        $this->selectedProfileId = $id;
        $this->revocation_reason = '';
        $this->showRevokeModal = true;
    }

    public function confirmRevocation(): void
    {
        $this->validate([
            'revocation_reason' => 'required|string|min:6|max:1000',
        ], [
            'revocation_reason.required' => 'Informe a fundamentação formal ou motivo da revogação do perfil.',
            'revocation_reason.min' => 'O motivo deve conter ao menos 6 caracteres para fins de auditoria.',
        ]);

        if (! $this->selectedProfileId) {
            return;
        }

        $profile = DB::transaction(function () {
            Company::query()->orderBy('id')->lockForUpdate()->first();
            $profile = LaborRuleProfile::approved()->lockForUpdate()->findOrFail($this->selectedProfileId);
            $profile->revoke(Auth::user(), $this->revocation_reason);

            return $profile;
        });

        $this->showRevokeModal = false;
        $this->selectedProfileId = null;
        $this->revocation_reason = '';

        session()->flash('message', "Perfil normativo '{$profile->name}' revogado com sucesso. Novas escalas sob este perfil não poderão mais ser atribuídas.");
        $this->dispatch('app-modal-alert', [
            'type' => 'info',
            'title' => 'Perfil Revogado',
            'message' => "O perfil '{$profile->name}' foi revogado e arquivado para consultas históricas.",
        ]);
    }

    public function save(): void
    {
        $user = Auth::user();
        $this->validate([
            'name' => 'required|string|min:4|max:150',
            'code' => [
                'nullable',
                'string',
                'max:60',
                Rule::unique('labor_rule_profiles', 'code')->ignore($this->editingProfileId),
            ],
            'legal_regime' => ['required', Rule::enum(LegalRegime::class)],
            'jurisdiction' => 'required|string|max:30',
            'entity_name' => 'nullable|string|max:150',
            'legal_reference' => 'required|string|min:4|max:255',
            'description' => 'nullable|string|max:1000',
            'effective_from' => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'allowed_modalities' => 'required|array|min:1',
            'allowed_modalities.*' => ['string', 'distinct', Rule::in(array_merge(
                array_keys(self::MODALITIES), $this->editingProfileId ? ($this->originalConfig['allowed_modalities'] ?? []) : []
            ))],
            'night_start_time' => 'required|date_format:H:i',
            'night_end_time' => 'required|date_format:H:i',
            'additional_percentage' => 'required|numeric|min:0|max:100',
            'reduced_hour_seconds' => 'required|integer|min:1800|max:3600',
        ], [
            'legal_reference.required' => 'Informe a norma que fundamenta o perfil.',
            'name.required' => 'Informe o nome do perfil.',
            'name.min' => 'Use pelo menos quatro caracteres no nome.',
            'code.unique' => 'Já existe um perfil com esse código.',
            'effective_from.required' => 'Informe o início da vigência.',
            'additional_percentage.required' => 'Informe o adicional noturno.',
            'reduced_hour_seconds.required' => 'Informe a duração da hora reduzida.',
            'reduced_hour_seconds.min' => 'Use pelo menos 1.800 segundos.',
            'reduced_hour_seconds.max' => 'Use até 3.600 segundos.',
            'allowed_modalities.*.in' => 'Selecione as jornadas disponíveis no perfil.',
            'allowed_modalities.required' => 'Selecione ao menos uma modalidade autorizada pela norma.',
            'effective_until.after_or_equal' => 'A data final de vigência não pode ser anterior à data de início.',
        ]);

        $config = $this->formConfig();
        $occurrencesEnabled = config('occurrences.ui_enabled', false);
        if ($occurrencesEnabled) {
            $config['occurrence_rules'] = array_filter($this->occurrenceRules, fn ($value) => $value !== null && $value !== '');
            OccurrenceRules::validate($config['occurrence_rules']);
        }
        if (! $occurrencesEnabled || (! $config['occurrence_rules'] && ! $this->editingProfileId && ! $this->isCreatingVersion)) {
            unset($config['occurrence_rules']);
        }

        try {
            DB::transaction(function () use ($config, $user, $occurrencesEnabled) {
                Company::query()->orderBy('id')->sharedLock()->first();
                if ($this->isCreatingVersion && $this->parentProfileId) {
                    $parent = LaborRuleProfile::approved()->lockForUpdate()->findOrFail($this->parentProfileId);
                    $config = $this->mergeConfig($parent, $config);
                    if (! $occurrencesEnabled) {
                        unset($config['occurrence_rules']);
                    }
                    $newVersion = $parent->createNextVersion([
                        'name' => $this->name,
                        'legal_regime' => $this->legal_regime,
                        'jurisdiction' => $this->jurisdiction,
                        'entity_name' => $this->entity_name ?: null,
                        'legal_reference' => $this->legal_reference,
                        'description' => $this->description ?: null,
                        'effective_from' => $this->effective_from,
                        'effective_until' => $this->effective_until ?: null,
                        'change_reason' => $this->change_reason ?: "Nova versão baseada na versão {$parent->version}",
                        'configuration' => $config,
                    ], $user);

                    session()->flash('message', "Nova versão {$newVersion->version} criada como rascunho com sucesso! Revise os parâmetros e aprove para ativá-la.");
                } elseif ($this->editingProfileId) {
                    $profile = LaborRuleProfile::lockForUpdate()->findOrFail($this->editingProfileId);
                    $this->ensureDraft($profile);
                    $config = $this->mergeConfig($profile, $config);
                    $profile->update([
                        'name' => $this->name,
                        'code' => $this->code ?: $profile->code,
                        'change_reason' => $this->change_reason ?: $profile->change_reason,
                        'legal_regime' => $this->legal_regime,
                        'jurisdiction' => $this->jurisdiction,
                        'entity_name' => $this->entity_name ?: null,
                        'legal_reference' => $this->legal_reference,
                        'description' => $this->description ?: null,
                        'effective_from' => $this->effective_from,
                        'effective_until' => $this->effective_until ?: null,
                        'configuration' => $config,
                    ]);

                    session()->flash('message', 'Perfil em rascunho atualizado com sucesso.');
                } else {
                    $finalCode = ! empty(trim($this->code))
                        ? trim($this->code)
                        : strtolower(preg_replace('/[^a-z0-9_-]/', '', str_replace(' ', '-', $this->name))).'-'.substr(md5(uniqid()), 0, 5);

                    LaborRuleProfile::create([
                        'name' => $this->name,
                        'code' => $finalCode,
                        'legal_regime' => $this->legal_regime,
                        'jurisdiction' => $this->jurisdiction,
                        'entity_name' => $this->entity_name ?: null,
                        'legal_reference' => $this->legal_reference,
                        'description' => $this->description ?: null,
                        'effective_from' => $this->effective_from,
                        'effective_until' => $this->effective_until ?: null,
                        'approval_status' => LaborRuleApprovalStatus::Draft,
                        'version' => 1,
                        'configuration' => $config,
                    ]);

                    session()->flash('message', 'Perfil normativo cadastrado em Rascunho com sucesso. Revise os parâmetros e clique em Aprovar quando estiver homologado.');
                }
            });

            $this->showFormModal = false;
            $this->resetForm();
            $this->dispatch('app-modal-alert', [
                'type' => 'success',
                'title' => 'Perfil Normativo Salvo',
                'message' => 'Rascunho salvo. Confira a vigência e as jornadas antes de aprovar.',
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(str_replace('configuration.', '', $key), $messages[0]);
            }
        } catch (\Exception $e) {
            report($e);
            $this->addError('name', 'Não foi possível salvar. Confira os dados e tente novamente.');
        }
    }

    private function formConfig(): array
    {
        return [
            'night_start_time' => $this->night_start_time,
            'night_end_time' => $this->night_end_time,
            'additional_percentage' => (float) $this->additional_percentage,
            'reduced_hour_seconds' => (int) $this->reduced_hour_seconds,
            'apply_reduced_hour' => (bool) $this->apply_reduced_hour,
            'apply_extension' => (bool) $this->apply_extension,
            'scale_12x36_compensates_extension' => (bool) $this->scale_12x36_compensates_extension,
            'scale_12x36_compensates_holidays' => (bool) $this->scale_12x36_compensates_holidays,
            'holiday_treatment' => $this->holiday_treatment,
            'deduct_break_from_night' => (bool) $this->deduct_break_from_night,
            'allowed_modalities' => array_values($this->allowed_modalities),
            'occurrence_rules' => $this->occurrenceRules,
        ];
    }

    private function mergeConfig(LaborRuleProfile $profile, array $config): array
    {
        $merged = $profile->configuration ?? [];
        foreach ($config as $key => $value) {
            if ($value != $this->originalConfig[$key]) {
                $merged[$key] = $value;
            }
        }

        return $merged;
    }

    private function populateFromProfile(LaborRuleProfile $profile): void
    {
        $this->name = $profile->name;
        $this->code = $profile->code;
        $this->legal_regime = $profile->legal_regime?->value ?? (string) $profile->legal_regime;
        $this->jurisdiction = $profile->jurisdiction;
        $this->entity_name = $profile->entity_name ?? '';
        $this->legal_reference = $profile->legal_reference;
        $this->description = $profile->description ?? '';
        $this->effective_from = $profile->effective_from->format('Y-m-d');
        $this->effective_until = $profile->effective_until?->format('Y-m-d');

        $cfg = $profile->configuration ?? [];
        $this->occurrenceRules = $cfg['occurrence_rules'] ?? [];
        $this->allowed_modalities = $cfg['allowed_modalities'] ?? ['standard'];
        $this->night_start_time = $cfg['night_start_time'] ?? '22:00';
        $this->night_end_time = $cfg['night_end_time'] ?? '05:00';
        $this->additional_percentage = (float) ($cfg['additional_percentage'] ?? 20.0);
        $this->reduced_hour_seconds = (int) ($cfg['reduced_hour_seconds'] ?? 3150);
        $this->apply_reduced_hour = ! empty($cfg['apply_reduced_hour']);
        $this->apply_extension = ! empty($cfg['apply_extension']);
        $this->scale_12x36_compensates_extension = ! empty($cfg['scale_12x36_compensates_extension']);
        $this->scale_12x36_compensates_holidays = ! empty($cfg['scale_12x36_compensates_holidays']);
        $this->holiday_treatment = $cfg['holiday_treatment'] ?? 'normal';
        $this->deduct_break_from_night = ! empty($cfg['deduct_break_from_night']);
        $this->originalConfig = $this->formConfig();
    }

    private function resetForm(): void
    {
        $this->resetExcept('search', 'regimeFilter', 'statusFilter', 'validityFilter', 'paginators', 'showReview');
        $this->effective_from = today()->toDateString();
        $this->resetErrorBag();
    }

    private function reviewLinks(Carbon $today): \Illuminate\Contracts\Pagination\Paginator
    {
        $special = array_filter(WorkScheduleModality::cases(), fn ($mode) => $mode->requiresSpecialAuthorization());
        $specialSchedule = fn ($query) => $query->whereIn('modality', array_column($special, 'value'));

        $links = Employee::query()
            ->where(fn ($query) => $query->whereHas('workSchedule', $specialSchedule)
                ->orWhereHas('workScheduleAssignments', fn ($assignments) => $assignments->activeAt($today)
                    ->whereHas('workSchedule', $specialSchedule)))
            ->with([
                'user:id,name', 'workSchedule', 'laborRuleProfile',
                'workScheduleAssignments' => fn ($query) => $query->activeAt($today)->with('workSchedule'),
                'laborRuleProfileAssignments' => fn ($query) => $query
                    ->whereDate('effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today))
                    ->with('laborRuleProfile'),
            ])->orderBy('id')->simplePaginate(15, ['id', 'user_id', 'registration_number', 'legal_regime',
                'normative_entity', 'work_schedule_id', 'labor_rule_profile_id'], 'reviewPage');

        return $links->through(function (Employee $employee) use ($today) {
            $schedule = $employee->getWorkScheduleForDate($today);
            $profile = $employee->laborRuleProfileAssignments->first()?->laborRuleProfile ?? $employee->laborRuleProfile;
            // A resolução sem vínculo pode criar um perfil padrão. A revisão é somente leitura.
            $warning = match (true) {
                ! $schedule?->modality?->requiresSpecialAuthorization() => 'Escala especial substituída por outra vigência.',
                ! $schedule->isAuthorizedForRegime($employee->legal_regime) => 'Regime incompatível com a escala.',
                ! $profile => 'Sem perfil explícito. Confira o padrão aplicável.',
                ! $employee->isProfileCompatible($profile, $today) => 'Vínculo incompatível. Confira aprovação, vigência, regime e ente.',
                default => $schedule->modalityAuthorizationErrorFor($employee, $today),
            };

            return [
                'employee' => $employee, 'schedule' => $schedule, 'warning' => $warning, 'profile' => $profile,
            ];
        });
    }

    public function with(): array
    {
        $today = Carbon::today()->format('Y-m-d');

        $query = LaborRuleProfile::query();

        if (! empty(trim($this->search))) {
            $term = '%'.trim($this->search).'%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('code', 'like', $term)
                    ->orWhere('legal_reference', 'like', $term)
                    ->orWhere('entity_name', 'like', $term);
            });
        }

        if (! empty($this->regimeFilter)) {
            $query->where('legal_regime', $this->regimeFilter);
        }

        if (! empty($this->statusFilter)) {
            $query->where('approval_status', $this->statusFilter);
        }

        if ($this->validityFilter === 'active') {
            $query->whereDate('effective_from', '<=', $today)
                ->where(function ($q) use ($today) {
                    $q->whereNull('effective_until')
                        ->orWhere('effective_until', '>=', $today);
                });
        } elseif ($this->validityFilter === 'expired') {
            $query->whereNotNull('effective_until')
                ->where('effective_until', '<', $today);
        }

        $profiles = $query->orderBy('legal_regime')
            ->orderBy('name')
            ->orderBy('version', 'desc')->orderBy('id')
            ->paginate(15);

        $viewingProfile = $this->selectedProfileId && ($this->showViewModal || $this->showApproveModal)
            ? LaborRuleProfile::with($this->showViewModal ? ['approvedByUser', 'revokedByUser', 'parentProfile'] : [])
                ->findOrFail($this->selectedProfileId)
            : null;

        return [
            'profiles' => $profiles,
            'essentialTypes' => OccurrenceRules::TYPES,
            'subtypes' => OccurrenceRules::SUBTYPES,
            'effects' => OccurrenceRules::EFFECTS,
            'modalities' => self::MODALITIES,
            'viewingProfile' => $viewingProfile,
            'linked' => $this->showViewModal && $viewingProfile
                ? $viewingProfile->employees()->with('user:id,name')->orderBy('id')->paginate(10, ['id', 'user_id', 'registration_number', 'cpf'], 'linkedPage')
                : null,
            'review' => $this->showReview ? $this->reviewLinks(today()) : null,
            'regimes' => LegalRegime::cases(),
            'approvalStatuses' => LaborRuleApprovalStatus::cases(),
        ];
    }
};
?>

<div class="mx-auto max-w-7xl space-y-4 px-4 py-6 text-sm text-slate-700 sm:px-6 lg:px-8">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Perfis normativos</h1>
            <p class="mt-1 text-slate-600">Consulte regras e vigências. Para mudar um perfil aprovado, crie uma versão.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="$toggle('showReview')" aria-expanded="{{ $showReview ? 'true' : 'false' }}" class="rounded-xl border border-slate-300 bg-white px-3 py-2.5 font-semibold hover:bg-slate-50">
                {{ $showReview ? 'Ocultar vínculos' : 'Revisar vínculos' }}
            </button>
            <button type="button" wire:click="openCreateModal" class="rounded-xl bg-indigo-600 px-4 py-2.5 font-semibold text-white hover:bg-indigo-700">Novo perfil</button>
        </div>
    </header>

    @if (config('occurrences.ui_enabled', false))
    <details class="rounded-xl border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-semibold text-indigo-800">Prévia de ocorrência</summary>
        <p class="my-3">Use a matrícula e o perfil aprovado em cada data. A simulação não registra ocorrências nem movimenta o banco de horas.</p>
        <form wire:submit="simulate" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label>Matrícula<input required wire:model="simulation.registration" class="block w-full rounded-lg border-slate-300"></label>
            <label>Modalidade
                <select wire:model.live="simulation.type" class="block w-full rounded-lg border-slate-300">
                    @foreach ($essentialTypes + $subtypes as $type => $label)
                        <option value="{{ $type }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Primeiro dia<input required type="date" wire:model="simulation.from" class="block w-full rounded-lg border-slate-300"></label>
            <label>Último dia<input required type="date" wire:model="simulation.until" class="block w-full rounded-lg border-slate-300"></label>
            @if (($simulation['type'] ?? '') === 'partial_certificate')
                <label>Início<input required type="time" wire:model="simulation.start" class="block w-full rounded-lg border-slate-300"></label>
                <label>Fim<input required type="time" wire:model="simulation.end" class="block w-full rounded-lg border-slate-300"></label>
            @elseif (($simulation['type'] ?? '') === 'compensatory_rest')
                <label class="sm:col-span-2">Identificador da compensação aprovada<input wire:model="simulation.source" class="block w-full rounded-lg border-slate-300"></label>
            @endif
            <button type="submit" class="self-end rounded-lg bg-indigo-700 px-4 py-2 font-semibold text-white">Simular impacto</button>
        </form>
        @foreach ($errors->getMessages() as $field => $messages)
            @if (str_starts_with($field, 'simulation') || in_array($field, ['start', 'end', 'from', 'until', 'source', 'type'], true))
                <p role="alert" class="mt-2 text-red-700">{{ $messages[0] }}</p>
            @endif
        @endforeach
        @if ($preview)
            <div wire:dirty.remove wire:target="simulation" class="mt-4 overflow-x-auto" aria-live="polite">
                <p>Competências afetadas · {{ implode(', ', $preview['competences']) }}</p>
                @if ($preview['closed'])
                    <p class="font-semibold text-amber-800">Simulação bloqueada por competência fechada · {{ implode(', ', $preview['closed']) }}</p>
                @else
                    <table class="mt-2 w-full text-left text-xs">
                        <caption class="mb-2 text-left">Minutos antes das tolerâncias e da destinação. O bruto desconta a previsão simulada do trabalho. O saldo inclui a justificativa. Traço indica resultado indisponível.</caption>
                        <thead><tr>
                            @foreach (['Dia', 'Perfil', 'Efeito', 'Previsão original', 'Trabalho', 'Previsão simulada', 'Justificativa', 'Falta', 'Bruto', 'Saldo', 'Alertas'] as $label)
                                <th class="p-2">{{ $label }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($preview['days'] as $row)
                                <tr class="border-t border-slate-200">
                                    <td class="whitespace-nowrap p-2">{{ $row['date'] }}</td>
                                    <td class="p-2">{{ $row['profile'] ?? '—' }}</td>
                                    <td class="p-2">{{ $effects[$row['effect'] ?? ''] ?? '—' }} {{ $row['source'] ?? '' }}</td>
                                    @foreach (['before', 'worked', 'scheduled', 'justified', 'absence', 'gross', 'balance'] as $metric)
                                        <td class="p-2 tabular-nums">{{ $row[$metric] ?? '—' }}</td>
                                    @endforeach
                                    <td class="p-2 text-amber-800">{{ implode(' ', $row['warnings']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endif
    </details>
    @endif

    @if (session()->has('message'))
        <p role="status" class="rounded-xl bg-emerald-50 p-3 text-emerald-900">{{ session('message') }}</p>
    @endif

    @if ($review)
        <section class="space-y-2 rounded-2xl border border-slate-200 bg-white p-4">
            <h2 class="font-bold text-slate-900">Vínculos de plantão em {{ today()->format('d/m/Y') }}</h2>
            <p>Confira escalas especiais e vínculos legados. A revisão considera o perfil explícito e não altera cadastros.</p>
            @forelse ($review as $item)
                <div class="grid gap-1 border-t border-slate-100 py-2 md:grid-cols-3" wire:key="link-{{ $item['employee']->id }}">
                    <strong>{{ $item['employee']->user?->name }} · {{ $item['employee']->registration_number }}</strong>
                    <span>{{ $item['schedule']?->name }} · {{ $item['profile']?->name ?? 'Sem vínculo' }}</span>
                    <span @class(['font-medium text-amber-800' => $item['warning']])>{{ $item['warning'] ?? 'Perfil compatível hoje' }}</span>
                </div>
            @empty
                <p>Nenhuma escala especial encontrada.</p>
            @endforelse
            {{ $review->links() }}
        </section>
    @endif

    <!-- FILTROS -->
    <div class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-xs space-y-3">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div>
                <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Perfil ou norma</label>
                <div class="relative">
                    <input type="text" wire:model.live.debounce.300ms="search" placeholder="Nome, código, lei ou ente..." class="block w-full pl-9 pr-3 py-2 text-sm border border-slate-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white min-h-[42px]">
                    <svg class="w-4 h-4 text-slate-400 absolute left-3 top-3 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Regime Jurídico</label>
                <select wire:model.live="regimeFilter" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500 min-h-[42px]">
                    <option value="">Todos os Regimes</option>
                    @foreach($regimes as $reg)
                        <option value="{{ $reg->value }}">{{ $reg->label() }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Situação</label>
                <select wire:model.live="statusFilter" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500 min-h-[42px]">
                    <option value="">Todas as Situações</option>
                    @foreach($approvalStatuses as $st)
                        <option value="{{ $st->value }}">{{ $st->isApproved() ? 'Aprovado' : $st->label() }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Vigência</label>
                <select wire:model.live="validityFilter" class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl bg-white focus:ring-2 focus:ring-indigo-500 min-h-[42px]">
                    <option value="">Todas as Vigências</option>
                    <option value="active">No período de vigência</option>
                    <option value="expired">Expirado / Encerrado</option>
                </select>
            </div>
        </div>
    </div>

    <section class="divide-y divide-slate-100 rounded-2xl border border-slate-200 bg-white shadow-xs">
        @forelse ($profiles as $prof)
            <article wire:key="profile-{{ $prof->id }}" class="grid gap-3 p-4 [overflow-wrap:anywhere] lg:grid-cols-[1fr_1fr_auto] lg:items-center">
                <div>
                    <h2 class="font-bold text-slate-900">{{ $prof->name }} <span class="text-xs text-indigo-700">v{{ $prof->version }}</span></h2>
                    <p class="text-xs text-slate-600">{{ $prof->code }} · {{ $prof->legal_regime?->label() }} {{ $prof->entity_name }}</p>
                    <p class="mt-1">{{ $prof->legal_reference }}</p>
                </div>
                <div class="space-y-1">
                    <p class="text-xs">
                        <strong @class(['text-emerald-800' => $prof->isApproved() && $prof->isEffectiveAt(today())])>
                            {{ $prof->isApproved() ? 'Aprovado' : ($prof->isDraft() ? 'Rascunho' : 'Revogado') }}
                        </strong>
                        · {{ $prof->effective_from->format('d/m/Y') }} {{ $prof->effective_until ? 'até '.$prof->effective_until->format('d/m/Y') : 'em diante' }}
                        @if (! $prof->isEffectiveAt(today()))
                            · {{ $prof->effective_from->gt(today()) ? 'Vigência futura' : 'Vigência encerrada' }}
                        @endif
                    </p>
                    <div class="flex flex-wrap gap-1">
                        @foreach ($prof->configuration['allowed_modalities'] ?? ['standard'] as $key)
                            <span class="rounded-md bg-indigo-50 px-2 py-1 text-xs font-medium text-indigo-900">
                                {{ $modalities[$key] ?? $key }}{{ $prof->isModalityAllowed($key) ? '' : ' · bloqueada' }}
                            </span>
                        @endforeach
                    </div>
                </div>
                <div class="flex flex-wrap gap-2 text-sm font-semibold text-indigo-700">
                    <button class="rounded-lg border border-indigo-100 px-3 py-2 hover:bg-indigo-50" wire:click="openViewModal({{ $prof->id }})">Detalhes</button>
                    @if ($prof->isDraft())
                        <button class="px-2 py-2 hover:underline" wire:click="openEditDraftModal({{ $prof->id }})">Editar</button>
                        <button class="px-2 py-2 text-emerald-800 hover:underline" wire:click="openApproveModal({{ $prof->id }})">Aprovar</button>
                    @elseif ($prof->isApproved())
                        <button class="px-2 py-2 hover:underline" wire:click="openCreateNextVersionModal({{ $prof->id }})">Nova versão</button>
                        <button class="px-2 py-2 text-rose-700 hover:underline" wire:click="openRevokeModal({{ $prof->id }})">Revogar</button>
                    @endif
                </div>
            </article>
        @empty
            <p class="p-6 text-center">Nenhum perfil encontrado.</p>
        @endforelse
        @if ($profiles->hasPages())
            <div class="p-4">{{ $profiles->links() }}</div>
        @endif
    </section>

    @if ($showFormModal)
        <div role="dialog" aria-modal="true" aria-labelledby="profile-title" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-2 sm:p-5" wire:keydown.escape="$set('showFormModal', false)">
            <form wire:submit="save" novalidate class="flex max-h-full min-h-0 w-full min-w-0 max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-xl">
                <header class="flex items-center justify-between gap-2 border-b border-slate-200 px-5 py-3">
                    <h2 id="profile-title" class="text-lg font-bold text-slate-900">{{ $isCreatingVersion ? 'Nova versão' : ($editingProfileId ? 'Editar rascunho' : 'Novo perfil normativo') }}</h2>
                    <button type="button" aria-label="Fechar" class="px-2 text-2xl" wire:click="$set('showFormModal', false)">×</button>
                </header>
                <div class="space-y-4 overflow-y-auto p-4 sm:p-5">
                    @if ($errors->any())
                        <div role="alert" class="rounded-xl bg-rose-50 p-3 text-rose-800">
                            @foreach ($errors->all() as $error)
                                <p>{{ $error }}</p>
                            @endforeach
                        </div>
                    @endif
                    @if ($parentProfileId)
                        <p class="rounded-lg bg-amber-50 p-3 text-amber-900">Confira as jornadas desta versão. A aprovação encerra a vigência aberta da anterior na véspera do início, sem transferir vínculos.</p>
                    @endif
                    <fieldset class="grid min-w-0 gap-3 sm:grid-cols-2">
                        <legend class="mb-2 font-bold text-slate-900">Configurações essenciais</legend>
                        <label>Nome do perfil *
                            <input wire:model="name" required maxlength="150" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                        </label>
                        <label>Regime jurídico *
                            <select wire:model.live="legal_regime" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                                @foreach ($regimes as $regime)
                                    <option value="{{ $regime->value }}">{{ $regime->label() }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Esfera *
                            <select wire:model="jurisdiction" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                                @foreach (['municipal' => 'Municipal', 'state' => 'Estadual', 'federal' => 'Federal', 'other' => 'Outra'] as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                                @if (! in_array($jurisdiction, ['municipal', 'state', 'federal', 'other']))
                                    <option value="{{ $jurisdiction }}">{{ $jurisdiction }}</option>
                                @endif
                            </select>
                        </label>
                        <label>Ente ou órgão
                            <input wire:model="entity_name" maxlength="150" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                        </label>
                        <label class="sm:col-span-2">Fundamento legal *
                            <input wire:model="legal_reference" required maxlength="255" placeholder="Informe a lei, o ato ou o acordo aplicável" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                        </label>
                        <label>Início da vigência *
                            <input type="date" wire:model="effective_from" required class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                        </label>
                        <label>Fim da vigência (opcional)
                            <input type="date" wire:model="effective_until" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                        </label>
                        @if ($parentProfileId)
                            <label class="sm:col-span-2">Motivo da revisão
                                <input wire:model="change_reason" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                            </label>
                        @endif
                    </fieldset>

                    <fieldset class="min-w-0 space-y-2" x-data="{ scenario: '{{ $editingProfileId || $parentProfileId ? 'Personalizado' : 'Administrativo' }}' }">
                        <legend class="font-bold text-slate-900">Jornadas previstas na norma *</legend>
                        <div class="flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1">
                            @foreach (['Administrativo', 'Hospitalar', 'Personalizado'] as $scenario)
                                <button type="button" class="grow rounded-lg px-2 py-2 font-semibold" x-on:click="scenario = '{{ $scenario }}'"
                                    x-bind:aria-pressed="scenario === '{{ $scenario }}'" x-bind:class="scenario === '{{ $scenario }}' && 'bg-white text-indigo-700 shadow-xs'">{{ $scenario }}</button>
                            @endforeach
                        </div>
                        <p class="text-xs text-slate-600">
                            <span x-show="scenario === 'Administrativo'">Confira a jornada semanal e o horário corrido.</span>
                            <span x-cloak x-show="scenario === 'Hospitalar'">Confira plantões, descansos e parâmetros noturnos nas opções avançadas.</span>
                            <span x-cloak x-show="scenario === 'Personalizado'">Combine apenas as modalidades previstas no ato.</span>
                            Mudar de cenário não altera a seleção.
                        </p>
                        <div class="grid gap-2 sm:grid-cols-2">
                            @foreach ($modalities as $key => $label)
                                @php($group = in_array($key, ['12x36', '24x72', 'shift_turn']) ? 'Hospitalar' : 'Administrativo')
                                <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2.5 has-checked:border-indigo-400 has-checked:bg-indigo-50"
                                    x-bind:class="scenario === '{{ $group }}' && 'order-first font-semibold'">
                                    <input type="checkbox" wire:model="allowed_modalities" value="{{ $key }}" class="rounded accent-indigo-600">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                        @if ($otherModalities = array_diff($allowed_modalities, array_keys($modalities)))
                            <p class="text-xs">Outras modalidades preservadas no rascunho · {{ implode(', ', $otherModalities) }}</p>
                        @endif
                        @error('allowed_modalities') <p class="text-rose-700">{{ $message }}</p> @enderror
                        <p class="text-xs text-slate-600">Plantões exigem perfil aprovado, compatível e vigente. O perfil CLT padrão não autoriza 24×72. As tolerâncias por marcação e por dia são da escala.</p>
                    </fieldset>

                    @if (config('occurrences.ui_enabled', false))
                    <fieldset class="rounded-xl border border-slate-200 p-3">
                        <legend class="font-bold text-slate-900">Ocorrências para simulação</legend>
                        <p>Habilite apenas efeitos amparados pelo fundamento e pela vigência desta versão. Opções em branco geram pendência normativa.</p>
                        @error('occurrenceRules') <p role="alert" class="text-red-700">{{ $message }}</p> @enderror
                        @foreach (['Essenciais' => $essentialTypes, 'Avançadas · licenças e afastamentos' => $subtypes] as $group => $types)
                            <details @if ($loop->first) open @endif class="mt-3">
                                <summary class="cursor-pointer font-semibold text-indigo-800">{{ $group }}</summary>
                                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                    @foreach ($types as $type => $label)
                                        <label>{{ $label }}
                                            <select wire:model="occurrenceRules.{{ $type }}" class="block w-full rounded-lg border-slate-300 text-sm">
                                                <option value="">Não configurado</option>
                                                @foreach ($effects as $value => $description)
                                                    @if (\App\Domain\LaborRules\OccurrenceRules::accepts($type, $value))
                                                        <option value="{{ $value }}">{{ $description }}</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                        </label>
                                    @endforeach
                                </div>
                            </details>
                        @endforeach
                    </fieldset>
                    @endif
                    <details @if ($errors->hasAny(['code', 'description', 'night_start_time', 'night_end_time', 'additional_percentage', 'reduced_hour_seconds']))open @endif aria-label="Configurações avançadas" class="rounded-xl border border-slate-200 p-3">
                        <summary class="cursor-pointer font-semibold text-indigo-800">Configurações avançadas</summary>
                        <div class="mt-3 grid min-w-0 gap-3 sm:grid-cols-2">
                            @unless ($isCreatingVersion)
                                <label class="sm:col-span-2">Código (automático se vazio)
                                    <input wire:model="code" maxlength="60" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                                </label>
                            @endunless
                            <label class="sm:col-span-2">Descrição
                                <textarea wire:model="description" rows="2" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500"></textarea>
                            </label>
                            <label>Início do período noturno
                                <input type="time" wire:model="night_start_time" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                            </label>
                            <label>Fim do período noturno
                                <input type="time" wire:model="night_end_time" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                            </label>
                            <label>Adicional noturno (%)
                                <input type="number" step="any" wire:model="additional_percentage" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                                @error('additional_percentage') <span class="text-rose-700">{{ $message }}</span> @enderror
                            </label>
                            <label>Hora reduzida (segundos)
                                <input type="number" wire:model="reduced_hour_seconds" class="mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                                @error('reduced_hour_seconds') <span class="text-rose-700">{{ $message }}</span> @enderror
                            </label>
                            @foreach ([
                                'apply_reduced_hour' => 'Aplicar hora reduzida',
                                'apply_extension' => 'Aplicar prorrogação noturna',
                                'scale_12x36_compensates_extension' => '12×36 compensa prorrogação',
                                'scale_12x36_compensates_holidays' => '12×36 compensa feriados',
                                'deduct_break_from_night' => 'Descontar intervalo noturno',
                            ] as $key => $label)
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" wire:model="{{ $key }}" class="rounded accent-indigo-600">{{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </details>
                </div>
                <footer class="flex justify-end gap-2 border-t border-slate-200 px-4 py-3">
                    <button type="button" class="px-3 py-2 font-semibold" wire:click="$set('showFormModal', false)">Cancelar</button>
                    <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 font-semibold text-white hover:bg-indigo-700">Salvar rascunho</button>
                </footer>
            </form>
        </div>
    @endif

    @if (($showViewModal || $showApproveModal) && $viewingProfile)
        <div role="dialog" aria-modal="true" aria-labelledby="profile-summary" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-3">
            <div class="max-h-full w-full max-w-2xl space-y-4 overflow-y-auto rounded-2xl bg-white p-5 shadow-xl [overflow-wrap:anywhere]">
                <header>
                    <h2 id="profile-summary" class="text-lg font-bold text-slate-900">{{ $viewingProfile->name }} · v{{ $viewingProfile->version }}</h2>
                    <p>{{ $viewingProfile->code }} · {{ $viewingProfile->isApproved() ? 'Aprovado' : $viewingProfile->approval_status->label() }}</p>
                    <p>{{ $viewingProfile->legal_regime?->label() }} · {{ $viewingProfile->jurisdiction }} {{ $viewingProfile->entity_name }}</p>
                    <p class="mt-2 font-semibold">{{ $viewingProfile->legal_reference }}</p>
                    <p>{{ $viewingProfile->description }}</p>
                </header>
                <section class="space-y-2 rounded-xl bg-indigo-50 p-4 text-indigo-950">
                    <h3 class="font-bold">Vigência de {{ $viewingProfile->effective_from->format('d/m/Y') }} {{ $viewingProfile->effective_until ? 'até '.$viewingProfile->effective_until->format('d/m/Y') : 'em diante' }}</h3>
                    <p>{{ $viewingProfile->isApproved() && $viewingProfile->isEffectiveAt(today()) ? 'Jornadas permitidas pelo perfil hoje' : 'Jornadas configuradas · perfil sem autorização vigente hoje' }}</p>
                    <ul class="list-inside list-disc">
                        @foreach ($viewingProfile->configuration['allowed_modalities'] ?? ['standard'] as $key)
                            <li>{{ $modalities[$key] ?? $key }}{{ $viewingProfile->isModalityAllowed($key) ? '' : ' · bloqueada pelo perfil' }}</li>
                        @endforeach
                    </ul>
                    <p class="text-xs">Confira o regime, o ente e a vigência na data do plantão. Tolerâncias por marcação e por dia dependem da escala. Entre plantões, o validador considera 11 h, 36 h no 12×36 e 72 h no 24×72.</p>
                </section>
                @if (config('occurrences.ui_enabled', false))
                <section>
                    <h3 class="font-bold">Ocorrências para simulação</h3>
                    @forelse ($viewingProfile->configuration['occurrence_rules'] ?? [] as $type => $effect)
                        <p>{{ ($essentialTypes + $subtypes)[$type] }} · {{ $effects[$effect] }}</p>
                    @empty
                        <p>Sem efeitos configurados.</p>
                    @endforelse
                </section>
                @endif
                <section>
                    <h3 class="font-bold">Trabalho noturno e compensações</h3>
                    <p>{{ $viewingProfile->getNightStartTime() }} às {{ $viewingProfile->getNightEndTime() }} · adicional {{ $viewingProfile->getAdditionalPercentage() === null ? 'não definido' : $viewingProfile->getAdditionalPercentage().'%' }}</p>
                    <p>Hora reduzida {{ $viewingProfile->shouldApplyReducedHour() ? $viewingProfile->getReducedHourSeconds().' s' : 'desativada' }} · prorrogação {{ $viewingProfile->shouldApplyExtension() ? 'ativa' : 'inativa' }}</p>
                    <p>Intervalo {{ !empty($viewingProfile->configuration['deduct_break_from_night']) ? 'descontado' : 'sem desconto configurado' }} · feriados {{ match ($viewingProfile->getHolidayTreatment()) { 'normal' => 'normais', 'scale_offset' => 'compensados pela escala', default => $viewingProfile->getHolidayTreatment() } }}</p>
                    <p>12×36 {{ $viewingProfile->shouldScale12x36CompensateExtension() ? 'compensa' : 'não compensa' }} prorrogação e {{ $viewingProfile->shouldScale12x36CompensateHolidays() ? 'compensa' : 'não compensa' }} feriados.</p>
                </section>

                @if ($showViewModal)
                    <!-- CICLO DE AUDITORIA E VERSÕES -->
                    <div class="p-4 bg-slate-50 rounded-2xl border border-slate-200 space-y-2 text-xs">
                        <span class="font-bold text-slate-500 uppercase block">Rastreabilidade & Auditoria</span>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-slate-600">
                            <div>Homologado por: <strong>{{ $viewingProfile->approvedByUser->name ?? 'Pendente de aprovação' }}</strong></div>
                            <div>Data de Homologação: <strong>{{ $viewingProfile->approved_at ? $viewingProfile->approved_at->format('d/m/Y H:i:s') : '—' }}</strong></div>
                            @if($viewingProfile->isRevoked())
                                <div>Revogado por: <strong>{{ $viewingProfile->revokedByUser->name ?? 'Não identificado' }}</strong></div>
                                <div>Data de Revogação: <strong>{{ $viewingProfile->revoked_at ? $viewingProfile->revoked_at->format('d/m/Y H:i:s') : '—' }}</strong></div>
                                <div class="sm:col-span-2 text-rose-700 bg-rose-50 p-2 rounded-xl border border-rose-200">
                                    <strong>Motivo da Revogação:</strong> {{ $viewingProfile->revocation_reason }}
                                </div>
                            @endif
                            @if($viewingProfile->parent_profile_id)
                                <div class="sm:col-span-2 text-indigo-700">
                                    Derivado da Versão Anterior: <strong>{{ $viewingProfile->parentProfile?->name ?? ('#'.$viewingProfile->parent_profile_id) }}</strong>
                                    @if($viewingProfile->change_reason)
                                        <div class="text-[11px] text-slate-500 mt-0.5">Motivo: {{ $viewingProfile->change_reason }}</div>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>

                    <section>
                        <h3 class="font-bold">Vínculos diretos ({{ $linked->total() }})</h3>
                        @foreach ($linked as $emp)
                            <p>{{ $emp->user?->name }} · {{ $emp->masked_cpf }} · Matrícula {{ $emp->registration_number }}</p>
                        @endforeach
                        {{ $linked->links() }}
                    </section>
                @else
                    <p class="rounded-xl bg-amber-50 p-3 text-amber-900">Confirme a norma e cada jornada selecionada. A aprovação bloqueia a edição.
                        @if ($viewingProfile->parent_profile_id)
                            A vigência aberta da versão anterior termina na véspera. Confira os vínculos dos servidores.
                        @endif
                    </p>
                    @error('approval') <p role="alert" class="text-rose-700">{{ $message }}</p> @enderror
                @endif
                <footer class="flex flex-wrap justify-end gap-2">
                    <button type="button" class="px-3 py-2 font-semibold" wire:click="$set('{{ $showApproveModal ? 'showApproveModal' : 'showViewModal' }}', false)">Fechar</button>
                    @if ($showApproveModal)
                        <button type="button" class="rounded-xl bg-emerald-700 px-4 py-2 font-semibold text-white" wire:click="confirmApproval">Confirmar aprovação</button>
                    @elseif ($viewingProfile->isDraft())
                        <button type="button" class="rounded-xl bg-indigo-600 px-4 py-2 font-semibold text-white" wire:click="openApproveModal({{ $viewingProfile->id }})">Aprovar</button>
                    @endif
                </footer>
            </div>
        </div>
    @endif

    <!-- MODAL DE REVOGAÇÃO -->
    @if($showRevokeModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs" wire:click="$set('showRevokeModal', false)"></div>
        <div class="flex min-h-screen items-center justify-center p-4">
            <div class="relative z-10 w-full max-w-md bg-white rounded-3xl p-6 shadow-2xl text-left space-y-4">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-2xl bg-rose-100 text-rose-700 flex items-center justify-center shrink-0">
                        <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
                    </div>
                    <div>
                        <h3 class="text-lg font-bold text-slate-900">Revogar Perfil Normativo</h3>
                        <p class="text-xs text-slate-500">Encerramento formal de autorizações</p>
                    </div>
                </div>

                <p class="text-sm text-slate-600">
                    Ao revogar este perfil, novas atribuições de escalas especiais serão bloqueadas. As apurações já fechadas permanecerão preservadas conforme o histórico legal.
                </p>

                <div>
                    <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Motivo / Fundamentação da Revogação *</label>
                    <textarea wire:model="revocation_reason" rows="3" placeholder="Ex: Substituído pela Lei Municipal nº 2.500/2026 a partir do próximo exercício..." class="block w-full px-3 py-2 text-sm border border-slate-300 rounded-xl focus:ring-2 focus:ring-rose-500" required></textarea>
                    @error('revocation_reason') <span class="text-xs text-rose-600 block mt-1 font-semibold">{{ $message }}</span> @enderror
                </div>

                <div class="pt-3 border-t border-slate-100 flex flex-wrap items-center justify-end gap-2">
                    <button type="button" wire:click="$set('showRevokeModal', false)" class="min-h-[44px] px-4 py-2 border border-slate-300 rounded-xl text-sm font-semibold text-slate-600 hover:bg-slate-50 transition cursor-pointer">
                        Cancelar
                    </button>
                    <button type="button" wire:click="confirmRevocation" class="min-h-[44px] px-5 py-2 bg-rose-600 text-white rounded-xl text-sm font-semibold hover:bg-rose-700 shadow-sm transition cursor-pointer">
                        Confirmar Revogação
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
