<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Models\ClinicalAccessGrant;
use App\Models\Employee;
use App\Models\TreatmentEvent;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class TreatmentPrivacyService
{
    /** @var list<string> */
    public const CLINICAL_REASON_CODES = [
        'medical_certificate',
        'medical_appointment',
    ];

    /** @var array<int, Collection<int, ClinicalAccessGrant>> */
    private array $activeGrantsCache = [];

    public function __construct(
        private SectorScopeService $scopeService,
    ) {}

    public function clearGrantCache(?int $userId = null): void
    {
        if ($userId === null) {
            $this->activeGrantsCache = [];

            return;
        }

        unset($this->activeGrantsCache[$userId]);
    }

    /**
     * Mascara CPF para listagens administrativas (LGPD Art. 6º, III) sem alterar documentos fiscais.
     */
    public function maskCpf(?string $cpf, string $fallback = '—'): string
    {
        if ($cpf === null || trim($cpf) === '') {
            return $fallback;
        }

        $digits = preg_replace('/\D/', '', $cpf);
        if (strlen((string) $digits) === 11) {
            return '***.'.substr((string) $digits, 3, 3).'.'.substr((string) $digits, 6, 3).'-**';
        }

        return '***.***.***-**';
    }

    /**
     * Identifica se o tratamento contém ou pode conter dado pessoal sensível de saúde (LGPD Art. 5º, II).
     */
    public function isClinical(TreatmentEvent $event): bool
    {
        if (in_array($event->reason_code, self::CLINICAL_REASON_CODES, true)) {
            return true;
        }

        // Proteção conservadora para abonos legados com documento anexado sem reason_code classificado.
        return $event->type === TreatmentEventType::AbsenceJustified
            && $event->reason_code === null
            && ! empty($event->attachment_path);
    }

    /**
     * Verifica se o usuário é o titular do vínculo associado ao evento de tratamento.
     */
    public function isOwner(User $actor, TreatmentEvent $event): bool
    {
        $event->loadMissing(['employee']);

        if ($event->employee !== null) {
            return (int) $event->employee->user_id === (int) $actor->id;
        }

        return (int) $event->requested_by === (int) $actor->id;
    }

    /**
     * Localiza concessão clínica ativa em banco que cubra o vínculo informado.
     * Nunca concede acesso automaticamente por perfil Admin, Auditor ou Manager.
     */
    public function findMatchingClinicalGrant(User $actor, ?Employee $employee = null): ?ClinicalAccessGrant
    {
        if (! $actor->isAdmin() && ! $actor->isAuditor()) {
            return null;
        }

        $grants = $this->activeGrantsFor($actor);
        if ($grants->isEmpty()) {
            return null;
        }

        if ($employee === null) {
            return $grants->first(
                static fn (ClinicalAccessGrant $grant): bool => $grant->scope_type === ClinicalAccessScopeType::Global
            );
        }

        $employee->loadMissing('sector');

        return $grants->first(
            static fn (ClinicalAccessGrant $grant): bool => $grant->coversEmployee($employee)
        );
    }

    /**
     * Verifica se o usuário possui concessão clínica ativa em banco cobrindo o contexto informado.
     */
    public function hasExplicitClinicalAuthorization(User $actor, ?Employee $employee = null): bool
    {
        return $this->findMatchingClinicalGrant($actor, $employee) !== null;
    }

    /**
     * Autorização administrativa para visualizar metadados operacionais e operar o fluxo do evento.
     */
    public function canAccessTreatment(User $actor, TreatmentEvent $event): bool
    {
        $event->loadMissing(['employee.sector']);

        if ($this->isOwner($actor, $event)) {
            return true;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if ($actor->isManager()) {
            return $event->employee !== null
                && $this->scopeService->canManageEmployee($actor, $event->employee);
        }

        return false;
    }

    /**
     * Autorização efetiva para visualizar justificativa textual completa (inclusive clínica).
     */
    public function canViewClinicalDetails(User $actor, TreatmentEvent $event): bool
    {
        $event->loadMissing(['employee.sector']);

        if (! $this->isClinical($event)) {
            return $this->canAccessTreatment($actor, $event);
        }

        if ($this->isOwner($actor, $event)) {
            return true;
        }

        if ($actor->isManager()) {
            return false;
        }

        return $this->hasExplicitClinicalAuthorization($actor, $event->employee);
    }

    /**
     * Autorização efetiva para baixar/visualizar o anexo do tratamento.
     */
    public function canDownloadAttachment(User $actor, TreatmentEvent $event): bool
    {
        return $this->resolveAttachmentAuthorization($actor, $event)['allowed'];
    }

    /**
     * Resolve autorização de anexo e retorna a base jurídica/funcional e o ID da concessão para auditoria.
     *
     * @return array{allowed: bool, basis: string, grant_id: int|null}
     */
    public function resolveAttachmentAuthorization(User $actor, TreatmentEvent $event): array
    {
        if (empty($event->attachment_path)) {
            return ['allowed' => false, 'basis' => 'denied', 'grant_id' => null];
        }

        $event->loadMissing(['employee.sector']);

        if ($this->isClinical($event)) {
            if ($this->isOwner($actor, $event)) {
                return ['allowed' => true, 'basis' => 'owner', 'grant_id' => null];
            }

            if ($actor->isManager()) {
                return ['allowed' => false, 'basis' => 'denied', 'grant_id' => null];
            }

            $grant = $this->findMatchingClinicalGrant($actor, $event->employee);
            if ($grant !== null) {
                return ['allowed' => true, 'basis' => 'clinical_grant', 'grant_id' => (int) $grant->id];
            }

            return ['allowed' => false, 'basis' => 'denied', 'grant_id' => null];
        }

        if ($this->isOwner($actor, $event)) {
            return ['allowed' => true, 'basis' => 'owner', 'grant_id' => null];
        }

        if ($this->canAccessTreatment($actor, $event)) {
            return ['allowed' => true, 'basis' => 'administrative_scope', 'grant_id' => null];
        }

        return ['allowed' => false, 'basis' => 'denied', 'grant_id' => null];
    }

    /**
     * Retorna resumo administrativo não sensível para eventos clínicos.
     */
    public function administrativeSummary(TreatmentEvent $event): string
    {
        return match ($event->reason_code) {
            'medical_certificate' => 'Atestado médico (conteúdo clínico restrito — LGPD)',
            'medical_appointment' => 'Consulta / exame médico (conteúdo clínico restrito — LGPD)',
            default => 'Justificativa médica / documental (conteúdo restrito — LGPD)',
        };
    }

    /**
     * Retorna o texto de justificativa adequado ao nível de autorização do visualizador.
     */
    public function visibleReasonText(User $actor, TreatmentEvent $event): string
    {
        if ($this->canViewClinicalDetails($actor, $event)) {
            return (string) $event->reason_text;
        }

        return $this->administrativeSummary($event);
    }

    /**
     * Retorna o texto de justificativa adequado ao nível de autorização do visualizador,
     * aceitando tanto modelos TreatmentEvent quanto itens desserializados de snapshots fechados.
     *
     * @param  Collection<string, TreatmentEvent>|null  $indexedEvents
     */
    public function visibleTreatmentReason(User $actor, mixed $treatment, ?Collection $indexedEvents = null, ?int $targetEmployeeUserId = null): string
    {
        if ($treatment instanceof TreatmentEvent) {
            return $this->visibleReasonText($actor, $treatment);
        }

        $id = is_array($treatment) ? ($treatment['id'] ?? null) : ($treatment->id ?? null);
        if (is_string($id) && $id !== '' && $indexedEvents !== null && $indexedEvents->has($id)) {
            return $this->visibleReasonText($actor, $indexedEvents->get($id));
        }

        $type = is_array($treatment) ? ($treatment['type'] ?? null) : ($treatment->type ?? null);
        $typeValue = $type instanceof TreatmentEventType ? $type->value : (is_string($type) ? $type : null);
        $rawReason = is_array($treatment) ? (string) ($treatment['reason_text'] ?? '') : (string) ($treatment->reason_text ?? '');

        if ($typeValue === TreatmentEventType::AbsenceJustified->value) {
            $isOwner = $targetEmployeeUserId !== null && (int) $actor->id === $targetEmployeeUserId;
            if (! $isOwner && ! $this->hasExplicitClinicalAuthorization($actor)) {
                return 'Justificativa médica / documental (conteúdo restrito — LGPD)';
            }
        }

        return $rawReason;
    }

    /**
     * Sanitiza notas diárias geradas pelo motor quando exibidas a visualizadores sem acesso clínico,
     * sem alterar o motor de apuração ou snapshots.
     *
     * @param  array<int, string>  $notes
     * @param  Collection<int, mixed>|array<int, mixed>  $dayTreatments
     * @param  Collection<string, TreatmentEvent>|null  $indexedEvents
     * @return array<int, string>
     */
    public function sanitizeDayNotes(
        User $actor,
        array $notes,
        Collection|array $dayTreatments,
        ?Collection $indexedEvents = null,
        ?int $targetEmployeeUserId = null,
    ): array {
        if ($notes === []) {
            return [];
        }

        $replacements = [];
        foreach ($dayTreatments as $treatment) {
            $resolved = $treatment instanceof TreatmentEvent
                ? $treatment
                : (is_object($treatment) && isset($treatment->id) && $indexedEvents?->has((string) $treatment->id)
                    ? $indexedEvents->get((string) $treatment->id)
                    : null);

            if ($resolved instanceof TreatmentEvent) {
                if (! $this->isClinical($resolved) || $this->canViewClinicalDetails($actor, $resolved)) {
                    continue;
                }

                $rawReason = trim((string) $resolved->reason_text);
                if ($rawReason === '') {
                    continue;
                }

                $summary = $this->administrativeSummary($resolved);
                $replacements['Ausência integral abonada/justificada: '.$rawReason] = 'Ausência integral abonada/justificada: '.$summary;
                if ($resolved->effective_at !== null) {
                    $replacements[sprintf('Batida manual inserida às %s (%s).', $resolved->effective_at->format('H:i'), $rawReason)] = sprintf('Batida manual inserida às %s (%s).', $resolved->effective_at->format('H:i'), $summary);
                }

                continue;
            }

            if (is_object($treatment)) {
                $type = $treatment->type ?? null;
                $typeValue = $type instanceof TreatmentEventType ? $type->value : (is_string($type) ? $type : null);
                $rawReason = trim((string) ($treatment->reason_text ?? ''));
                $isOwner = $targetEmployeeUserId !== null && (int) $actor->id === $targetEmployeeUserId;

                if ($typeValue === TreatmentEventType::AbsenceJustified->value
                    && $rawReason !== ''
                    && ! $isOwner
                    && ! $this->hasExplicitClinicalAuthorization($actor)) {
                    $replacements['Ausência integral abonada/justificada: '.$rawReason] = 'Ausência integral abonada/justificada: Justificativa médica / documental (conteúdo restrito — LGPD)';
                }
            }
        }

        if ($replacements === []) {
            return $notes;
        }

        return array_map(
            static fn (string $note): string => $replacements[$note] ?? $note,
            $notes
        );
    }

    /**
     * Valida que o caminho relativo do anexo não contém path traversal ou caracteres nulos.
     */
    public function isSafeAttachmentPath(?string $path): bool
    {
        if ($path === null || trim($path) === '') {
            return false;
        }

        if (str_contains($path, "\0") || str_contains($path, '..')) {
            return false;
        }

        if (str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[a-zA-Z]:/', $path) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Registra trilha de auditoria de acesso a documento protegido sem expor caminho, texto clínico ou CPF.
     */
    public function auditAttachmentAccess(
        User $actor,
        TreatmentEvent $event,
        bool $allowed,
        string $outcome = 'served',
        ?string $accessBasis = null,
        ?int $clinicalGrantId = null,
    ): void {
        $payload = [
            'event_id' => $event->id,
            'employee_id' => $event->employee_id,
            'actor_id' => $actor->id,
            'actor_role' => $actor->role?->value,
            'is_clinical' => $this->isClinical($event),
            'access_basis' => $accessBasis ?? ($allowed ? 'authorized' : 'denied'),
            'clinical_grant_id' => $clinicalGrantId,
            'outcome' => $outcome,
        ];

        if ($allowed) {
            Log::info('treatment.attachment_accessed', $payload);
        } else {
            Log::warning('treatment.attachment_access_denied', $payload);
        }
    }

    /**
     * @return Collection<int, ClinicalAccessGrant>
     */
    private function activeGrantsFor(User $actor): Collection
    {
        $userId = (int) $actor->id;

        if (! array_key_exists($userId, $this->activeGrantsCache)) {
            $this->activeGrantsCache[$userId] = ClinicalAccessGrant::query()
                ->where('user_id', $userId)
                ->active()
                ->get();
        }

        return $this->activeGrantsCache[$userId];
    }
}
