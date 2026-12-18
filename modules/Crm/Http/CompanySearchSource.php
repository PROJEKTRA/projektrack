<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use Modules\Crm\Domain\Company;

/** Customers in the global search (PRD-CORE-08): those of the customer list, for who may see it. */
final class CompanySearchSource implements SearchSource
{
    public function key(): string
    {
        return 'companies';
    }

    public function module(): string
    {
        return 'crm';
    }

    public function scope(): string
    {
        return 'crm:read';
    }

    public function label(): string
    {
        return 'crm:title';
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (! $user->can('crm.view')) {
            return [];
        }

        return array_values(CompanySearch::query($term, 'active')->limit($limit)->get()
            ->map(fn (Company $c): SearchHit => new SearchHit($c->id, $c->name, $c->number, route('crm.companies.show', $c->id, false)))
            ->all());
    }
}
