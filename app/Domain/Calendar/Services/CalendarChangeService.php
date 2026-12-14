<?php

namespace App\Domain\Calendar\Services;

use App\Enums\CalendarEventScope;
use App\Models\CalendarEvent;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Establishment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CalendarChangeService
{
    public function __construct(private WorkCalendarService $calendar) {}

    public function version(CalendarEvent $event): string
    {
        return hash('sha256', json_encode($event->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    /**
     * Detecta conflitos efetivos entre eventos ativos já existentes (ex.: legados),
     * sem modificar registros.
     *
     * @param  Collection<int, CalendarEvent>  $events
     * @param  Collection<int, Establishment>|null  $sites
     * @return array{
     *     items: list<array{date: string, scope: string, events: list<array{id: ?string, name: string, behavior: string}>, message: string}>,
     *     by_event_id: array<string, list<string>>,
     *     by_date: array<string, list<array{date: string, scope: string, events: list<array{id: ?string, name: string, behavior: string}>, message: string}>>
     * }
     */
    public function detectConflicts(Collection $events, ?Collection $sites = null): array
    {
        $sites ??= Establishment::query()->get(['id', 'name', 'state', 'city'])->keyBy('id');
        $items = [];
        $byEventId = [];
        $byDate = [];

        $grouped = $events
            ->filter(fn (CalendarEvent $event) => (bool) $event->active)
            ->groupBy(fn (CalendarEvent $event) => $event->event_date->toDateString());

        foreach ($grouped as $date => $dayEvents) {
            $keyed = [];
            foreach ($dayEvents->values() as $index => $event) {
                $key = $event->id !== null ? (string) $event->id : 'event:'.$index;
                $keyed[$key] = $event;
            }

            foreach ($this->conflictingPairs($keyed, $sites) as $pair) {
                $detail = $pair['detail'];
                $items[] = $detail;
                $byDate[$date][] = $detail;

                [$first, $second] = $pair['events'];
                if ($first->id !== null) {
                    $byEventId[(string) $first->id][] = sprintf('%s (%s)', $second->name, $this->behaviorLabel($second));
                }
                if ($second->id !== null) {
                    $byEventId[(string) $second->id][] = sprintf('%s (%s)', $first->name, $this->behaviorLabel($first));
                }
            }
        }

        foreach ($byEventId as $eventId => $partners) {
            $byEventId[$eventId] = array_values(array_unique($partners));
        }

        return [
            'items' => $items,
            'by_event_id' => $byEventId,
            'by_date' => $byDate,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $events
     * @return array{
     *     days: list<array<string, mixed>>,
     *     changes: int,
     *     blocked: bool,
     *     blocked_by_closed: bool,
     *     blocked_by_conflict: bool,
     *     conflicts: list<array{date: string, scope: string, events: list<array{id: ?string, name: string, behavior: string}>, message: string}>,
     *     legacy_conflicts: list<array{date: string, scope: string, events: list<array{id: ?string, name: string, behavior: string}>, message: string}>,
     *     token: string
     * }
     */
    public function preview(array $events, ?string $id = null, ?string $version = null, bool $import = false): array
    {
        return $this->plan($events, $id, $version, $import, false)[0];
    }

    /** @param list<array<string,mixed>> $events */
    public function apply(array $events, ?string $id, ?string $version, bool $import, string $token, ?User $actor): int
    {
        if (! $actor && (! $import || ! app()->runningInConsole())) {
            abort(403);
        }
        if ($actor) {
            Gate::forUser($actor)->authorize('manageTimeEntries', User::class);
        }

        return DB::transaction(function () use ($events, $id, $version, $import, $token, $actor) {
            // Mesmo ponto de sincronização do fechamento, inclusive antes da primeira competência.
            Company::query()->orderBy('id')->lockForUpdate()->firstOrFail();
            [$impact, $changes] = $this->plan($events, $id, $version, $import, true);
            if ($impact['conflicts'] !== []) {
                throw ValidationException::withMessages([
                    'impact' => implode(' ', array_column($impact['conflicts'], 'message')),
                ]);
            }
            if ($impact['blocked'] || ! hash_equals($impact['token'], $token)) {
                throw ValidationException::withMessages(['impact' => 'A competência ou o calendário mudou. Consulte o impacto novamente.']);
            }

            $audit = [];
            foreach ($changes as [$before, $after]) {
                if ($after === null) {
                    if (! $before->delete()) {
                        throw new \RuntimeException('Não foi possível excluir o evento.');
                    }
                } else {
                    if (! $before) {
                        $after->created_by = $actor?->id;
                    }
                    if (! $after->save()) {
                        throw new \RuntimeException('Não foi possível salvar o evento.');
                    }
                }
                $audit[] = [
                    'id' => $after?->id ?? $before->id,
                    'before' => $this->auditData($before),
                    'after' => $this->auditData($after),
                ];
            }

            DB::afterCommit(fn () => Log::info('calendar.changed', [
                'actor_id' => $actor?->id,
                'origin' => $actor ? 'rh' : 'console',
                'import' => $import,
                'changes' => $audit,
                'impact' => $impact['days'],
                'applied' => count($audit),
            ]));

            return count($audit);
        }, 3);
    }

    /**
     * Reconstitui o mesmo plano na confirmação. Uma exclusão tem origem e nenhum destino.
     *
     * @return array{array<string, mixed>, list<array{?CalendarEvent, ?CalendarEvent}>}
     */
    private function plan(array $events, ?string $id, ?string $version, bool $import, bool $locking): array
    {
        $source = null;
        $dates = array_filter(array_column($events, 'event_date'));
        if ($id !== null) {
            $source = CalendarEvent::query()->when($locking, fn ($q) => $q->lockForUpdate())->find($id);
            if (! $source || $this->version($source) !== $version) {
                throw ValidationException::withMessages(['impact' => 'Evento alterado ou removido. Reabra o cadastro.']);
            }
            $dates[] = $source->event_date->toDateString();
        }
        $dates = array_values(array_unique($dates));
        sort($dates);
        $periods = $this->periods($dates, $locking);

        $existing = $dates === []
            ? collect()
            : CalendarEvent::query()->where(function ($query) use ($dates) {
                foreach ($dates as $date) {
                    $query->orWhereBetween('event_date', [$date, $date.' 23:59:59']);
                }
            })->orderBy('id')->when($locking, fn ($q) => $q->lockForUpdate())->get();
        $byDate = $existing->groupBy(fn ($event) => $event->event_date->toDateString());
        $sites = Establishment::query()->get(['id', 'name', 'state', 'city'])->keyBy('id');
        $counts = Employee::query()->leftJoin('sectors', 'employees.sector_id', '=', 'sectors.id')
            ->selectRaw('sectors.establishment_id, count(*) as total')->groupBy('sectors.establishment_id')
            ->pluck('total', 'establishment_id');

        // As apurações abertas são calculadas na leitura. O fingerprint já contém os eventos
        // aplicáveis. Agregamos só a abrangência, sem regravar conferências ou gerar abonos.
        $days = [];
        $blockedByClosed = false;
        $blockedByConflict = false;
        $changes = [];
        foreach ($events ?: [null] as $data) {
            $before = $source;
            if ($import) {
                $before = $byDate->get($data['event_date'], collect())->first(fn ($e) => $e->name === $data['name'] && $e->scope->value === $data['scope'] && $e->type->value === $data['type']);
            }
            $after = $data === null ? null : ($before ? clone $before : new CalendarEvent(['active' => true, 'requires_compensation' => false]));
            $after?->fill($data ?? []);
            $changed = ! $before || ! $after || $after->isDirty();
            $closed = false;
            $affected = [];
            foreach (['before' => $before, 'after' => $after] as $side => $event) {
                if (! $event) {
                    continue;
                }
                $date = $event->event_date->toDateString();
                $period = substr($date, 0, 7);
                $frozen = $periods->get($period)?->status === 'closed';
                $closed = $closed || $frozen;
                $days[$date] ??= [
                    'date' => $date,
                    'period' => $period,
                    'closed' => $frozen,
                    'links' => 0,
                    'overlap' => false,
                    'conflicts' => [],
                    'legacy_conflicts' => [],
                    'resolved_conflicts' => [],
                ];
                $days[$date][$side] = $this->describe($event, $sites);
                if (! $event->active || $frozen) {
                    continue;
                }
                $others = $byDate->get($date, collect())->reject(fn ($e) => $e->id === $before?->id || ! $e->active);
                foreach ($counts as $siteId => $total) {
                    $site = $sites->get($siteId) ?? $sites->first();
                    if ($this->calendar->isEventApplicableTo($event, $site)) {
                        $affected[$date][$siteId] = $total;
                        if ($others->contains(fn ($e) => $this->calendar->isEventApplicableTo($e, $site))) {
                            $days[$date]['overlap'] = true;
                        }
                    }
                }
                if ($side === 'after' && ! $before && $others->contains(fn ($e) => ! (clone $e)->fill($data)->isDirty())) {
                    $changed = false;
                }
            }
            if ($closed && ! $import) {
                $blockedByClosed = true;
            }
            if ($changed && ! $closed) {
                $changes[] = [$before, $after];
                foreach ($affected as $date => $totals) {
                    $days[$date]['links'] = array_sum($totals);
                }
            }
        }

        $allConflicts = [];
        $allLegacyConflicts = [];

        foreach ($dates as $date) {
            if (! isset($days[$date])) {
                continue;
            }

            $beforeActive = [];
            foreach ($byDate->get($date, collect()) as $persisted) {
                if ($persisted->active) {
                    $beforeActive[(string) $persisted->id] = $persisted;
                }
            }

            $afterActive = $beforeActive;
            $changedFunctionalKeys = [];
            foreach ($changes as $index => [$before, $after]) {
                if ($before !== null && $before->event_date->toDateString() === $date) {
                    unset($afterActive[(string) $before->id]);
                }
                if ($after !== null && $after->active && $after->event_date->toDateString() === $date) {
                    $key = $before !== null ? (string) $before->id : 'new:'.$index;
                    $afterActive[$key] = $after;
                    if ($before === null || ! $this->isDescriptiveOnlyChange($after)) {
                        $changedFunctionalKeys[$key] = true;
                    }
                }
            }

            $beforePairs = $this->conflictingPairs($beforeActive, $sites);
            $afterPairs = $this->conflictingPairs($afterActive, $sites);

            $blockingPairs = array_diff_key($afterPairs, $beforePairs);
            foreach (array_keys($changedFunctionalKeys) as $changedKey) {
                $beforeCount = $this->countPairsContaining($beforePairs, $changedKey);
                $afterPairsForKey = $this->filterPairsContaining($afterPairs, $changedKey);
                if ($afterPairsForKey !== [] && count($afterPairsForKey) >= $beforeCount) {
                    $blockingPairs += $afterPairsForKey;
                }
            }

            $legacyPairs = array_diff_key($afterPairs, $blockingPairs);
            $resolvedPairs = array_diff_key($beforePairs, $afterPairs);

            if ($blockingPairs !== []) {
                $blockedByConflict = true;
                $dayConflicts = array_values(array_map(fn (array $pair) => $pair['detail'], $blockingPairs));
                $days[$date]['conflicts'] = $dayConflicts;
                $allConflicts = array_merge($allConflicts, $dayConflicts);
            }

            if ($legacyPairs !== []) {
                $dayLegacy = array_values(array_map(fn (array $pair) => $pair['detail'], $legacyPairs));
                $days[$date]['legacy_conflicts'] = $dayLegacy;
                $allLegacyConflicts = array_merge($allLegacyConflicts, $dayLegacy);
            }

            if ($resolvedPairs !== []) {
                $days[$date]['resolved_conflicts'] = array_values(array_map(fn (array $pair) => $pair['detail'], $resolvedPairs));
            }
        }

        $blocked = $blockedByClosed || $blockedByConflict;
        if ($blocked) {
            $changes = [];
        }

        $impact = [
            'days' => array_values($days),
            'changes' => count($changes),
            'blocked' => $blocked,
            'blocked_by_closed' => $blockedByClosed,
            'blocked_by_conflict' => $blockedByConflict,
            'conflicts' => $allConflicts,
            'legacy_conflicts' => $allLegacyConflicts,
        ];
        $impact['token'] = hash('sha256', json_encode([$events, $id, $version, $import, $impact, $periods, $existing->map($this->version(...))], JSON_THROW_ON_ERROR));

        return [$impact, $changes];
    }

    /**
     * Identifica pares de eventos ativos com igual prioridade, abrangência coincidente
     * e expedientes incompatíveis segundo o resolvedor existente.
     *
     * @param  array<string, CalendarEvent>  $activeEvents
     * @param  Collection<int, Establishment>  $sites
     * @return array<string, array{
     *     keys: array{0: string, 1: string},
     *     events: array{0: CalendarEvent, 1: CalendarEvent},
     *     detail: array{date: string, scope: string, events: list<array{id: ?string, name: string, behavior: string}>, message: string}
     * }>
     */
    private function conflictingPairs(array $activeEvents, Collection $sites): array
    {
        $keys = array_keys($activeEvents);
        $total = count($keys);
        $pairs = [];

        for ($i = 0; $i < $total; $i++) {
            for ($j = $i + 1; $j < $total; $j++) {
                $keyA = $keys[$i];
                $keyB = $keys[$j];
                $eventA = $activeEvents[$keyA];
                $eventB = $activeEvents[$keyB];

                if (! $this->areConflicting($eventA, $eventB)) {
                    continue;
                }

                $pairKeys = [$keyA, $keyB];
                sort($pairKeys);
                $pairId = $pairKeys[0].'|'.$pairKeys[1];

                $date = $eventA->event_date->toDateString();
                $scopeLabel = $this->scopeLabel($eventA, $sites);
                $behaviorA = $this->behaviorLabel($eventA);
                $behaviorB = $this->behaviorLabel($eventB);

                $pairs[$pairId] = [
                    'keys' => [$pairKeys[0], $pairKeys[1]],
                    'events' => [$eventA, $eventB],
                    'detail' => [
                        'date' => $date,
                        'scope' => $scopeLabel,
                        'events' => [
                            ['id' => $eventA->id, 'name' => $eventA->name, 'behavior' => $behaviorA],
                            ['id' => $eventB->id, 'name' => $eventB->name, 'behavior' => $behaviorB],
                        ],
                        'message' => sprintf(
                            'Conflito em %s (%s): "%s" (%s) e "%s" (%s) possuem expedientes incompatíveis com a mesma abrangência.',
                            Carbon::parse($date)->format('d/m/Y'),
                            $scopeLabel,
                            $eventA->name,
                            $behaviorA,
                            $eventB->name,
                            $behaviorB,
                        ),
                    ],
                ];
            }
        }

        return $pairs;
    }

    private function areConflicting(CalendarEvent $first, CalendarEvent $second): bool
    {
        if (! $first->active || ! $second->active) {
            return false;
        }

        if ($first->event_date->toDateString() !== $second->event_date->toDateString()) {
            return false;
        }

        $priorityFirst = $this->calendar->eventScopePriority($first);
        $prioritySecond = $this->calendar->eventScopePriority($second);

        if ($priorityFirst <= 0 || $priorityFirst !== $prioritySecond) {
            return false;
        }

        [$hasProbe, $probe] = $this->probeEstablishmentFor($first);
        if (! $hasProbe) {
            return false;
        }

        if (! $this->calendar->isEventApplicableTo($first, $probe) || ! $this->calendar->isEventApplicableTo($second, $probe)) {
            return false;
        }

        return $this->hasIncompatibleWorkBehavior($first, $second, $probe);
    }

    /**
     * @return array{0: bool, 1: ?Establishment}
     */
    private function probeEstablishmentFor(CalendarEvent $event): array
    {
        return match ($event->scope) {
            CalendarEventScope::National => [true, null],
            CalendarEventScope::State => ! empty($event->state)
                ? [true, (new Establishment)->forceFill(['state' => $event->state])]
                : [false, null],
            CalendarEventScope::Municipal => (! empty($event->state) && ! empty($event->city))
                ? [true, (new Establishment)->forceFill(['state' => $event->state, 'city' => $event->city])]
                : [false, null],
            CalendarEventScope::Establishment => ! empty($event->establishment_id)
                ? [true, (new Establishment)->forceFill(['id' => (int) $event->establishment_id])]
                : [false, null],
            default => [false, null],
        };
    }

    private function hasIncompatibleWorkBehavior(CalendarEvent $first, CalendarEvent $second, ?Establishment $probe): bool
    {
        $date = $first->event_date->toDateString();
        $probes = [
            [1440, [['start' => '00:00', 'end' => '24:00']]],
            [0, []],
        ];

        foreach ([$first, $second] as $event) {
            if (! $event->all_day && $event->starts_at && $event->ends_at) {
                $start = substr((string) $event->starts_at, 0, 5);
                $end = substr((string) $event->ends_at, 0, 5);
                if ($end > $start) {
                    $probes[] = [
                        $this->minutesBetween($start, $end),
                        [['start' => $start, 'end' => $end]],
                    ];
                }
            }
        }

        $firstOrder = collect([$first, $second]);
        $secondOrder = collect([$second, $first]);

        foreach ($probes as [$minutes, $periods]) {
            $resolvedFirst = $this->calendar->resolveDay($date, $probe, $minutes, $periods, $firstOrder);
            $resolvedSecond = $this->calendar->resolveDay($date, $probe, $minutes, $periods, $secondOrder);

            if (
                $resolvedFirst->expectedWork !== $resolvedSecond->expectedWork
                || $resolvedFirst->expectedMinutes !== $resolvedSecond->expectedMinutes
                || $resolvedFirst->specialStart !== $resolvedSecond->specialStart
                || $resolvedFirst->specialEnd !== $resolvedSecond->specialEnd
            ) {
                return true;
            }
        }

        return false;
    }

    private function minutesBetween(string $start, string $end): int
    {
        $startParts = explode(':', $start);
        $endParts = explode(':', $end);
        $startMinutes = (int) $startParts[0] * 60 + (int) ($startParts[1] ?? 0);
        $endMinutes = (int) $endParts[0] * 60 + (int) ($endParts[1] ?? 0);

        return max(0, $endMinutes - $startMinutes);
    }

    private function isDescriptiveOnlyChange(CalendarEvent $after): bool
    {
        $dirty = array_keys($after->getDirty());

        return $dirty !== [] && array_diff($dirty, ['name', 'legal_reference', 'notes']) === [];
    }

    /**
     * @param  array<string, array{keys: array{0: string, 1: string}, events: array{0: CalendarEvent, 1: CalendarEvent}, detail: array<string, mixed>}>  $pairs
     */
    private function countPairsContaining(array $pairs, string $key): int
    {
        return count($this->filterPairsContaining($pairs, $key));
    }

    /**
     * @param  array<string, array{keys: array{0: string, 1: string}, events: array{0: CalendarEvent, 1: CalendarEvent}, detail: array<string, mixed>}>  $pairs
     * @return array<string, array{keys: array{0: string, 1: string}, events: array{0: CalendarEvent, 1: CalendarEvent}, detail: array<string, mixed>}>
     */
    private function filterPairsContaining(array $pairs, string $key): array
    {
        return array_filter(
            $pairs,
            fn (array $pair) => in_array($key, $pair['keys'], true)
        );
    }

    /** @param list<string> $dates */
    private function periods(array $dates, bool $locking): Collection
    {
        if ($dates === []) {
            return collect();
        }

        return ClosedPeriod::query()->where(function ($query) use ($dates) {
            foreach (array_unique(array_map(fn ($date) => substr($date, 0, 7), $dates)) as $period) {
                $query->orWhere(['year' => (int) substr($period, 0, 4), 'month' => (int) substr($period, 5)]);
            }
        })->orderBy('year')->orderBy('month')->when($locking, fn ($q) => $q->lockForUpdate())
            ->get(['year', 'month', 'status', 'snapshot_version'])->keyBy(fn ($p) => sprintf('%04d-%02d', $p->year, $p->month));
    }

    private function describe(CalendarEvent $event, Collection $sites): string
    {
        $scope = $sites->get($event->establishment_id)?->name ?? trim($event->city.' '.$event->state);
        $time = $event->all_day ? '' : ' · '.substr((string) $event->starts_at, 0, 5).'–'.substr((string) $event->ends_at, 0, 5);

        return $event->name.' · '.$event->type->label().' · '.$event->scope->label().' '.$scope.' · '.($event->active ? $event->work_behavior->label().$time : 'Inativo')
            .($event->requires_compensation ? ' · Com compensação' : '');
    }

    private function scopeLabel(CalendarEvent $event, Collection $sites): string
    {
        return match ($event->scope) {
            CalendarEventScope::National => 'Nacional',
            CalendarEventScope::State => 'Estadual ('.$event->state.')',
            CalendarEventScope::Municipal => 'Municipal ('.$event->city.'/'.$event->state.')',
            CalendarEventScope::Establishment => 'Estabelecimento ('.($sites->get($event->establishment_id)?->name ?? '#'.$event->establishment_id).')',
        };
    }

    private function behaviorLabel(CalendarEvent $event): string
    {
        if ($event->all_day) {
            return $event->work_behavior->label().' (dia inteiro)';
        }

        return sprintf(
            '%s (%s–%s)',
            $event->work_behavior->label(),
            substr((string) $event->starts_at, 0, 5),
            substr((string) $event->ends_at, 0, 5)
        );
    }

    private function auditData(?CalendarEvent $event): ?array
    {
        return $event ? $event->toSnapshotArray() + [
            'establishment_id' => $event->establishment_id,
            'active' => $event->active,
            'notes_hash' => hash('sha256', (string) $event->notes),
        ] : null;
    }
}
