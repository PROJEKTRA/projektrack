<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * Entries whose hourly rate somebody entered by hand (BL-065). The approver is
 * told that there is one, not what it is: the price has its own right.
 */
interface RatesSetByHand
{
    /**
     * @param  list<string>  $entryIds
     * @return list<string> those of them with a rate of their own
     */
    public function among(array $entryIds): array;
}
