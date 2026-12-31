<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Modules\Work\Contracts\Releases;

/**
 * Tasks as rows of a file (PRD-TASK-06): what the list shows and the own
 * fields of the company.
 */
final class IssueSheet
{
    public const int MAX = 10000;

    private const array COLUMNS = ['key', 'title', 'project', 'issue_type', 'status', 'priority', 'assignee', 'reporter', 'sprint', 'release', 'labels', 'points', 'size', 'estimate', 'start_date', 'due_date', 'created_at', 'resolved_at'];

    public function __construct(private readonly IssueReader $reader, private readonly Fields $fields, private readonly TenantContext $tenant, private readonly Releases $releases) {}

    /**
     * @param  Builder<Issue>  $query  in its order
     * @return array{0: list<string>, 1: list<list<string>>} head and rows
     */
    public function table(Builder $query, User $user): array
    {
        $own = array_values(array_filter($this->fields->all(), fn (CustomField $f): bool => $f->active));
        $zone = $user->timezone ?? $this->tenant->current()->timezone;
        // Where there are no releases the column is not there either.
        $columns = array_values(array_diff(self::COLUMNS, $this->releases->shown() ? [] : ['release', 'size']));
        $rows = [];
        foreach ($query->limit(self::MAX)->get()->chunk(500) as $issues) {
            $values = $this->fields->values(Lists::strings($issues->pluck('id')));
            $people = User::query()->whereIn('id', $issues->pluck('reporter_id')->unique())->pluck('name', 'id');
            $sprints = Sprint::query()->whereIn('id', $issues->pluck('sprint_id')->filter()->unique())->pluck('name', 'id');
            $shown = array_column($this->reader->rows($issues), null, 'id');
            foreach ($issues as $i) {
                $r = $shown[$i->id];
                $rows[] = Lists::strings([
                    $r['key'], $r['title'], $r['project'], $r['type'], $r['status_name'], __("work:priority.{$r['priority']}"), $r['assignee']['name'] ?? '', $people[$i->reporter_id] ?? '', $sprints[(string) $i->sprint_id] ?? '', ...(in_array('release', $columns, true) ? [$r['release']['name'] ?? ''] : []), implode(', ', $r['labels']),
                    $r['points'] ?? '', ...(in_array('size', $columns, true) ? [$i->size ?? ''] : []), $i->estimate_minutes === null ? '' : sprintf('%d:%02d', intdiv($i->estimate_minutes, 60), $i->estimate_minutes % 60),
                    $i->start_date?->toDateString() ?? '', $r['due_date'] ?? '', $i->created_at->setTimezone($zone)->format('Y-m-d H:i'), $i->resolved_at?->setTimezone($zone)->format('Y-m-d H:i') ?? '',
                    ...array_map(fn (CustomField $f): string => $this->fields->text($f, implode(',', $values[$i->id][$f->id] ?? [])), $own),
                ]);
            }
        }

        return [[...array_map(fn (string $c): string => (string) __($c === 'labels' ? 'work:changed.labels' : "work:field.{$c}"), $columns), ...array_map(fn (CustomField $f): string => $f->name, $own)], $rows];
    }
}
