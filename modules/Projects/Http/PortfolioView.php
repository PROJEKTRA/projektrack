<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\ProjectRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkPackage;

/**
 * The portfolio (BL-053): the projects a user may open in one table, with the
 * figures of the project page (booked hours, the hours planned in its work
 * packages, health), the lead, the next open milestone and the own fields marked
 * "in list", grouped and summed.
 * One query per figure over the whole set, at most LIMIT projects. Booked time
 * comes from another module, so sorting and grouping happen here, not in SQL.
 * The share of the budget used (booked hours against the hour budget of the project)
 * is left out for projects whose budget the user may not see, and the hour budget
 * itself is never given out here; a group shows the share only when every project
 * with a budget in it is seen.
 *
 * @phpstan-type Row array{id: string, number: string, name: string, status: string, company: string, lead: array{id: string, name: string}|null, health?: string, planned_minutes: int|null, booked_minutes: int, budget_used?: int|null, milestone: array{name: string, due_date: string}|null, fields: array<string, string>}
 * @phpstan-type Entry array{row: Row, budget: int, key: string|null, label: string}
 */
final class PortfolioView
{
    public const int LIMIT = 200;

    /** Projects read for sorting and totals; above this the first by name. */
    public const int SCAN = 2000;

    public const array GROUPS = ['customer', 'lead', 'status'];

    public const array SORTS = ['number', 'name', 'company', 'lead', 'status', 'health', 'budget_used', 'planned', 'booked', 'milestone'];

    private const string BUDGET = 'projects.budget.view';

    private const array HEALTH = ['green' => 0, 'amber' => 1, 'red' => 2];

    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly BookedTime $time,
        private readonly Projects $projects,
        private readonly ProjectFields $fields,
        private readonly Permissions $permissions,
        private readonly ProjectMemberships $memberships,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function of(User $user, Request $request): array
    {
        $status = in_array($request->query('status'), Project::STATUSES, true) ? (string) $request->query('status') : null;
        $group = in_array($request->query('group'), self::GROUPS, true) ? (string) $request->query('group') : null;
        $columns = array_values(array_filter($this->fields->visible($user, null), fn (ProjectField $f): bool => $f->in_list));
        // Only a column the user sees can be sorted by: the order must not give away a restricted field.
        $sorts = [...self::SORTS, ...array_map(fn (ProjectField $f): string => "field.{$f->id}", $columns)];
        $sort = in_array($request->query('sort'), $sorts, true) ? (string) $request->query('sort') : 'name';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $query = $this->projects->visibleTo($user);
        if ($status !== null) {
            $query->where('status', $status);
        }
        $filters = $this->fields->filter($query, $request->query('field'), $user);
        $models = array_values($query->orderBy('name')->orderBy('id')->limit(self::SCAN)->get()->all());

        $entries = $this->entries($models, $columns, $user, $group);
        $numeric = in_array($sort, array_map(fn (ProjectField $f): string => "field.{$f->id}", array_filter($columns, fn (ProjectField $f): bool => $f->type === 'number')), true);
        // Ties keep the order by name (the sort is stable).
        usort($entries, fn (array $a, array $b): int => self::compare(self::value($a['row'], $sort), self::value($b['row'], $sort), $dir, $numeric));
        // Sorting and totals are over all of them; only the first rows in that order are shown.
        $shown = array_column(array_column(array_slice($entries, 0, self::LIMIT), 'row'), 'id');

        return [
            'status' => $status,
            'group' => $group,
            'sort' => $sort,
            'dir' => $dir,
            'filters' => (object) $filters,
            'limit' => self::LIMIT,
            'truncated' => count($entries) > self::LIMIT,
            'columns' => ProjectFields::meta($columns),
            'groups' => $this->groups($entries, $group, $shown),
        ];
    }

    /**
     * @param  list<Project>  $models
     * @param  list<ProjectField>  $columns
     * @return list<Entry>
     */
    private function entries(array $models, array $columns, User $user, ?string $group): array
    {
        $ids = array_map(fn (Project $p): string => $p->id, $models);
        $names = $this->companies->names(array_map(fn (Project $p): string => $p->company_id, $models));
        $time = $this->time->minutesByProject($ids);
        $leads = $this->leads($ids);
        $next = $this->milestones($ids);
        $may = $this->mayBudget($user, $ids);
        $plan = $this->planned($ids);
        $custom = $this->fields->values($ids, $columns);

        $entries = [];
        foreach ($models as $p) {
            $booked = $time[$p->id] ?? 0;
            $company = $names[$p->company_id] ?? '';
            $budget = max(0, $p->budget_minutes ?? 0);
            $lead = $leads[$p->id] ?? null;
            $row = [
                'id' => $p->id,
                'number' => $p->number,
                'name' => $p->name,
                'status' => $p->status,
                'company' => $company,
                'lead' => $lead,
                'planned_minutes' => $plan[$p->id] ?? null,
                'booked_minutes' => $booked,
                // Left out, never blanked, for those who may not see the budget (BL-124).
                ...($may[$p->id] ? ['health' => $p->health($booked), 'budget_used' => $budget > 0 ? self::percent($booked, $budget) : null] : []),
                'milestone' => $next[$p->id] ?? null,
                'fields' => $custom[$p->id] ?? [],
            ];
            [$key, $label] = match ($group) {
                'customer' => [$p->company_id, $company],
                'lead' => [$lead['id'] ?? null, $lead['name'] ?? ''],
                'status' => [$p->status, $p->status],
                default => [null, ''],
            };
            $entries[] = ['row' => $row, 'budget' => $budget, 'key' => $key, 'label' => $label];
        }

        return $entries;
    }

    /**
     * @param  list<Entry>  $entries
     * @param  list<string>  $shown
     * @return list<array{key: string|null, label: string, rows: list<array<string, mixed>>, sum: array<string, int|null>}>
     */
    private function groups(array $entries, ?string $group, array $shown): array
    {
        $shown = array_flip($shown);
        $groups = [];
        foreach ($entries as $e) {
            $groups[(string) $e['key']] ??= ['key' => $e['key'], 'label' => $e['label'], 'entries' => []];
            $groups[(string) $e['key']]['entries'][] = $e;
        }
        $groups = array_values($groups);
        // Status in its own order, the rest by name; "no lead" last.
        usort($groups, fn (array $a, array $b): int => $group === 'status'
            ? array_search($a['key'], Project::STATUSES, true) <=> array_search($b['key'], Project::STATUSES, true)
            : self::compare($a['label'] === '' ? null : $a['label'], $b['label'] === '' ? null : $b['label'], 'asc', false));

        // An empty set of own fields is an object, not a list, in JSON.
        return array_map(fn (array $g): array => [
            'key' => $g['key'], 'label' => $g['label'], 'sum' => self::sum($g['entries']),
            'rows' => array_values(array_map(fn (array $e): array => [...$e['row'], 'fields' => (object) $e['row']['fields']], array_filter($g['entries'], fn (array $e): bool => isset($shown[$e['row']['id']])))),
        ], $groups);
    }

    /**
     * Planned and booked hours of every project; the share of the budget over the projects that have one.
     *
     * @param  list<Entry>  $entries
     * @return array<string, int|null>
     */
    private static function sum(array $entries): array
    {
        $sum = ['projects' => count($entries), 'planned_minutes' => 0, 'booked_minutes' => 0];
        $budget = $booked = 0;
        $seen = true;
        foreach ($entries as $e) {
            $sum['planned_minutes'] += $e['row']['planned_minutes'] ?? 0;
            $sum['booked_minutes'] += $e['row']['booked_minutes'];
            if ($e['budget'] > 0) {
                $budget += $e['budget'];
                $booked += $e['row']['booked_minutes'];
                $seen = $seen && array_key_exists('budget_used', $e['row']);
            }
        }

        return $budget > 0 && $seen ? [...$sum, 'budget_used' => self::percent($booked, $budget)] : $sum;
    }

    /** Whole percent, rounded half up, in integers. */
    private static function percent(int $booked, int $planned): int
    {
        return intdiv($booked * 100 + intdiv($planned, 2), $planned);
    }

    /** @param Row $row */
    private static function value(array $row, string $sort): string|int|null
    {
        return match ($sort) {
            'company' => $row['company'],
            'lead' => $row['lead']['name'] ?? null,
            'status' => array_flip(Project::STATUSES)[$row['status']] ?? null,
            'health' => isset($row['health']) ? self::HEALTH[$row['health']] : null,
            'planned' => $row['planned_minutes'],
            'booked' => $row['booked_minutes'],
            'milestone' => $row['milestone']['due_date'] ?? null,
            'budget_used' => $row['budget_used'] ?? null,
            'number' => $row['number'],
            'name' => $row['name'],
            default => $row['fields'][substr($sort, 6)] ?? null,
        };
    }

    /** Empty values come last, whichever way it is sorted. */
    private static function compare(string|int|null $a, string|int|null $b, string $dir, bool $numeric): int
    {
        if ($a === null || $b === null) {
            return ($a === null) <=> ($b === null);
        }
        $order = is_int($a) && is_int($b) ? $a <=> $b : ($numeric ? (float) $a <=> (float) $b : (strnatcasecmp(Str::ascii((string) $a), Str::ascii((string) $b)) ?: strcmp((string) $a, (string) $b)));

        return $dir === 'desc' ? -$order : $order;
    }

    /**
     * The project lead of each project; with several, the one added first.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string}>
     */
    private function leads(array $ids): array
    {
        $role = ProjectRole::query()->where('key', 'project_lead')->value('id');
        if ($role === null || $ids === []) {
            return [];
        }
        $today = now($this->tenant->current()->timezone)->toDateString();
        $members = ProjectMember::query()->whereIn('project_id', $ids)->where('project_role_id', $role)
            ->where(fn (Builder $q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $today))
            ->orderBy('id')->get(['project_id', 'user_id']);
        $names = [];
        foreach (User::query()->whereIn('id', $members->pluck('user_id')->unique()->values()->all())->whereNull('deactivated_at')->get(['id', 'name']) as $u) {
            $names[$u->id] = $u->name;
        }
        $leads = [];
        foreach ($members as $m) {
            if (isset($names[$m->user_id])) {
                $leads[$m->project_id] ??= ['id' => $m->user_id, 'name' => $names[$m->user_id]];
            }
        }

        return $leads;
    }

    /**
     * The hours planned in the work packages of each project (the plan of the project page); none for a project without a plan.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function planned(array $ids): array
    {
        $plan = [];
        foreach (WorkPackage::query()->whereIn('project_id', $ids)->whereNotNull('planned_minutes')->groupBy('project_id')->get(['project_id', DB::raw('sum(planned_minutes) as planned')]) as $row) {
            $total = $row->getAttribute('planned');
            $plan[$row->project_id] = is_numeric($total) ? (int) $total : 0;
        }

        return $plan;
    }

    /**
     * The open milestone with the earliest day of each project.
     *
     * @param  list<string>  $ids
     * @return array<string, array{name: string, due_date: string}>
     */
    private function milestones(array $ids): array
    {
        $next = [];
        foreach (Milestone::query()->whereIn('project_id', $ids)->where('status', 'open')->orderBy('due_date')->orderBy('id')->get(['project_id', 'name', 'due_date']) as $m) {
            $next[$m->project_id] ??= ['name' => $m->name, 'due_date' => $m->due_date->toDateString()];
        }

        return $next;
    }

    /**
     * Whether the user may see the budget of each project. Held everywhere, it is one check;
     * otherwise only in the projects the user is a member of.
     *
     * @param  list<string>  $ids
     * @return array<string, bool>
     */
    private function mayBudget(User $user, array $ids): array
    {
        if ($this->permissions->allows($user, self::BUDGET)) {
            return array_fill_keys($ids, true);
        }
        $member = array_flip($this->memberships->projectIds($user));
        $may = [];
        foreach ($ids as $id) {
            $may[$id] = isset($member[$id]) && $this->permissions->allows($user, self::BUDGET, $id);
        }

        return $may;
    }
}
