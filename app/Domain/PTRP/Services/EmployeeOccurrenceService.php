<?php

namespace App\Domain\PTRP\Services;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\LaborRules\OccurrenceRules;
use App\Domain\PTRP\Actions\CalculateDailyJourneyAction;
use App\Domain\PTRP\DTOs\DailyJourneyPrefetch;
use App\Domain\PTRP\Enums\TreatmentEventStatus as Status;
use App\Enums\ShiftType;
use App\Enums\WorkScheduleModality;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\EmployeeOccurrenceRevision;
use App\Models\MonthlyAttendanceReview;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleAssignment;
use App\Models\WorkTimeSettlement;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class EmployeeOccurrenceService
{
    public function __construct(
        private SectorScopeService $scope,
        private OccurrenceConflictService $conflicts,
        private CompensatoryRestService $compensatory,
        private OccurrenceCoverageService $coverage,
    ) {}

    /**
     * @param  array{type:string,from:string,until:string,start?:string,end?:string,reason:string,act?:string,replaces?:string}  $data
     * @return array<string, mixed>
     */
    public function request(User $actor, int $employeeId, string $key, array $data, ?UploadedFile $attachment = null): array
    {
        return $this->execute($actor, $employeeId, 'request', $key, data: $data, attachment: $attachment);
    }

    /**
     * @param  array{type:string,from:string,until:string,start?:string,end?:string,reason?:string,act?:string}  $data
     * @return array<string, mixed>
     */
    public function updatePending(User $actor, int $employeeId, string $id, int $version, string $key, string $motivation, array $data, ?UploadedFile $attachment = null): array
    {
        return $this->execute($actor, $employeeId, 'edit', $key, $id, $version, $motivation, $data, $attachment);
    }

    /** @return array<string, mixed> */
    public function approve(User $actor, int $employeeId, string $id, int $version, string $key, string $motivation): array
    {
        return $this->execute($actor, $employeeId, 'approve', $key, $id, $version, $motivation);
    }

    /** @return array<string, mixed> */
    public function reject(User $actor, int $employeeId, string $id, int $version, string $key, string $motivation): array
    {
        return $this->execute($actor, $employeeId, 'reject', $key, $id, $version, $motivation);
    }

    /** @return array<string, mixed> */
    public function cancel(User $actor, int $employeeId, string $id, int $version, string $key, string $motivation): array
    {
        return $this->execute($actor, $employeeId, 'cancel', $key, $id, $version, $motivation);
    }

    /** @return array<string, mixed> */
    public function revoke(User $actor, int $employeeId, string $id, int $version, string $key, string $motivation): array
    {
        return $this->execute($actor, $employeeId, 'revoke', $key, $id, $version, $motivation);
    }

    /**
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    private function execute(
        User $actor, int $employeeId, string $action, string $key, ?string $id = null,
        ?int $version = null, ?string $motivation = null, array $data = [], ?UploadedFile $attachment = null,
    ): array {
        $this->validateCommand($action, $key, $id, $version, $motivation, $data, $attachment);
        $bytes = $attachment?->get();
        if ($bytes === false) {
            throw new RuntimeException('Falha na leitura do anexo.');
        }
        $sha = $bytes === null ? null : hash('sha256', $bytes);
        ksort($data);
        $digest = hash_hmac('sha256', json_encode([$actor->id, $action, $id, $version, $motivation, $data, $sha], JSON_THROW_ON_ERROR), config('app.key'));
        $key = hash('sha256', $key);

        return DB::transaction(function () use ($actor, $employeeId, $action, $key, $id, $version, $motivation, $data, $bytes, $sha, $digest) {
            Company::query()->orderBy('id')->sharedLock()->firstOrFail();
            $employee = Employee::lockForUpdate()->findOrFail($employeeId);
            $actor = User::sharedLock()->find($actor->id) ?? throw new AuthorizationException;
            if (! $employee->user_id || ! User::sharedLock()->find($employee->user_id)) {
                throw new DomainException('Vínculo indisponível.');
            }

            $record = $id === null ? new EmployeeOccurrence : EmployeeOccurrence::where('employee_id', $employeeId)->lockForUpdate()->findOrFail($id);
            $this->authorize($actor, $employee, $record, $action);
            $previous = EmployeeOccurrenceRevision::where('employee_id', $employeeId)->where('idempotency_key', $key)->first();
            if ($previous) {
                if (! hash_equals($previous->command_digest, $digest)) {
                    throw new DomainException('Chave já utilizada em outro comando.');
                }

                return $previous->occurrence->toArray();
            }

            $periods = [];
            if ($record->exists) {
                if ($version !== $record->version || $record->status !== ($action === 'revoke' ? Status::Approved : Status::Pending)) {
                    throw new DomainException('Versão ou estado incompatível. Consulte o protocolo atual.');
                }
                $periods[] = $this->conflicts->assertOpen($record);
            } else {
                $record->forceFill([
                    'id' => (string) Str::ulid(), 'employee_id' => $employeeId, 'status' => Status::Pending,
                    'requested_by' => $actor->id, 'replaces_occurrence_id' => $data['replaces'] ?? null,
                ]);
                if ($record->replaces_occurrence_id) {
                    $original = EmployeeOccurrence::where('employee_id', $employeeId)->where('status', Status::Revoked)
                        ->lockForUpdate()->findOrFail($record->replaces_occurrence_id);
                    $periods[] = $this->conflicts->assertOpen($original);
                    if (EmployeeOccurrence::where('replaces_occurrence_id', $original->id)->exists()) {
                        throw new DomainException('Este protocolo já possui substituição.');
                    }
                }
            }

            if ($data) {
                $this->applyRequest($record, $actor, $employee, $data, $bytes !== null);
                $periods[] = $this->conflicts->assertOpen($record);
            }

            $analysis = $this->conflicts->analyze($employee, $record);
            $record->warnings = $analysis['warnings'];
            $compensatoryEval = null;
            if ($action === 'approve') {
                $compensatoryEval = $this->validateApproval($employee, $record, $analysis['rules']);
            }
            if ($bytes !== null) {
                $path = 'occurrences/'.$record->id.'/'.bin2hex(random_bytes(24));
                DB::afterRollBack(fn () => Storage::disk('local')->delete($path));
                if (! Storage::disk('local')->put($path, $bytes, 'private')) {
                    throw new RuntimeException('Falha no armazenamento privado.');
                }
                $record->attachment_path = $path;
                $record->attachment_sha256 = $sha;
            }

            $record->version = ($version ?? 0) + 1;
            $record->forceFill(match ($action) {
                'edit' => ['edited_by' => $actor->id, 'edited_at' => now()],
                'approve' => ['status' => Status::Approved, 'approved_by' => $actor->id, 'decided_at' => now()],
                'reject' => ['status' => Status::Rejected, 'rejected_by' => $actor->id, 'decided_at' => now()],
                'cancel' => ['status' => Status::Cancelled, 'cancelled_by' => $actor->id, 'cancelled_at' => now()],
                'revoke' => ['status' => Status::Revoked, 'revoked_by' => $actor->id, 'revoked_at' => now()],
                'request' => [],
            });
            $record->save();
            $record->refresh();

            $settlementAudit = null;
            if ($action === 'approve' && $record->subtype === 'compensatory_rest' && $compensatoryEval !== null) {
                $settlementAudit = $this->compensatory->consumeOnApproval(
                    record: $record,
                    settlement: $compensatoryEval['settlement'],
                    policy: $compensatoryEval['policy'],
                    actor: $actor,
                );
            } elseif ($action === 'revoke' && $record->subtype === 'compensatory_rest') {
                $settlementAudit = $this->compensatory->reverseOnRevocation(
                    record: $record,
                    actor: $actor,
                    motivation: (string) $motivation,
                );
            }

            $revision = new EmployeeOccurrenceRevision;
            $revision->forceFill([
                'employee_occurrence_id' => $record->id, 'employee_id' => $employeeId, 'actor_id' => $actor->id,
                'version' => $record->version, 'action' => $action, 'status' => $record->status,
                'idempotency_key' => $key, 'command_digest' => $digest,
                'snapshot' => [
                    'summary' => $record->toArray(), 'type' => $record->subtype, 'rules' => $analysis['rules'],
                    'reason' => $record->reason_text, 'act' => $record->administrative_act_ref, 'motivation' => $motivation,
                    'path' => $record->attachment_path, 'sha256' => $record->attachment_sha256,
                    'replaces' => $record->replaces_occurrence_id,
                    'settlement' => $settlementAudit,
                ],
            ])->save();

            foreach (array_unique($periods, SORT_REGULAR) as $range) {
                $reviewIds = MonthlyAttendanceReview::where('employee_id', $employeeId)
                    ->whereRaw('year * 100 + month between ? and ?', $range)
                    ->pluck('id');
                if ($reviewIds->isNotEmpty()) {
                    MonthlyAttendanceReview::whereIn('id', $reviewIds)
                        ->update(['fingerprint' => null, 'has_unresolved_occurrences' => true]);
                }
            }

            return $record->toArray();
        });
    }

    private function authorize(User $actor, Employee $employee, EmployeeOccurrence $record, string $action): void
    {
        $owner = $employee->user_id === $actor->id;
        $manager = $this->scope->canManageEmployee($actor, $employee);
        $allowed = match ($action) {
            'request' => $owner || $manager,
            'edit', 'cancel' => $owner ? $record->requested_by === $actor->id : $manager,
            'approve', 'reject', 'revoke' => $manager && ! $owner && $record->requested_by !== $actor->id
                && ! $record->revisions()->where('action', 'edit')->where('actor_id', $actor->id)->exists(),
        };
        if ($actor->isAuditor() || ! $allowed) {
            throw new AuthorizationException;
        }
    }

    /** @param array<string, string> $data */
    private function applyRequest(EmployeeOccurrence $record, User $actor, Employee $employee, array $data, bool $newFile): void
    {
        $type = $data['type'];
        if ($record->exists && $type !== $record->subtype) {
            throw new DomainException('Mudança de modalidade exige novo protocolo.');
        }
        if ($record->exists && $actor->id !== $record->requested_by && (isset($data['reason']) || $newFile)) {
            throw new AuthorizationException;
        }
        $tz = $employee->sector?->establishment?->resolvedTimezone() ?? throw new DomainException('Vínculo sem estabelecimento.');
        $first = CarbonImmutable::parse($data['from'], 'UTC');
        $last = CarbonImmutable::parse($data['until'], 'UTC');
        $partial = $type === 'partial_certificate';
        $compensatory = $type === 'compensatory_rest';
        $hasWindow = $partial || ($compensatory && ! empty($data['start']) && ! empty($data['end']));
        $category = match ($type) {
            'certificate', 'partial_certificate', 'certificate_period' => 'medical_certificate',
            'health_leave' => 'medical_leave',
            'unpaid_leave', 'assignment' => 'administrative_leave',
            default => $type,
        };
        $medical = in_array($category, ['medical_certificate', 'medical_leave'], true);

        $settlementId = null;
        $compensatedMinutes = null;
        if ($compensatory) {
            $settlement = WorkTimeSettlement::where('id', $data['source'] ?? null)
                ->where('employee_id', $employee->id)
                ->lockForUpdate()
                ->first();
            if ($settlement === null) {
                throw new DomainException('Origem compensatória não encontrada para este vínculo.');
            }
            $settlementId = $settlement->id;
            $compensatedMinutes = max(0, (int) $settlement->minutes);
        }

        $record->forceFill([
            'category' => $category, 'subtype' => $type, 'timezone' => $tz,
            'start_date' => $data['from'], 'end_date' => $data['until'],
            'starts_at_local' => $hasWindow ? $data['from'].' '.$data['start'].':00' : $first->toDateTimeString(),
            'ends_at_local' => $hasWindow ? $data['until'].' '.$data['end'].':00' : $last->addDay()->toDateTimeString(),
            'days_count' => (int) $first->diffInDays($last) + 1,
            'work_time_settlement_id' => $settlementId,
            'compensated_minutes' => $compensatedMinutes,
            'public_summary' => $medical ? 'Ausência documental restrita' : (OccurrenceRules::TYPES + OccurrenceRules::SUBTYPES)[$type],
            'has_sensitive_medical_data' => $medical || $newFile || $record->has_sensitive_medical_data,
            'administrative_act_ref' => $data['act'] ?? $record->administrative_act_ref,
            'reason_text' => $data['reason'] ?? $record->reason_text,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>|null
     */
    private function validateApproval(Employee $employee, EmployeeOccurrence $record, array $rules): ?array
    {
        if (! $rules) {
            throw new DomainException('Pendência normativa. Confira atribuição, vigência, fundamento e efeito.');
        }
        $blocking = $record->category === 'vacation' ? $record->warnings : array_diff($record->warnings, ['active_shift']);
        if ($blocking) {
            throw new DomainException('Regularize os conflitos e o ato administrativo antes da aprovação.');
        }
        if (! OccurrenceCoverageService::supports($record->subtype, $record->start_date, $record->end_date)) {
            throw new DomainException('Aprovação indisponível até a integração da apuração.');
        }

        $compensatoryEval = null;
        if ($record->subtype === 'compensatory_rest') {
            $compensatoryEval = $this->validateCompensatoryApproval($employee, $record);
        } elseif ($record->category !== 'vacation') {
            $this->validateScheduleAndShifts($employee, $record);
        }

        $effects = array_unique(array_column($rules, 'effect'));
        $record->work_impact_mode = count($effects) === 1 ? $effects[0] : 'by_period';

        return $compensatoryEval;
    }

    /** @return array<string, mixed> */
    private function validateCompensatoryApproval(Employee $employee, EmployeeOccurrence $record): array
    {
        $eval = $this->compensatory->evaluate(
            employee: $employee,
            settlementId: $record->work_time_settlement_id,
            enjoymentDate: $record->start_date,
            ignoreOccurrenceId: $record->id,
            lock: true,
        );

        if ($eval['error'] !== null || $eval['settlement'] === null || $eval['policy'] === null) {
            throw new DomainException($eval['error'] ?? 'Origem compensatória inválida.');
        }

        $settlement = $eval['settlement'];
        $policy = $eval['policy'];
        $minutes = (int) $settlement->minutes;
        $record->compensated_minutes = $minutes;

        $day = CarbonImmutable::parse($record->start_date, $record->timezone);
        $shift = ShiftAssignment::active()
            ->where('employee_id', $employee->id)
            ->where('is_day_off', false)
            ->where('shift_type', '!=', ShiftType::OffDay)
            ->where('start_at_local', '>=', $record->start_date.' 00:00:00')
            ->where('start_at_local', '<', $day->addDay()->toDateString().' 00:00:00')
            ->with('workSchedule')
            ->first();

        if ($shift !== null) {
            $unconfirmedFlexible = $shift->isFlexible() && ! in_array($shift->recognized_turn, ['day', 'night'], true);
            $shiftSchedule = $shift->workSchedule ?? $employee->getWorkScheduleForDate($day);
            if ($unconfirmedFlexible || $shiftSchedule?->modalityAuthorizationErrorFor($employee, $day) !== null) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }
        } else {
            $schedule = $employee->getWorkScheduleForDate($day);
            if (! $schedule || $schedule->modalityAuthorizationErrorFor($employee, $day) !== null) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }
        }

        $baseline = app(CalculateDailyJourneyAction::class)->execute(
            employee: $employee,
            date: $day,
            prefetch: new DailyJourneyPrefetch(readOnly: true, occurrences: []),
        );

        if (! $baseline->hasSchedule || $baseline->reviewReason !== null || $baseline->isIncomplete || $baseline->isInProgress) {
            throw new DomainException('Jornada exige conciliação antes de aprovar a folga compensatória.');
        }

        if ($baseline->previewTimezone() !== null && $record->timezone !== $baseline->previewTimezone()) {
            throw new DomainException('Fuso horário da ocorrência incompatível com o estabelecimento na data do gozo.');
        }

        if ($baseline->scheduledMinutes <= 0) {
            throw new DomainException('Vedado consumir saldo compensatório em repouso, folga ou feriado sem obrigação prevista.');
        }

        if ($minutes > $baseline->scheduledMinutes) {
            throw new DomainException('Os minutos da origem compensatória excedem a jornada prevista do dia.');
        }

        if ($minutes < $baseline->scheduledMinutes && ! $this->compensatory->allowsPartialEnjoyment($policy, $settlement)) {
            throw new DomainException('A política vigente não autoriza gozo parcial de folga compensatória.');
        }

        if ($baseline->workedMinutes > ($baseline->scheduledMinutes - $minutes)) {
            throw new DomainException('Trabalho registrado excede a jornada exigível após a folga compensatória.');
        }

        $windowError = $this->coverage->validateCompensatoryWindow(
            startDate: $record->start_date,
            fromLocal: $record->starts_at_local,
            untilLocal: $record->ends_at_local,
            timezone: $record->timezone,
            minutes: $minutes,
            expectedIntervals: $baseline->previewExpectedIntervals(),
            workedIntervals: $baseline->previewWorkedIntervals(),
            shiftSpan: $baseline->previewShiftSpan(),
            shiftBreakMinutes: $baseline->previewShiftBreakMinutes(),
        );
        if ($windowError !== null) {
            throw new DomainException($windowError);
        }

        return $eval;
    }

    private function validateScheduleAndShifts(Employee $employee, EmployeeOccurrence $record): void
    {
        $day = CarbonImmutable::parse($record->start_date, $record->timezone);
        $baseShifts = fn () => ShiftAssignment::active()
            ->where('employee_id', $employee->id)
            ->where('is_day_off', false)
            ->where('shift_type', '!=', ShiftType::OffDay);

        if ($record->subtype === 'partial_certificate') {
            $shifts = $baseShifts()
                ->where('start_at_local', '<', $record->ends_at_local)
                ->where('end_at_local', '>', $record->starts_at_local)
                ->with('workSchedule')
                ->limit(2)
                ->get();

            if ($shifts->count() > 1) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }

            $shift = $shifts->first();
            if ($shift !== null) {
                $shiftStart = $shift->start_at_local->format('Y-m-d H:i:s');
                $shiftEnd = $shift->end_at_local->format('Y-m-d H:i:s');
                $unconfirmedFlexible = $shift->isFlexible() && ! in_array($shift->recognized_turn, ['day', 'night'], true);
                $shiftDay = CarbonImmutable::parse($shift->start_at_local->toDateString(), $record->timezone);
                $schedule = $shift->workSchedule ?? $employee->getWorkScheduleForDate($shiftDay);

                if ($shiftStart > $record->starts_at_local
                    || $shiftEnd < $record->ends_at_local
                    || $unconfirmedFlexible
                    || $schedule?->modalityAuthorizationErrorFor($employee, $shiftDay) !== null) {
                    throw new DomainException('Escala ou extensão do plantão exige análise.');
                }

                return;
            }

            $schedule = $employee->getWorkScheduleForDate($day);
            if (! $schedule || $schedule->modalityAuthorizationErrorFor($employee, $day) !== null) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }

            return;
        }

        // Ocorrências integrais e contínuas (incluindo períodos > 366 dias): validação em O(1) por faixas.
        $boundaryCrossing = $baseShifts()
            ->where(fn ($q) => $q
                ->where(fn ($s) => $s->where('start_at_local', '<', $record->starts_at_local)->where('end_at_local', '>', $record->starts_at_local))
                ->orWhere(fn ($e) => $e->where('start_at_local', '<', $record->ends_at_local)->where('end_at_local', '>', $record->ends_at_local)))
            ->exists();
        if ($boundaryCrossing) {
            throw new DomainException('Escala ou extensão do plantão exige análise.');
        }

        $shiftGroups = $baseShifts()
            ->where('start_at_local', '<', $record->ends_at_local)
            ->where('end_at_local', '>', $record->starts_at_local)
            ->selectRaw('work_schedule_id, min(start_at_local) as first_start, max(start_at_local) as last_start, sum(case when recognized_turn in (\'day\', \'night\') then 0 else 1 end) as unconfirmed_turns')
            ->groupBy('work_schedule_id')
            ->get();

        $shiftScheduleIds = $shiftGroups->pluck('work_schedule_id')->filter()->unique()->all();
        $shiftSchedules = $shiftScheduleIds !== []
            ? WorkSchedule::whereIn('id', $shiftScheduleIds)->get()->keyBy('id')
            : collect();

        foreach ($shiftGroups as $group) {
            $firstDay = CarbonImmutable::parse(substr((string) $group->first_start, 0, 10), $record->timezone);
            $lastDay = CarbonImmutable::parse(substr((string) $group->last_start, 0, 10), $record->timezone);
            $schedule = $group->work_schedule_id
                ? $shiftSchedules->get($group->work_schedule_id)
                : $employee->getWorkScheduleForDate($firstDay);

            $isFlexibleSchedule = $schedule !== null && (
                $schedule->modality === WorkScheduleModality::FlexibleTwelveByThirtySix
                || ! empty($schedule->cycle_data['is_flexible'])
            );

            if ($isFlexibleSchedule && (int) $group->unconfirmed_turns > 0) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }
            if ($schedule?->modalityAuthorizationErrorFor($employee, $firstDay) !== null
                || $schedule?->modalityAuthorizationErrorFor($employee, $lastDay) !== null) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }
        }

        $assignments = WorkScheduleAssignment::with('workSchedule')
            ->where('employee_id', $employee->id)
            ->where('effective_from', '<=', $record->end_date)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $record->start_date))
            ->orderBy('effective_from')
            ->get();

        if ($shiftGroups->isEmpty() && $assignments->isEmpty() && $employee->getWorkScheduleForDate($day) === null) {
            throw new DomainException('Escala ou extensão do plantão exige análise.');
        }

        foreach ($assignments as $assignment) {
            $sliceStart = CarbonImmutable::parse(max($record->start_date, $assignment->effective_from->toDateString()), $record->timezone);
            $sliceEnd = CarbonImmutable::parse(min($record->end_date, $assignment->effective_until?->toDateString() ?? $record->end_date), $record->timezone);
            $schedule = $assignment->workSchedule;
            if ($schedule?->modalityAuthorizationErrorFor($employee, $sliceStart) !== null
                || $schedule?->modalityAuthorizationErrorFor($employee, $sliceEnd) !== null) {
                throw new DomainException('Escala ou extensão do plantão exige análise.');
            }
        }

        $fallbackSchedule = $employee->getWorkScheduleForDate($day);
        if ($fallbackSchedule?->modalityAuthorizationErrorFor($employee, $day) !== null) {
            throw new DomainException('Escala ou extensão do plantão exige análise.');
        }
    }

    /** @param array<string, string> $data */
    private function validateCommand(string $action, string $key, ?string $id, ?int $version, ?string $motivation, array $data, ?UploadedFile $attachment): void
    {
        $rules = [
            'key' => ['required', 'string', 'max:128'],
            'id' => $action === 'request' ? ['prohibited'] : ['required', 'ulid'],
            'version' => $action === 'request' ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'motivation' => $action === 'request' ? ['prohibited'] : ['required', 'string', 'max:2000'],
        ];
        if (in_array($action, ['request', 'edit'], true)) {
            $type = $data['type'] ?? null;
            $partial = $type === 'partial_certificate';
            $compensatory = $type === 'compensatory_rest';
            $rules += [
                'data' => ['required', 'array:type,from,until,start,end,source,reason,act,replaces'],
                'data.type' => ['required', 'string', Rule::in(array_diff(array_keys(OccurrenceRules::TYPES + OccurrenceRules::SUBTYPES), ['schedule_rest']))],
                'data.from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
                'data.until' => ['required', 'date_format:Y-m-d', 'before:9999-12-31', match ($type) {
                    'certificate', 'partial_certificate', 'compensatory_rest' => 'same:data.from',
                    'certificate_period' => 'after:data.from',
                    default => 'after_or_equal:data.from',
                }],
                'data.start' => match (true) {
                    $partial => ['required', 'date_format:H:i'],
                    $compensatory => ['nullable', 'required_with:data.end', 'date_format:H:i'],
                    default => ['prohibited'],
                },
                'data.end' => match (true) {
                    $partial => ['required', 'date_format:H:i', 'after:data.start'],
                    $compensatory => ['nullable', 'required_with:data.start', 'date_format:H:i', 'after:data.start'],
                    default => ['prohibited'],
                },
                'data.source' => $compensatory ? ['required', 'ulid'] : ['prohibited'],
                'data.reason' => [$action === 'request' ? 'required' : 'sometimes', 'string', 'max:5000'],
                'data.act' => ['sometimes', 'string', 'max:120'],
                'data.replaces' => $action === 'request' ? ['sometimes', 'ulid'] : ['prohibited'],
                'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            ];
        }

        Validator::make(compact('data', 'key', 'id', 'version', 'motivation', 'attachment'), $rules)->validate();
    }
}
