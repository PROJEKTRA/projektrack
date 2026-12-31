<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Figures\FigureList;
use App\Models\ApiToken;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\Departments;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Domain\Projects;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Domain\TeamUtilization;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Cards of a dashboard (S-2048): a figure of the one list as a number, a chart over months or a small table. A card
 * holds no figure. It is asked for whoever looks, at that moment; what this person may not see is not there, and
 * nothing says so.
 *
 * @phpstan-import-type FigureValue from FigureList
 * @phpstan-import-type TeamRow from TeamUtilization
 *
 * @phpstan-type Card array{id: string, figure: string, form: string, size: string, by: string|null, of: string|null, period: string}
 * @phpstan-type Choice array{figure: string, unit: string, name: string, formula: string, forms: list<string>, by: list<string>, of: list<string>, needs_project: bool, period: bool}
 * @phpstan-type Row array{name?: string, month?: string, currency?: string, state: string, value: int|null, missing: int, left_out: int}
 * @phpstan-type Shown array{id: string, figure: string, name: string, formula: string, unit: string, form: string, size: string, by: string|null, of: string|null, from: string|null, to: string|null, rows: list<Row>, more: int, too_large: bool}
 */
final readonly class Cards
{
    public const array FORMS = ['number', 'chart', 'table'];

    public const array SIZES = ['small', 'medium', 'large'];

    /** The utilization of departments and of the company: not in the list, as it hides groups of too few people itself. */
    public const string TEAMS = 'team_utilization';

    private const int ROWS = 10;

    public function __construct(private FigureList $figures, private Projects $projects, private CompanyDirectory $companies, private TeamUtilization $teams, private PeoplePrivacy $privacy, private TenantContext $tenant) {}

    /** @return array<string, Choice> what the person can put on a card, by figure */
    public function choices(User $user): array
    {
        $choices = [];
        foreach ($this->figures->for($user) as $figure) {
            $ofProjects = in_array('project', $figure['by'], true);
            if ($ofProjects && ! self::scope($user, 'projects:read')) {
                // Such a card names projects and customers, as the list of figures does for this scope only.
                continue;
            }
            $byMonth = $figure['period'] && in_array('month', $figure['by'], true);
            // A share cannot be added over projects, and some figures say something of one project only.
            $needsProject = $ofProjects && ($figure['unit'] === 'percent' || ! in_array('customer', $figure['by'], true));
            $choices[$figure['key']] = [
                'figure' => $figure['key'], 'unit' => $figure['unit'], 'name' => $figure['name'], 'formula' => $figure['formula'],
                'forms' => ['number', ...($byMonth ? ['chart'] : []), 'table'],
                'by' => array_values(array_filter(['project', 'customer', 'person', 'month'], fn (string $by): bool => in_array($by, $figure['by'], true) && ($by !== 'month' || $byMonth) && ($by !== 'person' || $ofProjects))),
                'of' => $needsProject ? ['project'] : array_values(array_intersect(['project', 'customer'], $figure['by'])),
                'needs_project' => $needsProject, 'period' => $figure['period'],
            ];
        }
        if ($this->privacy->step() !== PeoplePrivacy::OWN && $this->teams->may($user) && self::scope($user, 'timesheets:read')) {
            $choices[self::TEAMS] = [
                'figure' => self::TEAMS, 'unit' => 'percent', 'name' => __('controlling:cards.team_utilization'), 'formula' => __('controlling:cards.team_utilization_formula'),
                'forms' => self::FORMS, 'by' => ['department'], 'of' => ['department'], 'needs_project' => false, 'period' => false,
            ];
        }

        return $choices;
    }

    /** A session has no scopes; what does not come from the list of figures has to ask for them here. */
    public static function scope(User $user, string $scope): bool
    {
        return ! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan($scope);
    }

    /**
     * What a card can be narrowed to: only what the person may open.
     *
     * @return array{project: list<array{id: string, name: string}>, customer: list<array{id: string, name: string}>, department: list<array{id: string, name: string}>}
     */
    public function targets(User $user): array
    {
        $projects = $this->projects->visibleTo($user)->orderBy('name')->orderBy('id')->get(['id', 'name', 'company_id']);
        $customers = $this->companies->names(array_values($projects->pluck('company_id')->filter(fn (mixed $id): bool => is_string($id))->unique()->all()));
        asort($customers);

        return [
            'project' => array_values($projects->map(fn ($p): array => ['id' => $p->id, 'name' => $p->name])->all()),
            'customer' => array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_map(strval(...), array_keys($customers)), array_values($customers)),
            'department' => $this->departments($user),
        ];
    }

    /**
     * The cards the person may see, with what they are about. A card that does not fit, any more or for this person, is
     * left out.
     *
     * @param  list<Card>  $cards
     * @param  bool  $own  whether the person made the cards; on those of others a table of people is there only for who may see others
     * @return list<array{card: Card, choice: Choice, of: string|null}>
     */
    public function open(array $cards, User $user, bool $own = true): array
    {
        $choices = $this->choices($user);
        $people = $own || ($this->privacy->step() === PeoplePrivacy::PEOPLE && $this->teams->may($user));
        $names = $this->names(array_values(array_filter(array_column($cards, 'of'), is_string(...))), $user);
        $open = [];
        foreach ($cards as $card) {
            $choice = $choices[$card['figure']] ?? null;
            if ($choice !== null && ($people || $card['by'] !== 'person') && self::fits($card, $choice) && ($card['of'] === null || isset($names[$card['of']]))) {
                $open[] = ['card' => $card, 'choice' => $choice, 'of' => $card['of'] === null ? null : $names[$card['of']]];
            }
        }

        return $open;
    }

    /**
     * @param  Card  $card
     * @param  Choice  $choice
     */
    public static function fits(array $card, array $choice): bool
    {
        $kind = $card['of'] === null ? null : explode(':', $card['of'])[0];

        return in_array($card['form'], $choice['forms'], true)
            && ($card['form'] === 'table' ? in_array($card['by'], $choice['by'], true) : $card['by'] === null)
            && ($kind === null || in_array($kind, $choice['of'], true))
            && (! $choice['needs_project'] || $kind === 'project' || ($card['form'] === 'table' && $card['by'] === 'project'));
    }

    /**
     * @param  list<Card>  $cards
     * @param  bool  $own  whether the person made the cards; on those of others a table of people is there only for who sees others in it
     * @return list<Shown>
     */
    public function show(array $cards, User $user, bool $own = true): array
    {
        $open = $this->open($cards, $user, $own);
        if ($open === []) {
            return [];
        }
        $today = now($this->tenant->current()->timezone)->toDateString();
        // Cards about the same period and parts are one question.
        $questions = [];
        foreach ($open as $i => ['card' => $card]) {
            if ($card['figure'] !== self::TEAMS) {
                $by = self::by($card);
                $questions[implode('|', [$card['period'], ...$by])][$i] = [$card['figure'], $by, MovingPeriod::days($card['period'], $today)];
            }
        }
        $ofTeams = array_any($open, fn (array $one): bool => $one['card']['figure'] === self::TEAMS);
        [$found, $teams] = $this->oneAtATime($user, function () use ($questions, $user, $ofTeams): array {
            $found = [];
            foreach ($questions as $asked) {
                $found += $this->ask($asked, $user);
            }

            // Twelve months of the whole company: once for all cards.
            return [$found, $ofTeams ? $this->teams->of($user)['rows'] : []];
        });

        $shown = [];
        foreach ($open as $i => ['card' => $card, 'choice' => $choice, 'of' => $of]) {
            $values = $card['figure'] === self::TEAMS ? [] : ($found[$i] ?? null);
            if ($values === null || ($values !== false && $card['by'] === 'person' && ! $own && ! array_any($values, fn (array $row): bool => ($row['person']['id'] ?? $user->id) !== $user->id))) {
                continue;
            }
            $tooLarge = $values === false;
            $rows = $card['figure'] === self::TEAMS ? $this->ofTeams($card, $teams) : $this->rows($card, $values ?: []);
            if ($rows === null) {
                continue;
            }
            [$from, $to] = $choice['period'] ? MovingPeriod::days($card['period'], $today) : [null, null];
            $some = $card['form'] === 'table' && $card['by'] !== 'month' ? self::first($rows) : $rows;
            $shown[] = [
                'id' => $card['id'], 'figure' => $card['figure'], 'name' => $choice['name'], 'formula' => $choice['formula'], 'unit' => $choice['unit'], 'form' => $card['form'], 'size' => $card['size'],
                'by' => $card['by'], 'of' => $of, 'from' => $from, 'to' => $to, 'rows' => $some, 'more' => count($rows) - count($some), 'too_large' => $tooLarge,
            ];
        }

        return $shown;
    }

    /**
     * The first rows of each currency.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private static function first(array $rows): array
    {
        $count = [];

        return array_values(array_filter($rows, function (array $row) use (&$count): bool {
            $currency = $row['currency'] ?? '';
            $count[$currency] = ($count[$currency] ?? 0) + 1;

            return $count[$currency] <= self::ROWS;
        }));
    }

    /**
     * One question of a person at a time, over the API and here: a large one must not take all the workers.
     *
     * @template T
     *
     * @param  \Closure(): T  $ask
     * @return T
     */
    public function oneAtATime(User $user, \Closure $ask): mixed
    {
        try {
            $lock = Cache::lock("figures:{$user->id}", 120);
            $lock->block(20);
        } catch (LockTimeoutException) {
            throw new TooManyRequestsHttpException(5);
        }
        try {
            return $ask();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  Card  $card
     * @return list<string>
     */
    private static function by(array $card): array
    {
        return array_values(array_unique(array_filter([$card['form'] === 'chart' ? 'month' : $card['by'], $card['of'] === null ? null : explode(':', $card['of'])[0]], is_string(...))));
    }

    /**
     * Values for each card: null where the person may not see them after all, false where it is too much to count.
     *
     * @param  non-empty-array<int, array{0: string, 1: list<string>, 2: array{0: string, 1: string}}>  $asked  by card, all about the same parts and period
     * @return array<int, list<FigureValue>|false|null>
     */
    private function ask(array $asked, User $user): array
    {
        [, $by, $days] = $asked[array_key_first($asked)];
        try {
            $values = $this->figures->values($user, array_values(array_unique(array_column($asked, 0))), $by, ...$days);

            return array_map(fn (array $one): array => array_values(array_filter($values, fn (array $value): bool => $value['figure'] === $one[0])), $asked);
        } catch (HttpException|ValidationException $e) {
            // One card must not take the others with it.
            if (count($asked) > 1) {
                $found = [];
                foreach ($asked as $i => $one) {
                    $found += $this->ask([$i => $one], $user);
                }

                return $found;
            }

            return [array_key_first($asked) => $e instanceof ValidationException ? false : null];
        }
    }

    /**
     * @param  Card  $card
     * @param  list<FigureValue>  $values
     * @return list<Row>
     */
    private function rows(array $card, array $values): array
    {
        [$kind, $id] = [...explode(':', $card['of'] ?? ''), ''];
        $rows = [];
        foreach ($values as $value) {
            $about = match ($kind) {
                'project' => $value['project'] ?? null,
                'customer' => $value['customer'] ?? null,
                default => null,
            };
            if ($about !== null && $about['id'] !== $id) {
                continue;
            }
            $of = match ($card['by']) {
                'project' => $value['project'] ?? null,
                'customer' => $value['customer'] ?? null,
                'person' => $value['person'] ?? null,
                default => null,
            };
            $rows[] = [
                ...($of === null ? [] : ['name' => $of['name']]), ...(isset($value['month']) ? ['month' => $value['month']] : []), ...(isset($value['currency']) ? ['currency' => $value['currency']] : []),
                'state' => $value['state'], 'value' => $value['value'], 'missing' => $value['missing'], 'left_out' => $value['left_out'] ?? 0,
            ];
        }
        if ($card['form'] === 'table' && $card['by'] !== 'month') {
            // The largest first, what is not known at the end; amounts of two currencies cannot be compared, so one after the other.
            usort($rows, fn (array $a, array $b): int => [$a['currency'] ?? '', $b['value'] !== null, $b['value'], $a['name'] ?? ''] <=> [$b['currency'] ?? '', $a['value'] !== null, $a['value'], $b['name'] ?? '']);
        }

        return $rows;
    }

    /**
     * @param  Card  $card
     * @param  list<TeamRow>  $teams
     * @return list<Row>|null
     */
    private function ofTeams(array $card, array $teams): ?array
    {
        $id = $card['of'] === null ? null : explode(':', $card['of'])[1];
        $chosen = array_values(array_filter($teams, fn (array $row): bool => $id === null || ($row['department']['id'] ?? null) === $id));
        if ($card['form'] !== 'table') {
            // The company comes first, when the person sees it.
            $chosen = array_slice($chosen, 0, 1);
        }
        $rows = [];
        foreach ($chosen as $row) {
            foreach ($card['form'] === 'chart' ? $row['months'] : array_slice($row['months'], -1) as $cell) {
                $value = $cell['utilization_percent'] ?? null;
                $rows[] = [
                    'name' => $row['department']['name'] ?? __('controlling:cards.company'), 'month' => $cell['month'],
                    'state' => $cell['state'] === 'few' ? 'few' : ($value === null ? 'not_known' : 'known'), 'value' => $cell['state'] === 'few' ? null : $value, 'missing' => 0, 'left_out' => 0,
                ];
            }
        }

        return $rows === [] ? null : $rows;
    }

    /**
     * @param  list<string>  $targets  "project:<id>" and so on
     * @return array<string, string> names of those the person may open
     */
    public function names(array $targets, User $user): array
    {
        $ids = ['project' => [], 'customer' => [], 'department' => []];
        foreach ($targets as $target) {
            [$kind, $id] = [...explode(':', $target, 2), ''];
            if (isset($ids[$kind])) {
                $ids[$kind][] = $id;
            }
        }
        $names = [];
        if ($ids['project'] !== []) {
            foreach ($this->projects->visibleTo($user)->whereIn('id', $ids['project'])->get(['id', 'name']) as $project) {
                $names["project:{$project->id}"] = $project->name;
            }
        }
        if ($ids['customer'] !== []) {
            $seen = $this->projects->visibleTo($user)->whereIn('company_id', $ids['customer'])->distinct()->pluck('company_id')->filter(fn (mixed $id): bool => is_string($id))->all();
            foreach ($this->companies->names(array_values($seen)) as $id => $name) {
                $names["customer:{$id}"] = $name;
            }
        }
        if ($ids['department'] !== []) {
            foreach ($this->departments($user) as $department) {
                $names["department:{$department['id']}"] = $department['name'];
            }
        }

        return $names;
    }

    /** @return list<array{id: string, name: string}> whose utilization the person may see */
    private function departments(User $user): array
    {
        if ($this->privacy->step() === PeoplePrivacy::OWN) {
            return [];
        }
        $all = $user->can('timesheets.view_utilization');

        return array_values(array_map(fn (array $d): array => ['id' => $d['id'], 'name' => $d['name']], array_filter(app(Departments::class)->all(), fn (array $d): bool => $all || $d['lead_id'] === $user->id)));
    }
}
