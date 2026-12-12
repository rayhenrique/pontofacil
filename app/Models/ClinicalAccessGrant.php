<?php

namespace App\Models;

use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use Carbon\CarbonInterface;
use Database\Factories\ClinicalAccessGrantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicalAccessGrant extends Model
{
    /** @use HasFactory<ClinicalAccessGrantFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'scope_type',
        'establishment_id',
        'sector_id',
        'granted_by',
        'granted_at',
        'expires_at',
        'grant_reason',
        'grant_channel',
        'cli_operator',
        'revoked_by',
        'revoked_at',
        'revocation_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope_type' => ClinicalAccessScopeType::class,
            'granted_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function establishment(): BelongsTo
    {
        return $this->belongsTo(Establishment::class);
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    public function scopeActive(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $reference = $at ?? now();

        return $query
            ->whereNull('revoked_at')
            ->where(function (Builder $q) use ($reference): void {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $reference);
            });
    }

    public function isActiveAt(?CarbonInterface $at = null): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        $reference = $at ?? now();

        return $this->expires_at === null || $this->expires_at->gt($reference);
    }

    public function coversEmployee(?Employee $employee): bool
    {
        if ($this->scope_type === ClinicalAccessScopeType::Global) {
            return true;
        }

        if ($employee === null) {
            return false;
        }

        if ($this->scope_type === ClinicalAccessScopeType::Sector) {
            return $this->sector_id !== null
                && $employee->sector_id !== null
                && (int) $employee->sector_id === (int) $this->sector_id;
        }

        if ($this->scope_type === ClinicalAccessScopeType::Establishment) {
            $employee->loadMissing('sector');
            $empEstablishmentId = $employee->sector?->establishment_id;

            return $this->establishment_id !== null
                && $empEstablishmentId !== null
                && (int) $empEstablishmentId === (int) $this->establishment_id;
        }

        return false;
    }

    public function isCliBreakGlass(): bool
    {
        return $this->grant_channel === 'cli_break_glass';
    }

    public function scopeSummary(): string
    {
        return match ($this->scope_type) {
            ClinicalAccessScopeType::Global => 'Global',
            ClinicalAccessScopeType::Establishment => 'Estabelecimento: '.($this->establishment?->name ?? '#'.$this->establishment_id),
            ClinicalAccessScopeType::Sector => 'Setor: '.($this->sector?->name ?? '#'.$this->sector_id),
        };
    }
}
