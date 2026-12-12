<?php

namespace Database\Factories;

use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Models\ClinicalAccessGrant;
use App\Models\Establishment;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClinicalAccessGrant>
 */
class ClinicalAccessGrantFactory extends Factory
{
    protected $model = ClinicalAccessGrant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'scope_type' => ClinicalAccessScopeType::Global,
            'establishment_id' => null,
            'sector_id' => null,
            'granted_by' => User::factory(),
            'granted_at' => now(),
            'expires_at' => null,
            'grant_reason' => 'Atuação formal em perícia médica e conferência de atestados (LGPD Art. 11).',
            'grant_channel' => 'web',
            'cli_operator' => null,
            'revoked_by' => null,
            'revoked_at' => null,
            'revocation_reason' => null,
        ];
    }

    public function forSector(Sector $sector): static
    {
        return $this->state(fn (): array => [
            'scope_type' => ClinicalAccessScopeType::Sector,
            'establishment_id' => $sector->establishment_id,
            'sector_id' => $sector->id,
        ]);
    }

    public function forEstablishment(Establishment $establishment): static
    {
        return $this->state(fn (): array => [
            'scope_type' => ClinicalAccessScopeType::Establishment,
            'establishment_id' => $establishment->id,
            'sector_id' => null,
        ]);
    }

    public function revoked(User $revoker, string $reason = 'Encerramento da delegação clínica.'): static
    {
        return $this->state(fn (): array => [
            'revoked_by' => $revoker->id,
            'revoked_at' => now(),
            'revocation_reason' => $reason,
        ]);
    }
}
