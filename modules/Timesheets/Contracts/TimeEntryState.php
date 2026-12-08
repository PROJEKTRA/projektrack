<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * Where one time entry stands, for modules that may act on it only before
 * its approval (rates of single entries, BL-038).
 */
interface TimeEntryState
{
    /**
     * draft, submitted, approved or rejected; null when the tenant has no such entry.
     * Inside a transaction the owner and then the entry are taken for writing, in the
     * order an approval takes them, so an approval waits until the caller is done.
     */
    public function state(string $entryId): ?string;

    /**
     * Entries of all people that are not approved yet, in date order, at most $limit,
     * so a rate can be set on one of them before its approval.
     *
     * @return list<array{id: string, date: string, user: string, project_id: string, minutes: int, status: string}>
     */
    public function open(string $from, string $to, int $limit): array;
}
