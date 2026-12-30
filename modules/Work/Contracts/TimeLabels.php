<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/**
 * The words time on a task goes into the timesheet with, when a module knows it by another name than its key: the
 * customer reads them in the service report (S-1905). The same task always has the same words, also after it was deleted.
 */
interface TimeLabels
{
    /** @return array{label: string, title: string|null}|null null for the key and title of the task; without a title only the label */
    public function of(string $issueId): ?array;

    /** Who else reads a note on the time of this task, in words for the person who writes one; null when nobody does. */
    public function hint(string $issueId): ?string;
}
