<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Enums\UserRole;
use App\Models\ClinicalAccessGrant;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GrantBreakGlassClinicalAccessAction
{
    public function __construct(
        private GrantClinicalAccessAction $grantClinicalAccessAction,
        private TreatmentPrivacyService $privacyService,
    ) {}

    /**
     * Concede acesso clínico excepcional exclusivamente via CLI no servidor para instalações
     * que possuam um único administrador ativo, exigindo confirmação explícita e auditoria completa.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     * @throws \InvalidArgumentException
     */
    public function execute(
        User $soleAdmin,
        ClinicalAccessScopeType $scopeType,
        string $reason,
        string $operator,
        bool $explicitConfirmation,
        ?int $establishmentId = null,
        ?int $sectorId = null,
        ?CarbonInterface $expiresAt = null,
    ): ClinicalAccessGrant {
        if (! app()->runningInConsole()) {
            throw new AuthorizationException('A concessão excepcional (break-glass) é restrita à execução via CLI no servidor.');
        }

        if (! $explicitConfirmation) {
            throw new \DomainException('Confirmação explícita obrigatória para concessão clínica excepcional via CLI.');
        }

        $trimmedOperator = trim($operator);
        if (mb_strlen($trimmedOperator) < 3 || mb_strlen($trimmedOperator) > 120) {
            throw new \InvalidArgumentException('Identificação do operador do servidor obrigatória (entre 3 e 120 caracteres).');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 15 || mb_strlen($trimmedReason) > 500) {
            throw new \InvalidArgumentException('Justificativa institucional obrigatória entre 15 e 500 caracteres para concessão excepcional via CLI.');
        }

        if ($expiresAt !== null && $expiresAt->lte(now())) {
            throw new \InvalidArgumentException('A data de expiração da concessão clínica deve ser futura.');
        }

        [$resolvedEstablishmentId, $resolvedSectorId] = $this->grantClinicalAccessAction->resolveScopeTargets(
            $scopeType,
            $establishmentId,
            $sectorId,
        );

        $grant = DB::transaction(function () use (
            $soleAdmin,
            $scopeType,
            $resolvedEstablishmentId,
            $resolvedSectorId,
            $trimmedReason,
            $trimmedOperator,
            $expiresAt,
        ): ClinicalAccessGrant {
            // Bloqueia todos os administradores ativos em ordem determinística para serializar
            // concorrência com criação/promoção simultânea de um segundo administrador.
            $activeAdmins = User::query()
                ->where('role', UserRole::Admin->value)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var User|null $lockedTarget */
            $lockedTarget = User::withTrashed()
                ->whereKey($soleAdmin->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedTarget || $lockedTarget->trashed()) {
                throw new \DomainException('Usuário informado não encontrado ou inativo.');
            }

            if (! $lockedTarget->isAdmin()) {
                throw new AuthorizationException('O comando CLI excepcional destina-se exclusivamente ao administrador único da instalação.');
            }

            if ($activeAdmins->count() !== 1 || (int) $activeAdmins->first()->id !== (int) $lockedTarget->id) {
                throw new AuthorizationException('Existem múltiplos administradores ativos na instalação. Utilize a interface administrativa web com outro administrador distinto.');
            }

            $this->grantClinicalAccessAction->assertNoActiveDuplicateGrant(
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
                'granted_by' => $lockedTarget->id,
                'granted_at' => now(),
                'expires_at' => $expiresAt,
                'grant_reason' => $trimmedReason,
                'grant_channel' => 'cli_break_glass',
                'cli_operator' => $trimmedOperator,
            ]);
        });

        $this->privacyService->clearGrantCache((int) $grant->user_id);

        Log::warning('clinical_access.cli_break_glass_granted', [
            'grant_id' => $grant->id,
            'user_id' => $grant->user_id,
            'scope_type' => $grant->scope_type->value,
            'establishment_id' => $grant->establishment_id,
            'sector_id' => $grant->sector_id,
            'grant_channel' => 'cli_break_glass',
            'cli_operator' => $trimmedOperator,
            'expires_at' => $grant->expires_at?->toIso8601String(),
        ]);

        return $grant;
    }
}
