<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\I18n\Week;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * How work flows through a project (BL-090): what was done in each of the last
 * twelve weeks, and the middle number of days a task of a type took, from the
 * day it was made (lead) and from the first day somebody worked on it (cycle).
 */
final class Flow
{
    private const int WEEKS = 12;

    public function __construct(private readonly TenantContext $tenant, private readonly IssueTypes $types) {}

    /** @return array{weeks: list<array{week: string, done: int}>, types: list<array{name: string, done: int, lead_days: float, cycle_days: float|null}>} */
    public function of(string $projectId): array
    {
        $zone = $this->tenant->current()->timezone;
        $first = Week::first(CarbonImmutable::now($zone)->startOfDay())->subWeeks(self::WEEKS - 1);
        $weeks = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $weeks[$first->addWeeks($i)->toDateString()] = 0;
        }

        $done = Issue::query()->where('project_id', $projectId)->where('status_category', 'done')->where('resolved_at', '>=', $first->utc())->get(['id', 'issue_type_id', 'created_at', 'resolved_at']);
        $started = [];
        foreach (IssueEvent::query()->whereIn('issue_id', $done->modelKeys())->where('field', 'status_category')->where('new_value', 'in_progress')->orderBy('occurred_at')->get() as $event) {
            $started[$event->issue_id] ??= $event->occurred_at;
        }

        $lead = $cycle = $count = [];
        foreach ($done as $issue) {
            $type = $this->types->find($issue->issue_type_id);
            // An epic is a heading over work, not work.
            if ($issue->resolved_at === null || $type === null || $type->level > 0) {
                continue;
            }
            $weeks[Week::first(CarbonImmutable::instance($issue->resolved_at)->setTimezone($zone)->startOfDay())->toDateString()]++;
            $name = $this->types->name($type);
            $count[$name] = ($count[$name] ?? 0) + 1;
            $lead[$name][] = $issue->created_at->diffInSeconds($issue->resolved_at) / 86400;
            if (isset($started[$issue->id])) {
                $cycle[$name][] = $started[$issue->id]->diffInSeconds($issue->resolved_at) / 86400;
            }
        }
        ksort($count);

        return [
            'weeks' => array_map(fn (string $week, int $n): array => ['week' => $week, 'done' => $n], array_keys($weeks), array_values($weeks)),
            'types' => array_map(fn (string $name): array => [
                'name' => $name, 'done' => $count[$name], 'lead_days' => self::middle($lead[$name]) ?? 0.0, 'cycle_days' => self::middle($cycle[$name] ?? []),
            ], array_keys($count)),
        ];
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
