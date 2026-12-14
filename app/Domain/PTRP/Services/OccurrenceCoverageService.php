<?php

namespace App\Domain\PTRP\Services;

use App\Domain\LaborRules\DTOs\WorkInterval;
use App\Domain\LaborRules\OccurrenceRules;
use App\Domain\PTRP\Enums\TreatmentEventStatus as Status;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Models\Employee;
use App\Models\EmployeeLaborRuleProfileAssignment;
use App\Models\EmployeeOccurrence;
use App\Models\WorkTimeSettlement;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Collection;

final class OccurrenceCoverageService
{
    public static function supports(string $type, string $from, string $until): bool
    {
        return match ($type) {
            'vacation' => $until >= $from,
            'certificate', 'partial_certificate', 'compensatory_rest' => $from === $until,
            'certificate_period' => $until > $from,
            default => isset(OccurrenceRules::SUBTYPES[$type]) && $until >= $from,
        };
    }

    /**
     * Expande apenas o recorte consultado (uma competência por vez). O motor recebe
     * referências administrativas, sem justificativas, documentos ou dados clínicos das revisões.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, list<array<string, mixed>>>>
     */
    public function forPeriod(Collection $employees, CarbonInterface $start, CarbonInterface $end, ?Collection $profileAssignments = null): array
    {
        $from = $start->toDateString();
        $until = $end->toDateString();
        if ($start->format('Y-m') !== $end->format('Y-m')) {
            throw new \InvalidArgumentException('Consultar uma competência por vez.');
        }
        if ($employees->isEmpty()) {
            return [];
        }
        $employees = $employees->keyBy('id');
        $records = EmployeeOccurrence::whereIn('employee_id', $employees->keys())
            ->whereIn('status', [Status::Approved, Status::Pending])
            ->where('start_date', '<=', $until)->where('end_date', '>=', $from)
            ->orderBy('id')->get([
                'id', 'employee_id', 'version', 'category', 'subtype', 'status', 'public_summary', 'start_date', 'end_date',
                'starts_at_local', 'ends_at_local', 'timezone', 'approved_by', 'requested_by', 'decided_at',
                'work_impact_mode', 'replaces_occurrence_id', 'work_time_settlement_id', 'compensated_minutes',
            ]);

        return $this->resolveRecordsIntoDays($employees, $records, $from, $until, $profileAssignments);
    }

    /**
     * Processamento segmentado e controlado por competência mensal para períodos contínuos,
     * inclusive superiores a 366 dias, sem expandir toda a janela em memória simultaneamente.
     *
     * @param  Collection<int, Employee>  $employees
     * @return Generator<string, array<int, array<string, list<array<string, mixed>>>>>
     */
    public function forSegmentedRange(Collection $employees, CarbonInterface $start, CarbonInterface $end): Generator
    {
        $rangeStart = CarbonImmutable::parse($start->toDateString(), 'UTC');
        $rangeEnd = CarbonImmutable::parse($end->toDateString(), 'UTC');
        if ($rangeEnd->lt($rangeStart) || $employees->isEmpty()) {
            return;
        }

        $cursor = $rangeStart->startOfMonth();
        $limit = $rangeEnd->startOfMonth();
        while ($cursor->lte($limit)) {
            $segStart = $cursor->gt($rangeStart) ? $cursor : $rangeStart;
            $monthEnd = $cursor->endOfMonth()->startOfDay();
            $segEnd = $monthEnd->lt($rangeEnd) ? $monthEnd : $rangeEnd;

            yield $segStart->format('Y-m') => $this->forPeriod($employees, $segStart, $segEnd);

            $cursor = $cursor->addMonth();
        }
    }

    /**
     * Resolve apenas justificativas parciais iniciadas em uma data de fronteira
     * (ex.: 1º dia do mês seguinte para plantão noturno iniciado no último dia do mês).
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, list<array<string, mixed>>>
     */
    public function partialForDate(Collection $employees, CarbonInterface $date): array
    {
        if ($employees->isEmpty()) {
            return [];
        }
        $dateStr = $date->toDateString();
        $employees = $employees->keyBy('id');
        $records = EmployeeOccurrence::whereIn('employee_id', $employees->keys())
            ->where('subtype', 'partial_certificate')
            ->whereIn('status', [Status::Approved, Status::Pending])
            ->where('start_date', $dateStr)
            ->orderBy('id')->get([
                'id', 'employee_id', 'version', 'category', 'subtype', 'status', 'public_summary', 'start_date', 'end_date',
                'starts_at_local', 'ends_at_local', 'timezone', 'approved_by', 'requested_by', 'decided_at',
                'work_impact_mode', 'replaces_occurrence_id', 'work_time_settlement_id', 'compensated_minutes',
            ]);

        $resolved = $this->resolveRecordsIntoDays($employees, $records, $dateStr, $dateStr);
        $byEmployee = [];
        foreach ($resolved as $employeeId => $dates) {
            if (! empty($dates[$dateStr])) {
                $byEmployee[$employeeId] = $dates[$dateStr];
            }
        }

        return $byEmployee;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, EmployeeOccurrence>  $records
     * @return array<int, array<string, list<array<string, mixed>>>>
     */
    private function resolveRecordsIntoDays(Collection $employees, Collection $records, string $from, string $until, ?Collection $profileAssignments = null): array
    {
        if ($records->isEmpty()) {
            return [];
        }
        $approved = $records->where('status', Status::Approved);
        $assignments = collect();
        $settlements = collect();
        $reversedSettlementIds = [];
        if ($approved->isNotEmpty()) {
            $approved->load(['revisions' => fn ($q) => $q->where('action', 'approve')
                ->select(['employee_occurrence_id', 'actor_id', 'version', 'status', 'snapshot'])]);
            $assignments = $profileAssignments ?? EmployeeLaborRuleProfileAssignment::with('laborRuleProfile')
                ->whereIn('employee_id', $approved->pluck('employee_id')->unique())
                ->where('effective_from', '<=', $until.' 23:59:59')
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $from))
                ->get()->groupBy('employee_id');

            $settlementIds = $approved->where('subtype', 'compensatory_rest')
                ->pluck('work_time_settlement_id')
                ->filter()
                ->unique()
                ->values()
                ->all();
            if ($settlementIds !== []) {
                $settlements = WorkTimeSettlement::with('discharge')
                    ->whereIn('id', $settlementIds)
                    ->get()
                    ->keyBy('id');
                $reversedSettlementIds = array_flip(
                    WorkTimeSettlement::whereIn('reversal_of_id', $settlementIds)
                        ->pluck('reversal_of_id')
                        ->all()
                );
            }
        }

        $days = [];
        foreach ($records as $record) {
            $employee = $employees[$record->employee_id];
            $rules = $this->decisionRules($record, $employee);
            $isCompensatory = $record->subtype === 'compensatory_rest';
            $settlement = $isCompensatory && $record->work_time_settlement_id
                ? $settlements->get($record->work_time_settlement_id)
                : null;
            $settlementValid = $isCompensatory
                && $settlement !== null
                && (int) $settlement->employee_id === (int) $employee->id
                && $settlement->settlement_type === WorkTimeSettlementType::TimeOffCompensation
                && $settlement->status === WorkTimeSettlementStatus::Executed
                && $settlement->executed_at !== null
                && $settlement->discharge !== null
                && ! isset($reversedSettlementIds[$settlement->id])
                && (int) $settlement->minutes === (int) $record->compensated_minutes
                && ($settlement->metadata['employee_occurrence_id'] ?? null) === $record->id;
            $last = min($until, $record->end_date);
            for ($day = CarbonImmutable::parse(max($from, $record->start_date), 'UTC'); $day->toDateString() <= $last; $day = $day->addDay()) {
                $date = $day->toDateString();
                $rule = $rules->first(fn ($rule) => $rule['from'] <= $date && $date <= $rule['until']);
                $valid = $rule && $this->isValid($record, $employee, $date, $rule, $assignments->get($employee->id, collect()));
                $days[$employee->id][$date][] = [
                    'id' => $record->id, 'version' => $record->version, 'status' => $record->status->value,
                    'subtype' => $record->subtype, 'partial' => $record->subtype === 'partial_certificate',
                    'compensatory' => $isCompensatory,
                    'compensated_minutes' => $isCompensatory ? (int) ($record->compensated_minutes ?? 0) : null,
                    'settlement_id' => $record->work_time_settlement_id,
                    'discharge_id' => $settlement?->discharge?->id,
                    'settlement_valid' => $settlementValid,
                    'label' => $record->public_summary, 'start_date' => $record->start_date, 'end_date' => $record->end_date,
                    'from' => $record->starts_at_local, 'until' => $record->ends_at_local, 'timezone' => $record->timezone,
                    'replaces' => $record->replaces_occurrence_id, 'vacation' => $record->subtype === 'vacation',
                    'effect' => $valid ? $rule['effect'] : null, 'profile_id' => $rule['profile_id'] ?? null,
                    'profile_version' => $rule['version'] ?? null, 'assignment_id' => $rule['assignment_id'] ?? null,
                ];
            }
        }

        return $days;
    }

    private function decisionRules(EmployeeOccurrence $record, Employee $employee): Collection
    {
        if ($record->status !== Status::Approved || ! $record->approved_by || ! $record->decided_at
            || in_array($record->approved_by, [$record->requested_by, $employee->user_id], true)
            || ! self::supports($record->subtype, $record->start_date, $record->end_date)
            || $record->revisions->count() !== 1) {
            return collect();
        }

        $revision = $record->revisions->first();
        $snapshot = $revision->snapshot;
        $summary = $snapshot['summary'] ?? [];
        if ($revision->version !== $record->version || $revision->actor_id !== $record->approved_by
            || $revision->status !== Status::Approved || ($snapshot['type'] ?? null) !== $record->subtype
            || ($summary['id'] ?? null) !== $record->id || ($summary['employee_id'] ?? null) !== $employee->id
            || ($summary['starts_at_local'] ?? null) !== $record->starts_at_local
            || ($summary['ends_at_local'] ?? null) !== $record->ends_at_local
            || ($summary['timezone'] ?? null) !== $record->timezone) {
            return collect();
        }

        return collect($snapshot['rules'] ?? []);
    }

    /** @param array<string, mixed> $rule */
    private function isValid(EmployeeOccurrence $record, Employee $employee, string $date, array $rule, Collection $assignments): bool
    {
        $current = $assignments->filter(fn ($item) => $item->effective_from->toDateString() <= $date
            && (! $item->effective_until || $item->effective_until->toDateString() >= $date));
        if ($current->count() !== 1 || $current->first()->id !== $rule['assignment_id']) {
            return false;
        }

        $profile = $current->first()->laborRuleProfile;
        $effect = $profile?->configuration['occurrence_rules'][$record->subtype] ?? null;

        return $profile && $profile->id === $rule['profile_id'] && $profile->version === $rule['version']
            && filled($profile->legal_reference) && $profile->legal_reference === $rule['basis']
            && $employee->isProfileCompatible($profile, $date)
            && OccurrenceRules::accepts($record->subtype, $effect) && $rule['effect'] === $effect
            && in_array($record->work_impact_mode, [$effect, 'by_period'], true);
    }

    /**
     * Extrai os atos administrativos aprovados e sanitizados para snapshot fechado,
     * sem dados clínicos, anexos ou consultas extras.
     *
     * @param  array<string, list<array<string, mixed>>>  $employeeDays
     * @return list<array<string, mixed>>
     */
    public function snapshotFromResolvedDays(array $employeeDays): array
    {
        $byId = [];
        foreach ($employeeDays as $date => $entries) {
            foreach ($entries as $entry) {
                if (($entry['status'] ?? null) !== Status::Approved->value) {
                    continue;
                }
                $id = (string) $entry['id'];
                if (! isset($byId[$id])) {
                    $byId[$id] = [
                        'id' => $id,
                        'version' => $entry['version'],
                        'label' => $entry['label'] ?? ($entry['vacation'] ? 'Férias' : 'Ocorrência'),
                        'start_date' => $entry['start_date'] ?? $date,
                        'end_date' => $entry['end_date'] ?? $date,
                        'starts_at_local' => $entry['from'],
                        'ends_at_local' => $entry['until'],
                        'timezone' => $entry['timezone'],
                        'replaces_occurrence_id' => $entry['replaces'],
                        'vacation' => (bool) ($entry['vacation'] ?? false),
                        'partial' => (bool) ($entry['partial'] ?? false),
                        'compensatory' => (bool) ($entry['compensatory'] ?? false),
                        'compensated_minutes' => $entry['compensated_minutes'] ?? null,
                        'work_time_settlement_id' => $entry['settlement_id'] ?? null,
                        'discharge_id' => $entry['discharge_id'] ?? null,
                        'effect' => $entry['effect'],
                        'profile_id' => $entry['profile_id'],
                        'profile_version' => $entry['profile_version'],
                        'assignment_id' => $entry['assignment_id'],
                        'covered_days_in_month' => 0,
                    ];
                }
                $byId[$id]['covered_days_in_month']++;
            }
        }

        ksort($byId);

        return array_values($byId);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  list<WorkInterval>  $expectedIntervals
     * @param  list<WorkInterval>  $workedIntervals
     * @param  list<WorkInterval>  $breakIntervals
     * @return array{scheduled:int, justified:int, compensated:int, conflict:bool, applied:?array, applied_records:list<array<string, mixed>>, pending:bool}
     */
    public function resolve(
        array $records,
        int $planned,
        bool $eligible,
        bool $hasShift,
        Collection $treatments,
        string $timezone,
        bool $shiftCrossesBoundary = false,
        bool $dayEligibleForPartial = false,
        int $workedMinutes = 0,
        array $expectedIntervals = [],
        array $workedIntervals = [],
        array $breakIntervals = [],
        int $shiftBreakMinutes = 0,
        ?WorkInterval $shiftSpan = null,
        ?WorkInterval $prevShiftSpan = null,
        bool $dayEligibleForOffset = false,
    ): array {
        $approved = array_values(array_filter($records, fn ($r) => $r['status'] === Status::Approved->value));
        $pending = count($records) !== count($approved);
        $legacy = $treatments->contains('type', TreatmentEventType::AbsenceJustified);

        if ($approved === []) {
            return [
                'scheduled' => $planned,
                'justified' => $eligible && $legacy ? $planned : 0,
                'compensated' => 0,
                'conflict' => false,
                'applied' => null,
                'applied_records' => [],
                'pending' => $pending,
            ];
        }

        $hasIncompatibleTreatment = $treatments->contains(fn ($t) => in_array($t->type, [
            TreatmentEventType::AbsenceJustified,
            TreatmentEventType::AbsenceAdded,
            TreatmentEventType::ClassificationOverride,
        ], true));

        $offsetRecords = array_values(array_filter($approved, fn ($r) => (bool) ($r['compensatory'] ?? false)));
        $partialRecords = array_values(array_filter($approved, fn ($r) => (bool) ($r['partial'] ?? false)));
        $fullRecords = array_values(array_filter($approved, fn ($r) => ! ($r['partial'] ?? false) && ! ($r['compensatory'] ?? false)));

        if ($offsetRecords !== []) {
            if (count($offsetRecords) !== 1 || $fullRecords !== [] || $partialRecords !== []) {
                return $this->conflictResult($planned, $pending);
            }

            return $this->resolveCompensatory(
                applied: $offsetRecords[0],
                planned: $planned,
                dayEligibleForOffset: $dayEligibleForOffset,
                hasIncompatibleTreatment: $hasIncompatibleTreatment,
                timezone: $timezone,
                workedMinutes: $workedMinutes,
                expectedIntervals: $expectedIntervals,
                workedIntervals: $workedIntervals,
                shiftSpan: $shiftSpan,
                shiftBreakMinutes: $shiftBreakMinutes,
                pending: $pending,
            );
        }

        if ($partialRecords !== [] && $fullRecords !== []) {
            return $this->conflictResult($planned, $pending);
        }

        if ($partialRecords !== []) {
            return $this->resolvePartial(
                approved: $partialRecords,
                planned: $planned,
                dayEligibleForPartial: $dayEligibleForPartial,
                hasIncompatibleTreatment: $hasIncompatibleTreatment,
                timezone: $timezone,
                workedMinutes: $workedMinutes,
                expectedIntervals: $expectedIntervals,
                workedIntervals: $workedIntervals,
                breakIntervals: $breakIntervals,
                shiftBreakMinutes: $shiftBreakMinutes,
                shiftSpan: $shiftSpan,
                prevShiftSpan: $prevShiftSpan,
                pending: $pending,
            );
        }

        $applied = $fullRecords[0];
        $crossesBoundary = false;
        if ($shiftSpan !== null) {
            $crossesBoundary = $shiftSpan->start->format('Y-m-d H:i:s') < $applied['from']
                || $shiftSpan->end->format('Y-m-d H:i:s') > $applied['until'];
        }
        if (! $crossesBoundary && $prevShiftSpan !== null) {
            $crossesBoundary = $prevShiftSpan->start->format('Y-m-d H:i:s') < $applied['from']
                || $prevShiftSpan->end->format('Y-m-d H:i:s') > $applied['until'];
        }
        if (! $crossesBoundary && $shiftSpan === null && $prevShiftSpan === null) {
            $crossesBoundary = $shiftCrossesBoundary;
        }

        $conflict = count($fullRecords) !== 1
            || ! $eligible
            || ! $applied['effect']
            || $applied['timezone'] !== $timezone
            || ($applied['vacation'] && $hasShift)
            || (! $applied['vacation'] && $crossesBoundary)
            || $hasIncompatibleTreatment;

        if ($conflict) {
            return $this->conflictResult($planned, $pending);
        }

        $scheduled = $applied['effect'] === 'suspend' ? 0 : $planned;
        $justified = $eligible && $applied['effect'] === 'justify' ? $scheduled : 0;

        return [
            'scheduled' => $scheduled,
            'justified' => $justified,
            'compensated' => 0,
            'conflict' => false,
            'applied' => $applied,
            'applied_records' => [$applied],
            'pending' => $pending,
        ];
    }

    /**
     * Valida a compatibilidade da janela horária explícita de uma folga compensatória
     * com os intervalos esperados, o plantão e o trabalho registrado.
     * Retorna null se compatível, ou a mensagem descritiva da incompatibilidade.
     *
     * @param  list<WorkInterval>  $expectedIntervals
     * @param  list<WorkInterval>  $workedIntervals
     */
    public function validateCompensatoryWindow(
        string $startDate,
        string $fromLocal,
        string $untilLocal,
        string $timezone,
        int $minutes,
        array $expectedIntervals,
        array $workedIntervals,
        ?WorkInterval $shiftSpan,
        int $shiftBreakMinutes = 0,
    ): ?string {
        if (! CompensatoryRestService::hasExplicitWindow($startDate, $fromLocal, $untilLocal)) {
            return null;
        }

        $start = CarbonImmutable::parse($fromLocal, $timezone);
        $end = CarbonImmutable::parse($untilLocal, $timezone);
        if ($end->lte($start)) {
            return 'A janela da folga compensatória é inválida.';
        }

        $window = new WorkInterval($start, $end, 'compensatory');
        foreach ($workedIntervals as $worked) {
            if ($window->overlaps($worked->start, $worked->end)) {
                return 'Trabalho registrado coincide com a janela da folga compensatória.';
            }
        }

        if ($expectedIntervals !== []) {
            $eligibleInWindow = $this->intersectionMinutes([$window], $expectedIntervals);
            if ($eligibleInWindow !== $minutes) {
                return 'A janela da folga compensatória é incompatível com a jornada prevista ou com os minutos do crédito.';
            }
        } elseif ($shiftSpan !== null) {
            if ($window->start->lt($shiftSpan->start) || $window->end->gt($shiftSpan->end)) {
                return 'A janela da folga compensatória está fora do intervalo do plantão previsto.';
            }
            $windowMinutes = (int) $window->start->diffInMinutes($window->end);
            if ($windowMinutes < $minutes || $windowMinutes > ($minutes + max(0, $shiftBreakMinutes))) {
                return 'A duração da janela da folga compensatória é incompatível com os minutos do crédito.';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $applied
     * @param  list<WorkInterval>  $expectedIntervals
     * @param  list<WorkInterval>  $workedIntervals
     * @return array{scheduled:int, justified:int, compensated:int, conflict:bool, applied:?array, applied_records:list<array<string, mixed>>, pending:bool}
     */
    private function resolveCompensatory(
        array $applied,
        int $planned,
        bool $dayEligibleForOffset,
        bool $hasIncompatibleTreatment,
        string $timezone,
        int $workedMinutes,
        array $expectedIntervals,
        array $workedIntervals,
        ?WorkInterval $shiftSpan,
        int $shiftBreakMinutes,
        bool $pending,
    ): array {
        $minutes = (int) ($applied['compensated_minutes'] ?? 0);
        if (! $dayEligibleForOffset
            || $hasIncompatibleTreatment
            || ($applied['effect'] ?? null) !== 'offset'
            || ! ($applied['settlement_valid'] ?? false)
            || ($applied['timezone'] ?? null) !== $timezone
            || $planned <= 0
            || $minutes <= 0
            || $minutes > $planned
            || $workedMinutes > ($planned - $minutes)) {
            return $this->conflictResult($planned, $pending);
        }

        $windowError = $this->validateCompensatoryWindow(
            startDate: $applied['start_date'],
            fromLocal: $applied['from'],
            untilLocal: $applied['until'],
            timezone: $timezone,
            minutes: $minutes,
            expectedIntervals: $expectedIntervals,
            workedIntervals: $workedIntervals,
            shiftSpan: $shiftSpan,
            shiftBreakMinutes: $shiftBreakMinutes,
        );
        if ($windowError !== null) {
            return $this->conflictResult($planned, $pending);
        }

        return [
            'scheduled' => $planned - $minutes,
            'justified' => 0,
            'compensated' => $minutes,
            'conflict' => false,
            'applied' => $applied,
            'applied_records' => [$applied],
            'pending' => $pending,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $approved
     * @param  list<WorkInterval>  $expectedIntervals
     * @param  list<WorkInterval>  $workedIntervals
     * @param  list<WorkInterval>  $breakIntervals
     * @return array{scheduled:int, justified:int, conflict:bool, applied:?array, applied_records:list<array<string, mixed>>, pending:bool}
     */
    private function resolvePartial(
        array $approved,
        int $planned,
        bool $dayEligibleForPartial,
        bool $hasIncompatibleTreatment,
        string $timezone,
        int $workedMinutes,
        array $expectedIntervals,
        array $workedIntervals,
        array $breakIntervals,
        int $shiftBreakMinutes,
        ?WorkInterval $shiftSpan,
        ?WorkInterval $prevShiftSpan,
        bool $pending,
    ): array {
        if (! $dayEligibleForPartial || $hasIncompatibleTreatment) {
            return $this->conflictResult($planned, $pending);
        }

        $partialIntervals = [];
        foreach ($approved as $record) {
            if (($record['effect'] ?? null) !== 'justify' || ($record['timezone'] ?? null) !== $timezone) {
                return $this->conflictResult($planned, $pending);
            }
            $start = CarbonImmutable::parse($record['from'], $timezone);
            $end = CarbonImmutable::parse($record['until'], $timezone);
            if ($end->lte($start)) {
                return $this->conflictResult($planned, $pending);
            }
            $partialIntervals[] = new WorkInterval($start, $end, 'partial_occurrence');
        }

        usort($partialIntervals, fn (WorkInterval $a, WorkInterval $b) => $a->start->getTimestamp() <=> $b->start->getTimestamp());

        for ($i = 1, $count = count($partialIntervals); $i < $count; $i++) {
            if ($partialIntervals[$i]->start->lt($partialIntervals[$i - 1]->end)) {
                return $this->conflictResult($planned, $pending);
            }
        }

        foreach ($partialIntervals as $partial) {
            foreach ($workedIntervals as $worked) {
                if ($partial->overlaps($worked->start, $worked->end)) {
                    return $this->conflictResult($planned, $pending);
                }
            }
            if ($shiftSpan !== null && ($partial->start->lt($shiftSpan->start) || $partial->end->gt($shiftSpan->end))) {
                return $this->conflictResult($planned, $pending);
            }
            if ($prevShiftSpan !== null && $partial->overlaps($prevShiftSpan->start, $prevShiftSpan->end)) {
                return $this->conflictResult($planned, $pending);
            }
        }

        if ($planned === 0) {
            return [
                'scheduled' => 0,
                'justified' => 0,
                'compensated' => 0,
                'conflict' => false,
                'applied' => $approved[0],
                'applied_records' => $approved,
                'pending' => $pending,
            ];
        }

        $expectedSum = array_sum(array_map(fn (WorkInterval $interval) => $interval->durationInMinutes(), $expectedIntervals));

        if ($expectedIntervals !== [] && $expectedSum === $planned) {
            $eligibleRaw = $this->intersectionMinutes($partialIntervals, $expectedIntervals);
        } elseif ($shiftSpan !== null && $shiftBreakMinutes > 0) {
            $rawOverlap = $this->intersectionMinutes($partialIntervals, [$shiftSpan]);
            if ($rawOverlap === 0) {
                $eligibleRaw = 0;
            } elseif ($breakIntervals === []) {
                return $this->conflictResult($planned, $pending);
            } else {
                $totalBreakRecorded = array_sum(array_map(fn (WorkInterval $b) => $b->durationInMinutes(), $breakIntervals));
                $breakInsidePartial = $this->intersectionMinutes($partialIntervals, $breakIntervals);
                $uncoveredBreak = max(0, $totalBreakRecorded - $breakInsidePartial);
                $breakOverlapNeeded = max(0, $shiftBreakMinutes - $uncoveredBreak);
                $eligibleRaw = max(0, $rawOverlap - $breakOverlapNeeded);
            }
        } else {
            return $this->conflictResult($planned, $pending);
        }

        $justified = min($eligibleRaw, max(0, $planned - $workedMinutes));

        return [
            'scheduled' => $planned,
            'justified' => $justified,
            'compensated' => 0,
            'conflict' => false,
            'applied' => $approved[0],
            'applied_records' => $approved,
            'pending' => $pending,
        ];
    }

    /**
     * @return array{scheduled:int, justified:int, compensated:int, conflict:bool, applied:?array, applied_records:list<array<string, mixed>>, pending:bool}
     */
    private function conflictResult(int $planned, bool $pending): array
    {
        return [
            'scheduled' => $planned,
            'justified' => 0,
            'compensated' => 0,
            'conflict' => true,
            'applied' => null,
            'applied_records' => [],
            'pending' => $pending,
        ];
    }

    /**
     * @param  list<WorkInterval>  $left
     * @param  list<WorkInterval>  $right
     */
    private function intersectionMinutes(array $left, array $right): int
    {
        $minutes = 0;
        foreach ($left as $a) {
            foreach ($right as $b) {
                $overlap = $a->intersection($b->start, $b->end);
                if ($overlap !== null) {
                    $minutes += $overlap->durationInMinutes();
                }
            }
        }

        return $minutes;
    }
}
