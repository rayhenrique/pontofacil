<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class Sector extends Model
{
    protected $fillable = [
        'establishment_id',
        'name',
        'description',
        'manager_id',
        'qr_code_hash',
        'latitude',
        'longitude',
        'allowed_radius_meters',
        'gps_enforcement_enabled',
    ];

    protected static function booted(): void
    {
        static::created(function (Sector $sector): void {
            if ($sector->manager_id !== null && Schema::hasTable('sector_managers')) {
                $sector->managers()->syncWithoutDetaching([(int) $sector->manager_id]);
            }
        });

        static::updated(function (Sector $sector): void {
            if (! $sector->wasChanged('manager_id') || ! Schema::hasTable('sector_managers')) {
                return;
            }

            $oldManagerId = $sector->getOriginal('manager_id');
            if ($oldManagerId !== null) {
                $sector->managers()->detach((int) $oldManagerId);
            }

            if ($sector->manager_id !== null) {
                $sector->managers()->syncWithoutDetaching([(int) $sector->manager_id]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:8',
            'longitude' => 'decimal:8',
            'allowed_radius_meters' => 'integer',
            'gps_enforcement_enabled' => 'boolean',
        ];
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * Relacionamento legado (mantido para compatibilidade).
     * A fonte principal de verdade para autorização é `managers()`.
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * Responsáveis (gestores/coordenadores) vinculados ao setor.
     */
    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'sector_managers')
            ->withTimestamps()
            ->orderBy('users.name');
    }

    /**
     * Sincroniza os responsáveis pelo setor na tabela pivô e mantém `manager_id`
     * consistente sem provocar permissões indevidas.
     *
     * @param  array<int, int|string|null>  $userIds
     */
    public function syncManagers(array $userIds): void
    {
        $cleanIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $userIds),
            static fn (int $id): bool => $id > 0
        )));

        $this->managers()->sync($cleanIds);

        $primaryManagerId = $cleanIds[0] ?? null;
        if ((int) $this->manager_id !== (int) $primaryManagerId || ($this->manager_id === null) !== ($primaryManagerId === null)) {
            $this->manager_id = $primaryManagerId;
            $this->saveQuietly();
        }

        $this->unsetRelation('managers');
        $this->unsetRelation('manager');
    }

    public function establishment(): BelongsTo
    {
        return $this->belongsTo(Establishment::class);
    }

    public function hasCustomLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    public function hasCustomQrCode(): bool
    {
        return ! empty($this->qr_code_hash);
    }
}
