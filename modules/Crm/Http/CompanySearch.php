<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Http;

use App\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Domain\Company;

final class CompanySearch
{
    /** @return Builder<Company> */
    public static function query(string $search, string $status): Builder
    {
        $query = Company::query()->where('status', $status)->orderBy('name')->orderBy('id');
        if ($search !== '') {
            // Lower case on both sides: PostgreSQL compares with case, the others without.
            $like = Search::like($search);
            $query->where(fn (Builder $q) => $q->whereRaw("lower(name) like ? escape '!'", [$like])->orWhereRaw("lower(number) like ? escape '!'", [$like]));
        }

        return $query;
    }
}
