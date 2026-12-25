<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Models\User;
use App\SavedViews\ListSource;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\InvoiceFilter;

/** The list of invoices under a name (S-1809). */
final class InvoiceViews extends ListSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function list(): string
    {
        return 'invoices';
    }

    public function module(): string
    {
        return 'invoices';
    }

    public function scope(): string
    {
        return 'invoices:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && $user->can('invoices.view');
    }

    public function fit(array $given, User $user, string $of): array
    {
        $kept = self::keeping($given, InvoiceFilter::rules());
        if (isset($kept['company_id']) && $this->companies->names([$kept['company_id']]) === []) {
            unset($kept['company_id']);
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('invoices.index', $address, false);
    }

    public function count(array $address, User $user): int
    {
        return InvoiceController::filtered(array_filter($address, is_string(...)), $this->companies, $this->tenant)->reorder()->count();
    }
}
