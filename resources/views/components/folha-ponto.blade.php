<?php

use App\Domain\Calendar\Services\WorkCalendarService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\TimesheetJourneyService;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Enums\LegalRegime;
use App\Enums\ShiftType;
use App\Enums\UserRole;
use App\Enums\WorkScheduleModality;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\SystemSetting;
use App\Models\TreatmentEvent;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('Folha de Ponto de Funcionário')] class extends Component
{
    public $userId;
    public $month;
    public $year;

    // Modelos de Apresentação: 'auto', 'administrative', 'continuous', 'nocturnal', 'shifts', 'blank'
    public string $reportModel = 'auto';

    // Modo de preenchimento: 'punches' (dados apurados PTRP) ou 'blank' (em branco p/ preenchimento manual)
    public string $fillMode = 'punches';

    // Rubricas de conferência: se true exibe 'Registro eletrônico' (nunca ✓ fictício)
    public bool $includeRubrica = true;

    // Alternador para exibição do documento A4 completo no mobile
    public bool $showMobileFullDoc = false;

    // Orientação de impressão: 'auto', 'portrait', 'landscape'
    public string $pageOrientation = 'auto';

    // Quadro complementar opcional de programação de escalas (referência do RH)
    public bool $showComplementarySchedule = false;

    /** @var Collection<string, TreatmentEvent>|null */
    private ?Collection $indexedSnapshotTreatments = null;

    protected function resolveVisibleTreatmentReason(mixed $treatment): string
    {
        $viewer = Auth::user();
        if (! $viewer) {
            return 'Justificativa médica / documental (conteúdo restrito — LGPD)';
        }

        return app(TreatmentPrivacyService::class)->visibleTreatmentReason(
            actor: $viewer,
            treatment: $treatment,
            indexedEvents: $this->indexedSnapshotTreatments,
            targetEmployeeUserId: (int) $this->userId,
        );
    }

    // Cabeçalho Institucional Oficial
    public $headerState = '';
    public $headerEntity = '';
    public $headerSubEntity = '';
    public $headerAddress = '';
    public $headerCnpj = '';
    public $headerPhone = '';
    public $headerEmail = '';
    public ?string $companyLogoUrl = null;
    public bool $isCompanyConfigured = true;
    public array $missingCompanyFields = [];

    // Metadados Funcionais (carregados do cadastro ou do snapshot congelado)
    public $employeeName = '';
    public $workload = '40h';
    public $zone = 'Urbana';
    public $jobTitle = '';
    public $contractType = 'CLT';
    public $location = '';
    public $registrationNumber = '';
    public $cpf = '';
    public $admissionDate = null;
    public $establishmentName = '';
    public bool $isEditedForPreview = false;

    public function mount(?int $userId = null, ?int $month = null, ?int $year = null): void
    {
        $this->month = $month ?? (int) (request('month') ?? now()->month);
        $this->year = $year ?? (int) (request('year') ?? now()->year);

        $currentUser = Auth::user();
        if (! $currentUser) {
            abort(401);
        }

        $targetUserId = $userId ?? (request('userId') !== null ? (int) request('userId') : (int) $currentUser->id);

        $this->validateAuthorizedUserId($targetUserId);
        $this->userId = $targetUserId;

        $this->loadSettings();
        $this->loadEmployeeData();
    }

    public function updatingUserId($value): void
    {
        $this->validateAuthorizedUserId((int) $value);
    }

    public function updatedUserId(): void
    {
        $this->isEditedForPreview = false;
        $this->loadEmployeeData();
    }

    public function updatedReportModel(): void
    {
        $allowedModels = ['auto', 'administrative', 'continuous', 'nocturnal', 'shifts', 'blank'];
        if (! in_array($this->reportModel, $allowedModels, true)) {
            $this->reportModel = 'auto';
        }

        if ($this->reportModel === 'blank') {
            $this->fillMode = 'blank';
        } else {
            $this->fillMode = 'punches';
        }
    }

    public function updatedFillMode(): void
    {
        $allowedModes = ['punches', 'blank'];
        if (! in_array($this->fillMode, $allowedModes, true)) {
            $this->fillMode = 'punches';
        }

        if ($this->fillMode === 'punches' && $this->reportModel === 'blank') {
            $this->reportModel = 'auto';
        }
    }

    public function updatedMonth(): void
    {
        $this->isEditedForPreview = false;
        $this->loadEmployeeData();
    }

    public function updatedYear(): void
    {
        $this->isEditedForPreview = false;
        $this->loadEmployeeData();
    }

    /**
     * Validação rigorosa de autorização no servidor (anti-tampering de parâmetros de URL e Livewire).
     */
    protected function validateAuthorizedUserId(int $targetUserId): void
    {
        $currentUser = Auth::user();
        if (! $currentUser) {
            abort(401);
        }

        if ($targetUserId === (int) $currentUser->id) {
            return;
        }

        if ($currentUser->role === UserRole::Admin) {
            if (! User::where('id', $targetUserId)->exists()) {
                abort(404, 'Colaborador não encontrado.');
            }
            return;
        }

        if ($currentUser->role === UserRole::Manager) {
            $managedSectorIds = app(\App\Domain\Company\Services\SectorScopeService::class)->managedSectorIds($currentUser);
            $allowedUserIds = Employee::whereIn('sector_id', $managedSectorIds)->pluck('user_id');

            if (! $allowedUserIds->contains($targetUserId)) {
                abort(403, 'Acesso não autorizado à folha de ponto deste colaborador.');
            }
            return;
        }

        abort(403, 'Acesso restrito à própria folha de ponto.');
    }

    public function loadSettings(): void
    {
        $company = CurrentCompany::get();
        $establishment = $company->defaultEstablishment();

        // 1. Prioriza dados reais da empresa e do estabelecimento cadastrado
        $this->headerEntity = $company->header_entity ?: ($company->trade_name ?: $company->legal_name);
        $this->headerState = $company->header_state ?: ($company->state ? 'ESTADO DE ' . $company->state : '');
        $this->headerSubEntity = $company->header_sub_entity ?: '';

        $addr = $company->address ?: ($establishment?->address ?: '');
        $city = $company->city ?: ($establishment?->city ?: '');
        $state = $company->state ?: ($establishment?->state ?: '');
        if ($addr && $city) {
            $addr .= " – {$city}";
        }
        if ($addr && $state) {
            $addr .= " – {$state}";
        }
        $this->headerAddress = $addr;

        $this->headerCnpj = $company->formatted_cnpj ?: ($establishment?->identifier_number ?: '');
        $this->headerPhone = $company->phone ?: '';
        $this->headerEmail = $company->email ?: '';
        $this->companyLogoUrl = $company->logo_url;

        // 2. Sobrescritas autorizadas via SystemSetting se cadastradas
        $settings = SystemSetting::whereIn('key', [
            'report_header_state',
            'report_header_entity',
            'report_header_sub_entity',
            'report_header_address',
            'report_header_cnpj',
            'report_header_phone',
            'report_header_email',
            'company_logo_url',
        ])->pluck('value', 'key');

        if (! empty($settings['report_header_state'])) $this->headerState = $settings['report_header_state'];
        if (! empty($settings['report_header_entity'])) $this->headerEntity = $settings['report_header_entity'];
        if (! empty($settings['report_header_sub_entity'])) $this->headerSubEntity = $settings['report_header_sub_entity'];
        if (! empty($settings['report_header_address'])) $this->headerAddress = $settings['report_header_address'];
        if (! empty($settings['report_header_cnpj'])) $this->headerCnpj = $settings['report_header_cnpj'];
        if (! empty($settings['report_header_phone'])) $this->headerPhone = $settings['report_header_phone'];
        if (! empty($settings['report_header_email'])) $this->headerEmail = $settings['report_header_email'];
        if (! empty($settings['company_logo_url'])) $this->companyLogoUrl = $settings['company_logo_url'];

        // 3. Verificação de completude institucional
        $this->missingCompanyFields = [];
        if (empty(trim((string) $this->headerEntity))) {
            $this->missingCompanyFields[] = 'Razão Social / Nome da Entidade';
        }
        if (empty(trim((string) $this->headerCnpj))) {
            $this->missingCompanyFields[] = 'CNPJ da Empresa';
        }
        if (empty(trim((string) $this->headerAddress))) {
            $this->missingCompanyFields[] = 'Endereço do Estabelecimento';
        }

        $this->isCompanyConfigured = empty($this->missingCompanyFields);
    }

    public function loadEmployeeData(): void
    {
        $targetUser = User::with('employee.sector.establishment')->find($this->userId);
        $closedPeriod = ClosedPeriod::findForPeriod($this->year, $this->month);
        $isClosed = $closedPeriod && $closedPeriod->status === 'closed';

        if ($targetUser && $targetUser->employee) {
            $emp = $targetUser->employee;
            $est = $emp->sector?->establishment ?? CurrentCompany::get()->defaultEstablishment();

            // Se competência estiver fechada e não editada na prévia, prioriza snapshot congelado
            if ($isClosed && ! $this->isEditedForPreview) {
                $snapshot = $closedPeriod->currentSnapshots()
                    ->where('employee_id', $emp->id)
                    ->first();

                if ($snapshot && ! empty($snapshot->employee_snapshot)) {
                    $snapEmp = $snapshot->employee_snapshot;
                    $this->employeeName = $snapEmp['name'] ?? 'Informação histórica não disponível';
                    $this->jobTitle = $snapEmp['job_title'] ?? 'Informação histórica não disponível';
                    $this->contractType = $snapEmp['contract_type'] ?? ($snapEmp['legal_regime'] ?? 'Informação histórica não disponível');
                    $this->workload = $snapEmp['workload'] ?? ($snapEmp['workload_description'] ?? 'Informação histórica não disponível');
                    $this->zone = $snapEmp['zone'] ?? 'Informação histórica não disponível';
                    $this->location = $snapEmp['department'] ?? ($snapEmp['sector_name'] ?? 'Informação histórica não disponível');
                    $this->registrationNumber = $snapEmp['registration_number'] ?? 'Informação histórica não disponível';
                    $this->cpf = $snapEmp['cpf'] ?? 'Informação histórica não disponível';
                    $this->admissionDate = ! empty($snapEmp['admission_date'])
                        ? Carbon::parse($snapEmp['admission_date'])->format('d/m/Y')
                        : 'Informação histórica não disponível';
                    $this->establishmentName = $snapEmp['establishment_name'] ?? 'Informação histórica não disponível';
                    return;
                }
            }

            $this->employeeName = $targetUser->name;
            $this->location = optional($emp->sector)->name ?? 'Geral';
            $this->jobTitle = $emp->job_title ?: ($targetUser->role === UserRole::Admin ? 'Administrador' : ($targetUser->role === UserRole::Manager ? 'Gestor' : 'Colaborador'));
            $this->contractType = $emp->contract_type ?: ($emp->legal_regime?->label() ?? 'CLT');
            $this->workload = $emp->workload ?: '40h';
            $this->zone = $emp->zone ?: 'Urbana';
            $this->registrationNumber = $emp->registration_number ?: 'Não informada';
            $this->cpf = $emp->cpf ?: 'Não informado';
            $this->admissionDate = ! empty($emp->admission_date) ? Carbon::parse($emp->admission_date)->format('d/m/Y') : 'Não informada';
            $this->establishmentName = $est?->name ?: 'Sede Central';
        } else {
            $this->employeeName = $targetUser?->name ?? 'Colaborador';
            $this->location = 'Geral';
            $this->jobTitle = ($targetUser && $targetUser->role === UserRole::Admin) ? 'Administrador' : (($targetUser && $targetUser->role === UserRole::Manager) ? 'Gestor' : 'Colaborador');
            $this->contractType = 'CLT';
            $this->workload = '40h';
            $this->zone = 'Urbana';
            $this->registrationNumber = 'Não informada';
            $this->cpf = 'Não informado';
            $this->admissionDate = 'Não informada';
            $this->establishmentName = CurrentCompany::get()->defaultEstablishment()?->name ?: 'Sede Central';
        }
    }

    /**
     * Detecta o modelo recomendado de folha com base na escala e plantões vigentes do mês.
     */
    protected function detectRecommendedModel(?Employee $employee, Carbon $periodStart, Carbon $periodEnd, $establishment = null): string
    {
        if (! $employee) {
            return 'administrative';
        }

        $tz = $establishment?->timezone ?? 'America/Maceio';
        $periodStartLocal = $periodStart->copy()->setTimezone($tz)->startOfDay();
        $periodEndExclusiveLocal = $periodEnd->copy()->addDay()->setTimezone($tz)->startOfDay();

        // 1. Plantões (ShiftAssignment ativo que intersecte o mês)
        $hasShifts = ShiftAssignment::where('employee_id', $employee->id)
            ->active()
            ->where('start_at_local', '<', $periodEndExclusiveLocal)
            ->where('end_at_local', '>', $periodStartLocal)
            ->exists();

        if ($hasShifts) {
            return 'shifts';
        }

        // 2. Escala de trabalho do colaborador para a competência
        $schedule = $employee->getWorkScheduleForDate($periodStart);
        if ($schedule) {
            if ($schedule->modality?->requiresSpecialAuthorization()
                || in_array($schedule->modality, [
                    WorkScheduleModality::TwelveByThirtySix,
                    WorkScheduleModality::TwentyFourBySeventyTwo,
                    WorkScheduleModality::VariableShifts,
                    WorkScheduleModality::CustomCycle,
                ], true)
            ) {
                return 'shifts';
            }

            // Inspecionar se os períodos da escala atravessam a meia-noite ou são corridos
            $scheduleData = $schedule->schedule_data ?? [];
            $hasNocturnal = false;
            $maxPeriodsPerDay = 0;

            foreach ($scheduleData as $dayCfg) {
                $periods = $dayCfg['periods'] ?? [];
                $count = count($periods);
                if ($count > $maxPeriodsPerDay) {
                    $maxPeriodsPerDay = $count;
                }
                foreach ($periods as $p) {
                    $start = $p['start'] ?? '';
                    $end = $p['end'] ?? '';
                    if (($start && $end && $end < $start) || ((int) substr($start, 0, 2) >= 21) || ((int) substr($start, 0, 2) <= 4)) {
                        $hasNocturnal = true;
                    }
                }
            }

            if ($hasNocturnal) {
                return 'nocturnal';
            }

            if ($maxPeriodsPerDay === 1) {
                return 'continuous';
            }
        }

        return 'administrative';
    }

    /**
     * Resolve a orientação formal de impressão conforme o modelo ativo e configurações.
     */
    public function getPrintOrientation(string $activeModel): string
    {
        if ($this->pageOrientation !== 'auto') {
            return $this->pageOrientation;
        }

        return match ($activeModel) {
            'continuous' => 'portrait',
            'administrative', 'nocturnal', 'shifts', 'blank' => 'landscape',
            default => 'landscape',
        };
    }

    private function resolveSelectableUsers(User $currentUser): Collection
    {
        if ($currentUser->role === UserRole::Admin) {
            return User::orderBy('name')->get();
        }

        if ($currentUser->role === UserRole::Manager) {
            $managedSectorIds = app(\App\Domain\Company\Services\SectorScopeService::class)->managedSectorIds($currentUser);
            $employeeUserIds = Employee::whereIn('sector_id', $managedSectorIds)->pluck('user_id');
            $allowedUserIds = $employeeUserIds->push($currentUser->id)->unique();

            return User::whereIn('id', $allowedUserIds)->orderBy('name')->get();
        }

        return collect([$currentUser]);
    }

    /**
     * @param  array<string, mixed>  $monthJourneyData
     * @param  array<int, mixed>  $shiftsRows
     * @return array{0: string, 1: string}
     */
    private function resolveScheduleMetadata(
        bool $isClosedPeriod,
        array $monthJourneyData,
        mixed $workSchedule,
        ?Employee $employee,
        string $activeModel,
        array $shiftsRows,
        mixed $preloadedShifts
    ): array {
        $scheduleName = null;
        if ($isClosedPeriod) {
            $schedSnap = $monthJourneyData['scheduleSnapshot'] ?? null;
            if ($schedSnap && ! empty($schedSnap['name'])) {
                $scheduleName = $schedSnap['name'];
            }
        } else {
            if ($workSchedule && $workSchedule->isAuthorizedForRegime($employee?->legal_regime)) {
                $scheduleName = $workSchedule->name;
            } elseif ($activeModel === 'shifts' && ! empty($shiftsRows)) {
                $firstShift = $preloadedShifts->first();
                $scheduleName = $firstShift?->workSchedule?->name
                    ?? ($firstShift?->shift_type?->label() ? 'Plantão '.$firstShift->shift_type->label() : 'Escala de Plantões');
            }
        }

        if (empty($scheduleName)) {
            return ['Escala não configurada', 'Escala não configurada'];
        }

        $scheduleSummary = $scheduleName;
        if ($activeModel === 'shifts') {
            if ($preloadedShifts && $preloadedShifts->isNotEmpty()) {
                $firstActive = $preloadedShifts->first(fn ($s) => empty($s->is_day_off) && ! empty($s->start_at_local));
                if ($firstActive) {
                    $startT = Carbon::parse($firstActive->start_at_local)->format('H:i');
                    $endT = Carbon::parse($firstActive->end_at_local)->format('H:i');
                    $scheduleSummary .= " (Previsto: {$startT} às {$endT})";
                }
            } elseif (! empty($monthJourneyData['shiftsSnapshot'])) {
                $firstActive = collect($monthJourneyData['shiftsSnapshot'])->first(fn ($s) => empty($s['is_day_off']) && ! empty($s['start_at_local']));
                if ($firstActive) {
                    $startT = Carbon::parse($firstActive['start_at_local'])->format('H:i');
                    $endT = Carbon::parse($firstActive['end_at_local'])->format('H:i');
                    $scheduleSummary .= " (Previsto: {$startT} às {$endT})";
                }
            }
        } elseif ($workSchedule && $workSchedule->isAuthorizedForRegime($employee?->legal_regime)) {
            $firstDaySched = collect($workSchedule->schedule_data)->first(fn ($d) => ! empty($d['active']));
            if ($firstDaySched && ! empty($firstDaySched['periods'])) {
                $periodsStr = collect($firstDaySched['periods'])->map(fn ($p) => ($p['start'] ?? '').'–'.($p['end'] ?? ''))->implode(' / ');
                if ($periodsStr) {
                    $scheduleSummary .= " ({$periodsStr})";
                }
            }
        }

        return [$scheduleName, $scheduleSummary];
    }

    /**
     * @param  array<string, mixed>  $monthJourneyData
     */
    private function resolveMonthTreatmentsList(
        ?Employee $employee,
        bool $isClosedPeriod,
        array $monthJourneyData,
        Carbon $periodStart,
        Carbon $periodEnd
    ): Collection {
        if (! $employee) {
            return collect([]);
        }

        if ($isClosedPeriod) {
            $rawTreatments = $monthJourneyData['treatmentSnapshot'] ?? [];
            $snapshotIds = collect($rawTreatments)->pluck('id')->filter()->values()->all();
            $this->indexedSnapshotTreatments = $snapshotIds !== []
                ? TreatmentEvent::with('employee.sector')->whereIn('id', $snapshotIds)->get()->keyBy('id')
                : collect();

            return collect($rawTreatments)->map(function ($t): array {
                $eff = isset($t['effective_at']) ? Carbon::parse($t['effective_at']) : null;
                $typeEnum = is_string($t['type'] ?? null) ? TreatmentEventType::tryFrom($t['type']) : ($t['type'] ?? null);
                $typeLabel = $typeEnum?->label() ?? ($t['type'] ?? 'Ajuste de Ponto');
                $timeOrRef = $eff ? $eff->format('H:i') : 'Competência';
                if (! empty($t['reference_punch_id'])) {
                    $timeOrRef = 'Marcação ref.';
                } elseif ($typeEnum === TreatmentEventType::AbsenceJustified) {
                    $timeOrRef = 'Dia integral';
                }

                $visibleReason = $this->resolveVisibleTreatmentReason($t);

                return [
                    'date' => $eff ? $eff->format('d/m/Y') : '--/--/----',
                    'type_label' => $typeLabel,
                    'time_or_ref' => $timeOrRef,
                    'status_label' => 'Aprovado (Snapshot)',
                    'reason' => $visibleReason !== '' ? $visibleReason : 'Conforme análise do RH',
                ];
            });
        }

        $treatments = TreatmentEvent::with('employee.sector')->where(function ($q) use ($employee): void {
            $q->where('employee_id', $employee->id)
                ->orWhere('employment_id', $employee->id);
        })
            ->whereBetween('effective_at', [$periodStart, $periodEnd])
            ->orderBy('effective_at')
            ->get();

        return $treatments->map(function ($t): array {
            $typeLabel = $t->type?->label() ?? 'Ajuste de Ponto';
            $timeOrRef = $t->effective_at ? $t->effective_at->format('H:i') : 'Competência';
            if ($t->reference_punch_id) {
                $timeOrRef = 'Marcação ref.';
            } elseif ($t->type === TreatmentEventType::AbsenceJustified) {
                $timeOrRef = 'Dia integral';
            }

            $reason = $this->resolveVisibleTreatmentReason($t);
            if ($t->rejection_reason) {
                $reason = $reason ? "{$reason} [Recusa: {$t->rejection_reason}]" : "Recusa: {$t->rejection_reason}";
            }
            $reason = $reason ?: 'Solicitação de ajuste';

            return [
                'date' => $t->effective_at ? $t->effective_at->format('d/m/Y') : '--/--/----',
                'type_label' => $typeLabel,
                'time_or_ref' => $timeOrRef,
                'status_label' => $t->status?->label() ?? 'Pendente',
                'reason' => $reason,
            ];
        });
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $daysCalculated
     * @return array<string, int|string|bool>
     */
    private function summarizeJourneyTotals(int $totalWorkedMinutes, array $daysCalculated): array
    {
        $totalScheduledMinutes = 0;
        $totalPhysicalNightMinutes = 0;
        $totalLegalNightMinutes = 0;
        $totalOvertimeMinutes = 0;
        $incompleteDaysCount = 0;
        $isPendingConfigOverall = false;

        foreach ($daysCalculated as $dayData) {
            $totalScheduledMinutes += (int) ($dayData['scheduled_minutes'] ?? 0);
            $totalPhysicalNightMinutes += (int) ($dayData['night_minutes'] ?? 0);
            $totalLegalNightMinutes += (int) ($dayData['night_equivalent_minutes'] ?? 0);
            $totalOvertimeMinutes += (int) ($dayData['overtime_minutes'] ?? 0);
            if (! empty($dayData['is_incomplete'])) {
                $incompleteDaysCount++;
            }
            if (! empty($dayData['is_pending_configuration'])) {
                $isPendingConfigOverall = true;
            }
        }

        return [
            'isPendingConfigOverall' => $isPendingConfigOverall,
            'totalWorkedMinutes' => $totalWorkedMinutes,
            'totalWorkedFormatted' => sprintf('%dh %02dm', intdiv($totalWorkedMinutes, 60), $totalWorkedMinutes % 60),
            'totalScheduledMinutes' => $totalScheduledMinutes,
            'totalScheduledFormatted' => sprintf('%dh %02dm', intdiv($totalScheduledMinutes, 60), $totalScheduledMinutes % 60),
            'totalPhysicalNightMinutes' => $totalPhysicalNightMinutes,
            'totalPhysicalNightFormatted' => sprintf('%dh %02dm', intdiv($totalPhysicalNightMinutes, 60), $totalPhysicalNightMinutes % 60),
            'totalLegalNightMinutes' => $totalLegalNightMinutes,
            'totalLegalNightFormatted' => sprintf('%dh %02dm', intdiv($totalLegalNightMinutes, 60), $totalLegalNightMinutes % 60),
            'totalOvertimeMinutes' => $totalOvertimeMinutes,
            'totalOvertimeFormatted' => sprintf('+%dh %02dm', intdiv($totalOvertimeMinutes, 60), $totalOvertimeMinutes % 60),
            'incompleteDaysCount' => $incompleteDaysCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $daysCalculated
     * @param  array<string, mixed>  $groupedEntries
     * @param  array<int, mixed>  $shiftsSnapshot
     * @return array{administrativeRows: array<int, mixed>, continuousRows: array<int, mixed>, nocturnalRows: array<int, mixed>, shiftsRows: array<int, mixed>}
     */
    private function resolveModelRows(
        ?Employee $employee,
        string $activeModel,
        int $daysInMonth,
        ?WorkSchedule $workSchedule,
        mixed $establishment,
        WorkCalendarService $calendarService,
        Collection $monthCalendarEvents,
        array $daysCalculated,
        array $groupedEntries,
        Carbon $periodStart,
        Carbon $periodEnd,
        bool $isClosedPeriod,
        array $shiftsSnapshot,
        Collection $preloadedShifts
    ): array {
        $rows = [
            'administrativeRows' => [],
            'continuousRows' => [],
            'nocturnalRows' => [],
            'shiftsRows' => [],
        ];

        if (! $employee) {
            return $rows;
        }

        if ($activeModel === 'administrative' || $activeModel === 'blank') {
            $rows['administrativeRows'] = $this->buildAdministrativeRows(
                daysInMonth: $daysInMonth,
                employee: $employee,
                workSchedule: $workSchedule,
                establishment: $establishment,
                calendarService: $calendarService,
                calendarEvents: $monthCalendarEvents,
                daysCalculated: $daysCalculated,
                groupedEntries: $groupedEntries
            );
        } elseif ($activeModel === 'continuous') {
            $rows['continuousRows'] = $this->buildContinuousRows(
                daysInMonth: $daysInMonth,
                employee: $employee,
                workSchedule: $workSchedule,
                establishment: $establishment,
                calendarService: $calendarService,
                calendarEvents: $monthCalendarEvents,
                daysCalculated: $daysCalculated,
                groupedEntries: $groupedEntries
            );
        } elseif ($activeModel === 'nocturnal') {
            $rows['nocturnalRows'] = $this->buildNocturnalRows(
                daysInMonth: $daysInMonth,
                employee: $employee,
                workSchedule: $workSchedule,
                establishment: $establishment,
                calendarService: $calendarService,
                calendarEvents: $monthCalendarEvents,
                daysCalculated: $daysCalculated,
                groupedEntries: $groupedEntries
            );
        } elseif ($activeModel === 'shifts') {
            $rows['shiftsRows'] = $this->buildShiftsRows(
                employee: $employee,
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                daysCalculated: $daysCalculated,
                groupedEntries: $groupedEntries,
                workSchedule: $workSchedule,
                isClosedPeriod: $isClosedPeriod,
                shiftsSnapshot: $shiftsSnapshot,
                preloadedShifts: $preloadedShifts,
                establishment: $establishment
            );
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $currentUser = Auth::user();
        $isAdmin = $currentUser->role === UserRole::Admin;
        $isManager = $currentUser->role === UserRole::Manager;

        $selectableUsers = $this->resolveSelectableUsers($currentUser);

        $canSelectUser = $isAdmin || ($isManager && $selectableUsers->count() > 1);
        $selectedUser = User::with('employee.sector.establishment')->find($this->userId) ?? $currentUser;

        $periodStart = Carbon::createFromDate($this->year, $this->month, 1)->startOfMonth();
        $periodEnd = Carbon::createFromDate($this->year, $this->month, 1)->endOfMonth();
        $daysInMonth = $periodStart->daysInMonth;
        $monthNameUpper = strtoupper($periodStart->locale('pt_BR')->translatedFormat('F'));

        // Consulta unificada à apuração PTRP existente (preserva competências fechadas via snapshot)
        $monthJourneyData = app(TimesheetJourneyService::class)->resolveMonthData($selectedUser, $this->year, $this->month);

        $isClosedPeriod = (bool) ($monthJourneyData['isClosedPeriod'] ?? false);
        $closedPeriod = $monthJourneyData['closedPeriod'] ?? null;
        $snapshotVersion = $monthJourneyData['snapshotVersion'] ?? null;
        $employee = $monthJourneyData['employee'];
        $daysCalculated = $monthJourneyData['daysCalculated'] ?? [];
        $groupedEntries = $monthJourneyData['groupedEntries'] ?? [];

        $establishment = $employee?->sector?->establishment ?? CurrentCompany::get()->defaultEstablishment();
        $establishmentTz = $establishment?->timezone ?? 'America/Maceio';

        // Resolução do modelo recomendado (escolha visual nunca altera a apuração)
        if ($this->reportModel === 'blank') {
            $this->fillMode = 'blank';
        }
        $detectedModel = $this->detectRecommendedModel($employee, $periodStart, $periodEnd, $establishment);
        $activeModel = $this->reportModel === 'auto' ? $detectedModel : $this->reportModel;
        $printOrientation = $this->getPrintOrientation($activeModel);

        // Obter Escala Aplicada e Calendário Laboral
        $workSchedule = $employee ? $employee->getWorkScheduleForDate($periodStart) : null;
        $calendarService = app(WorkCalendarService::class);

        // Otimização de Performance: Pré-carregar eventos mensais do calendário em consulta única (sem N+1)
        $monthCalendarEvents = CalendarEvent::forMonth($this->year, $this->month, $establishment)->get();

        // Otimização de Performance: Pré-carregar plantões do mês em consulta única (sem N+1)
        $periodStartLocal = $periodStart->copy()->setTimezone($establishmentTz)->startOfDay();
        $periodEndExclusiveLocal = $periodEnd->copy()->addDay()->setTimezone($establishmentTz)->startOfDay();

        $preloadedShifts = $isClosedPeriod
            ? collect($monthJourneyData['shiftsSnapshot'] ?? [])
            : ShiftAssignment::where('employee_id', $employee?->id)
                ->active()
                ->where('start_at_local', '<', $periodEndExclusiveLocal)
                ->where('end_at_local', '>', $periodStartLocal)
                ->orderBy('start_at_local')
                ->get();

        $totals = $this->summarizeJourneyTotals(
            totalWorkedMinutes: (int) ($monthJourneyData['totalWorkedMinutes'] ?? 0),
            daysCalculated: $daysCalculated,
        );

        $modelRows = $this->resolveModelRows(
            employee: $employee,
            activeModel: $activeModel,
            daysInMonth: $daysInMonth,
            workSchedule: $workSchedule,
            establishment: $establishment,
            calendarService: $calendarService,
            monthCalendarEvents: $monthCalendarEvents,
            daysCalculated: $daysCalculated,
            groupedEntries: $groupedEntries,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            isClosedPeriod: $isClosedPeriod,
            shiftsSnapshot: $monthJourneyData['shiftsSnapshot'] ?? [],
            preloadedShifts: $preloadedShifts,
        );

        [$scheduleName, $scheduleSummary] = $this->resolveScheduleMetadata(
            isClosedPeriod: $isClosedPeriod,
            monthJourneyData: $monthJourneyData,
            workSchedule: $workSchedule,
            employee: $employee,
            activeModel: $activeModel,
            shiftsRows: $modelRows['shiftsRows'],
            preloadedShifts: $preloadedShifts,
        );

        $monthTreatmentsList = $this->resolveMonthTreatmentsList(
            employee: $employee,
            isClosedPeriod: $isClosedPeriod,
            monthJourneyData: $monthJourneyData,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
        );

        return [
            'isMissingEmployee' => (bool) ($monthJourneyData['isMissingEmployee'] ?? false),
            'selectedUser' => $selectedUser,
            'employee' => $employee,
            'canSelectUser' => $canSelectUser,
            'selectableUsers' => $selectableUsers,
            'monthNameUpper' => $monthNameUpper,
            'daysInMonth' => $daysInMonth,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'isClosedPeriod' => $isClosedPeriod,
            'closedPeriod' => $closedPeriod,
            'snapshotVersion' => $snapshotVersion,
            'detectedModel' => $detectedModel,
            'activeModel' => $activeModel,
            'printOrientation' => $printOrientation,
            'workSchedule' => $workSchedule,
            'scheduleName' => $scheduleName,
            'scheduleSummary' => $scheduleSummary,
            'monthTreatmentsList' => $monthTreatmentsList,
            ...$totals,
            'jobTitle' => $this->jobTitle,
            'contractType' => $this->contractType,
            'workload' => $this->workload,
            'zone' => $this->zone,
            'location' => $this->location,
            'registrationNumber' => $this->registrationNumber,
            'cpf' => $this->cpf,
            'admissionDate' => $this->admissionDate,
            'establishmentName' => $this->establishmentName,
            ...$modelRows,
        ];
    }

    /**
     * Constrói as linhas para a Folha de Ponto Administrativa (Convencional).
     */
    protected function buildAdministrativeRows(
        int $daysInMonth,
        Employee $employee,
        ?WorkSchedule $workSchedule,
        $establishment,
        WorkCalendarService $calendarService,
        Collection $calendarEvents,
        array $daysCalculated,
        array $groupedEntries
    ): array {
        $rows = [];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $currentDate = Carbon::createFromDate($this->year, $this->month, $d)->locale('pt_BR');
            $dateKey = $currentDate->format('Y-m-d');
            $dayNum = sprintf('%02d', $d);
            $dayOfWeek = $currentDate->dayOfWeek; // 0=Dom, 6=Sáb

            $isSat = $currentDate->isSaturday();
            $isSun = $currentDate->isSunday();

            // Calendário Laboral utilizando eventos pré-carregados (zero N+1)
            $calendarDay = $calendarService->resolveDay($currentDate, $establishment, 0, [], $calendarEvents);
            $isHoliday = $calendarDay->isHoliday;
            $firstEvent = $calendarDay->appliedEvents[0] ?? null;
            $holidayName = is_object($firstEvent) ? $firstEvent->name : ($firstEvent['name'] ?? ($isHoliday ? 'Feriado' : null));

            // Apuração PTRP para a data
            $dayCalc = $daysCalculated[$dateKey] ?? null;
            $dayTreatments = $dayCalc['treatments'] ?? collect([]);
            $rawEntries = $groupedEntries[$dateKey] ?? collect([]);
            $disregardedEntries = $rawEntries->filter(fn ($entry) => ! empty($entry->is_disregarded));
            $effectiveEntries = $rawEntries
                ->reject(fn ($entry) => ! empty($entry->is_disregarded))
                ->sortBy('timestamp')
                ->values();
            $hasEffectiveEntries = $effectiveEntries->isNotEmpty();

            // Resolução de Folga da Escala
            $isDayOff = false;
            if ($dayCalc) {
                $isDayOff = (bool) ($dayCalc['is_day_off'] ?? false);
            } elseif ($workSchedule && $workSchedule->isAuthorizedForRegime($employee->legal_regime)) {
                $schedDay = $workSchedule->getScheduleForDay($dayOfWeek);
                $isDayOff = ($schedDay['is_day_off'] ?? ($isSat || $isSun));
            } else {
                $isDayOff = ($isSat || $isSun);
            }

            $hasScheduleForDate = ($workSchedule && $workSchedule->isAuthorizedForRegime($employee->legal_regime)) || ($dayCalc && ! empty($dayCalc['has_schedule']));
            $isWorkShift = ! $isDayOff;

            $row = [
                'day' => $dayNum,
                'dateKey' => $dateKey,
                'dayOfWeek' => $dayOfWeek,
                'isSaturday' => $isSat,
                'isSunday' => $isSun,
                'isHoliday' => $isHoliday,
                'isDayOff' => $isDayOff,
                'isWorkShift' => $isWorkShift,
                'hasEntries' => $hasEffectiveEntries,
                'entr1' => '',
                'rubrica1' => '',
                'saida1' => '',
                'rubrica2' => '',
                'entr2' => '',
                'rubrica3' => '',
                'saida2' => '',
                'rubrica4' => '',
                'intervalFormatted' => '--',
                'physicalWorkedFormatted' => '00h 00m',
                'observation' => '',
                'statusClass' => '',
            ];

            // 1. Cenário: Modo Preenchimento Manual (Folha em Branco)
            if ($this->fillMode === 'blank') {
                if ($isHoliday) {
                    $row['rubrica1'] = 'FERIADO';
                    $row['rubrica2'] = 'FERIADO';
                    $row['rubrica3'] = 'FERIADO';
                    $row['rubrica4'] = 'FERIADO';
                    $row['observation'] = $holidayName ?? 'Feriado';
                } elseif ($isDayOff) {
                    $label = $isSat ? 'SÁBADO' : ($isSun ? 'DOMINGO' : 'FOLGA');
                    $row['rubrica1'] = $label;
                    $row['rubrica2'] = $label;
                    $row['rubrica3'] = $label;
                    $row['rubrica4'] = $label;
                    $row['observation'] = $isSun ? 'Descanso Semanal Remunerado' : 'Folga da escala';
                } else {
                    $row['entr1'] = ': ';
                    $row['saida1'] = ': ';
                    $row['entr2'] = ': ';
                    $row['saida2'] = ': ';
                }
                $rows[] = $row;
                continue;
            }

            // 2. Cenário: Modo Batidas do Sistema com Marcações Efetivas
            if ($hasEffectiveEntries) {
                // Pareamento pela direção real da marcação (nunca pela posição no array)
                $pairs = [];
                foreach ($effectiveEntries as $entry) {
                    $time = Carbon::parse($entry->timestamp)->format('H:i');
                    $isManual = ! empty($entry->is_manual);
                    $lastIndex = count($pairs) - 1;

                    $entryDir = $entry->type ?? null;
                    if (! in_array($entryDir, ['in', 'out'], true)) {
                        $entryDir = ($lastIndex >= 0 && $pairs[$lastIndex]['in'] !== null && $pairs[$lastIndex]['out'] === null) ? 'out' : 'in';
                    }

                    if ($entryDir === 'out') {
                        if ($lastIndex >= 0 && $pairs[$lastIndex]['in'] !== null && $pairs[$lastIndex]['out'] === null) {
                            $pairs[$lastIndex]['out'] = $time;
                            $pairs[$lastIndex]['out_manual'] = $isManual;
                        } else {
                            $pairs[] = [
                                'in' => null,
                                'in_manual' => false,
                                'out' => $time,
                                'out_manual' => $isManual,
                            ];
                        }
                    } else {
                        $pairs[] = [
                            'in' => $time,
                            'in_manual' => $isManual,
                            'out' => null,
                            'out_manual' => false,
                        ];
                    }
                }

                $slots = [['entr1', 'rubrica1', 'saida1', 'rubrica2'], ['entr2', 'rubrica3', 'saida2', 'rubrica4']];
                foreach (array_slice($pairs, 0, 2) as $index => $pair) {
                    [$inKey, $inRubricaKey, $outKey, $outRubricaKey] = $slots[$index];
                    if ($pair['in'] !== null) {
                        $row[$inKey] = $pair['in'];
                        $row[$inRubricaKey] = $this->includeRubrica ? ($pair['in_manual'] ? 'Ajuste aprovado' : 'Registro eletrônico') : '';
                    }
                    if ($pair['out'] !== null) {
                        $row[$outKey] = $pair['out'];
                        $row[$outRubricaKey] = $this->includeRubrica ? ($pair['out_manual'] ? 'Ajuste aprovado' : 'Registro eletrônico') : '';
                    }
                }

                // Cálculo real do intervalo entre Saída 1 e Entrada 2 (sem fallback fictício)
                if (! empty($row['saida1']) && ! empty($row['entr2'])) {
                    $s1Time = Carbon::parse($dateKey.' '.$row['saida1']);
                    $e2Time = Carbon::parse($dateKey.' '.$row['entr2']);
                    if ($e2Time->gte($s1Time)) {
                        $diffBreak = $s1Time->diffInMinutes($e2Time);
                        $row['intervalFormatted'] = "{$diffBreak} min";
                    }
                } elseif ($workSchedule) {
                    $schedDay = $workSchedule->getScheduleForDay($dayOfWeek);
                    $schedBreak = (int) ($schedDay['break_minutes'] ?? 0);
                    if ($schedBreak > 0) {
                        $row['intervalFormatted'] = "{$schedBreak} min (Previsto)";
                    }
                }

                if ($dayCalc) {
                    $wm = (int) ($dayCalc['minutes'] ?? 0);
                    $row['physicalWorkedFormatted'] = sprintf('%02dh %02dm', intdiv($wm, 60), $wm % 60);
                }

                $observations = [];
                $hasMissingExit = collect($pairs)->contains(fn ($pair) => $pair['in'] !== null && $pair['out'] === null);
                $hasMissingEntry = collect($pairs)->contains(fn ($pair) => $pair['in'] === null);
                if ($hasMissingExit) {
                    $observations[] = 'Incompleta: Saída pendente';
                }
                if ($hasMissingEntry) {
                    $observations[] = 'Incompleta: Entrada pendente';
                }

                if (count($pairs) > 2) {
                    $extras = [];
                    foreach (array_slice($pairs, 2) as $pair) {
                        if ($pair['in'] !== null) {
                            $extras[] = "{$pair['in']} (E)";
                        }
                        if ($pair['out'] !== null) {
                            $extras[] = "{$pair['out']} (S)";
                        }
                    }
                    $observations[] = 'Batidas extras: '.implode(', ', $extras);
                }

                if ($disregardedEntries->isNotEmpty()) {
                    $observations[] = 'Marcação desconsiderada pelo RH';
                }

                $hasPendingTr = $dayTreatments->contains(fn ($t) => ($t->status === TreatmentEventStatus::Pending) || ($t->status?->value ?? '') === 'pending');
                if ($hasPendingTr) {
                    $observations[] = 'Ajuste aguardando análise';
                }

                $hasRejectedTr = $dayTreatments->contains(fn ($t) => ($t->status === TreatmentEventStatus::Rejected) || ($t->status?->value ?? '') === 'rejected');
                if ($hasRejectedTr) {
                    $observations[] = 'Ajuste rejeitado';
                }

                if ($isHoliday) {
                    $observations[] = 'Feriado trabalhado: ' . ($holidayName ?? 'Feriado');
                } elseif ($isDayOff) {
                    $observations[] = 'Folga trabalhada da escala';
                }

                $row['observation'] = implode(' | ', $observations);

                $rows[] = $row;
                continue;
            }

            // 3. Cenário: Modo Batidas do Sistema sem Marcações Efetivas no Dia
            if ($isHoliday) {
                $row['rubrica1'] = 'FERIADO';
                $row['rubrica2'] = 'FERIADO';
                $row['rubrica3'] = 'FERIADO';
                $row['rubrica4'] = 'FERIADO';
                $row['observation'] = $holidayName ?? 'Feriado previsto';
            } elseif ($isDayOff) {
                $label = $isSat ? 'SÁBADO' : ($isSun ? 'DOMINGO' : 'FOLGA');
                $row['rubrica1'] = $label;
                $row['rubrica2'] = $label;
                $row['rubrica3'] = $label;
                $row['rubrica4'] = $label;
                $row['observation'] = $isSun ? 'Descanso Semanal Remunerado' : 'Folga da escala';
            } else {
                // Dia de trabalho previsto sem registro efetivo
                $dayOccurrence = is_array($dayCalc['occurrence'] ?? null) ? $dayCalc['occurrence'] : null;
                $justified = $dayTreatments->first(fn ($t) => ($t->type === TreatmentEventType::AbsenceJustified || ($t->type?->value ?? '') === 'absence_justified') && (($t->status === TreatmentEventStatus::Approved) || ($t->status?->value ?? '') === 'approved'));
                $pending = $dayTreatments->first(fn ($t) => ($t->status === TreatmentEventStatus::Pending) || ($t->status?->value ?? '') === 'pending');
                $rejected = $dayTreatments->first(fn ($t) => ($t->status === TreatmentEventStatus::Rejected) || ($t->status?->value ?? '') === 'rejected');

                if ($dayOccurrence !== null) {
                    $occLabel = (string) ($dayOccurrence['label'] ?? ($dayOccurrence['vacation'] ? 'Férias' : 'Ocorrência'));
                    $rubrica = ! empty($dayOccurrence['vacation'])
                        ? 'FÉRIAS'
                        : (($dayOccurrence['effect'] ?? null) === 'suspend' ? 'LICENÇA' : 'JUSTIFICADA');
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['rubrica1'] = $rubrica;
                    $row['rubrica2'] = $rubrica;
                    $row['observation'] = $occLabel;
                } elseif ($justified) {
                    $safeJustifiedReason = $this->resolveVisibleTreatmentReason($justified);
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['rubrica1'] = 'JUSTIFICADA';
                    $row['rubrica2'] = 'JUSTIFICADA';
                    $row['observation'] = 'Ausência justificada' . ($safeJustifiedReason !== '' ? ": {$safeJustifiedReason}" : '');
                } elseif ($disregardedEntries->isNotEmpty()) {
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['observation'] = 'Marcação desconsiderada pelo RH';
                    if ($pending) {
                        $row['observation'] .= ' | Ajuste aguardando análise';
                    }
                } elseif ($pending) {
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['observation'] = 'Ajuste aguardando análise';
                } elseif ($rejected) {
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['observation'] = 'Sem registro / Ajuste rejeitado';
                } elseif (! $hasScheduleForDate) {
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['observation'] = 'Escala não configurada';
                } elseif ($currentDate->isPast() && ! $currentDate->isToday()) {
                    $row['entr1'] = '--:--';
                    $row['saida1'] = '--:--';
                    $row['observation'] = 'Sem registro / Ausência';
                } elseif ($currentDate->isToday()) {
                    $row['observation'] = 'Aguardando registro';
                } else {
                    $row['observation'] = 'Jornada prevista';
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Constrói as linhas para o Modelo de Horário Corrido (Entrada e Saída Únicas).
     */
    protected function buildContinuousRows(
        int $daysInMonth,
        Employee $employee,
        ?WorkSchedule $workSchedule,
        $establishment,
        WorkCalendarService $calendarService,
        Collection $calendarEvents,
        array $daysCalculated,
        array $groupedEntries
    ): array {
        $rows = [];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $currentDate = Carbon::createFromDate($this->year, $this->month, $d)->locale('pt_BR');
            $dateKey = $currentDate->format('Y-m-d');
            $dayNum = sprintf('%02d', $d);
            $dayOfWeek = $currentDate->dayOfWeek;

            $isSat = $currentDate->isSaturday();
            $isSun = $currentDate->isSunday();

            $calendarDay = $calendarService->resolveDay($currentDate, $establishment, 0, [], $calendarEvents);
            $isHoliday = $calendarDay->isHoliday;
            $firstEvent = $calendarDay->appliedEvents[0] ?? null;
            $holidayName = is_object($firstEvent) ? $firstEvent->name : ($firstEvent['name'] ?? ($isHoliday ? 'Feriado' : null));

            $dayCalc = $daysCalculated[$dateKey] ?? null;
            $dayTreatments = $dayCalc['treatments'] ?? collect([]);
            $rawEntries = $groupedEntries[$dateKey] ?? collect([]);
            $effectiveEntries = $rawEntries->reject(fn ($e) => ! empty($e->is_disregarded))->sortBy('timestamp')->values();
            $hasEntries = $effectiveEntries->isNotEmpty();

            $isDayOff = $dayCalc ? (bool) ($dayCalc['is_day_off'] ?? false) : ($isSat || $isSun);
            $hasSchedule = ($workSchedule && $workSchedule->isAuthorizedForRegime($employee->legal_regime)) || ($dayCalc && ! empty($dayCalc['has_schedule']));

            // Horários previstos da escala para o dia
            $entryScheduled = '--:--';
            $exitScheduled = '--:--';
            $breakScheduled = 0;
            if ($workSchedule && $workSchedule->isAuthorizedForRegime($employee->legal_regime)) {
                $schedDay = $workSchedule->getScheduleForDay($dayOfWeek);
                $periods = $schedDay['periods'] ?? [];
                if (! empty($periods)) {
                    $entryScheduled = $periods[0]['start'] ?? '--:--';
                    $exitScheduled = end($periods)['end'] ?? '--:--';
                }
                $breakScheduled = (int) ($schedDay['break_minutes'] ?? 0);
            }

            $row = [
                'day' => $dayNum,
                'dateKey' => $dateKey,
                'isSaturday' => $isSat,
                'isSunday' => $isSun,
                'isHoliday' => $isHoliday,
                'isDayOff' => $isDayOff,
                'hasEntries' => $hasEntries,
                'entryScheduled' => $entryScheduled,
                'entryReal' => '--:--',
                'exitScheduled' => $exitScheduled,
                'exitReal' => '--:--',
                'intervalFormatted' => $breakScheduled > 0 ? "{$breakScheduled} min (Previsto)" : 'Sem intervalo',
                'physicalWorkedFormatted' => '00h 00m',
                'statusLabel' => 'Sem registro',
                'observation' => '',
                'rubrica' => '',
            ];

            if ($this->fillMode === 'blank') {
                if ($isHoliday) {
                    $row['statusLabel'] = 'FERIADO';
                    $row['observation'] = $holidayName ?? 'Feriado';
                } elseif ($isDayOff) {
                    $row['statusLabel'] = 'FOLGA DA ESCALA';
                    $row['observation'] = 'Descanso programado';
                } else {
                    $row['entryReal'] = ': ';
                    $row['exitReal'] = ': ';
                    $row['statusLabel'] = 'Jornada Prevista';
                }
                $rows[] = $row;
                continue;
            }

            if ($hasEntries) {
                $first = $effectiveEntries->first();
                $last = $effectiveEntries->count() > 1 ? $effectiveEntries->last() : null;

                $row['entryReal'] = Carbon::parse($first->timestamp)->format('H:i');

                if ($last) {
                    $row['exitReal'] = Carbon::parse($last->timestamp)->format('H:i');
                    $row['statusLabel'] = 'Concluída';
                } else {
                    $row['exitReal'] = 'Não registrada';
                    $row['statusLabel'] = 'Incompleta';
                    $row['observation'] = 'Incompleta: Saída pendente';
                }

                if ($dayCalc) {
                    $wm = (int) ($dayCalc['minutes'] ?? 0);
                    $row['physicalWorkedFormatted'] = sprintf('%02dh %02dm', intdiv($wm, 60), $wm % 60);
                }

                if ($isHoliday) {
                    $row['observation'] = 'Feriado trabalhado: ' . ($holidayName ?? 'Feriado');
                } elseif ($isDayOff) {
                    $row['observation'] = 'Folga trabalhada';
                }

                $hasManual = $effectiveEntries->contains(fn ($e) => ! empty($e->is_manual));
                $row['rubrica'] = $this->includeRubrica ? ($hasManual ? 'Ajuste aprovado' : 'Registro eletrônico') : '';
                $rows[] = $row;
                continue;
            }

            // Sem batidas no dia
            $justified = $dayTreatments->first(fn ($t) => ($t->type === TreatmentEventType::AbsenceJustified || ($t->type?->value ?? '') === 'absence_justified') && (($t->status === TreatmentEventStatus::Approved) || ($t->status?->value ?? '') === 'approved'));
            $pending = $dayTreatments->first(fn ($t) => ($t->status === TreatmentEventStatus::Pending) || ($t->status?->value ?? '') === 'pending');

            if ($justified) {
                $safeJustifiedReason = $this->resolveVisibleTreatmentReason($justified);
                $row['statusLabel'] = 'JUSTIFICADA';
                $row['observation'] = 'Ausência justificada' . ($safeJustifiedReason !== '' ? ": {$safeJustifiedReason}" : '');
            } elseif ($isHoliday) {
                $row['statusLabel'] = 'FERIADO';
                $row['observation'] = $holidayName ?? 'Feriado previsto';
            } elseif ($isDayOff) {
                $row['statusLabel'] = 'FOLGA DA ESCALA';
                $row['observation'] = 'Descanso programado';
            } elseif ($pending) {
                $row['statusLabel'] = 'Ajuste pendente';
                $row['observation'] = 'Ajuste aguardando análise';
            } elseif (! $hasSchedule) {
                $row['observation'] = 'Escala não configurada';
            } elseif ($currentDate->isPast() && ! $currentDate->isToday()) {
                $row['observation'] = 'Sem registro / Ausência';
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Constrói as linhas para o Modelo de Jornada Noturna.
     * Utiliza estritamente a vinculação analítica e batidas efetivas já apuradas pelo motor PTRP.
     */
    protected function buildNocturnalRows(
        int $daysInMonth,
        Employee $employee,
        ?WorkSchedule $workSchedule,
        $establishment,
        WorkCalendarService $calendarService,
        Collection $calendarEvents,
        array $daysCalculated,
        array $groupedEntries
    ): array {
        $rows = [];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $currentDate = Carbon::createFromDate($this->year, $this->month, $d)->locale('pt_BR');
            $dateKey = $currentDate->format('Y-m-d');
            $dayNum = sprintf('%02d', $d);

            $calendarDay = $calendarService->resolveDay($currentDate, $establishment, 0, [], $calendarEvents);
            $isHoliday = $calendarDay->isHoliday;
            $firstEvent = $calendarDay->appliedEvents[0] ?? null;
            $holidayName = is_object($firstEvent) ? $firstEvent->name : ($firstEvent['name'] ?? ($isHoliday ? 'Feriado' : null));

            $dayCalc = $daysCalculated[$dateKey] ?? null;
            $dayTreatments = $dayCalc['treatments'] ?? collect([]);

            // Utiliza as batidas vinculadas à jornada diretamente pelo PTRP
            $effectivePunches = $dayCalc['effective_punches'] ?? [];
            // Remove batidas de saída que pertencem ao turno da véspera (já computadas no dia anterior)
            $unpairedPunches = array_values(array_filter($effectivePunches, fn ($p) => empty($p['is_previous_day_exit'])));
            $hasEntries = ! empty($unpairedPunches);

            $isDayOff = $dayCalc['is_day_off'] ?? $currentDate->isWeekend();

            $row = [
                'day' => $dayNum,
                'dateFormatted' => $currentDate->format('d/m/Y'),
                'dayOfWeekName' => ucfirst($currentDate->translatedFormat('D')),
                'isHoliday' => $isHoliday,
                'isDayOff' => $isDayOff,
                'entryTime' => '--:--',
                'exitTime' => '--:--',
                'crossesMidnight' => false,
                'intervalFormatted' => 'Sem intervalo',
                'physicalWorkedFormatted' => '00h 00m',
                'physicalNightFormatted' => '00h 00m',
                'legalNightFormatted' => '00h 00m',
                'statusLabel' => 'Sem registro',
                'observation' => '',
                'rubrica' => '',
            ];

            if ($this->fillMode === 'blank') {
                if ($isHoliday) {
                    $row['statusLabel'] = 'FERIADO';
                    $row['observation'] = $holidayName ?? 'Feriado';
                } elseif ($isDayOff) {
                    $row['statusLabel'] = 'FOLGA DA ESCALA';
                    $row['observation'] = 'Descanso programado';
                } else {
                    $row['entryTime'] = ': ';
                    $row['exitTime'] = ': ';
                    $row['statusLabel'] = 'Jornada Prevista';
                }
                $rows[] = $row;
                continue;
            }

            if ($hasEntries) {
                $first = $unpairedPunches[0];
                $hasExit = count($unpairedPunches) > 1;
                $last = $hasExit ? end($unpairedPunches) : null;
                $crosses = false;

                $row['entryTime'] = $first['time'];

                if ($last) {
                    $firstTime = Carbon::parse($first['timestamp'] ?? ($dateKey.' '.$first['time']));
                    $lastTime = Carbon::parse($last['timestamp'] ?? ($dateKey.' '.$last['time']));

                    $crosses = ! empty($last['is_next_day_exit'])
                        || $lastTime->format('Y-m-d') !== $firstTime->format('Y-m-d')
                        || $lastTime->hour < $firstTime->hour;

                    $row['exitTime'] = $last['time'] . ($crosses ? ' (+1d)' : '');
                    $row['crossesMidnight'] = $crosses;
                } else {
                    $row['exitTime'] = 'Não registrada';
                    $row['observation'] = 'Incompleta: Saída pendente';
                }

                if ($dayCalc) {
                    $wm = (int) ($dayCalc['minutes'] ?? 0);
                    $nm = (int) ($dayCalc['night_minutes'] ?? 0);
                    $nlm = (int) ($dayCalc['night_equivalent_minutes'] ?? 0);

                    $row['physicalWorkedFormatted'] = sprintf('%02dh %02dm', intdiv($wm, 60), $wm % 60);
                    $row['physicalNightFormatted'] = sprintf('%02dh %02dm', intdiv($nm, 60), $nm % 60);

                    // Equivalência legal somente se prevista pelo regime jurídico (CLT ou regra específica)
                    if ($employee->legal_regime === LegalRegime::CLT || $nlm > 0) {
                        $row['legalNightFormatted'] = sprintf('%02dh %02dm', intdiv($nlm, 60), $nlm % 60);
                    } else {
                        $row['legalNightFormatted'] = '--:--';
                    }

                    $row['statusLabel'] = ! empty($dayCalc['is_incomplete']) || ! $hasExit ? 'Incompleta' : ($dayCalc['status_label'] ?? 'Concluída');

                    if ($isHoliday) {
                        $row['observation'] = 'Feriado trabalhado: ' . ($holidayName ?? 'Feriado');
                    } elseif ($isDayOff) {
                        $row['observation'] = 'Folga trabalhada da escala';
                    }
                }

                $hasManual = collect($unpairedPunches)->contains(fn ($p) => ($p['source'] ?? '') === 'ptrp_manual');
                $row['rubrica'] = $this->includeRubrica ? ($hasManual ? 'Ajuste aprovado' : 'Registro eletrônico') : '';
                $rows[] = $row;
                continue;
            }

            $justified = $dayTreatments->first(fn ($t) => ($t->type === TreatmentEventType::AbsenceJustified || ($t->type?->value ?? '') === 'absence_justified') && (($t->status === TreatmentEventStatus::Approved) || ($t->status?->value ?? '') === 'approved'));
            $pending = $dayTreatments->first(fn ($t) => ($t->status === TreatmentEventStatus::Pending) || ($t->status?->value ?? '') === 'pending');

            if ($justified) {
                $safeJustifiedReason = $this->resolveVisibleTreatmentReason($justified);
                $row['statusLabel'] = 'JUSTIFICADA';
                $row['observation'] = 'Ausência justificada' . ($safeJustifiedReason !== '' ? ": {$safeJustifiedReason}" : '');
            } elseif ($pending) {
                $row['observation'] = 'Ajuste aguardando análise';
            } elseif ($isHoliday) {
                $row['statusLabel'] = 'FERIADO';
                $row['observation'] = $holidayName ?? 'Feriado previsto';
            } elseif ($isDayOff) {
                $row['statusLabel'] = 'FOLGA DA ESCALA';
                $row['observation'] = 'Descanso programado';
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Constrói as linhas para o Modelo de Escala de Plantões (12×36, 24×72 ou variáveis).
     * Separa de forma rigorosa Início/Fim Previstos vs Entrada/Saída Registradas.
     */
    protected function buildShiftsRows(
        Employee $employee,
        Carbon $periodStart,
        Carbon $periodEnd,
        array $daysCalculated,
        array $groupedEntries,
        ?WorkSchedule $workSchedule,
        bool $isClosedPeriod = false,
        array $shiftsSnapshot = [],
        ?Collection $preloadedShifts = null,
        $establishment = null
    ): array {
        $rows = [];
        $tz = $establishment?->timezone ?? 'America/Maceio';
        $periodStartLocal = $periodStart->copy()->setTimezone($tz)->startOfDay();

        // 1. Cenário: Competência Fechada — Carregar exclusivamente do Snapshot Imutável
        if ($isClosedPeriod) {
            if (empty($shiftsSnapshot)) {
                return [
                    [
                        'scheduledStartDate' => '--',
                        'scheduledStartTime' => '--:--',
                        'scheduledEndDate' => '--',
                        'scheduledEndTime' => '--:--',
                        'realEntryDate' => '--',
                        'realEntryTime' => '--:--',
                        'realExitDate' => '--',
                        'realExitTime' => '--:--',
                        'intervalFormatted' => '--',
                        'physicalWorkedFormatted' => '00h 00m',
                        'physicalNightFormatted' => '00h 00m',
                        'legalNightFormatted' => '00h 00m',
                        'statusLabel' => 'Histórico Indisponível',
                        'statusBadge' => 'bg-slate-100 text-slate-700',
                        'observation' => 'Programação de plantões não disponível no snapshot congelado desta competência fechada.',
                        'rubrica' => '--',
                        'startDate' => '--',
                        'startTime' => '--:--',
                        'endDate' => '--',
                        'endTime' => '--:--',
                    ]
                ];
            }

            foreach ($shiftsSnapshot as $shiftData) {
                $startLocal = Carbon::parse($shiftData['start_at_local']);
                $endLocal = Carbon::parse($shiftData['end_at_local']);
                $dateKey = $startLocal->format('Y-m-d');
                $dayCalc = $daysCalculated[$dateKey] ?? null;
                $isDayOff = ! empty($shiftData['is_day_off']);

                if ($isDayOff) {
                    $rows[] = [
                        'scheduledStartDate' => $startLocal->format('d/m/Y'),
                        'scheduledStartTime' => $startLocal->format('H:i'),
                        'scheduledEndDate' => $endLocal->format('d/m/Y'),
                        'scheduledEndTime' => $endLocal->format('H:i'),
                        'realEntryDate' => '--',
                        'realEntryTime' => '--:--',
                        'realExitDate' => '--',
                        'realExitTime' => '--:--',
                        'intervalFormatted' => '--',
                        'physicalWorkedFormatted' => '00h 00m',
                        'physicalNightFormatted' => '00h 00m',
                        'legalNightFormatted' => '00h 00m',
                        'statusLabel' => 'Folga da Escala',
                        'statusBadge' => 'bg-slate-100 text-slate-700',
                        'observation' => $shiftData['notes'] ?? 'Descanso programado da escala',
                        'rubrica' => '--',
                        'startDate' => $startLocal->format('d/m/Y'),
                        'startTime' => $startLocal->format('H:i'),
                        'endDate' => $endLocal->format('d/m/Y'),
                        'endTime' => $endLocal->format('H:i'),
                    ];
                    continue;
                }

                $effectivePunches = $dayCalc['effective_punches'] ?? [];
                $unpaired = array_values(array_filter($effectivePunches, fn ($p) => empty($p['is_previous_day_exit'])));

                $hasEntry = ! empty($unpaired);
                $realEntryTime = $hasEntry ? $unpaired[0]['time'] : 'Não registrada';
                $realEntryDate = $hasEntry && isset($unpaired[0]['timestamp']) ? Carbon::parse($unpaired[0]['timestamp'])->format('d/m/Y') : '—';

                $hasExit = count($unpaired) > 1;
                $realExitTime = $hasExit ? end($unpaired)['time'] : 'Não registrada';
                $realExitDate = $hasExit && isset(end($unpaired)['timestamp']) ? Carbon::parse(end($unpaired)['timestamp'])->format('d/m/Y') : '—';
                if ($hasExit && (! empty(end($unpaired)['is_next_day_exit']) || Carbon::parse(end($unpaired)['timestamp'])->isAfter($startLocal->copy()->endOfDay()))) {
                    $realExitTime .= ' (+1d)';
                }

                $wm = (int) ($dayCalc['minutes'] ?? 0);
                $nm = (int) ($dayCalc['night_minutes'] ?? 0);
                $nlm = (int) ($dayCalc['night_equivalent_minutes'] ?? 0);

                $statusLabel = 'Concluído';
                $statusBadge = 'bg-emerald-50 text-emerald-800';
                if ($wm === 0) {
                    $statusLabel = 'Falta / Sem registro';
                    $statusBadge = 'bg-rose-50 text-rose-800';
                } elseif (! empty($dayCalc['is_incomplete']) || ! $hasExit) {
                    $statusLabel = 'Incompleto';
                    $statusBadge = 'bg-amber-50 text-amber-800';
                }

                $breakMin = (int) ($shiftData['break_minutes'] ?? 0);
                $intervalFormatted = $breakMin > 0 ? "{$breakMin} min (Previsto)" : 'Sem intervalo';

                $shiftTypeLabel = 'Plantão';
                if (! empty($shiftData['shift_type'])) {
                    $enum = ShiftType::tryFrom($shiftData['shift_type']);
                    $shiftTypeLabel = $enum?->label() ?? $shiftData['shift_type'];
                }

                $obs = $shiftTypeLabel;

                $rows[] = [
                    'scheduledStartDate' => $startLocal->format('d/m/Y'),
                    'scheduledStartTime' => $startLocal->format('H:i'),
                    'scheduledEndDate' => $endLocal->format('d/m/Y'),
                    'scheduledEndTime' => $endLocal->format('H:i'),
                    'realEntryDate' => $realEntryDate,
                    'realEntryTime' => $realEntryTime,
                    'realExitDate' => $realExitDate,
                    'realExitTime' => $realExitTime,
                    'intervalFormatted' => $intervalFormatted,
                    'physicalWorkedFormatted' => sprintf('%02dh %02dm', intdiv($wm, 60), $wm % 60),
                    'physicalNightFormatted' => sprintf('%02dh %02dm', intdiv($nm, 60), $nm % 60),
                    'legalNightFormatted' => sprintf('%02dh %02dm', intdiv($nlm, 60), $nlm % 60),
                    'statusLabel' => $statusLabel,
                    'statusBadge' => $statusBadge,
                    'observation' => $obs,
                    'rubrica' => $wm > 0 && $this->includeRubrica ? 'Registro eletrônico' : '--',
                    'startDate' => $startLocal->format('d/m/Y'),
                    'startTime' => $startLocal->format('H:i'),
                    'endDate' => $endLocal->format('d/m/Y'),
                    'endTime' => $endLocal->format('H:i'),
                    'shiftTypeLabel' => $shiftTypeLabel,
                    'breakDurationMinutes' => $breakMin,
                    'isDayOff' => ! empty($shiftData['is_day_off']),
                    'shiftNotes' => $shiftData['notes'] ?? 'Conforme escala congelada',
                ];
            }

            return $rows;
        }

        // 2. Cenário: Competência Aberta com ShiftAssignments
        if ($preloadedShifts && $preloadedShifts->isNotEmpty()) {
            foreach ($preloadedShifts as $shift) {
                $startLocal = Carbon::parse($shift->start_at_local)->setTimezone($tz);
                $endLocal = Carbon::parse($shift->end_at_local)->setTimezone($tz);
                $dateKey = $startLocal->format('Y-m-d');
                $isFromPreviousMonth = $startLocal->lt($periodStartLocal);

                if ($shift->is_day_off) {
                    $rows[] = [
                        'scheduledStartDate' => $startLocal->format('d/m/Y'),
                        'scheduledStartTime' => $startLocal->format('H:i'),
                        'scheduledEndDate' => $endLocal->format('d/m/Y'),
                        'scheduledEndTime' => $endLocal->format('H:i'),
                        'realEntryDate' => '--',
                        'realEntryTime' => '--:--',
                        'realExitDate' => '--',
                        'realExitTime' => '--:--',
                        'intervalFormatted' => '--',
                        'physicalWorkedFormatted' => '00h 00m',
                        'physicalNightFormatted' => '00h 00m',
                        'legalNightFormatted' => '00h 00m',
                        'statusLabel' => 'Folga da Escala',
                        'statusBadge' => 'bg-slate-100 text-slate-700',
                        'observation' => $shift->notes ?: 'Descanso programado da escala',
                        'rubrica' => '--',
                        'startDate' => $startLocal->format('d/m/Y'),
                        'startTime' => $startLocal->format('H:i'),
                        'endDate' => $endLocal->format('d/m/Y'),
                        'endTime' => $endLocal->format('H:i'),
                        'shiftTypeLabel' => $shift->shift_type?->label() ?? 'Plantão',
                        'breakDurationMinutes' => (int) ($shift->break_minutes ?? 0),
                        'isDayOff' => true,
                        'shiftNotes' => $shift->notes ?: 'Descanso programado da escala',
                    ];
                    continue;
                }

                // Plantão que intersecta a competência iniciado no mês anterior
                if ($isFromPreviousMonth) {
                    $startDayStart = $startLocal->copy()->startOfDay();
                    $startDayEnd = $startLocal->copy()->addDay()->startOfDay();
                    $prevPunch = PunchEvent::where(function ($q) use ($employee) {
                        $q->where('employee_id', $employee->id)
                            ->orWhere('user_id', $employee->user_id);
                    })
                        ->where('occurred_at_local', '>=', $startDayStart)
                        ->where('occurred_at_local', '<', $startDayEnd)
                        ->where(fn ($q) => $q->where('direction', 'in')->orWhereNull('direction'))
                        ->orderBy('occurred_at_local', 'asc')
                        ->first();

                    $realEntry = $prevPunch ? $prevPunch->occurred_at_local->format('H:i') : 'Não registrada';
                    $realEntryDate = $prevPunch ? $prevPunch->occurred_at_local->format('d/m/Y') : '—';

                    $firstDayPunches = $groupedEntries[$periodStartLocal->format('Y-m-d')] ?? collect([]);
                    $exitPunch = $firstDayPunches->first(fn ($p) => ($p->type ?? '') === 'out' || ($p->direction ?? '') === 'out');
                    $realExit = $exitPunch ? Carbon::parse($exitPunch->timestamp)->format('H:i') : 'Não registrada';
                    $realExitDate = $exitPunch ? Carbon::parse($exitPunch->timestamp)->format('d/m/Y') : '—';

                    $rows[] = [
                        'scheduledStartDate' => $startLocal->format('d/m/Y'),
                        'scheduledStartTime' => $startLocal->format('H:i'),
                        'scheduledEndDate' => $endLocal->format('d/m/Y'),
                        'scheduledEndTime' => $endLocal->format('H:i'),
                        'realEntryDate' => $realEntryDate,
                        'realEntryTime' => $realEntry,
                        'realExitDate' => $realExitDate,
                        'realExitTime' => $realExit,
                        'intervalFormatted' => $shift->break_minutes > 0 ? "{$shift->break_minutes} min (Previsto)" : 'Sem intervalo',
                        'physicalWorkedFormatted' => '00h 00m',
                        'physicalNightFormatted' => '00h 00m',
                        'legalNightFormatted' => '00h 00m',
                        'statusLabel' => 'Mês anterior',
                        'statusBadge' => 'bg-slate-100 text-slate-700',
                        'observation' => sprintf('Plantão iniciado em %s (apurado na competência anterior sem duplicação)', $startLocal->format('d/m/Y')),
                        'rubrica' => $this->includeRubrica && ($realEntry !== 'Não registrada' || $realExit !== 'Não registrada') ? 'Registro eletrônico' : '--',
                        'startDate' => $startLocal->format('d/m/Y'),
                        'startTime' => $startLocal->format('H:i'),
                        'endDate' => $endLocal->format('d/m/Y'),
                        'endTime' => $endLocal->format('H:i'),
                        'shiftTypeLabel' => $shift->shift_type?->label() ?? 'Plantão',
                        'breakDurationMinutes' => (int) ($shift->break_minutes ?? 0),
                        'isDayOff' => false,
                        'shiftNotes' => sprintf('Plantão iniciado em %s (apurado na competência anterior sem duplicação)', $startLocal->format('d/m/Y')),
                    ];
                    continue;
                }

                $dayCalc = $daysCalculated[$dateKey] ?? null;
                $dayTreatments = $dayCalc['treatments'] ?? collect([]);

                $wm = (int) ($dayCalc['minutes'] ?? 0);
                $nm = (int) ($dayCalc['night_minutes'] ?? 0);
                $nlm = (int) ($dayCalc['night_equivalent_minutes'] ?? 0);

                if ($this->fillMode === 'blank') {
                    $rows[] = [
                        'scheduledStartDate' => $startLocal->format('d/m/Y'),
                        'scheduledStartTime' => $startLocal->format('H:i'),
                        'scheduledEndDate' => $endLocal->format('d/m/Y'),
                        'scheduledEndTime' => $endLocal->format('H:i'),
                        'realEntryDate' => $startLocal->format('d/m/Y'),
                        'realEntryTime' => ': ',
                        'realExitDate' => $endLocal->format('d/m/Y'),
                        'realExitTime' => ': ',
                        'intervalFormatted' => $shift->break_minutes > 0 ? "{$shift->break_minutes} min" : 'Sem intervalo',
                        'physicalWorkedFormatted' => '--:--',
                        'physicalNightFormatted' => '--:--',
                        'legalNightFormatted' => '--:--',
                        'statusLabel' => 'Preenchimento Manual',
                        'statusBadge' => 'bg-slate-100 text-slate-700',
                        'observation' => $shift->shift_type?->label() ?? 'Plantão Escala',
                        'rubrica' => '',
                        'startDate' => $startLocal->format('d/m/Y'),
                        'startTime' => $startLocal->format('H:i'),
                        'endDate' => $endLocal->format('d/m/Y'),
                        'endTime' => $endLocal->format('H:i'),
                        'shiftTypeLabel' => $shift->shift_type?->label() ?? 'Plantão',
                        'breakDurationMinutes' => (int) ($shift->break_minutes ?? 0),
                        'isDayOff' => false,
                        'shiftNotes' => $shift->notes ?: 'Preenchimento manual',
                    ];
                    continue;
                }

                $justified = $dayTreatments->first(fn ($t) => ($t->type === TreatmentEventType::AbsenceJustified || ($t->type?->value ?? '') === 'absence_justified') && (($t->status === TreatmentEventStatus::Approved) || ($t->status?->value ?? '') === 'approved'));
                $pending = $dayTreatments->first(fn ($t) => ($t->status === TreatmentEventStatus::Pending) || ($t->status?->value ?? '') === 'pending');

                // Batidas efetivas atribuídas pelo PTRP
                $effectivePunches = $dayCalc['effective_punches'] ?? [];
                $unpaired = array_values(array_filter($effectivePunches, fn ($p) => empty($p['is_previous_day_exit'])));

                $hasEntry = ! empty($unpaired);
                $realEntryTime = $hasEntry ? $unpaired[0]['time'] : 'Não registrada';
                $realEntryDate = $hasEntry && isset($unpaired[0]['timestamp']) ? Carbon::parse($unpaired[0]['timestamp'])->format('d/m/Y') : '—';

                $hasExit = count($unpaired) > 1;
                $realExitTime = $hasExit ? end($unpaired)['time'] : 'Não registrada';
                $realExitDate = $hasExit && isset(end($unpaired)['timestamp']) ? Carbon::parse(end($unpaired)['timestamp'])->format('d/m/Y') : '—';
                if ($hasExit && (! empty(end($unpaired)['is_next_day_exit']) || Carbon::parse(end($unpaired)['timestamp'])->isAfter($startLocal->copy()->endOfDay()))) {
                    $realExitTime .= ' (+1d)';
                }

                $statusLabel = 'Concluído';
                $statusBadge = 'bg-emerald-50 text-emerald-800';
                if ($wm === 0) {
                    if ($justified) {
                        $statusLabel = 'Justificado';
                        $statusBadge = 'bg-indigo-50 text-indigo-800';
                    } elseif ($pending) {
                        $statusLabel = 'Ajuste pendente';
                        $statusBadge = 'bg-amber-50 text-amber-800';
                    } elseif ($startLocal->isPast()) {
                        $statusLabel = 'Falta / Sem registro';
                        $statusBadge = 'bg-rose-50 text-rose-800';
                    } else {
                        $statusLabel = 'Programado';
                        $statusBadge = 'bg-sky-50 text-sky-800';
                    }
                } elseif (! empty($dayCalc['is_incomplete']) || ! $hasExit) {
                    $statusLabel = 'Incompleto';
                    $statusBadge = 'bg-amber-50 text-amber-800';
                }

                $obs = $shift->shift_type?->label() ?? 'Plantão 12×36';
                if ($justified) {
                    $safeJustifiedReason = $this->resolveVisibleTreatmentReason($justified);
                    $obs .= ' | Ausência justificada' . ($safeJustifiedReason !== '' ? ": {$safeJustifiedReason}" : '');
                }

                $hasManual = collect($unpaired)->contains(fn ($p) => ($p['source'] ?? '') === 'ptrp_manual');

                $rows[] = [
                    'scheduledStartDate' => $startLocal->format('d/m/Y'),
                    'scheduledStartTime' => $startLocal->format('H:i'),
                    'scheduledEndDate' => $endLocal->format('d/m/Y'),
                    'scheduledEndTime' => $endLocal->format('H:i'),
                    'realEntryDate' => $realEntryDate,
                    'realEntryTime' => $realEntryTime,
                    'realExitDate' => $realExitDate,
                    'realExitTime' => $realExitTime,
                    'intervalFormatted' => $shift->break_minutes > 0 ? "{$shift->break_minutes} min (Previsto)" : 'Sem intervalo',
                    'physicalWorkedFormatted' => sprintf('%02dh %02dm', intdiv($wm, 60), $wm % 60),
                    'physicalNightFormatted' => sprintf('%02dh %02dm', intdiv($nm, 60), $nm % 60),
                    'legalNightFormatted' => sprintf('%02dh %02dm', intdiv($nlm, 60), $nlm % 60),
                    'statusLabel' => $statusLabel,
                    'statusBadge' => $statusBadge,
                    'observation' => $obs,
                    'rubrica' => $wm > 0 && $this->includeRubrica ? ($hasManual ? 'Ajuste aprovado' : 'Registro eletrônico') : '--',
                    'startDate' => $startLocal->format('d/m/Y'),
                    'startTime' => $startLocal->format('H:i'),
                    'endDate' => $endLocal->format('d/m/Y'),
                    'endTime' => $endLocal->format('H:i'),
                    'shiftTypeLabel' => $shift->shift_type?->label() ?? 'Plantão',
                    'breakDurationMinutes' => (int) ($shift->break_minutes ?? 0),
                    'isDayOff' => false,
                    'shiftNotes' => $shift->notes ?: 'Conforme escala homologada',
                ];
            }

            return $rows;
        }

        // 3. Fallback: Se não houver ShiftAssignment explícito, mas o trabalhador tiver plantões cíclicos registrados
        $daysInMonth = $periodStart->daysInMonth;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $currentDate = Carbon::createFromDate($this->year, $this->month, $d);
            $dateKey = $currentDate->format('Y-m-d');
            $dayCalc = $daysCalculated[$dateKey] ?? null;
            $rawEntries = $groupedEntries[$dateKey] ?? collect([]);
            $effectiveEntries = $rawEntries->reject(fn ($e) => ! empty($e->is_disregarded))->values();

            if ($effectiveEntries->isNotEmpty()) {
                $sorted = $effectiveEntries->sortBy('timestamp')->values();
                $first = $sorted->first();
                $last = $sorted->count() > 1 ? $sorted->last() : null;

                $startTime = Carbon::parse($first->timestamp)->format('H:i');
                $endTime = $last ? Carbon::parse($last->timestamp)->format('H:i') : '--:--';
                $endDate = $last ? Carbon::parse($last->timestamp)->format('d/m/Y') : $currentDate->format('d/m/Y');

                $wm = (int) ($dayCalc['minutes'] ?? 0);
                $nm = (int) ($dayCalc['night_minutes'] ?? 0);
                $nlm = (int) ($dayCalc['night_equivalent_minutes'] ?? 0);
                $hasManual = $effectiveEntries->contains(fn ($e) => ! empty($e->is_manual));

                // Sem fallback fictício de 60m: indica Não informado quando não cadastrado
                $rows[] = [
                    'scheduledStartDate' => $currentDate->format('d/m/Y'),
                    'scheduledStartTime' => '--:--',
                    'scheduledEndDate' => $endDate,
                    'scheduledEndTime' => '--:--',
                    'realEntryDate' => $currentDate->format('d/m/Y'),
                    'realEntryTime' => $startTime,
                    'realExitDate' => $endDate,
                    'realExitTime' => $endTime,
                    'intervalFormatted' => 'Não informado',
                    'physicalWorkedFormatted' => sprintf('%02dh %02dm', intdiv($wm, 60), $wm % 60),
                    'physicalNightFormatted' => sprintf('%02dh %02dm', intdiv($nm, 60), $nm % 60),
                    'legalNightFormatted' => sprintf('%02dh %02dm', intdiv($nlm, 60), $nlm % 60),
                    'statusLabel' => $dayCalc['status_label'] ?? 'Concluído',
                    'statusBadge' => 'bg-emerald-50 text-emerald-800',
                    'observation' => 'Plantão Registrado',
                    'rubrica' => $this->includeRubrica ? ($hasManual ? 'Ajuste aprovado' : 'Registro eletrônico') : '',
                    'startDate' => $currentDate->format('d/m/Y'),
                    'startTime' => $startTime,
                    'endDate' => $endDate,
                    'endTime' => $endTime,
                    'shiftTypeLabel' => 'Plantão Registrado',
                    'breakDurationMinutes' => 0,
                    'isDayOff' => false,
                    'shiftNotes' => 'Plantão apurado por batidas',
                ];
            }
        }

        return $rows;
    }
};
?>

<div class="print-wrapper py-2 sm:py-6 px-1 sm:px-4 lg:px-8">

    <!-- 1. BARRA SUPERIOR DE CONTROLES E FILTROS (ESCONDIDA NA IMPRESSÃO) -->
    <div class="no-print max-w-5xl mx-auto mb-6 bg-white rounded-2xl shadow-sm border border-gray-200/80 p-4 sm:p-6 space-y-4">
        
        <!-- Cabeçalho Operacional Limpo -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-gray-200 pb-4">
            <div>
                <h1 class="text-xl sm:text-2xl font-bold text-gray-900 flex items-center gap-2">
                    <svg class="w-6 h-6 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                    </svg>
                    Folha de Ponto
                </h1>
                <p class="text-xs sm:text-sm text-gray-500 mt-0.5">
                    Consulte, revise e imprima o documento formal de frequência e registros da competência.
                </p>
            </div>

            <!-- Botões de Ação -->
            <div class="flex flex-wrap items-center gap-2.5">
                <button type="button" 
                        onclick="window.print()" 
                        class="inline-flex items-center justify-center gap-2 px-5 py-2.5 bg-indigo-600 hover:bg-indigo-700 active:bg-indigo-800 text-white rounded-xl text-sm font-bold shadow-md shadow-indigo-600/20 transition cursor-pointer min-h-[44px]">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24-1.076-.641-2.072-1.185-2.97a9.387 9.387 0 0 0-2.316-2.482M19.5 12c0-1.232-.046-2.453-.138-3.662a4.006 4.006 0 0 0-3.7-3.7 48.678 48.678 0 0 0-7.324 0 4.006 4.006 0 0 0-3.7 3.7c-.017.22-.032.441-.046.662M19.5 12l3-3m-3 3-3-3m-12 3c0 1.232.046 2.453.138 3.662a4.006 4.006 0 0 0 3.7 3.7 48.656 48.656 0 0 0 7.324 0 4.006 4.006 0 0 0 3.7-3.7c.017-.22.032-.441.046-.662M4.5 12l3 3m-3-3-3 3" />
                    </svg>
                    <span>Imprimir</span>
                </button>

                <a href="{{ route('timesheet', ['userId' => $this->userId, 'month' => $this->month, 'year' => $this->year]) }}" 
                   class="inline-flex items-center justify-center px-4 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-sm font-semibold transition min-h-[44px]">
                    Voltar ao espelho
                </a>
            </div>
        </div>

        @if(! $isCompanyConfigured)
            <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-amber-800 text-xs flex items-center gap-2">
                <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z" />
                </svg>
                <span>
                    <strong>Atenção:</strong> Configuração cadastral da empresa incompleta ({{ implode(', ', $missingCompanyFields) }}). 
                    Acesse as configurações do sistema para preencher os dados oficiais da organização.
                </span>
            </div>
        @endif

        <!-- Filtros Principais -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 pt-1">
            @if($canSelectUser)
            <div>
                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Colaborador</label>
                <select wire:model.live="userId" class="block w-full px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white min-h-[44px]">
                    @foreach($selectableUsers as $u)
                        <option value="{{ $u->id }}">{{ $u->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif

            <div>
                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Competência</label>
                <div class="grid grid-cols-2 gap-1.5">
                    <select wire:model.live="month" class="block w-full px-2 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 bg-white min-h-[44px]">
                        @for($m = 1; $m <= 12; $m++)
                            <option value="{{ $m }}">{{ sprintf('%02d', $m) }} - {{ Carbon::create(null, $m, 1)->translatedFormat('F') }}</option>
                        @endfor
                    </select>

                    <select wire:model.live="year" class="block w-full px-2 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 bg-white min-h-[44px]">
                        @for($y = now()->year - 8; $y <= now()->year + 1; $y++)
                            <option value="{{ $y }}">{{ $y }}</option>
                        @endfor
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Modelo da Folha</label>
                <select wire:model.live="reportModel" class="block w-full px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white min-h-[44px]">
                    <option value="auto">Automático (Recomendado: {{ $detectedModel === 'shifts' ? 'Plantões' : ($detectedModel === 'nocturnal' ? 'Jornada Noturna' : ($detectedModel === 'continuous' ? 'Horário Corrido' : 'Administrativo')) }})</option>
                    <option value="administrative">Administrativo (Convencional)</option>
                    <option value="continuous">Horário Corrido (Entrada e Saída)</option>
                    <option value="nocturnal">Jornada Noturna (Atravessa Meia-Noite)</option>
                    <option value="shifts">Plantões (12×36, 24×72 ou Variáveis)</option>
                    <option value="blank">Folha em Branco (Preenchimento Manual)</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Preenchimento</label>
                <select wire:model.live="fillMode" class="block w-full px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white font-medium min-h-[44px]">
                    <option value="punches">Batidas do Sistema (Apuração PTRP)</option>
                    <option value="blank">Folha em Branco (Preenchimento Manual)</option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">Orientação A4</label>
                <select wire:model.live="pageOrientation" class="block w-full px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white min-h-[44px]">
                    <option value="auto">Automática ({{ $printOrientation === 'landscape' ? 'Horizontal' : 'Vertical' }})</option>
                    <option value="portrait">Vertical (Retrato)</option>
                    <option value="landscape">Horizontal (Paisagem)</option>
                </select>
            </div>
        </div>

        <!-- Indicador de Status da Competência e Orientação no Painel -->
        <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-100 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                @if($isClosedPeriod)
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-slate-800 text-white font-medium">
                        <svg class="w-3.5 h-3.5 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                        </svg>
                        Competência Fechada (Snapshot v{{ $snapshotVersion ?? '1' }})
                    </span>
                    <span class="text-gray-500">Documento histórico congelado. Dados cadastrais e apurações preservam o snapshot.</span>
                @else
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-sky-100 text-sky-800 font-medium">
                        <svg class="w-3.5 h-3.5 text-sky-600" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                        </svg>
                        Competência Aberta (Dados Provisórios)
                    </span>
                    <span class="text-gray-500">Apuração em tempo real sujeita a tratamentos e fechamento oficial.</span>
                @endif
            </div>

            <div class="flex items-center gap-4">
                <div class="text-[11px] text-gray-500 hidden sm:flex items-center gap-1">
                    <svg class="w-3.5 h-3.5 text-indigo-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z" />
                    </svg>
                    <span>Impressão: <strong>{{ $printOrientation === 'landscape' ? 'Paisagem (Horizontal)' : 'Retrato (Vertical)' }}</strong></span>
                </div>

                <label class="flex items-center gap-1.5 cursor-pointer text-gray-700">
                    <input type="checkbox" wire:model.live="includeRubrica" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                    <span>Exibir registro eletrônico</span>
                </label>

                <label class="flex items-center gap-1.5 cursor-pointer text-gray-700">
                    <input type="checkbox" wire:model.live="showComplementarySchedule" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                    <span>Quadro complementar de programação (RH)</span>
                </label>
            </div>
        </div>

        <!-- Campos de Metadados Editáveis na Prévia -->
        @if(! $isClosedPeriod)
            <div x-data="{ showAdvanced: false }" class="pt-2 border-t border-gray-100">
                <button @click="showAdvanced = !showAdvanced" type="button" class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 flex items-center gap-1 focus:outline-hidden">
                    <span x-text="showAdvanced ? '− Ocultar Personalização de Prévia' : '+ Ajustar Cargo / Vínculo / Carga Horária na Prévia'"></span>
                </button>

                <div x-show="showAdvanced" x-cloak class="mt-3 p-3 bg-slate-50 border border-slate-200 rounded-xl space-y-2">
                    <div class="text-[11px] text-slate-500">
                        <strong>Nota:</strong> Alterações nestes campos afetam apenas esta prévia/impressão e <u>não</u> sobrescrevem o cadastro definitivo do servidor.
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-5 gap-2">
                        <div>
                            <label class="block text-[10px] font-semibold text-gray-600 uppercase mb-0.5">Cargo</label>
                            <input type="text" wire:model.live="jobTitle" wire:change="$set('isEditedForPreview', true)" class="block w-full px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-gray-600 uppercase mb-0.5">Vínculo</label>
                            <input type="text" wire:model.live="contractType" wire:change="$set('isEditedForPreview', true)" class="block w-full px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-gray-600 uppercase mb-0.5">Carga Horária</label>
                            <input type="text" wire:model.live="workload" wire:change="$set('isEditedForPreview', true)" class="block w-full px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-gray-600 uppercase mb-0.5">Zona</label>
                            <input type="text" wire:model.live="zone" wire:change="$set('isEditedForPreview', true)" class="block w-full px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-gray-600 uppercase mb-0.5">Local / Setor</label>
                            <input type="text" wire:model.live="location" wire:change="$set('isEditedForPreview', true)" class="block w-full px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg bg-white">
                        </div>
                    </div>
                </div>
            </div>
        @else
            <div class="pt-2 border-t border-gray-100 text-[11px] text-gray-500 flex items-center gap-1.5">
                <svg class="w-3.5 h-3.5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                </svg>
                <span>Competência fechada: metadados cadastrais e funcionais congelados para preservação histórica.</span>
            </div>
        @endif

    </div>

    <!-- 2. VISUALIZAÇÃO MOBILE-FIRST (SMARTPHONES < 640px) -->
    <div class="sm:hidden no-print max-w-xl mx-auto mb-6 space-y-4">
        <!-- Card Executivo Mobile de Resumo -->
        <div class="bg-white rounded-2xl border border-gray-200/80 p-4 shadow-xs space-y-3">
            <div class="flex items-center justify-between border-b border-gray-100 pb-2.5">
                <div>
                    <div class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Servidor</div>
                    <div class="text-base font-bold text-gray-900">{{ $employeeName ?: $selectedUser->name }}</div>
                </div>
                <div class="text-right">
                    <div class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Competência</div>
                    <div class="text-sm font-bold text-indigo-600">{{ $monthNameUpper }}/{{ $year }}</div>
                </div>
            </div>

            <!-- Grid de Indicadores no Mobile -->
            <div class="grid grid-cols-2 gap-2 text-center">
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-100">
                    <span class="block text-[10px] uppercase font-bold text-slate-500">Horas Físicas</span>
                    <span class="text-base font-bold font-mono text-slate-900">{{ $totalWorkedFormatted }}</span>
                </div>
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-100">
                    <span class="block text-[10px] uppercase font-bold text-slate-500">Horas Noturnas</span>
                    <span class="text-base font-bold font-mono text-indigo-600">{{ $totalPhysicalNightFormatted }}</span>
                </div>
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-100">
                    <span class="block text-[10px] uppercase font-bold text-slate-500">Horas Previstas</span>
                    <span class="text-sm font-bold font-mono text-slate-700">{{ $totalScheduledFormatted }}</span>
                </div>
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-100">
                    <span class="block text-[10px] uppercase font-bold text-slate-500">Ocorrências</span>
                    <span class="text-sm font-bold font-mono {{ $incompleteDaysCount > 0 ? 'text-amber-600' : 'text-emerald-600' }}">
                        {{ $incompleteDaysCount > 0 ? $incompleteDaysCount . ' pendente(s)' : 'Nenhuma' }}
                    </span>
                </div>
            </div>

            <!-- Botão de Alternância da Prévia A4 Completa -->
            <button type="button" 
                    wire:click="$toggle('showMobileFullDoc')"
                    class="w-full py-2.5 px-4 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 rounded-xl text-xs font-bold transition flex items-center justify-center gap-1.5 min-h-[44px]">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15" />
                </svg>
                <span>{{ $showMobileFullDoc ? 'Ocultar Prévia A4 Completa' : 'Visualizar Documento A4 Completo' }}</span>
            </button>
        </div>

        <!-- Lista Mobile Legível de Jornadas / Plantões -->
        <div class="bg-white rounded-2xl border border-gray-200/80 p-4 shadow-xs space-y-3">
            <h2 class="text-xs font-bold text-gray-700 uppercase tracking-wider">
                Registros do Mês ({{ $activeModel === 'shifts' ? 'Plantões' : ($activeModel === 'nocturnal' ? 'Jornadas Noturnas' : ($activeModel === 'continuous' ? 'Horário Corrido' : 'Jornadas Diárias')) }})
            </h2>

            <div class="space-y-2 max-h-96 overflow-y-auto pr-1">
                @if($activeModel === 'shifts')
                    @forelse($shiftsRows as $shift)
                        <div class="p-2.5 rounded-xl border border-gray-100 bg-slate-50/70 text-xs space-y-1">
                            <div class="flex items-center justify-between font-bold">
                                <span>{{ $shift['scheduledStartDate'] }} {{ $shift['scheduledStartTime'] }} → {{ $shift['scheduledEndDate'] }} {{ $shift['scheduledEndTime'] }}</span>
                                <span class="px-2 py-0.5 rounded text-[10px] {{ $shift['statusBadge'] }}">{{ $shift['statusLabel'] }}</span>
                            </div>
                            <div class="flex items-center justify-between text-[11px] text-gray-600">
                                <span>Realizado: <strong>{{ $shift['realEntryTime'] }} → {{ $shift['realExitTime'] }}</strong></span>
                                <span>Físicas: <strong>{{ $shift['physicalWorkedFormatted'] }}</strong></span>
                            </div>
                            @if(!empty($shift['observation']))
                                <div class="text-[10px] text-gray-500 italic">{{ $shift['observation'] }}</div>
                            @endif
                        </div>
                    @empty
                        <div class="text-center py-4 text-xs text-gray-400">Nenhum plantão registrado no período.</div>
                    @endforelse
                @elseif($activeModel === 'continuous')
                    @foreach($continuousRows as $row)
                        @if($row['hasEntries'] || $row['isHoliday'] || $row['isDayOff'])
                        <div class="p-2.5 rounded-xl border border-gray-100 {{ $row['hasEntries'] ? 'bg-white' : 'bg-slate-50' }} text-xs space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">Dia {{ $row['day'] }}</span>
                                @if($row['hasEntries'])
                                    <span class="text-indigo-600 font-mono font-bold">{{ $row['entryReal'] }} - {{ $row['exitReal'] }}</span>
                                @elseif($row['isHoliday'])
                                    <span class="text-amber-700 font-semibold text-[11px]">FERIADO</span>
                                @else
                                    <span class="text-gray-500 text-[11px]">FOLGA DA ESCALA</span>
                                @endif
                            </div>
                            @if(!empty($row['observation']))
                                <div class="text-[10px] text-gray-500">{{ $row['observation'] }}</div>
                            @endif
                        </div>
                        @endif
                    @endforeach
                @elseif($activeModel === 'nocturnal')
                    @foreach($nocturnalRows as $row)
                        @if($row['entryTime'] !== '--:--' || $row['statusLabel'] !== 'Sem registro')
                        <div class="p-2.5 rounded-xl border border-gray-100 bg-white text-xs space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">Dia {{ $row['day'] }}</span>
                                <span class="text-indigo-600 font-mono font-bold">{{ $row['entryTime'] }} - {{ $row['exitTime'] }}</span>
                            </div>
                            <div class="flex items-center justify-between text-[11px] text-gray-600">
                                <span>Físicas: <strong>{{ $row['physicalWorkedFormatted'] }}</strong></span>
                                <span>Noturnas: <strong>{{ $row['physicalNightFormatted'] }}</strong></span>
                            </div>
                            @if(!empty($row['observation']))
                                <div class="text-[10px] text-gray-500">{{ $row['observation'] }}</div>
                            @endif
                        </div>
                        @endif
                    @endforeach
                @else
                    @foreach($administrativeRows as $row)
                        @if($row['hasEntries'] || $row['isHoliday'] || $row['isDayOff'])
                        <div class="p-2.5 rounded-xl border border-gray-100 {{ $row['hasEntries'] ? 'bg-white' : 'bg-slate-50' }} text-xs space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-gray-900">Dia {{ $row['day'] }}</span>
                                @if($row['hasEntries'])
                                    <span class="text-indigo-600 font-mono font-bold">{{ $row['entr1'] }} - {{ $row['saida1'] ?: '--:--' }}</span>
                                @elseif($row['isHoliday'])
                                    <span class="text-amber-700 font-semibold text-[11px]">FERIADO</span>
                                @else
                                    <span class="text-gray-500 text-[11px]">FOLGA DA ESCALA</span>
                                @endif
                            </div>
                            @if(!empty($row['observation']))
                                <div class="text-[10px] text-gray-500">{{ $row['observation'] }}</div>
                            @endif
                        </div>
                        @endif
                    @endforeach
                @endif
            </div>
        </div>
    </div>

    <!-- 3. FOLHA DE PONTO OFICIAL (A4 ADAPTATIVA CENTRALIZADA COM SUPORTE A IMPRESSÃO E MULTIPÁGINAS) -->
    <div class="{{ ! $showMobileFullDoc ? 'hidden sm:block' : 'block' }} overflow-x-auto print:overflow-visible print:block">
        <div class="print-container {{ $printOrientation === 'landscape' ? 'max-w-[1050px]' : 'max-w-[820px]' }} mx-auto bg-white border border-gray-300 shadow-md p-6 sm:p-8 text-black print-sheet" style="font-family: Arial, Helvetica, 'Times New Roman', sans-serif;">
            
            <!-- CABEÇALHO DA EMPRESA / ESTABELECIMENTO -->
            <div class="flex items-center gap-4 border-b border-black pb-2 mb-2">
                <!-- Logotipo Real da Empresa -->
                <div class="w-16 h-16 shrink-0 flex items-center justify-center overflow-hidden">
                    @if(!empty($companyLogoUrl))
                        <img src="{{ $companyLogoUrl }}" 
                             alt="Logotipo Institucional" 
                             class="max-h-16 max-w-16 object-contain" 
                             onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');" />
                        <div class="hidden text-gray-400">
                            <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" />
                            </svg>
                        </div>
                    @else
                        <div class="text-gray-400">
                            <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" />
                            </svg>
                        </div>
                    @endif
                </div>

                <!-- Dados Institucionais Centralizados -->
                <div class="flex-1 text-center text-black leading-tight">
                    @if(!empty($headerState))
                        <div class="text-[12px] font-bold tracking-wider uppercase">{{ $headerState }}</div>
                    @endif
                    <div class="text-[14px] font-black uppercase tracking-tight">
                        {{ !empty($headerEntity) ? $headerEntity : 'EMPRESA / ENTIDADE NÃO CONFIGURADA' }}
                    </div>
                    @if(!empty($headerSubEntity))
                        <div class="text-[12px] font-bold uppercase">{{ $headerSubEntity }}</div>
                    @endif
                    <div class="text-[10px] mt-0.5 font-normal">
                        {{ !empty($headerAddress) ? $headerAddress : 'Endereço não cadastrado' }} &nbsp; 
                        <strong>CNPJ:</strong> {{ !empty($headerCnpj) ? $headerCnpj : 'Não cadastrado' }}
                    </div>
                    @if(!empty($headerPhone) || !empty($headerEmail))
                        <div class="text-[10px] font-normal">
                            @if(!empty($headerPhone))<strong>Telefone:</strong> {{ $headerPhone }} &nbsp;@endif
                            @if(!empty($headerEmail))<strong>EMAIL:</strong> {{ $headerEmail }}@endif
                        </div>
                    @endif
                </div>
            </div>

            <!-- TÍTULO DO DOCUMENTO COM INDICAÇÃO DE MODELO -->
            <div class="text-center my-2">
                <h2 class="text-[14px] sm:text-[15px] font-black uppercase tracking-wide">
                    @if($activeModel === 'shifts')
                        FOLHA DE FREQUÊNCIA — ESCALA DE PLANTÕES
                    @elseif($activeModel === 'nocturnal')
                        FOLHA DE PONTO — JORNADA NOTURNA
                    @elseif($activeModel === 'continuous')
                        FOLHA DE PONTO — HORÁRIO CORRIDO
                    @elseif($activeModel === 'blank' || $fillMode === 'blank')
                        FOLHA DE PONTO — DOCUMENTO PARA PREENCHIMENTO MANUAL
                    @else
                        FOLHA DE PONTO DE FUNCIONÁRIO
                    @endif
                </h2>
                
                <!-- Tarja de Status da Competência -->
                <div class="text-[9px] font-semibold text-gray-700 tracking-wider uppercase mt-0.5">
                    @if($isClosedPeriod)
                        [COMPETÊNCIA FECHADA] Documento consolidado e imutável (Snapshot v{{ $snapshotVersion ?? '1' }})
                    @elseif($fillMode === 'blank' || $activeModel === 'blank')
                        [FORMULÁRIO OFICIAL] Pronto para preenchimento manuscrito e arquivamento
                    @else
                        [COMPETÊNCIA ABERTA — DOCUMENTO PROVISÓRIO] Dados sujeitos a apuração e fechamento
                    @endif
                    @if($isEditedForPreview)
                        — [PRÉVIA EDITADA] Campos cadastrais ajustados apenas para esta visualização
                    @endif
                </div>
            </div>

            <!-- METADADOS DO SERVIDOR / COMPETÊNCIA / IDENTIFICAÇÃO DOCUMENTAL COMPLETA -->
            <div class="text-[11px] leading-relaxed mb-2 font-normal space-y-0.5">
                <div class="flex justify-between items-baseline">
                    <div>
                        <strong>Competência/{{ $monthNameUpper }}- Ano:</strong> {{ $year }}
                    </div>
                    <div>
                        <strong>Carga Horária:</strong> {{ $workload ?: '40h' }}
                    </div>
                    <div class="w-36 text-left">
                        <strong>Zona:</strong> {{ $zone ?: 'Urbana' }}
                    </div>
                </div>

                <div class="flex justify-between items-baseline">
                    <div class="flex-1 truncate mr-4">
                        <strong>Nome do Servidor:</strong> <span class="uppercase font-semibold">{{ mb_strtoupper($employeeName ?: $selectedUser->name) }}</span>
                    </div>
                    <div class="w-48 truncate">
                        <strong>Matrícula:</strong> {{ $registrationNumber ?: 'Não informada' }}
                    </div>
                    <div class="w-36 text-left truncate">
                        <strong>CPF:</strong> {{ $cpf ?: 'Não informado' }}
                    </div>
                </div>

                <div class="flex justify-between items-baseline">
                    <div class="flex-1 truncate mr-4">
                        <strong>Cargo:</strong> {{ $jobTitle ?: 'Colaborador' }}
                    </div>
                    <div class="w-48 truncate">
                        <strong>Vínculo:</strong> {{ $contractType ?: 'CLT' }}
                    </div>
                    <div class="w-36 text-left truncate">
                        <strong>Admissão:</strong> {{ $admissionDate ?: 'Não informada' }}
                    </div>
                </div>

                <div class="flex justify-between items-baseline">
                    <div class="flex-1 truncate mr-4">
                        <strong>Local / Lotação:</strong> {{ $location ?: 'Informação histórica não disponível' }}
                    </div>
                    <div class="max-w-[65%] truncate text-right">
                        <strong>Escala Vigente:</strong> {{ $scheduleSummary }}
                    </div>
                </div>

                <div class="flex justify-between items-baseline text-[10px] text-gray-600 print:text-black">
                    <div>
                        <strong>Estabelecimento:</strong> {{ $establishmentName }}
                    </div>
                    <div>
                        <strong>Emissão:</strong> {{ now()->format('d/m/Y H:i') }}
                    </div>
                </div>
            </div>

            <!-- NOTA NORMATIVA DE DISTINÇÃO DOCUMENTAL -->
            <div class="text-[8px] text-gray-500 print:text-black italic mb-2 border-b border-gray-300 pb-1">
                Nota: Folha de Frequência Administrativa de uso interno. Este documento não substitui o Espelho de Ponto Eletrônico emitido pelo PTRP nos termos da Portaria 671/2021 MTP.
            </div>

            <!-- QUADRO DE RESUMO DE JORNADA INSTITUCIONAL E LEGAL -->
            <div class="border border-black p-2 mb-3 text-[10px] bg-slate-50/50 print:bg-transparent">
                @if($isPendingConfigOverall)
                    <div class="text-amber-800 font-bold text-center">
                        Apuração pendente de configuração ou conferência.
                    </div>
                @else
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center">
                        <div>
                            <span class="block text-gray-600 uppercase font-semibold text-[9px]">Horas Físicas</span>
                            <span class="font-mono font-bold text-[11px]">{{ $totalWorkedFormatted }}</span>
                        </div>
                        <div>
                            <span class="block text-gray-600 uppercase font-semibold text-[9px]">Horas Previstas</span>
                            <span class="font-mono text-[11px]">{{ $totalScheduledFormatted }}</span>
                        </div>
                        <div>
                            <span class="block text-gray-600 uppercase font-semibold text-[9px]">Horas Noturnas (Físicas)</span>
                            <span class="font-mono font-bold text-[11px]">{{ $totalPhysicalNightFormatted }}</span>
                        </div>
                        <div>
                            <span class="block text-gray-600 uppercase font-semibold text-[9px]">Equiv. Legal Noturna</span>
                            <span class="font-mono text-[11px]">{{ $totalLegalNightFormatted }}</span>
                        </div>
                    </div>
                @endif
            </div>

            <!-- ========================================================================= -->
            <!-- MODELO 1: ADMINISTRATIVO (CONVENCIONAL) -->
            <!-- ========================================================================= -->
            @if($activeModel === 'administrative' || $activeModel === 'blank')
                <div class="w-full overflow-hidden print:overflow-visible">
                    <table class="w-full border-collapse border border-black text-center text-[10px] leading-tight">
                        <thead>
                            <tr class="font-bold text-[10px] bg-slate-50 print:bg-transparent">
                                <th colspan="5" class="border border-black py-1 tracking-wide">
                                    Horário Matutino
                                </th>
                                <th colspan="4" class="border border-black py-1 tracking-wide">
                                    Horário Vespertino
                                </th>
                                <th class="border border-black py-1 tracking-wide w-[90px]">
                                    Observações
                                </th>
                            </tr>
                            <tr class="font-bold text-[9px] bg-slate-50 print:bg-transparent">
                                <th class="border border-black py-1 w-[32px]">DIA</th>
                                <th class="border border-black py-1 w-[55px]">ENTR 1</th>
                                <th class="border border-black py-1 w-[75px]">RUBRICA</th>
                                <th class="border border-black py-1 w-[55px]">SAÍDA 1</th>
                                <th class="border border-black py-1 w-[75px]">RUBRICA</th>
                                <th class="border border-black py-1 w-[55px]">ENTR 2</th>
                                <th class="border border-black py-1 w-[75px]">RUBRICA</th>
                                <th class="border border-black py-1 w-[55px]">SAÍDA 2</th>
                                <th class="border border-black py-1 w-[75px]">RUBRICA</th>
                                <th class="border border-black py-1">OCORRÊNCIA</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($administrativeRows as $row)
                                <tr class="h-[18px] sm:h-[19px] print:h-[17px] {{ ($row['isSaturday'] || $row['isSunday']) && ! $row['hasEntries'] ? 'bg-slate-100/50 print:bg-transparent' : '' }}">
                                    <!-- Dia -->
                                    <td class="border border-black font-bold text-[9px]">
                                        {{ $row['day'] }}
                                    </td>

                                    <!-- ENTR 1 -->
                                    <td class="border border-black font-mono text-[9px] {{ $row['entr1'] && $row['entr1'] !== ': ' ? 'font-bold' : 'text-slate-400 print:text-black' }}">
                                        {{ $row['entr1'] }}
                                    </td>

                                    <!-- RUBRICA 1 -->
                                    <td class="border border-black text-[8px] {{ in_array($row['rubrica1'], ['SÁBADO', 'DOMINGO', 'FERIADO']) ? 'font-bold' : '' }}">
                                        {{ $row['rubrica1'] }}
                                    </td>

                                    <!-- SAÍDA 1 -->
                                    <td class="border border-black font-mono text-[9px] {{ $row['saida1'] && $row['saida1'] !== ': ' ? 'font-bold' : 'text-slate-400 print:text-black' }}">
                                        {{ $row['saida1'] }}
                                    </td>

                                    <!-- RUBRICA 2 -->
                                    <td class="border border-black text-[8px] {{ in_array($row['rubrica2'], ['SÁBADO', 'DOMINGO', 'FERIADO']) ? 'font-bold' : '' }}">
                                        {{ $row['rubrica2'] }}
                                    </td>

                                    <!-- ENTR 2 -->
                                    <td class="border border-black font-mono text-[9px] {{ $row['entr2'] && $row['entr2'] !== ': ' ? 'font-bold' : 'text-slate-400 print:text-black' }}">
                                        {{ $row['entr2'] }}
                                    </td>

                                    <!-- RUBRICA 3 -->
                                    <td class="border border-black text-[8px] {{ in_array($row['rubrica3'], ['SÁBADO', 'DOMINGO', 'FERIADO']) ? 'font-bold' : '' }}">
                                        {{ $row['rubrica3'] }}
                                    </td>

                                    <!-- SAÍDA 2 -->
                                    <td class="border border-black font-mono text-[9px] {{ $row['saida2'] && $row['saida2'] !== ': ' ? 'font-bold' : 'text-slate-400 print:text-black' }}">
                                        {{ $row['saida2'] }}
                                    </td>

                                    <!-- RUBRICA 4 -->
                                    <td class="border border-black text-[8px] {{ in_array($row['rubrica4'], ['SÁBADO', 'DOMINGO', 'FERIADO']) ? 'font-bold' : '' }}">
                                        {{ $row['rubrica4'] }}
                                    </td>

                                    <!-- OCORRÊNCIAS / OBSERVAÇÕES -->
                                    <td class="border border-black text-[8px] text-left px-1 truncate max-w-[110px]" title="{{ $row['observation'] }}">
                                        {{ $row['observation'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

            <!-- ========================================================================= -->
            <!-- MODELO 2: HORÁRIO CORRIDO (ENTRADA E SAÍDA ÚNICAS) -->
            <!-- ========================================================================= -->
            @elseif($activeModel === 'continuous')
                <div class="w-full overflow-hidden print:overflow-visible">
                    <table class="w-full border-collapse border border-black text-center text-[10px] leading-tight">
                        <thead>
                            <tr class="font-bold text-[9px] bg-slate-50 print:bg-transparent">
                                <th class="border border-black py-1 w-[40px]">DIA</th>
                                <th class="border border-black py-1 w-[80px]">ENTRADA</th>
                                <th class="border border-black py-1 w-[80px]">SAÍDA</th>
                                <th class="border border-black py-1 w-[80px]">INTERVALO</th>
                                <th class="border border-black py-1 w-[75px]">H. FÍSICAS</th>
                                <th class="border border-black py-1 w-[90px]">SITUAÇÃO</th>
                                <th class="border border-black py-1">OBSERVAÇÕES</th>
                                <th class="border border-black py-1 w-[90px]">CONFERÊNCIA</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($continuousRows as $row)
                                <tr class="h-[18px] sm:h-[19px] print:h-[17px] {{ ($row['isSaturday'] || $row['isSunday']) && ! $row['hasEntries'] ? 'bg-slate-100/50 print:bg-transparent' : '' }}">
                                    <td class="border border-black font-bold text-[9px]">{{ $row['day'] }}</td>
                                    <td class="border border-black font-mono text-[9px] font-bold">{{ $row['entryReal'] }}</td>
                                    <td class="border border-black font-mono text-[9px] font-bold">{{ $row['exitReal'] }}</td>
                                    <td class="border border-black text-[8px]">{{ $row['intervalFormatted'] }}</td>
                                    <td class="border border-black font-mono text-[9px] font-bold">{{ $row['physicalWorkedFormatted'] }}</td>
                                    <td class="border border-black text-[8px] font-semibold">{{ $row['statusLabel'] }}</td>
                                    <td class="border border-black text-[8px] text-left px-1 truncate max-w-[160px]" title="{{ $row['observation'] }}">{{ $row['observation'] }}</td>
                                    <td class="border border-black text-[8px]">{{ $row['rubrica'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

            <!-- ========================================================================= -->
            <!-- MODELO 3: JORNADA NOTURNA (ATRAVESSA MEIA-NOITE) -->
            <!-- ========================================================================= -->
            @elseif($activeModel === 'nocturnal')
                <div class="w-full overflow-hidden print:overflow-visible">
                    <table class="w-full border-collapse border border-black text-center text-[10px] leading-tight">
                        <thead>
                            <tr class="font-bold text-[9px] bg-slate-50 print:bg-transparent">
                                <th class="border border-black py-1 w-[65px]">DATA</th>
                                <th class="border border-black py-1 w-[55px]">ENTRADA</th>
                                <th class="border border-black py-1 w-[65px]">SAÍDA</th>
                                <th class="border border-black py-1 w-[60px]">INTERVALO</th>
                                <th class="border border-black py-1 w-[60px]">HORAS FÍS.</th>
                                <th class="border border-black py-1 w-[60px]">H. NOTURNA</th>
                                <th class="border border-black py-1 w-[60px]">EQ. LEGAL</th>
                                <th class="border border-black py-1 w-[70px]">SITUAÇÃO</th>
                                <th class="border border-black py-1">OBSERVAÇÕES</th>
                                <th class="border border-black py-1 w-[80px]">CONFERÊNCIA</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($nocturnalRows as $row)
                                <tr class="h-[18px] sm:h-[19px] print:h-[17px]">
                                    <td class="border border-black font-bold text-[9px]">
                                        {{ $row['day'] }} ({{ $row['dayOfWeekName'] }})
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $row['entryTime'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold {{ $row['crossesMidnight'] ? 'text-indigo-700 print:text-black' : '' }}">
                                        {{ $row['exitTime'] }}
                                    </td>
                                    <td class="border border-black text-[8px]">
                                        {{ $row['intervalFormatted'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $row['physicalWorkedFormatted'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $row['physicalNightFormatted'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px]">
                                        {{ $row['legalNightFormatted'] }}
                                    </td>
                                    <td class="border border-black text-[8px] font-semibold">
                                        {{ $row['statusLabel'] }}
                                    </td>
                                    <td class="border border-black text-[8px] text-left px-1 truncate max-w-[130px]" title="{{ $row['observation'] }}">
                                        {{ $row['observation'] }}
                                    </td>
                                    <td class="border border-black text-[8px]">
                                        {{ $row['rubrica'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

            <!-- ========================================================================= -->
            <!-- MODELO 4: PLANTÕES (12×36, 24×72 OU VARIÁVEIS) -->
            <!-- ========================================================================= -->
            @elseif($activeModel === 'shifts')
                <div class="w-full overflow-hidden print:overflow-visible">
                    <table class="w-full border-collapse border border-black text-center text-[10px] leading-tight">
                        <thead>
                            <tr class="font-bold text-[9px] bg-slate-50 print:bg-transparent">
                                <th class="border border-black py-1 w-[70px]">DATA INÍCIO</th>
                                <th class="border border-black py-1 w-[60px]">ENTRADA</th>
                                <th class="border border-black py-1 w-[70px]">DATA FIM</th>
                                <th class="border border-black py-1 w-[60px]">SAÍDA</th>
                                <th class="border border-black py-1 w-[65px]">INTERVALO</th>
                                <th class="border border-black py-1 w-[60px]">H. FÍSICAS</th>
                                <th class="border border-black py-1 w-[60px]">H. NOTURNA</th>
                                <th class="border border-black py-1 w-[60px]">EQ. LEGAL</th>
                                <th class="border border-black py-1 w-[75px]">SITUAÇÃO</th>
                                <th class="border border-black py-1">OCORRÊNCIAS / OBSERVAÇÕES</th>
                                <th class="border border-black py-1 w-[80px]">CONFERÊNCIA</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($shiftsRows as $shift)
                                <tr class="h-[18px] sm:h-[19px] print:h-[17px]">
                                    <td class="border border-black font-semibold text-[9px]">
                                        {{ $shift['realEntryDate'] ?? $shift['scheduledStartDate'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $shift['realEntryTime'] }}
                                    </td>
                                    <td class="border border-black font-semibold text-[9px]">
                                        {{ $shift['realExitDate'] ?? $shift['scheduledEndDate'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $shift['realExitTime'] }}
                                    </td>
                                    <td class="border border-black text-[8px]">
                                        {{ $shift['intervalFormatted'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $shift['physicalWorkedFormatted'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px] font-bold">
                                        {{ $shift['physicalNightFormatted'] }}
                                    </td>
                                    <td class="border border-black font-mono text-[9px]">
                                        {{ $shift['legalNightFormatted'] }}
                                    </td>
                                    <td class="border border-black text-[8px] font-semibold">
                                        {{ $shift['statusLabel'] }}
                                    </td>
                                    <td class="border border-black text-[8px] text-left px-1 truncate max-w-[130px]" title="{{ $shift['observation'] }}">
                                        {{ $shift['observation'] }}
                                    </td>
                                    <td class="border border-black text-[8px]">
                                        {{ $shift['rubrica'] }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="11" class="border border-black py-3 text-gray-500 text-xs">
                                        Nenhum plantão agendado ou registrado na competência.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($showComplementarySchedule && !empty($shiftsRows))
                    <!-- QUADRO COMPLEMENTAR DE PROGRAMAÇÃO DA ESCALA (REFERÊNCIA DO RH) -->
                    <div class="mt-3 page-break-avoid border border-black p-2 bg-slate-50/50 print:bg-transparent">
                        <div class="text-[9px] font-bold uppercase tracking-wider mb-1 flex items-center justify-between border-b border-black pb-0.5">
                            <span>Quadro Complementar de Programação da Escala (Referência do RH)</span>
                            <span class="text-[8px] font-normal italic">Horários previstos conforme escala oficial — Não computa batidas reais</span>
                        </div>
                        <table class="w-full border-collapse border border-black text-center text-[9px] leading-tight mt-1">
                            <thead>
                                <tr class="font-bold bg-slate-100 print:bg-transparent">
                                    <th class="border border-black py-0.5 w-[75px]">DATA INÍCIO</th>
                                    <th class="border border-black py-0.5 w-[65px]">INÍCIO PREV.</th>
                                    <th class="border border-black py-0.5 w-[75px]">DATA FIM</th>
                                    <th class="border border-black py-0.5 w-[65px]">FIM PREV.</th>
                                    <th class="border border-black py-0.5 w-[90px]">TIPO DE ESCALA</th>
                                    <th class="border border-black py-0.5 w-[85px]">INTERVALO PREV.</th>
                                    <th class="border border-black py-0.5 w-[85px]">STATUS ESCALA</th>
                                    <th class="border border-black py-0.5">OBSERVAÇÕES DA PROGRAMAÇÃO</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($shiftsRows as $shift)
                                    <tr class="h-[16px] print:h-[15px]">
                                        <td class="border border-black font-semibold">{{ $shift['scheduledStartDate'] }}</td>
                                        <td class="border border-black font-mono">{{ $shift['scheduledStartTime'] }}</td>
                                        <td class="border border-black font-semibold">{{ $shift['scheduledEndDate'] }}</td>
                                        <td class="border border-black font-mono">{{ $shift['scheduledEndTime'] }}</td>
                                        <td class="border border-black">{{ $shift['shiftTypeLabel'] ?? 'Plantão' }}</td>
                                        <td class="border border-black">{{ ($shift['breakDurationMinutes'] ?? 0) > 0 ? $shift['intervalFormatted'] : 'Sem intervalo' }}</td>
                                        <td class="border border-black font-semibold">{{ !empty($shift['isDayOff']) ? 'Folga' : 'Plantão Programado' }}</td>
                                        <td class="border border-black text-left px-1 truncate max-w-[200px]">{{ $shift['shiftNotes'] ?? 'Conforme escala homologada' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif

            <!-- QUADRO DE TRATAMENTOS E JUSTIFICATIVAS DE PONTO -->
            @if(isset($monthTreatmentsList) && $monthTreatmentsList->isNotEmpty())
                <div class="mt-4 mb-3 page-break-avoid border border-black p-2 text-[10px] bg-slate-50/30 print:bg-transparent">
                    <div class="font-bold text-[10px] uppercase mb-1 border-b border-black pb-0.5 flex justify-between items-center">
                        <span>Quadro de Tratamentos, Ajustes e Justificativas de Ponto (Portaria 671/2021 MTP)</span>
                        <span class="text-[9px] font-normal text-gray-600 print:text-black">Auditado via PTRP</span>
                    </div>
                    <table class="w-full border-collapse border border-black text-left text-[9px] leading-tight">
                        <thead>
                            <tr class="bg-slate-100 print:bg-transparent font-bold text-center">
                                <th class="border border-black px-1.5 py-1 w-[70px]">DATA</th>
                                <th class="border border-black px-1.5 py-1 w-[160px] text-left">TIPO DE AJUSTE</th>
                                <th class="border border-black px-1.5 py-1 w-[90px]">REF. / HORÁRIO</th>
                                <th class="border border-black px-1.5 py-1 w-[80px]">SITUAÇÃO</th>
                                <th class="border border-black px-1.5 py-1 text-left">MOTIVO / JUSTIFICATIVA REGISTRADA</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($monthTreatmentsList as $tr)
                                <tr>
                                    <td class="border border-black px-1.5 py-1 font-mono text-center">{{ $tr['date'] }}</td>
                                    <td class="border border-black px-1.5 py-1 font-semibold">{{ $tr['type_label'] }}</td>
                                    <td class="border border-black px-1.5 py-1 font-mono text-center">{{ $tr['time_or_ref'] }}</td>
                                    <td class="border border-black px-1.5 py-1 font-semibold text-center">{{ $tr['status_label'] }}</td>
                                    <td class="border border-black px-1.5 py-1">{{ $tr['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <!-- LEGENDA NORMATIVA DE AUDITORIA (PTRP) -->
            <div class="flex items-center justify-between text-[8px] text-gray-600 print:text-black mb-3 px-1">
                <div>
                    <strong>Legenda:</strong> 
                    <span>[Registro eletrônico] Marcação original do REP</span> · 
                    <span>[Ajuste aprovado] Batida manual aprovada pelo RH</span> · 
                    <span>[JUSTIFICADA] Ausência legalmente amparada</span>
                </div>
                <div>
                    Portaria 671/2021 MTP — PTRP
                </div>
            </div>

            <!-- BLOCO DE ASSINATURAS FÍSICAS -->
            <div class="mt-6 page-break-avoid text-black">
                <!-- Linha 1: Servidor, Coordenador, Responsável pelo Setor -->
                <div class="grid grid-cols-3 gap-6 text-center text-[10px]">
                    <div>
                        <div class="border-b border-black w-4/5 mx-auto mb-1"></div>
                        <span class="font-bold tracking-wider">SERVIDOR (a)</span>
                    </div>

                    <div>
                        <div class="border-b border-black w-4/5 mx-auto mb-1"></div>
                        <span class="font-bold tracking-wider">Coordenador (a)</span>
                    </div>

                    <div>
                        <div class="border-b border-black w-4/5 mx-auto mb-1"></div>
                        <span class="font-bold tracking-wider">RESPONSÁVEL PELO SETOR</span>
                    </div>
                </div>

                <!-- Linha 2: Setor de Recursos Humanos -->
                <div class="mt-6 text-center text-[10px]">
                    <div class="border-b border-black w-56 mx-auto mb-1"></div>
                    <span class="font-bold tracking-wider">Setor de Recursos Humanos</span>
                </div>
            </div>

        </div>
    </div>
    <!-- ESTILOS ESPECÍFICOS DE IMPRESSÃO (A4 ADAPTATIVA CONFORME O MODELO) -->
    <style>
        @media print {
            @page {
                size: A4 {{ $printOrientation }};
                margin: 8mm;
            }

            /* Oculta tudo que não faz parte do documento formal */
            .no-print,
            header,
            nav,
            aside,
            button,
            footer,
            .fixed,
            [role="dialog"] {
                display: none !important;
            }

            html, body {
                background: #ffffff !important;
                color: #000000 !important;
                margin: 0 !important;
                padding: 0 !important;
                font-size: 9pt !important;
                overflow: visible !important;
                height: auto !important;
                min-height: auto !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            /* Desbloquear quebra de página de todos os contêineres ancestrais */
            div, main, section, article {
                overflow: visible !important;
            }

            div[class*="md:pl-"], div[class*="pl-"], main, .print-wrapper, .min-h-full {
                padding: 0 !important;
                margin: 0 !important;
                width: 100% !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
            }

            .print-container {
                max-width: 100% !important;
                width: 100% !important;
                border: none !important;
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
                height: auto !important;
                overflow: visible !important;
            }

            table {
                border-collapse: collapse !important;
                width: 100% !important;
                page-break-inside: auto !important;
                break-inside: auto !important;
            }

            th, td {
                border: 1px solid #000000 !important;
                padding-top: 1.5px !important;
                padding-bottom: 1.5px !important;
            }

            .page-break-avoid {
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            thead {
                display: table-header-group !important;
            }

            tbody {
                display: table-row-group !important;
            }

            tr {
                break-inside: avoid !important;
                page-break-inside: avoid !important;
            }

            /* Observações sem truncamento na impressão */
            .truncate {
                overflow: visible !important;
                white-space: normal !important;
                text-overflow: clip !important;
                max-width: none !important;
            }
        }
    </style>

</div>
