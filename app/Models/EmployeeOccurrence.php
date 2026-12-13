<?php

namespace App\Models;

use App\Domain\PTRP\Enums\TreatmentEventStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EmployeeOccurrence extends Model
{
    use HasFactory, HasUlids;

    protected $visible = [
        'id', 'employee_id', 'version', 'status', 'public_summary', 'start_date', 'end_date',
        'starts_at_local', 'ends_at_local', 'timezone', 'warnings', 'work_time_settlement_id', 'compensated_minutes',
    ];

    protected function casts(): array
    {
        return [
            'status' => TreatmentEventStatus::class,
            'version' => 'integer',
            'compensated_minutes' => 'integer',
            'has_sensitive_medical_data' => 'boolean',
            'warnings' => 'array',
            'reason_text' => 'encrypted',
            'administrative_act_ref' => 'encrypted',
            'attachment_path' => 'encrypted',
            'attachment_sha256' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \DomainException('Preserve o protocolo. Use cancelamento ou revogação.'));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_occurrence_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_occurrence_id');
    }

    public function workTimeSettlement(): BelongsTo
    {
        return $this->belongsTo(WorkTimeSettlement::class, 'work_time_settlement_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(EmployeeOccurrenceRevision::class);
    }
}
