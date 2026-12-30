<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use Carbon\CarbonImmutable;

/** Runs that wait for something a module of its own decides, such as an approval in several steps (S-1909). */
interface PausedRuns
{
    /** How many rules would ask people for an approval if this happened now (S-1915). */
    public function listening(Happened $happened): int;

    /**
     * The run that waits for this key goes on by itself at another time.
     *
     * @param  string  $key  as given in Done::$wake
     */
    public function postpone(string $key, CarbonImmutable $until): void;

    /**
     * What would go out after a yes, with the item as it is now, when that is no longer what was shown. The run then
     * sends the new words. Call it inside a transaction.
     *
     * @param  string  $seal  the "seal" the asking step was given
     * @return array{sends: list<string>, leaves: list<string>, raw: list<string>, answer: string, unread: bool, seal: string}|null null while nothing has changed, or nobody waits
     */
    public function renew(string $key, string $seal): ?array;
}
