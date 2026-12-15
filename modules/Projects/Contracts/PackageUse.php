<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Whether work of other modules hangs on work packages, answered by the time
 * tracking module: booked time, a running timer, a recurring booking. It is asked
 * inside the transaction that removes the packages and locks what it reads (BL-102).
 */
interface PackageUse
{
    /**
     * @param  list<string>  $packageIds
     * @return list<string> the ids among them that something refers to
     */
    public function used(array $packageIds): array;
}
