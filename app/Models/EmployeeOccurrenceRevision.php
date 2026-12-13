<?php

namespace App\Models;

use App\Domain\PTRP\Enums\TreatmentEventStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeOccurrenceRevision extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $visible = ['version', 'action', 'status', 'actor_id', 'created_at'];

    protected function casts(): array
    {
        return ['snapshot' => 'encrypted:array', 'status' => TreatmentEventStatus::class];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \DomainException('Histórico imutável.'));
        static::deleting(fn () => throw new \DomainException('Histórico imutável.'));
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(EmployeeOccurrence::class, 'employee_occurrence_id');
    }
}
