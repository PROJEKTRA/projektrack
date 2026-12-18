<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Search;

use App\Models\User;

/**
 * A group of the global search (PRD-CORE-08), owned by a module and
 * registered with the tag below, so the core never reads module tables.
 * The source applies the same rights and scopes as the list page it stands for.
 */
interface SearchSource
{
    public const string TAG = 'search.sources';

    /** Name of the group in the answer, such as "companies". */
    public function key(): string;

    /** Key of the module; the group is left out where the company has it switched off. */
    public function module(): string;

    /** Token scope that reads this group over the API. */
    public function scope(): string;

    /** String identifier of the group title. */
    public function label(): string;

    /** @return list<SearchHit> at most $limit hits the user may open */
    public function search(User $user, string $term, int $limit): array;
}
