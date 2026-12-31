<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\ApiToken;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\CompletionCost;

/**
 * The light of a project (S-1921): each rule that is on is counted, and the worst one counts. The nearest says the
 * limits: the project, then the company. While nobody has set a rule for the hours, each project has the share of its
 * hour budget it was given for amber, and is red above the budget, as before there were rules.
 *
 * Everybody who may see a light sees the same one. Why it is amber or red, the limits, and changing them are only for
 * who may see the figures of the rule: moving a limit until the light changes would tell the figure.
 *
 * @phpstan-type Limits array{amber: int, red: int}
 * @phpstan-type Said array{mode: string, amber: int|null, red: int|null}
 * @phpstan-type Reason array{rule: string|null, percent?: int, at_least?: true, limit?: int, side?: string, name?: string, days?: int}
 * @phpstan-type Light array{health: string, reasons: list<Reason>, unknown: list<string>}
 * @phpstan-type Found array{0: string, 1: array{percent: int, limit?: int, side?: string}}
 * @phpstan-type Row array{rule: string, may: bool, mode: string|null, amber: int|null, red: int|null, inherited: Limits|null}
 */
final class HealthRules
{
    /** Each rule and the smallest and largest limit: percent, or days for what is late. */
    public const array RULES = [
        'hours' => [1, 1000], 'budget' => [1, 1000], 'margin' => [-100, 100],
        'milestones' => [1, 1000], 'packages' => [1, 1000], 'completion' => [1, 1000],
    ];

    public const array MODES = ['inherit', 'off', 'on'];

    private const array ORDER = ['green' => 0, 'amber' => 1, 'red' => 2];

    /** Beside the rules that lack something: a margin that cannot be there yet. */
    public const string NO_INCOME = 'no_income';

    /** Above the limit of the budget is red, as it always was. */
    private const int WHOLE_BUDGET = 100;

    public function __construct(
        private readonly Figures $figures,
        private readonly CompletionCost $completion,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /** @return list<string> the rules this company can have */
    public function rules(): array
    {
        return $this->completion->available() ? array_keys(self::RULES) : ['hours', 'budget', 'margin', 'milestones', 'packages'];
    }

    /**
     * The lights of projects whose budget the person may see.
     *
     * @param  list<Project>  $projects
     * @param  array<string, int>  $booked  minutes by project
     * @return array<string, Light> by project
     */
    public function lights(array $projects, array $booked, User $user): array
    {
        $lights = [];
        $all = $this->all($projects, $booked);
        foreach ($projects as $project) {
            $light = $all[$project->id];
            // Asked only where a rule has something to say.
            $hidden = $light['reasons'] === [] && $light['unknown'] === [] ? [] : array_diff(array_keys(self::RULES), $this->seen($user, $project));
            if (in_array('margin', $hidden, true)) {
                $hidden[] = self::NO_INCOME;
            }
            $reasons = array_values(array_filter($light['reasons'], fn (array $r): bool => ! in_array($r['rule'], $hidden, true)));
            $lights[$project->id] = [
                'health' => $light['health'],
                'reasons' => count($reasons) === count($light['reasons']) ? $reasons : [['rule' => null], ...$reasons],
                'unknown' => array_values(array_diff($light['unknown'], $hidden)),
            ];
        }

        return $lights;
    }

    /** The light alone, as a status report takes it. */
    public function health(Project $project, int $booked): string
    {
        return $this->all([$project], [$project->id => $booked])[$project->id]['health'];
    }

    /** Whether anything but the hours can decide the light of a project. */
    public function wider(Project $project): bool
    {
        return array_diff(array_keys($this->counting([$project])[$project->id]), ['hours']) !== [];
    }

    /** Whether a rule is on for a project. */
    public function counts(string $rule, Project $project): bool
    {
        return isset($this->counting([$project])[$project->id][$rule]);
    }

    /**
     * What the company, or one project, says about each rule.
     *
     * @return list<Row>
     */
    public function said(?Project $project, User $user): array
    {
        $company = $this->read(null);
        $own = $project === null ? $company : $this->read($project->id);
        $may = $this->seen($user, $project);

        return array_map(function (string $rule) use ($company, $own, $may, $project): array {
            if (! in_array($rule, $may, true)) {
                return ['rule' => $rule, 'may' => false, 'mode' => null, 'amber' => null, 'red' => null, 'inherited' => null];
            }
            $above = $project === null ? null : $company[$rule] ?? ($rule === 'hours' ? ['amber' => $project->amber_percent, 'red' => self::WHOLE_BUDGET] : null);

            $row = self::row($own[$rule] ?? null);
            if ($project === null && $rule !== 'hours' && $row['mode'] === 'inherit') {
                $row['mode'] = 'off';
            }

            return ['rule' => $rule, 'may' => true, ...$row, 'inherited' => $above === null || $above['amber'] === null || $above['red'] === null ? null : ['amber' => $above['amber'], 'red' => $above['red']]];
        }, $this->rules());
    }

    /**
     * What is not sent stays.
     *
     * @param  list<array{rule: string, mode: string, amber: int|null, red: int|null}>  $input
     */
    public function save(?Project $project, array $input, User $actor): void
    {
        $may = $this->seen($actor, $project);
        foreach ($input as $i => $row) {
            if (! in_array($row['rule'], $may, true)) {
                throw new AuthorizationException;
            }
            [$first, $second] = $row['rule'] === 'margin' ? [$row['red'], $row['amber']] : [$row['amber'], $row['red']];
            if ($row['mode'] === 'on' && ($first === null || $second === null || $first > $second)) {
                throw ValidationException::withMessages(["rules.{$i}.red" => __('projects:health_rules.order')]);
            }
        }
        DB::transaction(function () use ($project, $input, $actor): void {
            // One after the other, also before there is a row to lock.
            DB::table('tenants')->where('id', $this->tenant->id())->lockForUpdate()->value('id');
            $before = $this->read($project?->id);
            $changes = [];
            foreach ($input as $row) {
                // Above the company there is only what each project says about its hours: off is the same as nothing.
                if ($project === null && $row['rule'] !== 'hours' && $row['mode'] === 'off') {
                    $row['mode'] = 'inherit';
                }
                $from = self::row($before[$row['rule']] ?? null);
                $to = $row['mode'] === 'on' ? ['mode' => 'on', 'amber' => $row['amber'], 'red' => $row['red']] : ['mode' => $row['mode'], 'amber' => null, 'red' => null];
                if ($from === $to) {
                    continue;
                }
                $changes[$row['rule']] = ['from' => $from, 'to' => $to];
                $to['mode'] === 'inherit'
                    ? HealthRule::query()->where('project_id', $project?->id)->where('rule', $row['rule'])->delete()
                    : HealthRule::query()->updateOrCreate(['project_id' => $project?->id, 'rule' => $row['rule']], ['amber' => $to['amber'], 'red' => $to['red']]);
            }
            if ($changes !== []) {
                $this->audit->record('projects.health_rules.changed', $project, ['changes' => $changes], $actor);
            }
        });
    }

    /**
     * The rules whose figures a person may see, in a project or in the whole company.
     *
     * @return list<string>
     */
    private function seen(User $user, ?Project $project): array
    {
        // A token needs the scopes too, as in a project.
        $scope = fn (string $scope): bool => ! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan($scope);
        $sees = $project === null
            ? ['sales' => $user->can('rates.view_sales') && $scope('rates:read'), 'cost' => $user->can('rates.view_cost') && $scope('rates:read'), 'invoices' => $user->can('invoices.view') && $scope('invoices:read')]
            : $this->figures->sees($user, $project->id);
        $budget = $user->can('projects.budget.view', $project === null ? [] : [$project]);

        return ['milestones', 'packages', ...($budget ? ['hours'] : []), ...($budget && $sees['sales'] ? ['budget'] : []), ...($sees['sales'] && $sees['cost'] && $sees['invoices'] ? ['margin'] : []), ...($sees['cost'] && $this->completion->seenBy($user, $project) ? ['completion'] : [])];
    }

    /**
     * @param  list<Project>  $projects
     * @param  array<string, int>  $booked
     * @return array<string, Light>
     */
    private function all(array $projects, array $booked): array
    {
        $rules = $this->counting($projects);
        $with = fn (string ...$any): array => array_values(array_filter($projects, fn (Project $p): bool => array_intersect($any, array_keys($rules[$p->id])) !== []));
        $lines = ($asked = $with('budget', 'margin')) === [] ? [] : array_map(fn (array $of): array => $of['project'], $this->figures->standing($asked));
        $ends = ($asked = $with('completion')) === [] ? [] : $this->completion->of(array_map(fn (Project $p): string => $p->id, $asked));
        $open = fn (string $rule): array => array_values(array_filter($with($rule), fn (Project $p): bool => $p->status !== 'closed'));
        $late = ['milestones' => $this->late(Milestone::query(), 'due_date', $open('milestones')), 'packages' => $this->late(WorkPackage::query(), 'end_date', $open('packages'))];

        $lights = [];
        foreach ($projects as $project) {
            $id = $project->id;
            $light = ['health' => 'green', 'reasons' => [], 'unknown' => []];
            foreach ($rules[$id] as $rule => $limits) {
                $found = match ($rule) {
                    'hours' => self::share($booked[$id] ?? 0, $project->budget_minutes, $limits),
                    'budget' => self::share($lines[$id]['used_minor'] ?? 0, $project->budget_minor, $limits),
                    'margin' => self::margin($project, $lines[$id] ?? [], $limits),
                    'completion' => isset($ends[$id]) ? self::overrun($ends[$id]['planned_minor'], $ends[$id]['at_completion_minor'], $limits) : null,
                    default => isset($late[$rule][$id]) ? [self::level($late[$rule][$id]['days'] >= $limits['amber'], $late[$rule][$id]['days'] >= $limits['red']), $late[$rule][$id]] : null,
                };
                // What has no value yet can only add to the money used: the known part may be too much already.
                if ($rule === 'budget' && is_array($found) && (($lines[$id]['without_sales'] ?? 0) > 0 || ($lines[$id]['expenses_not_counted'] ?? 0) > 0)) {
                    $light['unknown'][] = $rule;
                    $found[1] = ['percent' => $found[1]['percent'] ?? 0, 'at_least' => true, ...$found[1]];
                }
                if (is_string($found)) {
                    $light['unknown'][] = $found === 'unknown' ? $rule : $found;
                } elseif ($found !== null && $found[0] !== 'green' && self::ORDER[$found[0]] >= self::ORDER[$light['health']]) {
                    $light = ['health' => $found[0], 'reasons' => [...($found[0] === $light['health'] ? $light['reasons'] : []), ['rule' => $rule, ...$found[1]]], 'unknown' => $light['unknown']];
                }
            }
            $lights[$id] = $light;
        }

        return $lights;
    }

    /**
     * The rules that are on for each project, in the order of RULES.
     *
     * @param  list<Project>  $projects
     * @return array<string, array<string, Limits>>
     */
    private function counting(array $projects): array
    {
        $said = [];
        foreach (HealthRule::query()->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereIn('project_id', array_map(fn (Project $p): string => $p->id, $projects)))->get() as $row) {
            $said[$row->project_id ?? ''][$row->rule] = $row;
        }
        $rules = $this->rules();
        $counting = [];
        foreach ($projects as $project) {
            $counting[$project->id] = [];
            foreach ($rules as $rule) {
                $row = $said[$project->id][$rule] ?? $said[''][$rule] ?? null;
                [$amber, $red] = $row === null ? ($rule === 'hours' ? [$project->amber_percent, self::WHOLE_BUDGET] : [null, null]) : [$row->amber, $row->red];
                if ($amber !== null && $red !== null) {
                    $counting[$project->id][$rule] = ['amber' => $amber, 'red' => $red];
                }
            }
        }

        return $counting;
    }

    /** @return array<string, array{amber: int|null, red: int|null}> by rule */
    private function read(?string $projectId): array
    {
        $rows = [];
        foreach (HealthRule::query()->where('project_id', $projectId)->get() as $row) {
            $rows[$row->rule] = ['amber' => $row->amber, 'red' => $row->red];
        }

        return $rows;
    }

    /**
     * @param  array{amber: int|null, red: int|null}|null  $row
     * @return Said
     */
    private static function row(?array $row): array
    {
        return ['mode' => $row === null ? 'inherit' : ($row['amber'] === null ? 'off' : 'on'), 'amber' => $row['amber'] ?? null, 'red' => $row['red'] ?? null];
    }

    /**
     * The one that is late the longest in each project; the first by name when several are.
     *
     * @param  Builder<Milestone>|Builder<WorkPackage>  $query
     * @param  list<Project>  $projects
     * @return array<string, array{name: string, days: int}>
     */
    private function late(Builder $query, string $day, array $projects): array
    {
        if ($projects === []) {
            return [];
        }
        $today = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC');
        $late = [];
        foreach ($query->whereIn('project_id', array_map(fn (Project $p): string => $p->id, $projects))->where('status', 'open')->whereDate($day, '<', $today->toDateString())->orderBy($day)->orderBy('name')->orderBy('id')->toBase()->get(['project_id', 'name', "{$day} as day"]) as $row) {
            if (is_string($row->project_id) && is_string($row->name) && is_string($row->day)) {
                $late[$row->project_id] ??= ['name' => $row->name, 'days' => (int) CarbonImmutable::parse(substr($row->day, 0, 10), 'UTC')->diffInDays($today)];
            }
        }

        return $late;
    }

    /**
     * Amber from a share of the budget, red above one.
     *
     * @param  Limits  $limits
     * @return Found|null null without a budget
     */
    private static function share(int $used, ?int $budget, array $limits): ?array
    {
        return $budget === null || $budget === 0 ? null
            : self::found($used * 100 >= $budget * $limits['amber'], $used * 100 > $budget * $limits['red'], self::percent($used, $budget), $limits, 'from', 'above');
    }

    /**
     * Below a share of the income.
     *
     * @param  array<string, int|null>  $line
     * @param  Limits  $limits
     * @return Found|'unknown'|'no_income'|null null for own projects and before there is income or cost
     */
    private static function margin(Project $project, array $line, array $limits): array|string|null
    {
        [$income, $margin] = [$line['income_minor'] ?? null, $line['margin_minor'] ?? null];
        if ($project->billing_model === 'internal' || ($income === 0 && $margin === 0)) {
            return null;
        }
        if ($income === null || $margin === null) {
            return 'unknown';
        }
        if ($income <= 0) {
            return self::NO_INCOME;
        }

        return self::found($margin * 100 < $income * $limits['amber'], $margin * 100 < $income * $limits['red'], $line['margin_percent'] ?? 0, $limits, 'below', 'below');
    }

    /**
     * More than a share above the plan.
     *
     * @param  Limits  $limits
     * @return Found|'unknown'|null
     */
    private static function overrun(int $planned, ?int $end, array $limits): array|string|null
    {
        if ($planned === 0) {
            return null;
        }
        $over = $end === null ? null : $end - $planned;

        return $over === null ? 'unknown' : self::found($over * 100 > $planned * $limits['amber'], $over * 100 > $planned * $limits['red'], self::percent(max(0, $over), $planned), $limits, 'above', 'above');
    }

    /**
     * The level with the limit that was passed: a rounded percent alone does not say on which side of it the figure is.
     *
     * @param  Limits  $limits
     * @return Found
     */
    private static function found(bool $amber, bool $red, int $percent, array $limits, string $amberSide, string $redSide): array
    {
        $level = self::level($amber, $red);

        return [$level, ['percent' => $percent, ...($level === 'green' ? [] : ['limit' => $limits[$level], 'side' => $red ? $redSide : $amberSide])]];
    }

    private static function level(bool $amber, bool $red): string
    {
        return $red ? 'red' : ($amber ? 'amber' : 'green');
    }

    /** Whole percent, half up. */
    private static function percent(int $part, int $of): int
    {
        return intdiv($part * 100 + intdiv($of, 2), $of);
    }
}
