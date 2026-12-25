<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteFilter;

/** Quotes in the global search (S-1792): those of the quote list, by number, title and client. */
final class QuoteSearchSource implements SearchSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'quotes';
    }

    public function module(): string
    {
        return 'quotes';
    }

    public function scope(): string
    {
        return 'quotes:read';
    }

    public function label(): string
    {
        return 'quotes:title';
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (! $user->can('quotes.view')) {
            return [];
        }
        $zone = $this->tenant->current()->timezone;
        $today = now($zone)->toDateString();
        $quotes = QuoteFilter::apply(Quote::query()->with('versions'), ['q' => $term], $this->companies, $today, $zone)->limit($limit)->get();

        return array_map(fn (array $q): SearchHit => new SearchHit(
            $q['id'],
            implode(', ', array_filter([$q['title'], $q['company'], $q['status'] === null ? '' : (string) __("quotes:status.{$q['status']}")])),
            $q['number'],
            route('quotes.show', $q['id'], false),
        ), QuoteController::rows(array_values($quotes->all()), $this->companies, $today));
    }
}
