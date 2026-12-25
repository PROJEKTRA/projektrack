<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use App\Support\Contains;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;

/** People at clients in the global search (S-1792), by name or address; a click opens the client. */
final class ContactSearchSource implements SearchSource
{
    public function key(): string
    {
        return 'contacts';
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
        return 'crm:section.contacts';
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (! $user->can('crm.view')) {
            return [];
        }
        $query = Contact::query()->whereIn('company_id', Company::query()->where('status', 'active')->select('id'));
        // Each word may stand in another field: first and last name are two of them.
        foreach (array_slice(preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $word) {
            $query->where(function (Builder $any) use ($word): void {
                foreach (['first_name', 'last_name', 'email_normalized'] as $field) {
                    $any->orWhere(fn (Builder $q) => Contains::where($q, $field, $word));
                }
            });
        }
        $contacts = $query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit($limit)->get();
        $names = [];
        foreach (Company::query()->whereIn('id', $contacts->pluck('company_id'))->get(['id', 'name']) as $company) {
            $names[$company->id] = $company->name;
        }

        return array_values($contacts->map(fn (Contact $c): SearchHit => new SearchHit(
            $c->id, trim("{$c->first_name} {$c->last_name}").', '.($names[$c->company_id] ?? ''), null, route('crm.companies.show', $c->company_id, false),
        ))->all());
    }
}
