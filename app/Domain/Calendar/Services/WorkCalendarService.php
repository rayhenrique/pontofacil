<?php

namespace App\Domain\Calendar\Services;

use App\Domain\Calendar\DTOs\ResolvedCalendarDay;
use App\Enums\CalendarEventScope;
use App\Enums\CalendarEventType;
use App\Enums\WorkBehavior;
use App\Models\CalendarEvent;
use App\Models\Establishment;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * 20.18.8 — Serviço de resolução do calendário laboral.
 *
 * Consulta os CalendarEvents ativos e resolve, para um dia e estabelecimento,
 * qual é o impacto real sobre a jornada esperada do trabalhador.
 *
 * Fluxo: Employee → Establishment → Date → WorkCalendarService → WorkSchedule → CalculatedJourney
 */
class WorkCalendarService
{
    /**
     * Resolve o calendário laboral para um dia específico.
     *
     * @param  int  $originalScheduledMinutes  Minutos da escala normal (WorkSchedule) para o dia
     * @param  array<int, array<string, mixed>>  $expectedPeriods
     */
    public function resolveDay(
        CarbonInterface|string $date,
        ?Establishment $establishment,
        int $originalScheduledMinutes = 0,
        array $expectedPeriods = [],
        ?Collection $prefetchedEvents = null,
    ): ResolvedCalendarDay {
        $dateStr = $date instanceof CarbonInterface ? $date->format('Y-m-d') : $date;
        $normalizedPeriods = $this->normalizePeriods($expectedPeriods);
        $hasOvernightPeriods = $this->hasOvernightSegments($normalizedPeriods);

        // 20.18.7 — Buscar eventos aplicáveis por hierarquia territorial
        $events = $this->resolveEventsForDate($dateStr, $establishment, $prefetchedEvents);

        if ($events->isEmpty() && ! $hasOvernightPeriods) {
            return new ResolvedCalendarDay(
                date: $dateStr,
                isHoliday: false,
                isOptionalDay: false,
                expectedWork: $originalScheduledMinutes > 0,
                expectedMinutes: $originalScheduledMinutes,
                specialStart: null,
                specialEnd: null,
                requiresCompensation: false,
                appliedEvents: [],
            );
        }

        // Determinar estado global do dia a partir de todos os eventos aplicáveis.
        // O evento mais específico (maior prioridade de escopo) governa o work_behavior.
        $dominantEvent = $events->first();
        $isHoliday = $events->contains(fn (CalendarEvent $e) => $e->type === CalendarEventType::Holiday);
        $isOptionalDay = $events->contains(fn (CalendarEvent $e) => $e->type === CalendarEventType::OptionalDay);
        $requiresCompensation = $events->contains(fn (CalendarEvent $e) => $e->requires_compensation);
        $appliedEvents = $events->all();

        // Resolver minutos esperados e períodos especiais
        $expectedMinutes = $originalScheduledMinutes;
        $specialStart = null;
        $specialEnd = null;
        $expectedWork = $originalScheduledMinutes > 0;
        $activeSegments = $normalizedPeriods;
        $totalPeriodMinutes = $this->sumSegments($normalizedPeriods);
        $segmentsModified = false;
        $isReducedWorkday = false;
        $allDaySuspended = false;

        if ($dominantEvent !== null) {
            $behavior = $dominantEvent->work_behavior;

            if ($behavior->suspendsWork()) {
                // 20.18.9, 20.18.11, 20.18.12 — Jornada zerada
                if ($dominantEvent->all_day) {
                    $allDaySuspended = true;
                    $activeSegments = [];
                    $expectedMinutes = 0;
                    $expectedWork = false;
                } else {
                    // 20.18.6 — Evento parcial: suspende apenas o intervalo especificado
                    $specialStart = $dominantEvent->starts_at ? substr((string) $dominantEvent->starts_at, 0, 5) : null;
                    $specialEnd = $dominantEvent->ends_at ? substr((string) $dominantEvent->ends_at, 0, 5) : null;

                    if ($specialStart && $specialEnd) {
                        [$sStart, $sEnd] = $this->normalizeInterval($specialStart, $specialEnd);
                        if ($normalizedPeriods !== []) {
                            $activeSegments = $this->subtractWindow($activeSegments, $sStart, $sEnd);
                            $segmentsModified = true;
                        } else {
                            $suspendedMinutes = max(0, $sEnd - $sStart);
                            $expectedMinutes = max(0, $originalScheduledMinutes - $suspendedMinutes);
                        }
                    }
                    $expectedWork = $expectedMinutes > 0;
                }
            } elseif ($behavior === WorkBehavior::ReducedWorkday) {
                // 20.18.6 — Expediente reduzido com horários configurados
                $isReducedWorkday = true;
                if (! $dominantEvent->all_day && $dominantEvent->starts_at && $dominantEvent->ends_at) {
                    $specialStart = substr((string) $dominantEvent->starts_at, 0, 5);
                    $specialEnd = substr((string) $dominantEvent->ends_at, 0, 5);
                    [$wStart, $wEnd] = $this->normalizeInterval($specialStart, $specialEnd);

                    if ($normalizedPeriods !== []) {
                        $activeSegments = $this->intersectWindow($activeSegments, $wStart, $wEnd);
                        $segmentsModified = true;
                    } else {
                        $expectedMinutes = max(0, $wEnd - $wStart);
                    }
                }
                $expectedWork = $expectedMinutes > 0;
            }
        }

        // Jornadas que atravessam a meia-noite: aplicar suspensão parcial da madrugada do dia seguinte
        // somente quando houver sobreposição real com a parcela pós-meia-noite da jornada.
        if (! $allDaySuspended && $hasOvernightPeriods && $this->hasOvernightSegments($activeSegments)) {
            $nextDateStr = Carbon::parse($dateStr)->addDay()->format('Y-m-d');
            $nextEvents = $this->resolveEventsForDate($nextDateStr, $establishment, $prefetchedEvents);
            $nextDominant = $nextEvents->first();

            if (
                $nextDominant !== null
                && $nextDominant->work_behavior->suspendsWork()
                && ! $nextDominant->all_day
                && $nextDominant->starts_at
                && $nextDominant->ends_at
            ) {
                $nextStartStr = substr((string) $nextDominant->starts_at, 0, 5);
                $nextEndStr = substr((string) $nextDominant->ends_at, 0, 5);
                [$nStart, $nEnd] = $this->normalizeInterval($nextStartStr, $nextEndStr);
                $shiftedStart = $nStart + 1440;
                $shiftedEnd = $nEnd + 1440;

                if ($this->overlapMinutes($activeSegments, $shiftedStart, $shiftedEnd) > 0) {
                    $activeSegments = $this->subtractWindow($activeSegments, $shiftedStart, $shiftedEnd);
                    $segmentsModified = true;
                    $appliedEvents[] = $nextDominant;
                    $requiresCompensation = $requiresCompensation || (bool) $nextDominant->requires_compensation;
                    if ($specialStart === null) {
                        $specialStart = $nextStartStr;
                        $specialEnd = $nextEndStr;
                    }
                }
            }
        }

        if (! $allDaySuspended && $segmentsModified && $normalizedPeriods !== []) {
            $remainingSegmentMinutes = $this->sumSegments($activeSegments);
            if ($originalScheduledMinutes <= 0) {
                $expectedMinutes = 0;
            } elseif ($isReducedWorkday) {
                $expectedMinutes = min($originalScheduledMinutes, $remainingSegmentMinutes);
            } elseif ($totalPeriodMinutes > $originalScheduledMinutes) {
                $removedMinutes = max(0, $totalPeriodMinutes - $remainingSegmentMinutes);
                $expectedMinutes = max(0, $originalScheduledMinutes - $removedMinutes);
            } else {
                $expectedMinutes = $remainingSegmentMinutes;
            }
            $expectedWork = $expectedMinutes > 0;
        }

        return new ResolvedCalendarDay(
            date: $dateStr,
            isHoliday: $isHoliday,
            isOptionalDay: $isOptionalDay,
            expectedWork: $expectedWork,
            expectedMinutes: $expectedMinutes,
            specialStart: $specialStart,
            specialEnd: $specialEnd,
            requiresCompensation: $requiresCompensation,
            appliedEvents: $appliedEvents,
        );
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    private function resolveEventsForDate(
        string $dateStr,
        ?Establishment $establishment,
        ?Collection $prefetchedEvents,
    ): Collection {
        if ($prefetchedEvents !== null) {
            return $prefetchedEvents->filter(function (CalendarEvent $e) use ($dateStr, $establishment) {
                if (isset($e->active) && ! $e->active) {
                    return false;
                }

                $evDate = $e->event_date instanceof CarbonInterface
                    ? $e->event_date->format('Y-m-d')
                    : substr((string) $e->event_date, 0, 10);

                if ($evDate !== $dateStr) {
                    return false;
                }

                return $this->isEventApplicableTo($e, $establishment);
            })->sortByDesc(fn (CalendarEvent $e) => $this->eventScopePriority($e))->values();
        }

        return CalendarEvent::forDate($dateStr, $establishment)
            ->orderByRaw("CASE scope
                WHEN 'establishment' THEN 4
                WHEN 'municipal' THEN 3
                WHEN 'state' THEN 2
                WHEN 'national' THEN 1
                ELSE 0
            END DESC")
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * @param  array<int, array<string, mixed>>  $expectedPeriods
     * @return list<array{0: int, 1: int}>
     */
    private function normalizePeriods(array $expectedPeriods): array
    {
        $segments = [];
        foreach ($expectedPeriods as $period) {
            $pStart = substr((string) ($period['start'] ?? ''), 0, 5);
            $pEnd = substr((string) ($period['end'] ?? ''), 0, 5);
            if ($pStart === '' || $pEnd === '') {
                continue;
            }
            $segments[] = $this->normalizeInterval($pStart, $pEnd);
        }

        return $segments;
    }

    /**
     * Converte um intervalo HH:MM–HH:MM em minutos na linha do tempo do dia,
     * normalizando viradas de meia-noite (fim <= início → +1440 min).
     *
     * @return array{0: int, 1: int}
     */
    private function normalizeInterval(string $start, string $end): array
    {
        $startMin = $this->toMinutes($start);
        $endMin = $this->toMinutes($end);

        if ($endMin <= $startMin) {
            $endMin += 1440;
        }

        return [$startMin, $endMin];
    }

    private function toMinutes(string $time): int
    {
        $parts = explode(':', $time);

        return ((int) $parts[0]) * 60 + (int) ($parts[1] ?? 0);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     */
    private function hasOvernightSegments(array $segments): bool
    {
        foreach ($segments as [, $end]) {
            if ($end > 1440) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     */
    private function sumSegments(array $segments): int
    {
        $total = 0;
        foreach ($segments as [$start, $end]) {
            $total += max(0, $end - $start);
        }

        return $total;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     */
    private function overlapMinutes(array $segments, int $winStart, int $winEnd): int
    {
        $overlap = 0;
        foreach ($segments as [$start, $end]) {
            $interStart = max($start, $winStart);
            $interEnd = min($end, $winEnd);
            if ($interEnd > $interStart) {
                $overlap += ($interEnd - $interStart);
            }
        }

        return $overlap;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    private function subtractWindow(array $segments, int $cutStart, int $cutEnd): array
    {
        if ($cutEnd <= $cutStart) {
            return $segments;
        }

        $remaining = [];
        foreach ($segments as [$start, $end]) {
            if ($end <= $cutStart || $start >= $cutEnd) {
                $remaining[] = [$start, $end];

                continue;
            }
            if ($start < $cutStart) {
                $remaining[] = [$start, $cutStart];
            }
            if ($end > $cutEnd) {
                $remaining[] = [$cutEnd, $end];
            }
        }

        return $remaining;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    private function intersectWindow(array $segments, int $winStart, int $winEnd): array
    {
        if ($winEnd <= $winStart) {
            return [];
        }

        $clipped = [];
        foreach ($segments as [$start, $end]) {
            $interStart = max($start, $winStart);
            $interEnd = min($end, $winEnd);
            if ($interEnd > $interStart) {
                $clipped[] = [$interStart, $interEnd];
            }
        }

        return $clipped;
    }

    /**
     * Verifica se o evento se aplica ao estabelecimento respeitando hierarquia territorial.
     */
    public function isEventApplicableTo(CalendarEvent $event, ?Establishment $establishment): bool
    {
        if (isset($event->active) && ! $event->active) {
            return false;
        }

        if ($event->scope === CalendarEventScope::National) {
            return true;
        }

        if ($establishment === null) {
            return false;
        }

        if ($event->scope === CalendarEventScope::State) {
            return ! empty($establishment->state) && $event->state === $establishment->state;
        }

        if ($event->scope === CalendarEventScope::Municipal) {
            return ! empty($establishment->state) && ! empty($establishment->city)
                && $event->state === $establishment->state
                && $event->city === $establishment->city;
        }

        if ($event->scope === CalendarEventScope::Establishment) {
            return (int) $event->establishment_id === (int) $establishment->id;
        }

        return false;
    }

    /**
     * Prioridade para resolução hierárquica (maior = mais específico).
     */
    public function eventScopePriority(CalendarEvent $event): int
    {
        return match ($event->scope) {
            CalendarEventScope::Establishment => 4,
            CalendarEventScope::Municipal => 3,
            CalendarEventScope::State => 2,
            CalendarEventScope::National => 1,
            default => 0,
        };
    }
}
