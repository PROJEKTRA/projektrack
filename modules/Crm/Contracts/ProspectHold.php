<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

/**
 * A module that still needs the data of a prospect, for example for an open
 * quote or an invoice. Implementations are tagged with TAG.
 */
interface ProspectHold
{
    public const string TAG = 'crm.prospect_holds';

    /**
     * @param  list<string>  $companyIds
     * @return list<string> those that must not be erased today
     */
    public function held(array $companyIds, string $today): array;
}
