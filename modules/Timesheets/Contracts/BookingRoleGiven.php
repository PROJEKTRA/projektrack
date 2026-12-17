<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/** A person was given a job in a project, so time booked before may now share a row (BL-113). */
final readonly class BookingRoleGiven
{
    public function __construct(public string $userId, public string $projectId) {}
}
