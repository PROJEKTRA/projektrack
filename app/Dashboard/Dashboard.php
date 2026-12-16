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
    /** @var list<array{module: string, cards: Closure(User): list<array{label: string, name?: string, value: string, href: string, alert?: bool}>}> */
    private array $sources = [];

    /** @var list<array{module: string, label: string, href: Closure(): string, done: Closure(): bool}> */
    private array $steps = [];

    /**
     * A step of "Getting started"; done as soon as anybody did it.
     *
     * @param  Closure(): string  $href
     * @param  Closure(): bool  $done
     */
    public function step(string $module, string $label, Closure $href, Closure $done): void
    {
        $this->steps[] = ['module' => $module, 'label' => $label, 'href' => $href, 'done' => $done];
    }

    /** @return list<array{label: string, href: string, done: bool, skipped: bool}> */
    public function steps(): array
    {
        $modules = app(TenantModules::class);
        $skipped = SkippedStep::query()->pluck('step')->all();

        return array_values(array_map(fn (array $s): array => ['label' => $s['label'], 'href' => ($s['href'])(), 'done' => ($s['done'])(), 'skipped' => in_array($s['label'], $skipped, true)], array_filter($this->steps, fn (array $s): bool => $modules->isEnabled($s['module']))));
    }

    /**
     * Skip a step of the tenant, or undo that (S-0936). Only steps of enabled
     * modules; a change is audited like a settings change.
     *
     * @throws NotFoundHttpException for a step that is not offered
     */
    public function skip(string $label, bool $skipped, User $actor): void
    {
        $modules = app(TenantModules::class);
        $known = array_filter($this->steps, fn (array $s): bool => $s['label'] === $label && $modules->isEnabled($s['module']));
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

    /** @var list<array{module: string, chart: Closure(User): ?array<string, mixed>}> */
    private array $charts = [];

    /**
     * A chart of a module: null for users who may not see it. Shape:
     * key, title (string id), unit (minutes or money), currency (money only),
     * labels (one per column), series (label string id and one integer per column).
     *
     * @param  Closure(User): ?array<string, mixed>  $chart
     */
    public function chart(string $module, Closure $chart): void
    {
        $this->charts[] = ['module' => $module, 'chart' => $chart];
    }

    /** @return list<array<string, mixed>> */
    public function chartsFor(User $user): array
    {
        $modules = app(TenantModules::class);
        $charts = [];
        foreach ($this->charts as $source) {
            if ($modules->isEnabled($source['module']) && ($chart = ($source['chart'])($user)) !== null) {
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

    /** @param Closure(User): list<array{label: string, name?: string, value: string, href: string, alert?: bool}> $cards "label" is a string id, "name" words of a person shown in its place */
    public function add(string $module, Closure $cards): void
    {
        $this->sources[] = ['module' => $module, 'cards' => $cards];
    }

    /** @return list<array{label: string, name?: string, value: string, href: string, alert?: bool}> */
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
