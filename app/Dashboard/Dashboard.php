<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Dashboard;

use App\Audit\AuditLog;
use App\Models\SkippedStep;
use App\Models\User;
use App\Modules\TenantModules;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Figures on the dashboard. Modules add their own; each answers only for
 * users who may see it, and a switched-off module answers nothing.
 */
final class Dashboard
{
    /** @var list<array{module: string, cards: Closure(User): list<array{label: string, name?: string, value: string, detail?: string, href: string, alert?: bool}>}> */
    private array $sources = [];

    /** @var list<array{module: string, label: string, href: Closure(): string, done: Closure(): bool, page: string|null}> */
    private array $steps = [];

    /**
     * A step of "Getting started"; done as soon as anybody did it.
     *
     * @param  Closure(): string  $href
     * @param  Closure(): bool  $done
     * @param  string|null  $page  a module with a list of its own (S-1988); null for the start page
     */
    public function step(string $module, string $label, Closure $href, Closure $done, ?string $page = null): void
    {
        $this->steps[] = ['module' => $module, 'label' => $label, 'href' => $href, 'done' => $done, 'page' => $page];
    }

    /** @return list<array{label: string, href: string, done: bool, skipped: bool}> */
    public function steps(?string $page = null): array
    {
        $modules = app(TenantModules::class);
        $skipped = SkippedStep::query()->pluck('step')->all();

        return array_values(array_map(fn (array $s): array => ['label' => $s['label'], 'href' => ($s['href'])(), 'done' => ($s['done'])(), 'skipped' => in_array($s['label'], $skipped, true)], array_filter($this->steps, fn (array $s): bool => $s['page'] === $page && $modules->isEnabled($s['module']))));
    }

    /**
     * Skip a step of the tenant, or undo that (S-0936). Only steps of enabled
     * modules; a change is audited like a settings change.
     *
     * @throws NotFoundHttpException for a step that is not offered
     */
    public function skip(string $label, bool $skipped, User $actor, ?string $page = null): void
    {
        $modules = app(TenantModules::class);
        $known = array_filter($this->steps, fn (array $s): bool => $s['label'] === $label && $s['page'] === $page && $modules->isEnabled($s['module']));
        if ($known === []) {
            throw new NotFoundHttpException;
        }

        DB::transaction(function () use ($label, $skipped, $actor): void {
            $row = SkippedStep::query()->where('step', $label)->lockForUpdate()->first();
            if (($row !== null) === $skipped) {
                return;
            }
            if ($skipped) {
                try {
                    // In a savepoint of its own: PostgreSQL ends the whole transaction after a refused statement.
                    DB::transaction(fn () => SkippedStep::query()->create(['step' => $label]));
                } catch (UniqueConstraintViolationException) {
                    // Another request skipped the same step at the same moment: skipped, and audited there.
                    return;
                }
            } else {
                $row?->delete();
            }
            app(AuditLog::class)->record('settings.changed', null, ['component' => 'getting_started', 'keys' => [$label], 'changes' => [$label => ['from' => ! $skipped, 'to' => $skipped]]], $actor);
        }, 3);
    }

    /** @var list<array{module: string, chart: Closure(User): ?array<string, mixed>, instead: bool}> */
    private array $charts = [];

    /**
     * A chart of a module: null for users who may not see it. Shape:
     * key, title (string id), unit (minutes or money), currency (money only),
     * labels (one per column), series (label string id and one integer per column), notes (string ids, optional).
     *
     * @param  Closure(User): ?array<string, mixed>  $chart
     * @param  bool  $instead  only for who does not see the result of the period, which counts otherwise (S-1742)
     */
    public function chart(string $module, Closure $chart, bool $instead = false): void
    {
        $this->charts[] = ['module' => $module, 'chart' => $chart, 'instead' => $instead];
    }

    /** @return list<array<string, mixed>> */
    public function chartsFor(User $user, bool $withResult = false): array
    {
        $modules = app(TenantModules::class);
        $charts = [];
        foreach ($this->charts as $source) {
            if (! ($withResult && $source['instead']) && $modules->isEnabled($source['module']) && ($chart = ($source['chart'])($user)) !== null) {
                $charts[] = $chart;
            }
        }

        return $charts;
    }

    /** @var list<array{module: string, tasks: Closure(User): ?array<string, mixed>}> */
    private array $tasks = [];

    /**
     * The person's own open tasks: null for users who may not see them. Shape:
     * today (Y-m-d), all (address of the whole list) and rows (id, key, title, project,
     * project_id, status, due, href), those with a date first.
     *
     * @param  Closure(User): ?array<string, mixed>  $tasks
     */
    public function tasks(string $module, Closure $tasks): void
    {
        $this->tasks[] = ['module' => $module, 'tasks' => $tasks];
    }

    /** @return ?array<string, mixed> */
    public function tasksFor(User $user): ?array
    {
        $modules = app(TenantModules::class);
        foreach ($this->tasks as $source) {
            if ($modules->isEnabled($source['module']) && ($tasks = ($source['tasks'])($user)) !== null) {
                return $tasks;
            }
        }

        return null;
    }

    /** @var list<array{module: string, events: Closure(User): list<array{id: string, at: string, actor: string|null, by: string, text: string, kind: string, object: string|null, place: string, href: string}>}> */
    private array $events = [];

    /**
     * What happened where the person works along (S-1810), newest first. "text", "kind" and "by" (shown
     * where there is no name) are string ids; the rest is shown as it is.
     *
     * @param  Closure(User): list<array{id: string, at: string, actor: string|null, by: string, text: string, kind: string, object: string|null, place: string, href: string}>  $events
     */
    public function events(string $module, Closure $events): void
    {
        $this->events[] = ['module' => $module, 'events' => $events];
    }

    /** @return list<array{id: string, at: string, actor: string|null, by: string, text: string, kind: string, object: string|null, place: string, href: string}> */
    public function eventsFor(User $user): array
    {
        $modules = app(TenantModules::class);
        foreach ($this->events as $source) {
            if ($modules->isEnabled($source['module'])) {
                return ($source['events'])($user);
            }
        }

        return [];
    }

    private const int RESULT_MONTHS = 12;

    /** @var list<array{module: string, side: 'income'|'expense', figures: Closure(User, string, string, string): ?array{amounts: list<array{0: string, 1: int}>, other: bool, converted: bool, link: ?array{label: string, href: string}}}> */
    private array $figures = [];

    /**
     * What a module adds to the result of the period (S-1742). The closure gets the person, the first
     * and last day (Y-m-d) and the base currency, and answers null for a person who may not see the
     * figures. "amounts" are net, in minor units of that currency only, each with its month (Y-m);
     * "other" says that amounts in other currencies were left out, "converted" that some are in it at a
     * rate of their own; "link" leads to entering one.
     *
     * @param  'income'|'expense'  $side
     * @param  Closure(User, string, string, string): ?array{amounts: list<array{0: string, 1: int}>, other: bool, converted: bool, link: ?array{label: string, href: string}}  $figures
     */
    public function figures(string $module, string $side, Closure $figures): void
    {
        $this->figures[] = ['module' => $module, 'side' => $side, 'figures' => $figures];
    }

    /**
     * Income, expenses and result per month, the last twelve up to the current one. Null unless both
     * sides are there and the person may see every one of them: half a result would mislead.
     *
     * @param  string  $today  local date of the tenant, Y-m-d
     * @return ?array{currency: string, labels: list<string>, income: list<int>, expense: list<int>, totals: array{income: int, expense: int, result: int}, partial: bool, converted: bool, links: list<array{label: string, href: string}>}
     */
    public function resultFor(User $user, string $today, string $currency): ?array
    {
        $first = CarbonImmutable::parse($today, 'UTC')->startOfMonth()->subMonths(self::RESULT_MONTHS - 1);
        $labels = array_map(fn (int $i): string => $first->addMonths($i)->format('Y-m'), range(0, self::RESULT_MONTHS - 1));
        $last = $first->addMonths(self::RESULT_MONTHS)->subDay()->toDateString();

        $modules = app(TenantModules::class);
        $sides = [];
        $partial = false;
        $converted = false;
        $links = [];
        // Income first, not the order the modules happen to start in.
        foreach (collect($this->figures)->sortBy(fn (array $s): int => $s['side'] === 'income' ? 0 : 1) as $source) {
            if (! $modules->isEnabled($source['module'])) {
                continue;
            }
            $found = ($source['figures'])($user, $first->toDateString(), $last, $currency);
            if ($found === null) {
                return null;
            }
            $sides[$source['side']] ??= array_fill(0, self::RESULT_MONTHS, 0);
            foreach ($found['amounts'] as [$month, $minor]) {
                $index = array_search($month, $labels, true);
                if (is_int($index)) {
                    $sides[$source['side']][$index] += $minor;
                }
            }
            $partial = $partial || $found['other'];
            $converted = $converted || $found['converted'];
            if ($found['link'] !== null) {
                $links[] = $found['link'];
            }
        }
        if (! isset($sides['income'], $sides['expense'])) {
            return null;
        }
        $income = $sides['income'];
        $expense = $sides['expense'];

        return [
            'currency' => $currency,
            'labels' => $labels,
            'income' => $income,
            'expense' => $expense,
            'totals' => ['income' => array_sum($income), 'expense' => array_sum($expense), 'result' => array_sum($income) - array_sum($expense)],
            'partial' => $partial,
            'converted' => $converted,
            'links' => $links,
        ];
    }

    /** @var list<array{module: string, order: int, actions: Closure(User): list<array{label: string, href: string, icon: string}>}> */
    private array $actions = [];

    /**
     * A quick action of a module (S-1742): one click to the real dialog or page. The closure answers for
     * users who may do it; "label" is a string id, "icon" a name the page knows.
     *
     * @param  Closure(User): list<array{label: string, href: string, icon: string}>  $actions
     */
    public function action(string $module, Closure $actions, int $order = 100): void
    {
        $this->actions[] = ['module' => $module, 'actions' => $actions, 'order' => $order];
    }

    /** @return list<array{label: string, href: string, icon: string}> */
    public function actionsFor(User $user): array
    {
        $modules = app(TenantModules::class);
        $actions = [];
        // Not the order the modules happen to start in.
        foreach (collect($this->actions)->sortBy('order') as $source) {
            if ($modules->isEnabled($source['module'])) {
                array_push($actions, ...($source['actions'])($user));
            }
        }

        return $actions;
    }

    /** @var list<array{module: string, boards: Closure(User): ?array{first: string|null, boards: list<array{name: string, href: string}>, shared: string|null, arrange: string|null}}> */
    private array $boards = [];

    /**
     * Pages of a person beside the start page, or in its place (S-2048): "first" is the address that opens instead of
     * it, "shared" the page of those other people share with the person, "arrange" the page to put a new one together; null
     * where there is nothing.
     *
     * @param  Closure(User): ?array{first: string|null, boards: list<array{name: string, href: string}>, shared: string|null, arrange: string|null}  $boards
     */
    public function boards(string $module, Closure $boards): void
    {
        $this->boards[] = ['module' => $module, 'boards' => $boards];
    }

    /** @return ?array{first: string|null, boards: list<array{name: string, href: string}>, shared: string|null, arrange: string|null} */
    public function boardsFor(User $user): ?array
    {
        $modules = app(TenantModules::class);
        foreach ($this->boards as $source) {
            if ($modules->isEnabled($source['module'])) {
                return ($source['boards'])($user);
            }
        }

        return null;
    }

    /** @param Closure(User): list<array{label: string, name?: string, value: string, detail?: string, href: string, alert?: bool}> $cards "label" is a string id, "name" words of a person shown in its place */
    public function add(string $module, Closure $cards): void
    {
        $this->sources[] = ['module' => $module, 'cards' => $cards];
    }

    /** @return list<array{label: string, name?: string, value: string, detail?: string, href: string, alert?: bool}> */
    public function for(User $user): array
    {
        $modules = app(TenantModules::class);
        $cards = [];
        foreach ($this->sources as $source) {
            if ($modules->isEnabled($source['module'])) {
                array_push($cards, ...($source['cards'])($user));
            }
        }

        return $cards;
    }
}
