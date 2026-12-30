<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Work\Contracts\Figures;

/**
 * Counts work for sprints, releases, initiatives and goals alike (ADR-0014).
 *
 * @phpstan-import-type Sum from Figures
 * @phpstan-import-type Figure from Figures
 *
 * @phpstan-type Tally array{all: Sum, done: Sum, dates: array<string, int>}
 * @phpstan-type Moment array{project_id: string, points: string|null, size: string|null, minutes: int|null, category: string, days: list<string>, type: string, release: string|null, sprint: string|null, parent: string|null, exists: bool}
 */
final class Counting implements Figures
{
    private const array READ = ['id', 'project_id', 'issue_type_id', 'parent_id', 'release_id', 'sprint_id', 'points', 'size', 'estimate_minutes', 'status_category', 'start_date', 'due_date', 'deleted_at'];

    /** More ids than this in one question are too many for some databases. */
    private const int AT_ONCE = 1000;

    /** What of the history of a task changes a day. */
    private const array UNDONE = ['points', 'size', 'estimate_minutes', 'status_category', 'issue_type_id', 'release_id', 'sprint_id', 'parent_id', 'created', 'deleted', 'restored'];

    /** More days than this are no picture any more. */
    private const int DAYS = 400;

    /** More tasks than this are not rebuilt day by day. */
    private const int MOST = 5000;

    private const array NONE = ['count' => 0, 'tenths' => 0, 'minutes' => 0, 'sizes' => [], 'with_points' => 0, 'with_minutes' => 0];

    public function __construct(private readonly IssueTypes $types, private readonly TenantContext $tenant) {}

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
            foreach ($this->tasks(fn (Builder $q) => $q->whereIn('id', $ids)->orWhereIn('parent_id', $ids)) as $id => $task) {
                foreach ([...($wanted[$id] ?? []), ...($wanted[(string) $task['parent']] ?? [])] as $name) {
                    $states[$name][$id] = $task;
                }
            }
        }

        return array_map(self::figures(...), $states);
    }

    public function releases(array $releaseIds): array
    {
        $states = array_fill_keys($releaseIds, []);
        if ($releaseIds === []) {
            return $states;
        }
        $epics = self::moments($this->types->ofLevels(Issue::query()->whereIn('release_id', $releaseIds), 1));
        foreach ($this->tasks(fn (Builder $q) => $q->whereIn('release_id', $releaseIds)) as $id => $task) {
            $states[(string) $task['release']][$id] = $task;
        }
        foreach (array_chunk(array_keys($epics), self::AT_ONCE) as $ids) {
            foreach ($this->tasks(fn (Builder $q) => $q->whereNull('release_id')->whereIn('parent_id', $ids)) as $id => $task) {
                $states[(string) $epics[(string) $task['parent']]['release']][$id] = $task;
            }
        }

        return array_map(self::figures(...), $states);
    }

    public function finished(string $releaseId, CarbonImmutable $since): array
    {
        return self::figures($this->tasks(fn (Builder $q) => $q->where('status_category', 'done')->where('resolved_at', '>=', $since->utc())
            ->where(fn (Builder $in) => $in->where('release_id', $releaseId)->orWhere(fn (Builder $b) => $b->whereNull('release_id')->whereIn('parent_id', Issue::query()->where('release_id', $releaseId)->select('id'))))));
    }

    public function days(string $releaseId, CarbonImmutable $until, string $from): ?array
    {
        return $this->walk('release', $releaseId, $until, $from);
    }

    public function sprints(array $projectIds): array
    {
        $zone = $this->tenant->current()->timezone;
        $found = [];
        foreach ($projectIds as $project) {
            foreach (Sprint::query()->where('project_id', $project)->where('state', 'closed')->orderByDesc('completed_at')->orderByDesc('id')->limit(3)->get() as $sprint) {
                $done = $sprint->result['done'] ?? null;
                if ($done === null || $sprint->start_date === null || $sprint->completed_at === null) {
                    continue;
                }
                $start = CarbonImmutable::parse($sprint->start_date->toDateString(), 'UTC');
                // As long as it was planned, or longer when it was closed later.
                $planned = $sprint->end_date === null ? 0 : (int) $start->diffInDays(CarbonImmutable::parse($sprint->end_date->toDateString(), 'UTC')) + 1;
                $real = (int) $start->diffInDays(CarbonImmutable::parse($sprint->completed_at->setTimezone($zone)->toDateString(), 'UTC'));
                $found[$project][] = ['days' => max(1, $planned, $real), 'tenths' => (int) round($done['points'] * 10), 'count' => $done['count']];
            }
        }

        return $found;
    }

    /**
     * The same for a sprint. A task is in it itself, never through its epic.
     *
     * @return array<string, array<string, Figure>>|null
     */
    public function sprint(string $sprintId, CarbonImmutable $until, string $from): ?array
    {
        return $this->walk('sprint', $sprintId, $until, $from);
    }

    /**
     * Backwards from now: undoes what happened after the end of each day.
     *
     * @param  'release'|'sprint'  $place
     * @return array<string, array<string, Figure>>|null day => project => figure
     */
    private function walk(string $place, string $id, CarbonImmutable $until, string $from): ?array
    {
        $from = max($from, $until->subDays(self::DAYS - 1)->toDateString());
        $all = $this->everIn($place, $id);
        if (count($all) > self::MOST) {
            return null;
        }
        $levels = array_column($this->types->all(), 'level', 'id');
        $under = $sums = [];
        // What a task adds to the sums, or takes from them again.
        $weigh = function (string $of, int $sign) use (&$all, &$sums, $levels, $place, $id): void {
            $task = $all[$of];
            $epic = $place === 'release' ? $all[(string) $task['parent']] ?? null : null;
            $in = $task[$place] ?? ($epic !== null && ($levels[$epic['type']] ?? 0) === 1 ? $epic['release'] : null);
            if ($task['exists'] && $in === $id && ($levels[$task['type']] ?? 1) === 0) {
                self::weigh($sums, $task, $sign);
            }
        };
        foreach ($all as $of => $task) {
            $under[(string) $task['parent']][$of] = true;
            $weigh($of, 1);
        }

        $events = $this->since(array_keys($all), CarbonImmutable::parse($from, $until->getTimezone())->startOfDay());
        $days = [];
        $by = null;
        $next = 0;
        for ($day = $until; $day->toDateString() >= $from; $day = $day->subDay()) {
            $end = $day->endOfDay()->min($until)->utc()->format('Y-m-d H:i:s');
            for (; isset($events[$next]) && $events[$next]['at'] > $end; $next++) {
                $event = $events[$next];
                $of = $event['task'];
                // Only what an event touches is counted anew: the task, and the tasks of an epic that moves or becomes none.
                $touched = [$of, ...(in_array($event['field'], ['release_id', 'issue_type_id'], true) ? array_keys($under[$of] ?? []) : [])];
                foreach ($touched as $one) {
                    $weigh($one, -1);
                }
                unset($under[(string) $all[$of]['parent']][$of]);
                $all[$of] = self::undo($all[$of], $event['field'], $event['old']);
                $under[(string) $all[$of]['parent']][$of] = true;
                foreach ($touched as $one) {
                    $weigh($one, 1);
                }
                $by = null;
            }
            $days[$day->toDateString()] = $by ??= array_map(self::figure(...), $sums);
        }

        return array_reverse($days);
    }

    /**
     * Whoever is in it now or was in it once, itself or through its epic; also what was deleted since. One more than
     * can be rebuilt is enough to know that there are too many.
     *
     * @param  'release'|'sprint'  $place
     * @return array<string, Moment>
     */
    private function everIn(string $place, string $id): array
    {
        $all = self::everUnder("{$place}_id", [$id]);
        if ($place === 'sprint' || count($all) > self::MOST) {
            return $all;
        }
        $levels = array_column($this->types->all(), 'level', 'id');
        $epics = array_filter($all, fn (array $m): bool => ($levels[$m['type']] ?? 0) === 1);
        foreach (array_chunk(array_keys($all), self::AT_ONCE) as $ids) {
            // What was an epic once had tasks as well.
            $epics += array_intersect_key($all, array_flip(Lists::strings(IssueEvent::query()->whereIn('issue_id', $ids)->where('field', 'issue_type_id')->pluck('issue_id'))));
        }
        foreach (array_chunk(array_keys($epics), self::AT_ONCE) as $ids) {
            $all += self::everUnder('parent_id', $ids);
        }

        return $all;
    }

    /**
     * What is there now, and what the history knows of. Two questions: with "or" between them no index helps, and every
     * task of the company is read.
     *
     * @param  list<string>  $ids
     * @return array<string, Moment>
     */
    private static function everUnder(string $field, array $ids): array
    {
        $all = self::moments(Issue::query()->withTrashed()->whereIn($field, $ids)->limit(self::MOST + 1));
        $moved = Lists::strings(IssueEvent::query()->where('field', $field)->where(fn (Builder $q) => $q->whereIn('old_value', $ids)->orWhereIn('new_value', $ids))->distinct()->pluck('issue_id'));
        foreach (array_chunk(array_values(array_diff($moved, array_keys($all))), self::AT_ONCE) as $some) {
            $all += self::moments(Issue::query()->withTrashed()->whereIn('id', $some));
        }

        return $all;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, task: string, field: string, old: string|null, at: string}> what changed the work or its place since then, the last first
     */
    private function since(array $ids, CarbonImmutable $from): array
    {
        $events = [];
        foreach (array_chunk($ids, self::AT_ONCE) as $some) {
            foreach (IssueEvent::query()->whereIn('issue_id', $some)->whereIn('field', self::UNDONE)->where('occurred_at', '>=', $from->utc())->toBase()->get(['id', 'issue_id', 'field', 'old_value', 'occurred_at']) as $row) {
                $r = self::texts($row);
                $events[] = ['id' => (string) $r['id'], 'task' => (string) $r['issue_id'], 'field' => (string) $r['field'], 'old' => $r['old_value'], 'at' => substr((string) $r['occurred_at'], 0, 19)];
            }
        }
        usort($events, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return $events;
    }

    /**
     * @param  Moment  $m
     * @return Moment as it was before the event
     */
    private static function undo(array $m, string $field, ?string $old): array
    {
        return match ($field) {
            'points' => [...$m, 'points' => $old],
            'size' => [...$m, 'size' => $old],
            'estimate_minutes' => [...$m, 'minutes' => $old === null ? null : (int) $old],
            'status_category' => [...$m, 'category' => (string) $old],
            'issue_type_id' => [...$m, 'type' => (string) $old],
            'release_id' => [...$m, 'release' => $old],
            'sprint_id' => [...$m, 'sprint' => $old],
            'parent_id' => [...$m, 'parent' => $old],
            // Before it was deleted it was there; before it was made or brought back it was not.
            'deleted' => [...$m, 'exists' => true],
            default => [...$m, 'exists' => false],
        };
    }

    /**
     * @param  \Closure(Builder<Issue>): mixed  $which
     * @return array<string, Moment> tasks that count: no epics, no sub-tasks
     */
    private function tasks(\Closure $which): array
    {
        return self::moments($this->types->ofLevels(Issue::query()->where($which), 0));
    }

    /**
     * Plain rows: a plan counts thousands of tasks on each visit, and a model for each takes ten times as long.
     *
     * @param  Builder<Issue>  $query
     * @return array<string, Moment>
     */
    private static function moments(Builder $query): array
    {
        $found = [];
        foreach ($query->toBase()->get(self::READ) as $row) {
            $r = self::texts($row);
            $found[(string) $r['id']] = [
                'project_id' => (string) $r['project_id'], 'points' => $r['points'], 'size' => $r['size'], 'minutes' => $r['estimate_minutes'] === null ? null : (int) $r['estimate_minutes'], 'category' => (string) $r['status_category'],
                // Some databases give a day with a time of 0:00.
                'days' => array_map(fn (string $day): string => substr($day, 0, 10), array_values(array_filter([$r['start_date'], $r['due_date']]))),
                'type' => (string) $r['issue_type_id'], 'release' => $r['release_id'], 'sprint' => $r['sprint_id'], 'parent' => $r['parent_id'], 'exists' => $r['deleted_at'] === null,
            ];
        }

        return $found;
    }

    /** @return array<array-key, string|null> */
    private static function texts(object $row): array
    {
        return array_map(fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null, (array) $row);
    }

    /**
     * @param  array<string, Moment>  $states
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
     * @param  Moment  $s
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
     * @param  Moment  $s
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
