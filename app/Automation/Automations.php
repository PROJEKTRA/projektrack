<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use App\Models\User;
use App\Modules\TenantModules;
use Closure;

/**
 * Where modules register what they bring to rules. A switched-off module
 * brings nothing.
 */
final class Automations
{
    /** @var array<string, class-string<AutomationSource>> by module */
    private array $sources = [];

    /** @var Closure(string, string, string, User): list<array{id: string, name: string}>|null */
    private ?Closure $buttons = null;

    /** @var Closure(list<string>, User): array<string, string>|null */
    private ?Closure $runs = null;

    /** @var Closure(): ServiceAccounts|null */
    private ?Closure $accounts = null;

    /** @var Closure(): PausedRuns|null */
    private ?Closure $paused = null;

    /** @var (Closure(string, string, User): (array{url: string|null}|null))|null */
    private ?Closure $waiting = null;

    /** @param class-string<AutomationSource> $source */
    public function add(string $module, string $source): void
    {
        $this->sources[$module] = $source;
    }

    /** @return array<string, AutomationSource> */
    public function sources(): array
    {
        $found = [];
        foreach (array_keys($this->sources) as $module) {
            $source = $this->source($module);
            if ($source !== null) {
                $found[$module] = $source;
            }
        }

        return $found;
    }

    public function source(string $module): ?AutomationSource
    {
        $source = isset($this->sources[$module]) && app(TenantModules::class)->isEnabled($module) ? app()->make($this->sources[$module]) : null;

        return $source instanceof AutomationSource ? $source : null;
    }

    /** The module whose items a trigger is about. */
    public function itemsOf(string $trigger): ?string
    {
        return array_find($this->source(explode('.', $trigger)[0])?->triggers() ?? [], fn (array $t): bool => $t['key'] === $trigger)['items'] ?? null;
    }

    /** @param Closure(string, string, string, User): list<array{id: string, name: string}> $buttons */
    public function answerButtons(Closure $buttons): void
    {
        $this->buttons = $buttons;
    }

    /** @param Closure(): ServiceAccounts $accounts */
    public function serveAccounts(Closure $accounts): void
    {
        $this->accounts = $accounts;
    }

    /** The accounts rules can run as (S-2006); null where no module brings any. */
    public function accounts(): ?ServiceAccounts
    {
        return $this->accounts === null ? null : ($this->accounts)();
    }

    /** @param Closure(): PausedRuns $paused */
    public function servePaused(Closure $paused): void
    {
        $this->paused = $paused;
    }

    /** The runs that wait (S-1909); null without a module that runs rules. */
    public function paused(): ?PausedRuns
    {
        return $this->paused === null ? null : ($this->paused)();
    }

    /** @param Closure(string, string, User): (array{url: string|null}|null) $waiting */
    public function answerWaiting(Closure $waiting): void
    {
        $this->waiting = $waiting;
    }

    /**
     * Whether an item waits for an approval (S-1909). Who may see the item learns only this, and whoever is part of
     * the approval also where it stands.
     *
     * @return array{url: string|null}|null
     */
    public function waiting(string $module, string $itemId, User $user): ?array
    {
        return $this->waiting === null || ! app(TenantModules::class)->isEnabled('automation_pro') ? null : ($this->waiting)($module, $itemId, $user);
    }

    /** @param Closure(list<string>, User): array<string, string> $runs */
    public function answerRuns(Closure $runs): void
    {
        $this->runs = $runs;
    }

    /**
     * @param  list<string>  $ids  runs of rules
     * @return array<string, string> where a person can read them, by id; without those that are gone or not for them
     */
    public function runs(array $ids, User $user): array
    {
        return $this->runs === null || $ids === [] || ! app(TenantModules::class)->isEnabled('automation') ? [] : ($this->runs)($ids, $user);
    }

    /** @return list<array{id: string, name: string}> rules a person may start by hand on an item */
    public function buttons(string $module, string $itemId, string $projectId, User $user): array
    {
        return $this->buttons === null || ! app(TenantModules::class)->isEnabled('automation') ? [] : ($this->buttons)($module, $itemId, $projectId, $user);
    }
}
