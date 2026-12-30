<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Notifications\AppNotice;

/** Tells everybody that who sees figures of single people was changed (S-2037). */
class PrivacyChanged extends AppNotice
{
    /** @param 'own'|'teams'|'people'|'least' $step  what is told: the new step, or that the least number went down */
    public function __construct(private readonly string $step) {}

    public function type(): string
    {
        return 'timesheets.privacy_changed';
    }

    public function message(): string
    {
        return match ($this->step) {
            'own' => 'timesheets:notice.privacy_own',
            'teams' => 'timesheets:notice.privacy_teams',
            'people' => 'timesheets:notice.privacy_people',
            'least' => 'timesheets:notice.privacy_least',
        };
    }

    public function url(): string
    {
        return '/timesheets/privacy';
    }
}
