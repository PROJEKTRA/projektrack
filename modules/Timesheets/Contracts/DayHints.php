<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use App\Models\User;
use App\Modules\TenantModules;
use Closure;

/**
 * What a person did on a day and has not booked yet (PRD-AI-09): modules say
 * what they saw, the person decides and enters the hours. Needs no AI.
 *
 * @phpstan-type Hint array{work_package_id: string, text: string}
 * @phpstan-type Find Closure(User, string): list<Hint>
 */
final class DayHints
{
    /** @var array<string, Find> by module */
    private array $finders = [];

    /** @param Find $find */
    public function add(string $module, Closure $find): void
    {
        $this->finders[$module] = $find;
    }

    /** @return list<Hint> */
    public function of(User $user, string $date): array
    {
        $found = [];
        foreach ($this->finders as $module => $find) {
            if (app(TenantModules::class)->isEnabled($module)) {
                $found = [...$found, ...$find($user, $date)];
            }
        }

        return $found;
    }
}
