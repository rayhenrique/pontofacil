<?php

namespace App\Models;

use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TreatmentEvent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'employee_id',
        'employment_id',
        'reference_punch_id',
        'reference_time_entry_id',
        'reference_source',
        'type',
        'status',
        'effective_at',
        'old_value_json',
        'new_value_json',
        'reason_code',
        'reason_text',
        'attachment_path',
        'attachment_disk',
        'attachment_sha256',
        'attachment_migrated_at',
        'requested_by',
        'approved_by',
        'rejected_by',
        'decided_at',
        'rejection_reason',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $casts = [
        'effective_at' => 'datetime',
        'decided_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'attachment_migrated_at' => 'datetime',
        'type' => TreatmentEventType::class,
        'status' => TreatmentEventStatus::class,
        'old_value_json' => 'array',
        'new_value_json' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::ulid();
            }

            if (empty($model->employment_id) && ! empty($model->employee_id)) {
                $model->employment_id = $model->employee_id;
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employment(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function referencePunch(): BelongsTo
    {
        return $this->belongsTo(PunchEvent::class, 'reference_punch_id', 'id');
    }

    public function referenceTimeEntry(): BelongsTo
    {
        return $this->belongsTo(TimeEntry::class, 'reference_time_entry_id', 'id');
    }

    public function isForPunchEvent(): bool
    {
        return ($this->reference_source ?? 'punch_event') === 'punch_event';
    }

    public function isForTimeEntry(): bool
    {
        return $this->reference_source === 'time_entry' || ! empty($this->reference_time_entry_id);
    }

    public function targetReferenceId(): string|int|null
    {
        return $this->isForTimeEntry()
            ? ($this->reference_time_entry_id ?? $this->reference_punch_id)
            : $this->reference_punch_id;
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', TreatmentEventStatus::Pending->value);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', TreatmentEventStatus::Approved->value);
    }

    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', TreatmentEventStatus::Rejected->value);
    }

    public function scopeCancelled(Builder $query): Builder
    {
        return $query->where('status', TreatmentEventStatus::Cancelled->value);
    }

    public function scopeRevoked(Builder $query): Builder
    {
        return $query->where('status', TreatmentEventStatus::Revoked->value);
    }

    public function isPending(): bool
    {
        return $this->status === TreatmentEventStatus::Pending;
    }

    public function isApproved(): bool
    {
        return $this->status === TreatmentEventStatus::Approved;
    }

    public function isCancelled(): bool
    {
        return $this->status === TreatmentEventStatus::Cancelled;
    }

    public function isRevoked(): bool
    {
        return $this->status === TreatmentEventStatus::Revoked;
    }

    public function getPayloadAttribute(): ?array
    {
        return $this->new_value_json;
    }
}
