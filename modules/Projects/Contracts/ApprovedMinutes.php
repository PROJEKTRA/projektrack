<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Approved working time of a project, answered by the time tracking module
 * (S-0942, S-0944).
 */
interface ApprovedMinutes
{
    /**
     * Approved minutes and billable minutes per work package, corrections
     * included, summed by the database.
     *
     * @return array<string, array{minutes: int, billable_minutes: int}> work package id => sums
     */
    public function byWorkPackage(string $projectId): array;
}
