<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Models\ClinicalAccessGrant;
use App\Models\Establishment;
use App\Models\Sector;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class GrantClinicalAccessAction
{
    public function __construct(
        private TreatmentPrivacyService $privacyService,
    ) {}

    /**
     * Concede autorização clínica auditada e delimitada por escopo a um usuário elegível,
     * exigindo estritamente um administrador distinto na aplicação (sem autoconcessão).
     *
     * @throws AuthorizationException
     * @throws \DomainException
     * @throws \InvalidArgumentException
     */
    public function execute(
        User $targetUser,
        User $grantedBy,
        ClinicalAccessScopeType $scopeType,
        string $reason,
        ?int $establishmentId = null,
        ?int $sectorId = null,
        ?CarbonInterface $expiresAt = null,
    ): ClinicalAccessGrant {
        if (! Gate::forUser($grantedBy)->allows('manageClinicalAccess', User::class)) {
            throw new AuthorizationException('Apenas a Coordenação de RH (Administrador) pode conceder acesso clínico auditado.');
        }

        if ((int) $targetUser->id === (int) $grantedBy->id) {
            throw new AuthorizationException('Segregação de funções (LGPD): não é permitido autoconceder acesso clínico pela aplicação. Solicite a outro administrador distinto.');
        }

        if (Auth::check() && (int) Auth::id() === (int) $targetUser->id) {
            throw new AuthorizationException('Segregação de funções (LGPD): a sessão autenticada não pode conceder acesso clínico ao próprio usuário.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10 || mb_strlen($trimmedReason) > 500) {
            throw new \InvalidArgumentException('Informe uma justificativa institucional entre 10 e 500 caracteres para conceder acesso clínico.');
        }

        if ($expiresAt !== null && $expiresAt->lte(now())) {
            throw new \InvalidArgumentException('A data de expiração da concessão clínica deve ser futura.');
        }

        [$resolvedEstablishmentId, $resolvedSectorId] = $this->resolveScopeTargets($scopeType, $establishmentId, $sectorId);

        $grant = DB::transaction(function () use (
            $targetUser,
            $grantedBy,
            $scopeType,
            $resolvedEstablishmentId,
            $resolvedSectorId,
            $trimmedReason,
            $expiresAt,
        ): ClinicalAccessGrant {
            /** @var User $lockedGranter */
            $lockedGranter = User::withTrashed()->whereKey($grantedBy->id)->firstOrFail();
            if ($lockedGranter->trashed() || ! $lockedGranter->isAdmin()) {
                throw new AuthorizationException('O administrador concedente não está ativo ou perdeu permissão administrativa.');
            }

            /** @var User $lockedTarget */
            $lockedTarget = User::withTrashed()->whereKey($targetUser->id)->lockForUpdate()->firstOrFail();

            if ((int) $lockedTarget->id === (int) $lockedGranter->id) {
                throw new AuthorizationException('Segregação de funções (LGPD): autoconcessão de acesso clínico é bloqueada.');
            }

            if ($lockedTarget->trashed()) {
                throw new \DomainException('Não é possível conceder acesso clínico a um usuário inativo ou excluído.');
            }

            if (! $lockedTarget->isAdmin() && ! $lockedTarget->isAuditor()) {
                throw new \DomainException('Por segregação funcional e minimização (LGPD), a concessão clínica é permitida apenas para perfis Administrador (RH/Perícia) ou Auditor formalmente designados.');
            }

            $this->assertNoActiveDuplicateGrant(
                targetUserId: (int) $lockedTarget->id,
                scopeType: $scopeType,
                establishmentId: $resolvedEstablishmentId,
                sectorId: $resolvedSectorId,
            );

            return ClinicalAccessGrant::create([
                'user_id' => $lockedTarget->id,
                'scope_type' => $scopeType,
                'establishment_id' => $resolvedEstablishmentId,
                'sector_id' => $resolvedSectorId,
                'granted_by' => $lockedGranter->id,
                'granted_at' => now(),
                'expires_at' => $expiresAt,
                'grant_reason' => $trimmedReason,
                'grant_channel' => 'web',
                'cli_operator' => null,
            ]);
        });

        $this->privacyService->clearGrantCache((int) $grant->user_id);

        Log::info('clinical_access.granted', [
            'grant_id' => $grant->id,
            'user_id' => $grant->user_id,
            'scope_type' => $grant->scope_type->value,
            'establishment_id' => $grant->establishment_id,
            'sector_id' => $grant->sector_id,
            'granted_by' => $grantedBy->id,
            'grant_channel' => 'web',
            'expires_at' => $grant->expires_at?->toIso8601String(),
        ]);

        return $grant;
    }

    /**
     * Resolve e valida os alvos de estabelecimento/setor conforme a abrangência escolhida.
     *
     * @return array{0: int|null, 1: int|null}
     */
    public function resolveScopeTargets(
        ClinicalAccessScopeType $scopeType,
        ?int $establishmentId,
        ?int $sectorId,
    ): array {
        if ($scopeType === ClinicalAccessScopeType::Global) {
            return [null, null];
        }

        if ($scopeType === ClinicalAccessScopeType::Establishment) {
            if ($establishmentId === null || $establishmentId <= 0) {
                throw new \InvalidArgumentException('Selecione o estabelecimento para concessão clínica por estabelecimento.');
            }

            $establishment = Establishment::find($establishmentId);
            if (! $establishment) {
                throw new \InvalidArgumentException('Estabelecimento informado não encontrado.');
            }

            return [(int) $establishment->id, null];
        }

        if ($sectorId === null || $sectorId <= 0) {
            throw new \InvalidArgumentException('Selecione o setor para concessão clínica por setor.');
        }

        $sector = Sector::find($sectorId);
        if (! $sector) {
            throw new \InvalidArgumentException('Setor informado não encontrado.');
        }

        return [$sector->establishment_id !== null ? (int) $sector->establishment_id : null, (int) $sector->id];
    }

    /**
     * Garante sob bloqueio transacional que não existe concessão ativa equivalente para o usuário.
     */
    public function assertNoActiveDuplicateGrant(
        int $targetUserId,
        ClinicalAccessScopeType $scopeType,
        ?int $establishmentId,
        ?int $sectorId,
    ): void {
        $duplicateQuery = ClinicalAccessGrant::query()
            ->where('user_id', $targetUserId)
            ->where('scope_type', $scopeType->value)
            ->active();

        if ($establishmentId === null) {
            $duplicateQuery->whereNull('establishment_id');
        } else {
            $duplicateQuery->where('establishment_id', $establishmentId);
        }

        if ($sectorId === null) {
            $duplicateQuery->whereNull('sector_id');
        } else {
            $duplicateQuery->where('sector_id', $sectorId);
        }

        if ($duplicateQuery->lockForUpdate()->exists()) {
            throw new \DomainException('Já existe uma concessão clínica ativa com esta mesma abrangência para o usuário.');
        }
    }
}
