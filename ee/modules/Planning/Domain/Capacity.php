<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Figures\SmallGroups;
use App\I18n\Week;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Domain\Memberships;
use Modules\Projects\Domain\Project;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Timesheets\Domain\Utilization;

/**
 * Hours people have against hours planned for them, by week or by month (S-1925).
 *
 * Whoever may see figures of a person (S-2037) gets everything about the person: available, planned in projects of
 * others as one number without names, too much. Everybody else sees only what is planned in the projects he sees,
 * spread over the working days of the company, so that not even the week in which it stands tells of an absence.
 *
 * @phpstan-import-type Weeks from Spread
 *
 * @phpstan-type Cell array{planned_minutes: int, tentative_minutes: int, available_minutes?: int|null, other_minutes?: int, free_minutes?: int|null, over_minutes?: int|null, percent?: int|null, weeks_over?: int, waiting?: true}
 * @phpstan-type Total array{available_minutes: int|null, planned_minutes: int, tentative_minutes: int, percent: int|null, people_over: int|null}
 * @phpstan-type Period array{from: string, to: string}
 */
final readonly class Capacity
{
    public const array SCALES = ['weeks', 'months'];

    public const int WEEKS = 13;

    public const int MONTHS = 12;

    /** People shown at once. */
    public const int PEOPLE = 200;

    /** Those without a department. */
    private const string REST = '-';

    public function __construct(private Reach $reach, private Load $load, private Spread $spread, private TeamHours $hours, private PeoplePrivacy $privacy, private Memberships $memberships, private JobRoleCatalog $roles, private Departments $departments, private Allocations $allocations, private TenantContext $tenant) {}

    /**
     * @param  'weeks'|'months'  $scale
     * @param  string|null  $from  a day in the first week or month; null for the current one
     * @param  array{department?: string|null, project?: string|null, role?: string|null}  $of
     * @param  bool  $tentative  whether tentative hours count
     * @param  bool  $waiting  whether the viewer may be told that an absence is asked for
     * @return array{scale: string, tentative: bool, step: string, least: int, periods: list<Period>, people: list<array{id: string, name: string, shown: bool, assumed: bool, periods: list<Cell>}>, more: bool, total: list<Total>|null, groups: list<array{department: array{id: string, name: string}|null, periods: list<array{state: 'known'|'few', percent?: int|null}>}>, open: list<array{person: array{id: string, name: string}|null, periods: list<int>}>}
     */
    public function of(User $viewer, string $scale = 'weeks', ?string $from = null, array $of = [], bool $tentative = true, bool $waiting = true): array
    {
        $periods = $this->periods($scale, $from ?? $this->today());
        [$first, $last] = [$periods[0]['from'], $periods[count($periods) - 1]['to']];
        $projects = $this->reach->projects($viewer);
        $people = $this->people($viewer, $projects, $of, $first, $last)->orderBy('name')->orderBy('id')->limit(self::PEOPLE + 1)->get();
        $more = $people->count() > self::PEOPLE;
        $people = $people->take(self::PEOPLE);
        $ids = array_values($people->map(fn (User $person): string => $person->id)->all());
        $seen = array_values($people->filter(fn (User $person): bool => $this->privacy->mayLook($viewer, $person))->all());
        $this->privacy->looked($viewer, ...$seen);
        $seen = array_map(fn (User $person): string => $person->id, $seen);

        $at = $this->index($periods);
        // By month a week can be too full without the month being so; a week belongs to every month it touches.
        $weeks = $scale === 'months' ? $this->spread->weeks($first, $last) : [];
        [$begin, $end] = $weeks === [] ? [$first, $last] : [$weeks[0]['from'], $weeks[count($weeks) - 1]['to']];
        $hours = $this->hours->days($seen, $begin, $end, $viewer);
        $waiting = $waiting ? $this->hours->waiting($viewer, $ids, $first, $last) : [];
        $rows = $this->load->rows($seen, $begin, $end);
        $sums = $this->sums($rows, $at, $projects, $tentative);
        $in = $this->index($weeks);
        $byWeek = $this->sums($rows, $in, $projects, $tentative);
        $plain = $this->plain(array_values(array_diff($ids, $seen)), $projects, $first, $last, $at, $tentative);

        $rows = [];
        foreach ($people as $person) {
            $shown = in_array($person->id, $seen, true);
            $cells = [];
            foreach (array_keys($periods) as $i) {
                $sum = ($shown ? $sums : $plain)[$person->id][$i] ?? ['planned' => 0, 'tentative' => 0, 'other' => 0];
                $cells[$i] = ['planned_minutes' => $sum['planned'], 'tentative_minutes' => $sum['tentative']];
            }
            if ($shown) {
                $free = $this->free($hours === null ? null : $hours[$person->id] ?? [], $at, count($periods));
                foreach ($cells as $i => $cell) {
                    $available = $free[$i] ?? null;
                    $cells[$i] = [...$cell, 'available_minutes' => $available, 'other_minutes' => $sums[$person->id][$i]['other'] ?? 0,
                        'free_minutes' => $available === null ? null : max(0, $available - $cell['planned_minutes']), 'over_minutes' => $available === null ? null : max(0, $cell['planned_minutes'] - $available), 'percent' => Utilization::share($cell['planned_minutes'], $available)];
                }
            }
            if ($shown && $weeks !== []) {
                $free = $this->free($hours === null ? null : $hours[$person->id] ?? [], $in, count($weeks));
                $over = array_filter($weeks, fn (int $w): bool => ($byWeek[$person->id][$w]['planned'] ?? 0) > ($free[$w] ?? PHP_INT_MAX), ARRAY_FILTER_USE_KEY);
                foreach ($cells as $i => $cell) {
                    $cells[$i] = [...$cell, 'weeks_over' => count(array_filter($over, fn (array $week): bool => $week['to'] >= $periods[$i]['from'] && $week['from'] <= $periods[$i]['to']))];
                }
            }
            foreach ($waiting[$person->id] ?? [] as $day) {
                if (isset($at[$day], $cells[$at[$day]])) {
                    $cells[$at[$day]]['waiting'] = true;
                }
            }
            $rows[] = ['id' => $person->id, 'name' => $person->name, 'shown' => $shown, 'assumed' => $shown && in_array(true, array_column($hours[$person->id] ?? [], 'assumed'), true), 'periods' => array_values($cells)];
        }
        // A sum with somebody hidden in it would tell what the names left out do.
        $whole = $rows !== [] && ! $more && count($seen) === count($rows);

        return [
            'scale' => $scale, 'tentative' => $tentative, 'step' => $this->privacy->step(), 'least' => $this->privacy->least(), 'periods' => $periods, 'people' => $rows, 'more' => $more,
            'total' => $whole ? $this->total(array_column($rows, 'periods'), count($periods)) : null,
            'groups' => $whole || $scale !== 'weeks' ? [] : $this->groups($viewer, $periods, $at),
            'open' => $this->open($projects, $first, $last, $at, count($periods), $tentative),
        ];
    }

    /**
     * What can be chosen: departments with somebody in sight, projects whose plan the viewer sees, job roles.
     *
     * @return array{departments: list<array{id: string, name: string}>, projects: list<array{id: string, name: string}>, roles: list<array{id: string, name: string}>}
     */
    public function choices(User $viewer): array
    {
        $projects = $this->reach->projects($viewer);
        $today = $this->today();

        return [
            'departments' => $this->departments->of(fn (): Builder => $this->people($viewer, $projects, [], $today, $today)),
            'projects' => array_values(Project::query()->whereIn('id', $projects)->where('status', '!=', 'closed')->orderBy('name')->orderBy('id')->get()->map(fn (Project $p): array => ['id' => $p->id, 'name' => "{$p->number} {$p->name}"])->all()),
            'roles' => $this->roles->options(),
        ];
    }

    /** @return non-empty-list<Period> */
    private function periods(string $scale, string $day): array
    {
        $first = CarbonImmutable::parse($day, 'UTC');
        if ($scale === 'months') {
            return array_map(fn (int $i): array => ['from' => $first->startOfMonth()->addMonths($i)->toDateString(), 'to' => $first->startOfMonth()->addMonths($i)->endOfMonth()->toDateString()], range(0, self::MONTHS - 1));
        }

        return array_map(fn (int $i): array => ['from' => Week::first($first)->addWeeks($i)->toDateString(), 'to' => Week::first($first)->addWeeks($i)->addDays(6)->toDateString()], range(0, self::WEEKS - 1));
    }

    /**
     * @param  list<array{from: string, to: string, ...}>  $periods
     * @return array<string, int> day => which period it is in
     */
    private function index(array $periods): array
    {
        $at = [];
        foreach ($periods as $i => $period) {
            foreach (Spread::dates($period['from'], $period['to']) as $day) {
                $at[$day] = $i;
            }
        }

        return $at;
    }

    /**
     * Everybody of the company with the right for all, else the people of the projects whose plan the viewer sees.
     *
     * @param  list<string>  $projects
     * @param  array{department?: string|null, project?: string|null, role?: string|null}  $of
     * @return Builder<User>
     */
    private function people(User $viewer, array $projects, array $of, string $from, string $to): Builder
    {
        $query = Departments::people()->whereNull('deactivated_at');
        $within = ($of['project'] ?? null) === null ? $projects : array_values(array_intersect($projects, [$of['project']]));
        if (($of['project'] ?? null) !== null || ! $this->reach->everywhere($viewer)) {
            $query->where(fn (Builder $q) => $q->whereIn('id', array_keys($this->memberships->membersBetween($within, $from, $to)))
                ->orWhereIn('id', Allocation::query()->whereIn('project_id', $within)->whereNotNull('user_id')->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->select('user_id')));
        }
        if (($of['department'] ?? null) !== null) {
            $query->where('department_id', $of['department']);
        }
        if (($of['role'] ?? null) !== null) {
            $query->whereIn('id', $this->roles->holders($of['role'], $within));
        }

        return $query;
    }

    /**
     * @param  list<array{user: string, project: string, day: string, tentative: bool, minutes: int}>  $rows
     * @param  array<string, int>  $at
     * @param  list<string>  $projects  whose plan the viewer sees
     * @return array<string, array<int, array{planned: int, tentative: int, other: int}>>
     */
    private function sums(array $rows, array $at, array $projects, bool $tentative): array
    {
        $sums = [];
        $visible = array_flip($projects);
        foreach ($rows as $row) {
            if ((! $tentative && $row['tentative']) || ! isset($at[$row['day']])) {
                continue;
            }
            $sum = $sums[$row['user']][$at[$row['day']]] ?? ['planned' => 0, 'tentative' => 0, 'other' => 0];
            $sums[$row['user']][$at[$row['day']]] = ['planned' => $sum['planned'] + $row['minutes'], 'tentative' => $sum['tentative'] + ($row['tentative'] ? $row['minutes'] : 0), 'other' => $sum['other'] + (isset($visible[$row['project']]) ? 0 : $row['minutes'])];
        }

        return $sums;
    }

    /**
     * Hours in the projects of the viewer of people whose figures the viewer may not see, over the days of the company.
     *
     * @param  list<string>  $userIds
     * @param  list<string>|null  $projects  null for all of the company
     * @param  array<string, int>  $at
     * @return array<string, array<int, array{planned: int, tentative: int, other: int}>>
     */
    private function plain(array $userIds, ?array $projects, string $from, string $to, array $at, bool $tentative): array
    {
        $rows = [];
        $plans = $userIds === [] ? new Collection : Allocation::query()->whereIn('user_id', $userIds)->when($projects !== null, fn (Builder $q) => $q->whereIn('project_id', $projects ?? []))->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get();
        $weeks = $this->weeksOf($plans);
        foreach ($plans as $allocation) {
            foreach ($this->spread->evenly($allocation, $weeks) as $day => $minutes) {
                $rows[] = ['user' => (string) $allocation->user_id, 'project' => $allocation->project_id, 'day' => $day, 'tentative' => $allocation->tentative, 'minutes' => $minutes];
            }
        }

        return $this->sums($rows, $at, $projects ?? [], $tentative);
    }

    /**
     * @param  Collection<int, Allocation>  $plans
     * @return Weeks the weeks all of them touch
     */
    private function weeksOf(Collection $plans): array
    {
        return $plans->isEmpty() ? [] : $this->spread->weeks($plans->min(fn (Allocation $a): string => $a->start_date->toDateString()) ?? '', $plans->max(fn (Allocation $a): string => $a->end_date->toDateString()) ?? '');
    }

    /**
     * @param  array<string, array{full: int, free: int, assumed: bool}>|null  $days
     * @param  array<string, int>  $at
     * @param  'free'|'full'  $what  hours to work without or with approved absences
     * @return list<int|null>
     */
    private function free(?array $days, array $at, int $count, string $what = 'free'): array
    {
        if ($days === null) {
            return array_fill(0, $count, null);
        }
        $free = array_fill(0, $count, 0);
        foreach ($days as $day => $own) {
            if (isset($at[$day])) {
                $free[$at[$day]] = ($free[$at[$day]] ?? 0) + $own[$what];
            }
        }

        return array_values($free);
    }

    /**
     * @param  list<list<Cell>>  $people
     * @return list<Total>
     */
    private function total(array $people, int $count): array
    {
        return array_map(function (int $i) use ($people): array {
            $cells = array_map(fn (array $cells): array => $cells[$i] ?? ['planned_minutes' => 0, 'tentative_minutes' => 0], $people);
            $known = ! in_array(null, array_map(fn (array $cell): ?int => $cell['available_minutes'] ?? null, $cells), true);
            $available = $known ? array_sum(array_column($cells, 'available_minutes')) : null;
            $planned = array_sum(array_column($cells, 'planned_minutes'));

            return ['available_minutes' => $available, 'planned_minutes' => $planned, 'tentative_minutes' => array_sum(array_column($cells, 'tentative_minutes')), 'percent' => Utilization::share($planned, $available),
                'people_over' => $known ? count(array_filter($cells, fn (array $cell): bool => ($cell['over_minutes'] ?? 0) > 0 || ($cell['weeks_over'] ?? 0) > 0)) : null];
        }, range(0, $count - 1));
    }

    /**
     * The load of departments and of the company for who may not see all people singly, in steps of ten percent, as
     * the company allows it (S-2037). Hidden or not is decided over the whole company and never by what was chosen on
     * the page, and only those count behind a figure whom the viewer does not see. Tentative hours are always in it:
     * without them the difference would tell of one person.
     *
     * Whoever gets these rows sees the planned hours of everybody by name, or plans them. So nothing in them may depend on
     * an absence: hours are spread evenly, and measured by the hours to work as if nobody had leave.
     *
     * @param  list<Period>  $periods
     * @param  array<string, int>  $at
     * @return list<array{department: array{id: string, name: string}|null, periods: list<array{state: 'known'|'few', percent?: int|null}>}>
     */
    private function groups(User $viewer, array $periods, array $at): array
    {
        if ($this->privacy->step() === PeoplePrivacy::OWN || ! $this->reach->everywhere($viewer)) {
            return [];
        }
        $people = Departments::people()->whereNull('deactivated_at')->orderBy('id')->get();
        $ids = array_values($people->map(fn (User $person): string => $person->id)->all());
        [$first, $last] = [$periods[0]['from'] ?? '', $periods[count($periods) - 1]['to'] ?? ''];
        $hours = $this->hours->days($ids, $first, $last, $viewer);
        if ($hours === null) {
            return [];
        }
        $sums = $this->plain($ids, null, $first, $last, $at, true);
        $names = array_column($this->departments->all(), 'name', 'id');
        $in = $full = [];
        /** @var Collection<int, User> $people */
        foreach ($people as $person) {
            $in[isset($names[$person->department_id ?? '']) ? (string) $person->department_id : self::REST][] = $person->id;
            $full[$person->id] = $this->free($hours[$person->id] ?? [], $at, count($periods), 'full');
        }
        $hidden = $people->reject(fn (User $person): bool => $this->privacy->mayLook($viewer, $person))->map(fn (User $person): string => $person->id)->flip()->all();
        // Where the viewer sees everybody the names say it already.
        $in = array_filter($in, fn (array $list): bool => array_any($list, fn (string $id): bool => isset($hidden[$id])));
        $cells = $looked = [];
        foreach (array_keys($periods) as $i) {
            $behind = array_map(fn (array $list): array => array_values(array_filter($list, fn (string $id): bool => isset($hidden[$id]) && ($sums[$id][$i]['planned'] ?? 0) > 0)), $in);
            $few = SmallGroups::hidden($behind, $this->privacy->least());
            foreach ($in as $group => $list) {
                $cells[$group][] = $cell = $this->about($list, $i, $sums, $full, in_array((string) $group, $few['groups'], true));
                $looked = $cell['state'] === 'known' && $group !== self::REST ? [...$looked, ...array_flip($behind[$group] ?? [])] : $looked;
            }
            $cells[''][] = $cell = $this->about($ids, $i, $sums, $full, $few['all']);
            $looked = $cell['state'] === 'known' ? [...$looked, ...array_flip(array_merge(...array_values($behind)))] : $looked;
        }
        $this->privacy->looked($viewer, ...array_values($people->filter(fn (User $person): bool => isset($looked[$person->id]))->all()));
        $groups = [['department' => null, 'periods' => $cells[''] ?? []]];
        foreach ($names as $id => $name) {
            if (isset($cells[$id])) {
                $groups[] = ['department' => ['id' => (string) $id, 'name' => $name], 'periods' => $cells[$id]];
            }
        }

        return $groups;
    }

    /**
     * @param  list<string>  $people
     * @param  array<string, array<int, array{planned: int, ...}>>  $sums
     * @param  array<string, list<int|null>>  $full
     * @return array{state: 'known'|'few', percent?: int|null}
     */
    private function about(array $people, int $period, array $sums, array $full, bool $few): array
    {
        if ($few) {
            return ['state' => 'few'];
        }
        $planned = $available = 0;
        foreach ($people as $id) {
            $planned += $sums[$id][$period]['planned'] ?? 0;
            $available += $full[$id][$period] ?? 0;
        }
        // The tens at once: rounded to whole percent first, 44.6 would become 50.
        $tens = Utilization::share($planned, 10 * $available);

        return ['state' => 'known', 'percent' => $tens === null ? null : 10 * $tens];
    }

    /**
     * Planned hours in the projects of the viewer that nobody has any more.
     *
     * @param  list<string>  $projects
     * @param  array<string, int>  $at
     * @return list<array{person: array{id: string, name: string}|null, periods: list<int>}>
     */
    private function open(array $projects, string $from, string $to, array $at, int $count, bool $tentative): array
    {
        $open = $people = [];
        $plans = Allocation::query()->whereIn('project_id', $projects)->with(['user'])->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->when(! $tentative, fn (Builder $q) => $q->where('tentative', false))
            ->where(fn (Builder $q) => $q->whereNull('user_id')->orWhereIn('user_id', User::query()->whereNotNull('deactivated_at')->select('id')))->orderBy('id')->get();
        $weeks = $this->weeksOf($plans);
        foreach ($plans as $allocation) {
            foreach ($this->allocations->open($allocation, $weeks) as $date => $minutes) {
                if (isset($at[$date])) {
                    $id = (string) $allocation->user_id;
                    $people[$id] = $allocation->user === null ? null : ['id' => $allocation->user->id, 'name' => $allocation->user->name];
                    $open[$id] ??= array_fill(0, $count, 0);
                    $open[$id][$at[$date]] = ($open[$id][$at[$date]] ?? 0) + $minutes;
                }
            }
        }

        return array_map(fn (string $id): array => ['person' => $people[$id] ?? null, 'periods' => array_values($open[$id] ?? [])], array_map(strval(...), array_keys($open)));
    }

    private function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }
}
