<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\I18n\Week;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * How work flows through a project (BL-090): what was done in each of the last
 * twelve weeks, the middle number of days a task of a type took, from the day
 * it was made (lead) and from the first day somebody worked on it (cycle), how
 * many tasks stood in each stage at the end of each week, and each finished one.
 */
final class Flow
{
    private const int WEEKS = 12;

    /** More dots than this say nothing more; the newest are kept. */
    private const int DOTS = 500;

    public function __construct(private readonly TenantContext $tenant, private readonly IssueTypes $types) {}

    /** @return array{weeks: list<array{week: string, done: int}>, types: list<array{name: string, done: int, lead_days: float, cycle_days: float|null}>, stages: list<array{week: string, todo: int, in_progress: int, done: int}>, points: list<array{key: string, title: string, day: string, lead_days: float, cycle_days: float|null}>} */
    public function of(string $projectId): array
    {
        $zone = $this->tenant->current()->timezone;
        $first = Week::first(CarbonImmutable::now($zone)->startOfDay())->subWeeks(self::WEEKS - 1);
        $weeks = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $weeks[$first->addWeeks($i)->toDateString()] = 0;
        }

        $done = Issue::query()->where('project_id', $projectId)->where('status_category', 'done')->where('resolved_at', '>=', $first->utc())->get(['id', 'no', 'title', 'issue_type_id', 'created_at', 'resolved_at']);
        $started = [];
        foreach (IssueEvent::query()->whereIn('issue_id', $done->modelKeys())->where('field', 'status_category')->where('new_value', 'in_progress')->toBase()->groupBy('issue_id')->selectRaw('issue_id, min(occurred_at) as moment')->pluck('moment', 'issue_id') as $id => $moment) {
            $started[$id] = is_string($moment) ? CarbonImmutable::parse($moment, 'UTC')->getTimestamp() : null;
        }

        $key = WorkProject::query()->where('project_id', $projectId)->first()->key ?? '';
        $lead = $cycle = $count = $points = $weekOf = $names = [];
        foreach ($done as $issue) {
            $type = $this->types->find($issue->issue_type_id);
            // An epic is a heading over work, not work.
            $end = $issue->resolved_at;
            if ($end === null || $type === null || $type->level > 0) {
                continue;
            }
            $resolved = $end->getTimestamp();
            $day = $end->setTimezone($zone)->toDateString();
            // Hundreds are done on one day; its week is asked for once.
            $weeks[$weekOf[$day] ??= Week::first(CarbonImmutable::parse($day, $zone))->toDateString()]++;
            $name = $names[$type->id] ??= $this->types->name($type);
            $count[$name] = ($count[$name] ?? 0) + 1;
            $lead[$name][] = $days = ($resolved - $issue->created_at->getTimestamp()) / 86400;
            $worked = isset($started[$issue->id]) ? ($resolved - $started[$issue->id]) / 86400 : null;
            if ($worked !== null) {
                $cycle[$name][] = $worked;
            }
            $points[] = ['key' => "{$key}-{$issue->no}", 'title' => $issue->title, 'day' => $day, 'lead_days' => round($days, 1), 'cycle_days' => $worked === null ? null : round($worked, 1)];
        }
        ksort($count);
        usort($points, fn (array $a, array $b): int => [$a['day'], $a['key']] <=> [$b['day'], $b['key']]);

        return [
            'weeks' => array_map(fn (string $week, int $n): array => ['week' => $week, 'done' => $n], array_keys($weeks), array_values($weeks)),
            'types' => array_map(fn (string $name): array => [
                'name' => $name, 'done' => $count[$name], 'lead_days' => self::middle($lead[$name]) ?? 0.0, 'cycle_days' => self::middle($cycle[$name] ?? []),
            ], array_keys($count)),
            'stages' => $this->stages($projectId, $first),
            'points' => array_slice($points, -self::DOTS),
        ];
    }

    /**
     * Where every task of the project stood at the end of each week: where it stands now, or
     * where its first step after that week left from. A deleted task is in no week.
     *
     * @return list<array{week: string, todo: int, in_progress: int, done: int}>
     */
    private function stages(string $projectId, CarbonImmutable $first): array
    {
        // Moments as the database writes them: the same form for all, so they compare as text.
        $end = fn (CarbonImmutable $week): string => $week->addWeek()->subSecond()->utc()->toDateTimeString();
        // Plain rows: a project can have ten thousand tasks, and a model for each takes seconds (S-1768).
        $rows = fn (Builder $query): array => $query->get()->map(fn (object $row): array => array_filter((array) $row, is_string(...)))->all();
        $issues = $rows($this->types->ofLevels(Issue::query()->where('project_id', $projectId), -1, 0)->select(['id', 'status_category', 'created_at', 'updated_at'])->toBase());
        // A step changes the task as well: one that was not touched since the first week took none.
        $since = $first->utc()->toDateTimeString();
        $touched = array_column(array_filter($issues, fn (array $i): bool => ($i['updated_at'] ?? '') >= $since), 'id');
        $later = [];
        foreach (array_chunk($touched, 5000) as $ids) {
            foreach ($rows(IssueEvent::query()->whereIn('issue_id', $ids)->where('field', 'status_category')->where('occurred_at', '>', $end($first))->orderBy('occurred_at')->orderBy('id')->select(['issue_id', 'old_value', 'occurred_at'])->toBase()) as $event) {
                $later[$event['issue_id'] ?? ''][] = [$event['occurred_at'] ?? '', $event['old_value'] ?? ''];
            }
        }

        $stages = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $week = $first->addWeeks($i);
            $stages[] = ['week' => $week->toDateString(), 'todo' => 0, 'in_progress' => 0, 'done' => 0, 'until' => $end($week)];
        }
        $still = [];
        foreach ($issues as $issue) {
            $steps = $later[$issue['id'] ?? ''] ?? [];
            // Most tasks of a large project are older and did not move: the same in every week.
            if ($steps === [] && ($issue['created_at'] ?? '') <= $stages[0]['until']) {
                $still[$issue['status_category'] ?? ''] = ($still[$issue['status_category'] ?? ''] ?? 0) + 1;

                continue;
            }
            // Steps and weeks both go forward, so each step is looked at once.
            $next = 0;
            foreach ($stages as $i => ['until' => $until]) {
                if (($issue['created_at'] ?? '') > $until) {
                    continue;
                }
                while (isset($steps[$next]) && $steps[$next][0] <= $until) {
                    $next++;
                }
                $at = $steps[$next][1] ?? $issue['status_category'] ?? '';
                match ($at) {
                    'done' => $stages[$i]['done']++,
                    'in_progress' => $stages[$i]['in_progress']++,
                    default => $stages[$i]['todo']++,
                };
            }
        }

        return array_map(fn (array $s): array => ['week' => $s['week'], 'todo' => $s['todo'] + ($still['todo'] ?? 0), 'in_progress' => $s['in_progress'] + ($still['in_progress'] ?? 0), 'done' => $s['done'] + ($still['done'] ?? 0)], $stages);
    }

    /**
     * The median, to one place: a few very old tasks do not move it.
     *
     * @param  list<float>  $values
     */
    private static function middle(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $at = intdiv(count($values), 2);

        return round(count($values) % 2 === 1 ? $values[$at] : ($values[$at - 1] + $values[$at]) / 2, 1);
    }
}
