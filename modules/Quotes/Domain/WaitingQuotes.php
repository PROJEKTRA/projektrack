<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

namespace Modules\Quotes\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Invoices\Contracts\InvoiceDrafts;

/** The accepted quotes without a standing invoice (S-1718). */
final class WaitingQuotes implements BillableQuotes
{
    public function __construct(
        private readonly TenantModules $modules,
        private readonly Quotes $quotes,
        private readonly InvoiceDrafts $invoices,
        private readonly CompanyDirectory $companies,
    ) {}

    public function offered(User $user): bool
    {
        return $this->modules->isEnabled('quotes')
            && $user->can('quotes.view') && $user->can('quotes.convert') && $user->can('invoices.create');
    }

    public function waiting(User $user): array
    {
        if (! $this->offered($user)) {
            return [];
        }
        $versions = QuoteVersion::query()->with('lines')->where('status', 'accepted')->orderByDesc('decided_on')->orderByDesc('id')->get(['id', 'quote_id', 'discount_ppm']);
        $quotes = Quote::query()->whereIn('id', $versions->pluck('quote_id'))->get()->keyBy('id');
        // Most accepted quotes are invoiced: one query settles those, only the rest is followed one by one.
        $live = array_flip($this->invoices->live(array_values(array_filter($quotes->pluck('invoice_id')->all(), is_string(...)))));
        $waiting = [];
        foreach ($versions as $version) {
            $quote = $quotes->get($version->quote_id);
            if ($quote === null || ($quote->invoice_id !== null && (isset($live[$quote->invoice_id]) || $this->quotes->invoiceOf($quote) !== null))) {
                continue;
            }
            // What the draft will hold; a quote with nothing left to bill does not wait.
            $lines = Quotes::billable($quote, $version->lines);
            if ($lines->isNotEmpty()) {
                $waiting[] = [$quote, Quotes::sums($lines, $version->discount_ppm)['net']];
            }
        }
        $names = $this->companies->names(array_values(array_unique(array_map(fn (array $row): string => $row[0]->company_id, $waiting))));

        return array_map(fn (array $row): array => [
            'id' => $row[0]->id,
            'number' => $row[0]->number,
            'company' => $names[$row[0]->company_id] ?? '',
            'title' => $row[0]->title,
            'net_minor' => $row[1],
            'currency' => $row[0]->currency,
            'url' => route('quotes.invoice', $row[0]->id, false),
        ], $waiting);
    }
}
