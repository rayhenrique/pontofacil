<?php

namespace App\Models;

use App\Enums\ShiftOrigin;
use App\Enums\ShiftStatus;
use App\Enums\ShiftType;
use App\Enums\WorkScheduleModality;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ShiftAssignment extends Model
{
    protected $fillable = [
        'shift_code',
        'employee_id',
        'work_schedule_assignment_id',
        'work_schedule_id',
        'start_at_utc',
        'end_at_utc',
        'start_at_local',
        'end_at_local',
        'timezone',
        'break_minutes',
        'expected_work_minutes',
        'shift_type',
        'origin',
        'status',
        'is_day_off',
        'is_night_shift',
        'crosses_midnight',
        'recognized_turn',
        'reason',
        'assigned_by',
        'swapped_with_employee_id',
        'notes',
    ];

    protected $casts = [
        'shift_type' => ShiftType::class,
        'origin' => ShiftOrigin::class,
        'status' => ShiftStatus::class,
        'start_at_utc' => 'datetime',
        'end_at_utc' => 'datetime',
        'start_at_local' => 'datetime',
        'end_at_local' => 'datetime',
        'is_day_off' => 'boolean',
        'is_night_shift' => 'boolean',
        'crosses_midnight' => 'boolean',
        'break_minutes' => 'integer',
        'expected_work_minutes' => 'integer',
    ];

    protected $attributes = [
        'timezone' => 'America/Sao_Paulo',
        'break_minutes' => 0,
        'expected_work_minutes' => 0,
        'shift_type' => 'regular',
        'origin' => 'generated_cycle',
        'status' => 'scheduled',
        'is_day_off' => false,
        'is_night_shift' => false,
        'crosses_midnight' => false,
    ];

    protected static function booted(): void
    {
        static::creating(function (ShiftAssignment $shift) {
            if (empty($shift->shift_code)) {
                $shift->shift_code = (string) Str::uuid();
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workScheduleAssignment(): BelongsTo
    {
        return $this->belongsTo(WorkScheduleAssignment::class);
    }

    public function workSchedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class);
    }

    public function assignedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function swappedWithEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'swapped_with_employee_id');
    }

    /**
     * Duração bruta da permanência em minutos.
     */
    public function durationInMinutes(): int
    {
        return (int) $this->start_at_local->diffInMinutes($this->end_at_local);
    }

    /**
     * Duração bruta da permanência em horas.
     */
    public function durationInHours(): float
    {
        return round($this->durationInMinutes() / 60, 2);
    }

    /**
     * Indica se o plantão é de trabalho efetivo (não é folga de escala).
     */
    public function isWorkShift(): bool
    {
        return ! $this->is_day_off;
    }

    public function effectiveShiftType(): ShiftType
    {
        if ($this->shift_type !== ShiftType::Swapped) {
            return $this->shift_type;
        }

        // Permutas antigas guardavam a origem no lugar do tipo da jornada.
        return match ($this->workSchedule?->modality) {
            WorkScheduleModality::TwentyFourBySeventyTwo => ShiftType::Shift24x72,
            WorkScheduleModality::TwelveByThirtySix, WorkScheduleModality::FlexibleTwelveByThirtySix => ShiftType::Shift12x36,
            default => ShiftType::Swapped,
        };
    }

    public function isOvernight24x72(): bool
    {
        return $this->isWorkShift()
            && ! in_array($this->shift_type, [ShiftType::OffDay, ShiftType::OnCall], true)
            && $this->end_at_local->gt($this->start_at_local->copy()->startOfDay()->addDay())
            && ($this->effectiveShiftType() === ShiftType::Shift24x72 || $this->workSchedule?->modality === WorkScheduleModality::TwentyFourBySeventyTwo);
    }

    public function isOvernight12x36(): bool
    {
        return $this->isWorkShift()
            && ! in_array($this->shift_type, [ShiftType::OffDay, ShiftType::OnCall], true)
            && $this->end_at_local->gt($this->start_at_local->copy()->startOfDay()->addDay())
            && ($this->effectiveShiftType() === ShiftType::Shift12x36 || in_array($this->workSchedule?->modality, [
                WorkScheduleModality::TwelveByThirtySix,
                WorkScheduleModality::FlexibleTwelveByThirtySix,
            ], true));
    }

    /**
     * Verifica se o plantão sobrepõe outro período de tempo.
     */
    public function overlapsWith(CarbonInterface $start, CarbonInterface $end): bool
    {
        return $this->start_at_utc->lt($end) && $this->end_at_utc->gt($start);
    }

    /**
     * Indica se este plantão pertence a uma escala de plantonista flexível 12x36.
     */
    public function isFlexible(): bool
    {
        $schedule = $this->relationLoaded('workSchedule') ? $this->workSchedule : $this->workSchedule()->first();

        return $schedule?->modality === WorkScheduleModality::FlexibleTwelveByThirtySix
            || (! empty($schedule?->cycle_data['is_flexible']));
    }

    /**
     * Rótulo descritivo do turno reconhecido ou planejado.
     */
    public function recognizedTurnLabel(): string
    {
        return match ($this->recognized_turn) {
            'day' => 'Diurno',
            'night' => 'Noturno',
            'pending_classification' => 'Pendente de Classificação',
            'undefined' => 'A Definir',
            default => $this->is_night_shift ? 'Noturno' : ($this->is_day_off ? 'Folga' : 'Diurno'),
        };
    }

    /**
     * Classes Tailwind de estilo para o badge de turno.
     */
    public function turnBadgeClasses(): string
    {
        return match ($this->recognized_turn) {
            'day' => 'bg-sky-50 text-sky-800 border-sky-300',
            'night' => 'bg-indigo-900 text-indigo-100 border-indigo-700',
            'pending_classification' => 'bg-amber-100 text-amber-900 border-amber-300',
            'undefined' => 'bg-slate-100 text-slate-700 border-slate-300',
            default => $this->is_night_shift
                ? 'bg-indigo-900 text-indigo-100 border-indigo-700'
                : 'bg-sky-50 text-sky-800 border-sky-300',
        };
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [ShiftStatus::Scheduled, ShiftStatus::Confirmed, ShiftStatus::Completed]);
    }

    public function scopeForEmployee(Builder $query, int $employeeId): Builder
    {
        return $query->where('employee_id', $employeeId);
    }

    public function scopeForPeriod(Builder $query, CarbonInterface|string $from, CarbonInterface|string $to): Builder
    {
        $fromStr = is_string($from) ? $from : $from->format('Y-m-d H:i:s');
        $toStr = is_string($to) ? $to : $to->format('Y-m-d H:i:s');

        return $query->where(function (Builder $q) use ($fromStr, $toStr) {
            $q->whereBetween('start_at_local', [$fromStr, $toStr])
                ->orWhereBetween('end_at_local', [$fromStr, $toStr])
                ->orWhere(function (Builder $sub) use ($fromStr, $toStr) {
                    $sub->where('start_at_local', '<=', $fromStr)
                        ->where('end_at_local', '>=', $toStr);
                });
        });
    }
}
