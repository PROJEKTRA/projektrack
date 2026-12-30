<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/**
 * Who is away today and who stands in (S-1914), for what the program does itself: a rule or the scheduler has
 * nobody who looks. What a person may read of it is asked from Availability.
 */
interface Cover
{
    /**
     * @param  list<string>|null  $userIds  null for everybody
     * @return array<string, array{until: string, deputy: string|null}> user id => last day away (Y-m-d) and the deputy; who is here is missing
     */
    public function today(?array $userIds = null): array;
}
