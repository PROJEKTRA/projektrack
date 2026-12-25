<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * An entry that was not approved yet is gone or holds other minutes now: emptied
 * by its owner (`emptied`), joined into another entry of its cell (`merged`), the
 * entry the cell was joined into (`joined`), or one that got more minutes
 * (`grown`). Raised inside the transaction, before the entry is changed, so what other modules keep for the entry (a rate
 * of its own, BL-038) goes with it and is never carried onto other minutes.
 */
final readonly class TimeEntryDropped
{
    /**
     * @param  'emptied'|'merged'|'joined'|'grown'  $cause
     * @param  string|null  $into  the entry that holds its minutes now, when it was merged
     * @param  array{user: string, date: string}|null  $of  whose time of which day, where the entry stays
     */
    public function __construct(
        public string $entryId,
        public string $cause,
        public ?string $into = null,
        public ?array $of = null,
    ) {}
}
