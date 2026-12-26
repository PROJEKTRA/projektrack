<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use App\Modules\TenantModules;

/** The actions modules offer to the assistant. A module adds its own when it is loaded. */
final class Actions
{
    /** @var array<string, class-string<Action>> */
    private array $actions = [];

    /** @param class-string<Action> ...$actions */
    public function add(string ...$actions): void
    {
        foreach ($actions as $action) {
            $this->actions[$action] = $action;
        }
    }

    /** @return array<string, Action> by key, only those of modules that are on */
    public function offered(TenantModules $modules): array
    {
        $offered = [];
        foreach ($this->actions as $class) {
            $action = app($class);
            if ($action instanceof Action && $modules->isEnabled($action->module())) {
                $offered[$action->key()] = $action;
            }
        }

        return $offered;
    }
}
