<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Notifications\AppNotice;

/** The owner of a schedule has left, so nothing is sent (S-1924); told once to who manages the settings. */
class ScheduleStopped extends AppNotice
{
    public function type(): string
    {
        return 'controlling.schedule_stopped';
    }

    public function message(): string
    {
        return 'controlling:schedule.stopped';
    }

    public function url(): string
    {
        return '/controlling/schedules';
    }
}
