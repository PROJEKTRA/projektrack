<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/** One invented customer for the sample of another module (S-1988), which writes it down as such. */
interface SampleCustomer
{
    /**
     * With one contact that has no address: nothing can be sent to it.
     *
     * @return array<string, array<string, string|null>> companies and contacts by id, with the names they were given
     */
    public function one(string $locale, User $actor): array;

    /**
     * @param  array<string, list<string>>  $ids  by table
     * @return array<string, string> the names they have now
     */
    public function names(array $ids): array;

    /** @param array<string, list<string>> $ids by table; nothing of the company may hang on them */
    public function remove(array $ids, User $actor): void;
}
