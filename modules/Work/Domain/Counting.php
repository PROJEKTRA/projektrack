<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Work\Contracts\Figures;

/**
 * Counts work for sprints, releases, initiatives and goals alike (ADR-0014).
 *
 * @phpstan-import-type Sum from Figures
 * @phpstan-import-type Figure from Figures
 *
 * @phpstan-type State array{project_id: string, points: string|null, size: string|null, minutes: int|null, category: string, days: list<string>}
 * @phpstan-type Tally array{all: Sum, done: Sum, dates: array<string, int>}
 * @phpstan-type Moment array{project_id: string, points: string|null, size: string|null, minutes: int|null, category: string, days: list<string>, release: string|null, parent: string|null, exists: bool}
 */
final class Counting implements Figures
{
    private const array READ = ['id', 'project_id', 'issue_type_id', 'parent_id', 'release_id', 'points', 'size', 'estimate_minutes', 'status_category', 'start_date', 'due_date'];

    /** More ids than this in one question are too many for some databases. */
    private const int AT_ONCE = 1000;

    /** What of the history of a task changes a day. */
    private const array UNDONE = ['points', 'size', 'estimate_minutes', 'status_category', 'release_id', 'parent_id', 'created', 'deleted', 'restored'];

    /** More days than this are no picture any more. */
    private const int DAYS = 400;

    /** More tasks than this are not rebuilt day by day. */
    private const int MOST = 5000;

    private const array NONE = ['count' => 0, 'tenths' => 0, 'minutes' => 0, 'sizes' => [], 'with_points' => 0, 'with_minutes' => 0];

    public function __construct(private readonly IssueTypes $types) {}

    public function of(array $sets): array
    {
        $wanted = [];
        foreach ($sets as $name => $ids) {
            foreach ($ids as $id) {
                $wanted[$id][] = $name;
            }
        }
        $states = array_fill_keys(array_keys($sets), []);
        foreach (array_chunk(array_keys($wanted), self::AT_ONCE) as $ids) {
            foreach ($this->tasks(fn (Builder $q) => $q->whereIn('id', $ids)->orWhereIn('parent_id', $ids)) as $task) {
                foreach ([...($wanted[$task->id] ?? []), ...($wanted[(string) $task->parent_id] ?? [])] as $name) {
                    $states[$name][$task->id] = self::state($task);
                }
            }
        }

        return array_map(self::figures(...), $states);
    }

    public function releases(array $releaseIds): array
    {
        $states = array_fill_keys($releaseIds, []);
        $epics = [];
        foreach ($this->types->ofLevels(Issue::query()->whereIn('release_id', $releaseIds), 1)->get(['id', 'release_id']) as $epic) {
            $epics[$epic->id] = (string) $epic->release_id;
        }
        foreach ($this->tasks(fn (Builder $q) => $q->whereIn('release_id', $releaseIds)) as $task) {
            $states[(string) $task->release_id][$task->id] = self::state($task);
        }
        foreach (array_chunk(array_keys($epics), self::AT_ONCE) as $ids) {
            foreach ($this->tasks(fn (Builder $q) => $q->whereNull('release_id')->whereIn('parent_id', $ids)) as $task) {
                $states[$epics[(string) $task->parent_id]][$task->id] = self::state($task);
            }
        }

        return array_map(self::figures(...), $states);
    }

    public function days(string $releaseId, CarbonImmutable $until, string $from): ?array
    {
        $from = max($from, $until->subDays(self::DAYS - 1)->toDateString());
        $release = fn (string $field, array $ids) => IssueEvent::query()->select('issue_id')->where('field', $field)->where(fn (Builder $q) => $q->whereIn('old_value', $ids)->orWhereIn('new_value', $ids));
        // Whoever is in it now or was in it once, itself or through its epic; also what was deleted since.
        $epics = [];
        foreach ($this->types->ofLevels(Issue::query()->withTrashed()->where(fn (Builder $q) => $q->where('release_id', $releaseId)->orWhereIn('id', $release('release_id', [$releaseId]))), 1)->get([...self::READ, 'deleted_at']) as $epic) {
            $epics[$epic->id] = self::moment($epic);
        }
        $parents = array_map(strval(...), array_keys($epics));
        $found = $this->types->ofLevels(Issue::query()->withTrashed()->where(fn (Builder $q) => $q->where('release_id', $releaseId)->orWhereIn('parent_id', $parents)->orWhereIn('id', $release('release_id', [$releaseId]))->orWhereIn('id', $release('parent_id', $parents))), 0);
        if ((clone $found)->count() > self::MOST) {
            return null;
        }
        $tasks = $under = $sums = [];
        // What a task adds to the sums, or takes from them again.
        $weigh = function (array $task, int $sign) use (&$epics, &$sums, $releaseId): void {
            /** @var Moment $task */
            if ($task['exists'] && ($task['release'] ?? $epics[(string) $task['parent']]['release'] ?? null) === $releaseId) {
                self::weigh($sums, $task, $sign);
            }
        };
        foreach ($found->get([...self::READ, 'deleted_at']) as $task) {
            $tasks[$task->id] = self::moment($task);
            $under[(string) $task->parent_id][$task->id] = true;
            $weigh($tasks[$task->id], 1);
        }

        $events = $this->since([...$parents, ...array_map(strval(...), array_keys($tasks))], CarbonImmutable::parse($from, $until->getTimezone())->startOfDay());
        $days = [];
        $by = null;
        $next = 0;
        // Backwards from now: undo what happened after the end of each day.
        for ($day = $until; $day->toDateString() >= $from; $day = $day->subDay()) {
            $end = $day->endOfDay()->min($until);
            for (; isset($events[$next]) && $events[$next]->occurred_at->gt($end); $next++) {
                $event = $events[$next];
                $id = $event->issue_id;
                // Only what an event touches is counted anew: the task, or the tasks of the epic.
                $touched = isset($epics[$id]) ? array_keys($under[$id] ?? []) : [$id];
                foreach ($touched as $one) {
                    $weigh($tasks[$one], -1);
                }
                if (isset($epics[$id])) {
                    $epics[$id] = self::undo($epics[$id], $event);
                } else {
                    unset($under[(string) $tasks[$id]['parent']][$id]);
                    $tasks[$id] = self::undo($tasks[$id], $event);
                    $under[(string) $tasks[$id]['parent']][$id] = true;
                }
                foreach ($touched as $one) {
                    $weigh($tasks[$one], 1);
                }
                $by = null;
            }
            $by ??= array_map(self::figure(...), $sums);
            $days[$day->toDateString()] = $by;
        }

        return array_reverse($days);
    }

    /**
     * @param  list<string>  $ids
     * @return list<IssueEvent> what changed the work or its place since then, the last first
     */
    private function since(array $ids, CarbonImmutable $from): array
    {
        $events = [];
        foreach (array_chunk($ids, self::AT_ONCE) as $some) {
            $events = [...$events, ...array_values(IssueEvent::query()->whereIn('issue_id', $some)->whereIn('field', self::UNDONE)->where('occurred_at', '>=', $from->utc())->get(['id', 'issue_id', 'field', 'old_value', 'occurred_at'])->all())];
        }
        usort($events, fn (IssueEvent $a, IssueEvent $b): int => [$b->occurred_at->getTimestamp(), $b->id] <=> [$a->occurred_at->getTimestamp(), $a->id]);

        return $events;
    }

    /** @return Moment */
    private static function moment(Issue $issue): array
    {
        return [...self::state($issue), 'release' => $issue->release_id, 'parent' => $issue->parent_id, 'exists' => $issue->deleted_at === null];
    }

    /**
     * @param  Moment  $m
     * @return Moment as it was before the event
     */
    private static function undo(array $m, IssueEvent $event): array
    {
        $old = $event->old_value;

        return match ($event->field) {
            'points' => [...$m, 'points' => $old],
            'size' => [...$m, 'size' => $old],
            'estimate_minutes' => [...$m, 'minutes' => $old === null ? null : (int) $old],
            'status_category' => [...$m, 'category' => (string) $old],
            'release_id' => [...$m, 'release' => $old],
            'parent_id' => [...$m, 'parent' => $old],
            // Before it was deleted it was there; before it was made or brought back it was not.
            'deleted' => [...$m, 'exists' => true],
            default => [...$m, 'exists' => false],
        };
    }

    /**
     * @param  \Closure(Builder<Issue>): mixed  $which
     * @return iterable<Issue> tasks that count: no epics, no sub-tasks
     */
    private function tasks(\Closure $which): iterable
    {
        return $this->types->ofLevels(Issue::query()->where($which), 0)->get(self::READ);
    }

    /** @return State */
    private static function state(Issue $task): array
    {
        return ['project_id' => $task->project_id, 'points' => $task->points, 'size' => $task->size, 'minutes' => $task->estimate_minutes, 'category' => $task->status_category, 'days' => array_values(array_filter([$task->start_date?->toDateString(), $task->due_date?->toDateString()]))];
    }

    /**
     * @param  array<array-key, State>  $states
     * @return array<string, Figure> by project
     */
    private static function figures(array $states): array
    {
        $sums = [];
        foreach ($states as $s) {
            self::weigh($sums, $s, 1);
        }

        return array_map(self::figure(...), $sums);
    }

    /**
     * @param  array<string, Tally>  $sums  by project; one without a task leaves
     * @param  State  $s
     * @param  int  $sign  1 puts the task in, -1 takes it out
     */
    private static function weigh(array &$sums, array $s, int $sign): void
    {
        $sum = $sums[$s['project_id']] ?? ['all' => self::NONE, 'done' => self::NONE, 'dates' => []];
        $sum['all'] = self::add($sum['all'], $s, $sign);
        if ($s['category'] === 'done') {
            $sum['done'] = self::add($sum['done'], $s, $sign);
        }
        foreach ($s['days'] as $day) {
            $sum['dates'] = self::number($sum['dates'], $day, $sign);
        }
        $sums[$s['project_id']] = $sum;
        if ($sum['all']['count'] === 0) {
            unset($sums[$s['project_id']]);
        }
    }

    /**
     * @param  Tally  $sum
     * @return Figure
     */
    private static function figure(array $sum): array
    {
        $dates = array_keys($sum['dates']);

        return ['all' => $sum['all'], 'done' => $sum['done'], 'first' => $dates === [] ? null : min($dates), 'last' => $dates === [] ? null : max($dates)];
    }

    /**
     * @param  Sum  $sum
     * @param  State  $s
     * @return Sum
     */
    private static function add(array $sum, array $s, int $sign): array
    {
        return [
            'count' => $sum['count'] + $sign, 'tenths' => $sum['tenths'] + $sign * self::tenths($s['points']), 'minutes' => $sum['minutes'] + $sign * ($s['minutes'] ?? 0),
            'sizes' => $s['size'] === null ? $sum['sizes'] : self::number($sum['sizes'], $s['size'], $sign),
            'with_points' => $sum['with_points'] + ($s['points'] === null ? 0 : $sign), 'with_minutes' => $sum['with_minutes'] + ($s['minutes'] === null ? 0 : $sign),
        ];
    }

    /**
     * @param  array<string, int>  $of
     * @return array<string, int> without what is there no more
     */
    private static function number(array $of, string $what, int $sign): array
    {
        $of[$what] = ($of[$what] ?? 0) + $sign;
        if ($of[$what] === 0) {
            unset($of[$what]);
        }

        return $of;
    }

    /** "2.5" is 25; there is one decimal place and never a sign. */
    public static function tenths(?string $points): int
    {
        [$whole, $part] = [...explode('.', (string) $points, 2), ''];

        return (int) $whole * 10 + (int) substr($part.'0', 0, 1);
    }
}
