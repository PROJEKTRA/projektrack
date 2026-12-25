<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceFilter;

/** Invoices in the global search (S-1792): those of the invoice list, by number and client. */
final class InvoiceSearchSource implements SearchSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function key(): string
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

    public function label(): string
    {
        return 'invoices:title';
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (! $user->can('invoices.view')) {
            return [];
        }
        $today = now($this->tenant->current()->timezone)->toDateString();
        $invoices = InvoiceFilter::apply(Invoice::query(), ['q' => $term], $this->companies, $today)->limit($limit)->get();
        $names = $this->companies->names(array_values(array_unique($invoices->map(fn (Invoice $i): string => $i->company_id)->all())));

        return array_values($invoices->map(function (Invoice $i) use ($names, $today): SearchHit {
            /** @var string $status */
            $status = InvoiceController::row($i, CarbonImmutable::parse($today, 'UTC'))['status'];

            return new SearchHit($i->id, ($names[$i->company_id] ?? '').', '.__("invoices:status.{$status}"), $i->number, route('invoices.show', $i->id, false));
        })->all());
    }
}
