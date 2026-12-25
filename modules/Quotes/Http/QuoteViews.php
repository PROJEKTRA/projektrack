<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Models\User;
use App\SavedViews\ListSource;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Quotes\Domain\QuoteFilter;
use Modules\Quotes\Domain\Quotes;

/** The list of quotes under a name (S-1809). */
final class QuoteViews extends ListSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly Quotes $quotes, private readonly TenantContext $tenant) {}

    public function list(): string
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

    public function may(User $user, string $of): bool
    {
        return $of === '' && $user->can('quotes.view');
    }

    public function fit(array $given, User $user, string $of): array
    {
        $kept = self::keeping($given, QuoteFilter::rules());
        if (isset($kept['company_id']) && $this->companies->names([$kept['company_id']]) === []) {
            unset($kept['company_id']);
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('quotes.index', $address, false);
    }

    public function count(array $address, User $user): int
    {
        return QuoteController::filtered(array_filter($address, is_string(...)), $this->companies, $this->quotes, $this->tenant)->reorder()->count();
    }
}
