<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * The jobs a person can book time in on a project (BL-113). Names only: what
 * an hour of a job costs has its own right.
 */
interface BookingRoles
{
    /** @return list<array{id: string, name: string}> the one taken where none is said first */
    public function of(string $userId, string $projectId): array;

    /** The first job ever given there, also one taken away: time without a job keeps to it. */
    public function first(string $userId, string $projectId): ?string;

    /**
     * @param  array<int, string|null>  $ids
     * @return array<string, string> id => name
     */
    public function names(array $ids): array;
}
