<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use Illuminate\Support\Facades\Auth;
use Modules\Work\Contracts\Availability;

/** Who is away today, told only about people the viewer may see in the team calendar. */
final class OutOfOffice implements Availability
{
    public function __construct(private readonly TenantModules $modules, private readonly Absences $absences, private readonly AwayToday $away) {}

    public function awayUntil(array $userIds): array
    {
        $viewer = Auth::user();
        if ($userIds === [] || ! $this->modules->isEnabled('absences') || ! $viewer instanceof User || ! $viewer->can('absences.request')) {
            return [];
        }
        // A token made for tasks does not read absences.
        if ($viewer->currentAccessToken() instanceof ApiToken && ! $viewer->tokenCan('absences:read')) {
            return [];
        }
        $seen = Lists::strings($this->absences->visibleTo($viewer)->whereIn('id', $userIds)->pluck('id'));

        return array_map(fn (array $a): string => $a['until'], $this->away->today($seen));
    }
}
