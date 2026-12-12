<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Models\ClinicalAccessGrant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class RevokeClinicalAccessAction
{
    public function __construct(
        private TreatmentPrivacyService $privacyService,
    ) {}

    /**
     * Revoga de forma auditada e imutável uma concessão clínica existente.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     * @throws \InvalidArgumentException
     */
    public function execute(
        ClinicalAccessGrant $grant,
        User $revokedBy,
        string $reason,
    ): ClinicalAccessGrant {
        if (! Gate::forUser($revokedBy)->allows('manageClinicalAccess', User::class)) {
            throw new AuthorizationException('Apenas a Coordenação de RH (Administrador) pode revogar concessões de acesso clínico.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10 || mb_strlen($trimmedReason) > 500) {
            throw new \InvalidArgumentException('Informe uma justificativa institucional entre 10 e 500 caracteres para revogar o acesso clínico.');
        }

        $revokedGrant = DB::transaction(function () use ($grant, $revokedBy, $trimmedReason): ClinicalAccessGrant {
            /** @var ClinicalAccessGrant $lockedGrant */
            $lockedGrant = ClinicalAccessGrant::whereKey($grant->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedGrant->revoked_at !== null) {
                throw new \DomainException('Esta concessão de acesso clínico já foi revogada anteriormente.');
            }

            $lockedGrant->update([
                'revoked_by' => $revokedBy->id,
                'revoked_at' => now(),
                'revocation_reason' => $trimmedReason,
            ]);

            return $lockedGrant;
        });

        $this->privacyService->clearGrantCache((int) $revokedGrant->user_id);

        Log::info('clinical_access.revoked', [
            'grant_id' => $revokedGrant->id,
            'user_id' => $revokedGrant->user_id,
            'scope_type' => $revokedGrant->scope_type->value,
            'establishment_id' => $revokedGrant->establishment_id,
            'sector_id' => $revokedGrant->sector_id,
            'revoked_by' => $revokedBy->id,
        ]);

        return $revokedGrant;
    }
}
