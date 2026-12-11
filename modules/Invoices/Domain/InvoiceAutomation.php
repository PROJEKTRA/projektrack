<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\I18n\Formats;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Crm\Contracts\CompanyDirectory;

/** What invoices bring to rules. No step changes an invoice. */
final class InvoiceAutomation extends AutomationSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly Formats $formats, private readonly TenantContext $tenant) {}

    public function triggers(): array
    {
        return array_map(fn (string $what): array => ['key' => "invoices.{$what}", 'label' => "invoices:auto.{$what}", 'items' => null, 'permission' => 'invoices.view', 'settings' => [], 'values' => ['invoice.number', 'invoice.customer', 'invoice.amount', 'invoice.open', 'invoice.due']], ['finalized', 'paid', 'overdue']);
    }

    public function raise(string $what, Invoice $invoice, ?string $actorId = null): void
    {
        $format = $this->formats->for(null);
        event(new Happened("invoices.{$what}", null, $invoice->project_id, $actorId, [], [
            'invoice.number' => (string) $invoice->number, 'invoice.customer' => $this->companies->names([$invoice->company_id])[$invoice->company_id] ?? '',
            'invoice.amount' => $format->money($invoice->gross_minor, $invoice->currency), 'invoice.open' => $format->money($invoice->openMinor(), $invoice->currency),
            'invoice.due' => $invoice->due_date === null ? '' : $format->day($invoice->due_date->toDateString()),
        ]));
    }

    /** The first day an invoice is late; called once a day. */
    public function overdue(): void
    {
        $yesterday = CarbonImmutable::now($this->tenant->current()->timezone)->subDay()->toDateString();
        foreach (Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->whereRaw('paid_minor < gross_minor + credited_minor')->whereDate('due_date', $yesterday)->orderBy('id')->get() as $invoice) {
            $this->raise('overdue', $invoice);
        }
    }
}
