<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use Illuminate\Database\Query\Builder;
use Modules\Quotes\Contracts\ComingQuotes;

final readonly class QuoteSums implements ComingQuotes
{
    public function __construct(private Quotes $quotes) {}

    public function sums(): array
    {
        $sums = ['open' => [], 'accepted' => []];
        $versions = QuoteVersion::query()->whereIn('status', ['sent', 'accepted'])->with('quote')
            // A newer version that left the draft takes the place of an older one.
            ->whereNotExists(fn (Builder $q) => $q->from('quote_versions as newer')->whereColumn('newer.quote_id', 'quote_versions.quote_id')->whereColumn('newer.version', '>', 'quote_versions.version')->where('newer.status', '!=', 'draft'))
            ->get(['id', 'tenant_id', 'quote_id', 'version', 'status', 'valid_until', 'net_minor']);
        foreach ($versions as $version) {
            $quote = $version->quote;
            $state = $version->status === 'sent' ? 'open' : 'accepted';
            if ($state === 'open' ? $version->valid_until->toDateString() < $this->quotes->today() : ($quote->project_id !== null || $quote->invoice_id !== null)) {
                continue;
            }
            $sum = $sums[$state][$quote->currency] ?? ['currency' => $quote->currency, 'count' => 0, 'minor' => 0];
            $sums[$state][$quote->currency] = ['currency' => $quote->currency, 'count' => $sum['count'] + 1, 'minor' => $sum['minor'] + $version->net_minor];
        }

        return ['open' => array_values($sums['open']), 'accepted' => array_values($sums['accepted'])];
    }
}
