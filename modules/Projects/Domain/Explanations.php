<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Models\ApiToken;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Modules\Projects\Contracts\PeopleMinutes;
use Modules\Projects\Contracts\WorkValues;

/**
 * How the figures of a project are made and what is missing in them (S-2045). Nothing is counted here: values and gaps
 * are those of the list of figures, for the person who asks. A figure with a part this person may not see is not there
 * at all, because the part could be worked out from the rest.
 *
 * @phpstan-type Missing array{what: string, count: int, packages: list<array{id: string, name: string, count: int}>, people: list<string>, who: list<string>, may: bool, url: string|null}
 * @phpstan-type Explanation array{day: string, currency: string, figures: list<array{key: string, unit: string, state: 'known'|'not_known', value: int|null, parts: list<array{key: string, name: string, sign: int, value: int|null}>, lacks: list<array{what: string, count: int}>, name: string, formula: string, packages: list<array{id: string, name: string, value: int}>, entries: string|null}>, missing: list<Missing>}
 */
final class Explanations
{
    /** Figures whose sum can be read by work package, and their name in its row. */
    private const array BY_PACKAGE = [
        'planned_minutes' => 'planned_minutes', 'booked_minutes' => 'booked_minutes', 'approved_minutes' => 'approved_minutes', 'billable_minutes' => 'billable_minutes',
        'value_of_time' => 'sales_minor', 'cost_of_time' => 'cost_minor', 'purchased' => 'purchased_minor', 'planned_cost' => 'planned_cost_minor',
    ];

    /** What the page of the entries asks for, in the whole company. */
    private const array ENTRIES = ['rates.view_sales', 'rates.view_cost'];

    /** Who repairs what is missing: the rights needed in the whole company, and those that may also be held in the project. */
    private const array NEEDS = [
        'without_sales' => [['rates.manage', ...self::ENTRIES], []], 'without_cost' => [['rates.manage', ...self::ENTRIES], []],
        'without_contract' => [[], ['projects.contracts.manage']], 'unpriced_minutes' => [[], ['projects.contracts.manage']],
        'without_packages' => [[], ['projects.wbs.manage']], 'without_planned_hours' => [[], ['projects.wbs.manage']], 'without_days' => [[], ['projects.wbs.manage']],
        'without_planned_cost' => [[], ['projects.wbs.manage', 'rates.view_cost']],
        'without_working_time' => [['absences.manage'], []],
    ];

    /** @var array<string, list<string>> names by the rights they hold */
    private array $holders = [];

    public function __construct(
        private readonly ProjectFigures $figures,
        private readonly WorkValues $values,
        private readonly PeopleMinutes $people,
        private readonly Permissions $permissions,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  list<WorkPackage>  $packages  of the project
     * @param  array<string, array<string, int|null>>  $rows  their figures as Figures counted them for this person, with planned_minutes and booked_minutes
     * @param  array<string, array<string, int|null>>  $contracts  the same by contract
     * @param  array<string, int|null>  $line  the same of the project
     * @return Explanation
     */
    public function of(Project $project, User $user, array $packages, array $rows, array $contracts, array $line): array
    {
        $day = now($this->tenant->current()->timezone)->toDateString();
        $explained = $this->figures->explained($project, $line, $contracts);
        // The page of the entries belongs to the company.
        $days = array_all(self::ENTRIES, fn (string $p): bool => $this->permissions->allows($user, $p)) ? $this->values->days($project->id, $project->currency) : ['all' => null, 'sales' => null, 'cost' => null];

        return [
            'day' => $day,
            'currency' => $project->currency,
            'figures' => array_map(fn (array $figure): array => [
                ...$figure,
                'name' => (string) __("projects:figure.{$figure['key']}"), 'formula' => (string) __("projects:figure.{$figure['key']}_formula"),
                'packages' => $this->byPackage($packages, $rows, self::BY_PACKAGE[$figure['key']] ?? null),
                'entries' => in_array($figure['key'], ['value_of_time', 'cost_of_time'], true) ? self::entries($days['all']) : null,
            ], $explained),
            'missing' => $this->missing($project, $user, $packages, $rows, $line, $days, $day),
        ];
    }

    /**
     * @param  list<WorkPackage>  $packages
     * @param  array<string, array<string, int|null>>  $rows
     * @param  array<string, int|null>  $line
     * @param  array{all: array{0: string, 1: string}|null, sales: array{0: string, 1: string}|null, cost: array{0: string, 1: string}|null}  $days
     * @return list<Missing>
     */
    private function missing(Project $project, User $user, array $packages, array $rows, array $line, array $days, string $day): array
    {
        $found = [];
        foreach (ProjectFigures::gaps($line) as $what => $count) {
            $of = array_map(fn (array $one): array => ['id' => $one['id'], 'name' => $one['name'], 'count' => $one['value']], $this->byPackage($packages, $rows, in_array($what, ['without_sales', 'without_cost'], true) ? $what : null));
            $found[] = $this->item($project, $user, $what, $count, $of, [], match ($what) {
                'without_sales' => self::entries($days['sales']),
                'without_cost' => self::entries($days['cost']),
                'without_contract', 'unpriced_minutes' => self::page($project, 'contracts'),
                default => null,
            });
        }
        if ($packages === []) {
            $found[] = $this->item($project, $user, 'without_packages', 1, [], [], self::page($project, 'packages'));
        }
        // One above others takes its plan from them, and one that is closed is not planned any more.
        $above = array_map(fn (WorkPackage $p): ?string => $p->parent_id, $packages);
        $open = array_filter($packages, fn (WorkPackage $p): bool => $p->status !== 'closed' && ! in_array($p->id, $above, true));
        foreach ([
            'without_planned_hours' => fn (WorkPackage $p): bool => $p->planned_minutes === null,
            'without_planned_cost' => fn (WorkPackage $p): bool => array_key_exists('planned_cost_minor', $line) && $p->planned_cost_minor === null,
            'without_days' => fn (WorkPackage $p): bool => $p->start_date === null || $p->end_date === null,
        ] as $what => $lacks) {
            $of = array_map(fn (WorkPackage $p): array => ['id' => $p->id, 'name' => $p->name, 'count' => 1], array_values(array_filter($open, $lacks)));
            if ($of !== []) {
                $found[] = $this->item($project, $user, $what, count($of), $of, [], self::page($project, 'packages'));
            }
        }

        return [...$found, ...$this->workingTimes($project, $user, $day)];
    }

    /**
     * People of the team whose hours nobody has set: said to who leads the project and to who sets them.
     *
     * @return list<Missing>
     */
    private function workingTimes(Project $project, User $user, string $day): array
    {
        if ((! $this->permissions->allows($user, 'projects.manage', $project->id) && ! $this->permissions->allows($user, 'absences.manage')) || ($user->currentAccessToken() instanceof ApiToken && ! $user->tokenCan('absences:read'))) {
            return [];
        }
        $team = Lists::strings(ProjectMember::query()->where('project_id', $project->id)->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $day))->pluck('user_id'));
        $without = $this->people->withoutWorkingTime(Lists::strings(User::query()->whereIn('id', $team)->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->pluck('id')), $day);
        if ($without === []) {
            return [];
        }
        $names = Lists::strings(User::query()->whereIn('id', $without)->orderBy('name')->pluck('name'));

        return [$this->item($project, $user, 'without_working_time', count($names), [], $names, route('absences.working_time.index', ['person' => $without[0]], absolute: false))];
    }

    /**
     * @param  list<array{id: string, name: string, count: int}>  $packages
     * @param  list<string>  $people
     * @param  string|null  $url  where it is repaired; given only to who may
     * @return Missing
     */
    private function item(Project $project, User $user, string $what, int $count, array $packages, array $people, ?string $url): array
    {
        // An issued invoice and an amount in another currency stay as they are: nobody repairs them.
        $needs = self::NEEDS[$what] ?? null;
        $may = $needs !== null && $this->holds($user, $project, $needs);

        return ['what' => $what, 'count' => $count, 'packages' => $packages, 'people' => $people, 'who' => $needs === null ? [] : $this->who($project, $needs), 'may' => $may, 'url' => $may ? $url : null];
    }

    /** @param array{0: list<string>, 1: list<string>} $needs */
    private function holds(User $user, Project $project, array $needs): bool
    {
        return array_all($needs[0], fn (string $p): bool => $this->permissions->allows($user, $p)) && array_all($needs[1], fn (string $p): bool => $this->permissions->allows($user, $p, $project->id));
    }

    /**
     * The names of those who hold all these rights.
     *
     * @param  array{0: list<string>, 1: list<string>}  $needs
     * @return list<string>
     */
    private function who(Project $project, array $needs): array
    {
        return $this->holders[implode(' ', array_merge(...$needs))] ??= (function () use ($project, $needs): array {
            $ids = Lists::strings(User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->pluck('id'));
            // The first ones are needed in the whole company, so a role in this project is not enough: no project has an empty id.
            foreach ([[$needs[0], ''], [$needs[1], $project->id]] as [$permissions, $where]) {
                foreach ($permissions as $permission) {
                    $ids = $this->permissions->holders($permission, $where, $ids);
                }
            }

            return Lists::strings(User::query()->whereIn('id', $ids)->orderBy('name')->pluck('name'));
        })();
    }

    /**
     * @param  list<WorkPackage>  $packages
     * @param  array<string, array<string, int|null>>  $rows
     * @return list<array{id: string, name: string, value: int}> only where there is something
     */
    private function byPackage(array $packages, array $rows, ?string $field): array
    {
        $parts = [];
        foreach ($field === null ? [] : $packages as $package) {
            $value = $rows[$package->id][$field] ?? 0;
            if ($value !== 0) {
                $parts[] = ['id' => $package->id, 'name' => $package->name, 'value' => $value];
            }
        }

        return $parts;
    }

    /** @param array{0: string, 1: string}|null $days */
    private static function entries(?array $days): ?string
    {
        return $days === null ? null : route('rates.margin', ['from' => $days[0], 'to' => $days[1]], absolute: false);
    }

    private static function page(Project $project, string $part): string
    {
        return route('projects.show', $project->id, absolute: false)."#{$part}";
    }
}
