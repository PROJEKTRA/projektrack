<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Step;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\Invoices;

/** "Invoice for Demo d.o.o. for 10 hours at 80" (S-1862). */
final class DraftInvoice implements Action
{
    public function __construct(private readonly Invoices $invoices, private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'draft_invoice';
    }

    public function module(): string
    {
        return 'invoices';
    }

    public function shape(): string
    {
        return '{"action":"draft_invoice","customer":name or number of the customer,"from":first day of the service,"to":last day,"lines":list of {"description","quantity":number,"unit":one of "hour","day","piece","flat","price":number for one unit without tax},"with_tax":true when the prices include tax,"currency":three letters of the prices such as "BAM","discount":percent off the whole, never one for paying early} for lines the command names';
    }

    public function takes(): array
    {
        return ['customer' => 'name', 'from' => 'day', 'to' => 'day', 'lines' => 'lines', 'with_tax' => 'yes', 'currency' => 'currency', 'discount' => 'percent'];
    }

    public function scopes(): array
    {
        return ['invoices:read', 'invoices:write', 'crm:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('invoices.view') && $user->can('invoices.create');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $currencies = $this->companies->currencies();
        $companies = array_map(fn (array $c): array => Names::option($c['id'], "{$c['number']} {$c['name']} ({$currencies[$c['id']]})", $c['number'], $c['name']), $this->companies->choices());
        // As the page: the service was today.
        $today = now($this->tenant->current()->timezone)->toDateString();

        $company = $context->choice('company', 'company_id', 'invoices:field.company', $given->text('customer'), $companies, 'invoices:assistant.no_company');
        [$lines, $note] = $context->items($given, $company, $currencies);

        return new Step([
            $company,
            Field::of('service_from', 'invoices:field.from', $given->text('from') ?? $given->text('to') ?? $today, true, 'day'),
            Field::of('service_to', 'invoices:field.to', $given->text('to') ?? $given->text('from') ?? $today, true, 'day'),
            Field::lines('lines', 'invoices:assistant.lines', $lines, Field::words('core:assistant.unit.', ['hour', 'day', 'piece', 'flat'])),
            ...($given->text('discount') === null ? [] : [Field::of('discount', 'invoices:field.discount', $given->text('discount'), kind: 'amount')]),
        ], note: __('invoices:assistant.draft').$note);
    }

    public function run(User $user, array $values): Done
    {
        // The standard rate, as a new line of the page; the program decides the tax from the customer.
        $values['lines'] = array_map(fn (mixed $l): mixed => ! is_array($l) ? $l : ['description' => $l['description'] ?? null, 'quantity' => $l['quantity'] ?? null, 'unit' => $l['unit'] ?? null, 'unit_price' => $l['price'] ?? null, 'rate_class' => 'standard'], is_array($values['lines'] ?? null) ? array_values($values['lines']) : []);
        [$company, $from, $to, $lines] = InvoiceController::draftInput(Request::create('/', 'POST', $values), $this->companies);
        $discount = isset($values['discount']) ? InvoiceController::discountInput(Request::create('/', 'POST', $values)) : 0;
        $id = DB::transaction(function () use ($company, $from, $to, $lines, $discount, $user): string {
            $invoice = $this->invoices->draft($company, $from, $to, $lines, $user);
            if ($discount > 0) {
                $this->invoices->setDiscount($invoice, $discount, $user);
            }

            return $invoice->id;
        });

        return new Done($id, (string) __('invoices:assistant.made'), route('invoices.show', $id, false));
    }
}
