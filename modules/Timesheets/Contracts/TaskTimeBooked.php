<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * The timer of a task was stopped and its time is in the timesheet (S-1756).
 * Raised inside the transaction, so the task and the timesheet never differ.
 */
final readonly class TaskTimeBooked
{
    /** @param list<array{date: string, minutes: int, entry_id: string}> $parts one per local day */
    public function __construct(
        public string $userId,
        public string $issueId,
        public ?string $note,
        public array $parts,
    ) {}
}
