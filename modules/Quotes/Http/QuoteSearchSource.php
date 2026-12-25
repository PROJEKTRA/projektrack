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
        $names = $this->companies->names(array_values(array_unique($quotes->map(fn (Quote $q): string => $q->company_id)->all())));

        return array_values($quotes->map(function (Quote $q) use ($names, $today): SearchHit {
            $status = $q->versions->last()?->shownStatus($today);

            return new SearchHit(
                $q->id,
                implode(', ', array_filter([$q->title, $names[$q->company_id] ?? '', $status === null ? '' : __("quotes:status.{$status}")])),
                $q->number,
                route('quotes.show', $q->id, false),
            );
        })->all());
    }
}
