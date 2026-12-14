<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Support\Lists;
use Modules\Crm\Contracts\ProspectHold;

/** A prospect with an accepted or a still open quote is not erased (GS-02). */
final class ProspectQuotes implements ProspectHold
{
    public function held(array $companyIds, string $today): array
    {
        $quotes = Quote::query()->whereIn('company_id', $companyIds)
            ->with(['versions' => fn ($q) => $q->select(['id', 'tenant_id', 'quote_id', 'version', 'status', 'valid_until'])])->get();

        return Lists::strings($quotes->filter(fn (Quote $quote): bool => self::needed($quote, $today))->pluck('company_id')->unique()->values());
    }

    private static function needed(Quote $quote, string $today): bool
    {
        // A replaced version can no longer be accepted; only the newest sent one counts.
        $sent = $quote->versions->where('status', '!=', 'draft')->sortByDesc('version')->first();

        return $quote->versions->contains(fn (QuoteVersion $v): bool => $v->status === 'accepted' || ($v->status === 'draft' && $v->valid_until->toDateString() >= $today))
            || ($sent !== null && $sent->status === 'sent' && $sent->valid_until->toDateString() >= $today);
    }
}
