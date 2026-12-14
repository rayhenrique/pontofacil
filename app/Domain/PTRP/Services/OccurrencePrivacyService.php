<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Company\Services\SectorScopeService;
use App\Models\EmployeeOccurrence;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class OccurrencePrivacyService
{
    /** @var list<string> */
    private const CLINICAL_CATEGORIES = [
        'medical_certificate',
        'medical_leave',
    ];

    /** @var list<string> */
    private const CLINICAL_SUBTYPES = [
        'certificate',
        'partial_certificate',
        'certificate_period',
        'health_leave',
    ];

    public function __construct(
        private SectorScopeService $scope,
        private TreatmentPrivacyService $privacy,
    ) {}

    /** @return array<string, mixed> */
    public function summary(User $actor, string $id): array
    {
        return $this->authorized($actor, $id, 'summary')->toArray();
    }

    /** @return list<array<string, mixed>> */
    public function history(User $actor, string $id, int $afterVersion = 0): array
    {
        return $this->authorized($actor, $id, 'history')->revisions()
            ->where('version', '>', $afterVersion)->orderBy('version')->limit(50)
            ->get(['version', 'action', 'status', 'actor_id', 'created_at'])->toArray();
    }

    /**
     * Metadados booleanos de acesso protegido (nunca retorna texto clínico, caminho ou hash).
     *
     * @return array{can_view_details: bool, has_attachment: bool, has_sensitive_medical_data: bool}
     */
    public function protectedAccessInfo(User $actor, string $id): array
    {
        $record = $this->authorized($actor, $id, 'summary');
        $employee = $record->employee;
        $owner = $employee->user_id === $actor->id;
        $isClinical = $this->isClinicallyProtected($record);
        $grant = null;

        if (! $owner && $isClinical) {
            $this->privacy->clearGrantCache($actor->id);
            $grant = $this->privacy->findMatchingClinicalGrant($actor, $employee);
        }

        $canViewDetails = $owner
            || ($isClinical
                ? $grant !== null
                : (! $actor->isAuditor() && $this->scope->canManageEmployee($actor, $employee)));

        return [
            'can_view_details' => $canViewDetails,
            'has_attachment' => filled($record->attachment_path),
            'has_sensitive_medical_data' => $isClinical,
        ];
    }

    /** Conteúdo reservado. Nunca incorporar em estado Livewire ou em relatórios.
     * @return array{reason: string, act: ?string, motivation: ?string}
     */
    public function protectedDetails(User $actor, string $id, ?int $version = null): array
    {
        $record = $this->authorized($actor, $id, 'details', $version);
        $snapshot = $record->revisions()->where('version', $version ?? $record->version)->firstOrFail()->snapshot;

        // Fail-closed por revisão: mesmo que o registro atual pareça administrativo,
        // uma revisão histórica com subtipo clínico ou anexo exige titularidade ou concessão clínica.
        $owner = $record->employee->user_id === $actor->id;
        $revisionIsClinical = in_array((string) ($snapshot['type'] ?? ''), self::CLINICAL_SUBTYPES, true)
            || filled($snapshot['path'] ?? null);

        if (! $owner && $revisionIsClinical) {
            $this->privacy->clearGrantCache($actor->id);
            if ($this->privacy->findMatchingClinicalGrant($actor, $record->employee) === null) {
                throw new AuthorizationException;
            }
        }

        return ['reason' => $snapshot['reason'], 'act' => $snapshot['act'], 'motivation' => $snapshot['motivation']];
    }

    public function download(User $actor, string $id, ?int $version = null): Response
    {
        $record = $this->authorized($actor, $id, 'attachment', $version);
        $snapshot = $record->revisions()->where('version', $version ?? $record->version)->firstOrFail()->snapshot;
        $path = $snapshot['path'];
        abort_unless($this->privacy->isSafeAttachmentPath($path)
            && preg_match('#^occurrences/'.$record->id.'/[a-f0-9]{48}$#D', $path), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path) && $disk->size($path) <= 5 * 1024 * 1024, 404);
        $bytes = $disk->get($path);
        if (! is_string($bytes) || ! hash_equals($snapshot['sha256'], hash('sha256', $bytes))) {
            Log::warning('occurrence.integrity_failed', ['occurrence_id' => $record->id, 'actor_id' => $actor->id]);
            abort(404);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="documento"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorized(User $actor, string $id, string $operation, ?int $version = null): EmployeeOccurrence
    {
        $actor = User::find($actor->id) ?? throw new AuthorizationException;
        $record = EmployeeOccurrence::with('employee.sector')->findOrFail($id);
        $employee = $record->employee;
        $owner = $employee->user_id === $actor->id;
        $isClinical = $this->isClinicallyProtected($record);
        $requiresClinicalGrant = $operation === 'attachment' || ($operation === 'details' && $isClinical);
        $grant = null;

        if ($requiresClinicalGrant && ! $owner) {
            $this->privacy->clearGrantCache($actor->id);
            $grant = $this->privacy->findMatchingClinicalGrant($actor, $employee);
        }

        $canManageAdmin = ! $actor->isAuditor() && $this->scope->canManageEmployee($actor, $employee);
        $allowed = match (true) {
            $owner => true,
            $requiresClinicalGrant => $grant !== null,
            $operation === 'details' => $canManageAdmin,
            default => $this->scope->canManageEmployee($actor, $employee),
        };

        Log::info('occurrence.access', [
            'actor_id' => $actor->id,
            'occurrence_id' => $record->id,
            'operation' => $operation,
            'version' => $version ?? $record->version,
            'clinical_protected' => $isClinical,
            'grant_id' => $grant?->id,
            'allowed' => $allowed,
        ]);
        if (! $allowed) {
            throw new AuthorizationException;
        }

        return $record;
    }

    /**
     * Proteção fail-closed: trata como dado clínico sensível qualquer ocorrência
     * sinalizada, de categoria/subtipo clínico ou com documento anexado.
     */
    private function isClinicallyProtected(EmployeeOccurrence $record): bool
    {
        return (bool) $record->has_sensitive_medical_data
            || in_array((string) $record->category, self::CLINICAL_CATEGORIES, true)
            || in_array((string) $record->subtype, self::CLINICAL_SUBTYPES, true)
            || filled($record->attachment_path);
    }
}
