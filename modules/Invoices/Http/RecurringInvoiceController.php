<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\RecurringInvoices;

/**
 * @phpstan-import-type PlanData from RecurringInvoices
 */
class RecurringInvoiceController extends Controller
{
    public function index(Request $request, CompanyDirectory $companies): Response
    {
        return Inertia::render('Invoices::Recurring', [
            'plans' => self::plans($companies),
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
            'canCreate' => $this->currentUser($request)->can('invoices.create'),
        ]);
    }

    public function store(Request $request, RecurringInvoices $recurring): RedirectResponse
    {
        $recurring->create(self::input($request), $this->currentUser($request));

        return to_route('invoices.recurring.index');
    }

    public function update(Request $request, string $plan, RecurringInvoices $recurring): RedirectResponse
    {
        $recurring->change(RecurringInvoice::query()->findOrFail($plan), self::input($request), $this->currentUser($request));

        return to_route('invoices.recurring.index');
    }

    public function destroy(Request $request, string $plan, RecurringInvoices $recurring): RedirectResponse
    {
        $recurring->delete(RecurringInvoice::query()->findOrFail($plan), $this->currentUser($request));

        return to_route('invoices.recurring.index');
    }

    /** @return PlanData shared with the API, like everything below */
    public static function input(Request $request): array
    {
        $request->validate([
            'company_id' => ['required', 'ulid'], 'title' => ['required', 'string', 'max:160'], 'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before:2100-01-01'],
            'months' => ['required', 'integer', Rule::in([1, 3, 6, 12])], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after:starts_on', 'before:2100-01-01'], 'in_advance' => ['required', 'boolean'],
        ]);

        return [
            'company_id' => $request->string('company_id')->toString(), 'title' => $request->string('title')->toString(), 'starts_on' => $request->string('starts_on')->toString(), 'months' => $request->integer('months'),
            'ends_on' => $request->filled('ends_on') ? $request->string('ends_on')->toString() : null, 'in_advance' => $request->boolean('in_advance'), 'lines' => InvoiceController::lines($request),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function plans(CompanyDirectory $companies): array
    {
        $plans = RecurringInvoice::query()->orderBy('title')->orderBy('id')->limit(500)->get();
        $names = $companies->names(array_values(array_unique($plans->map(fn (RecurringInvoice $p): string => $p->company_id)->all())));

        return array_values($plans->map(fn (RecurringInvoice $p): array => self::row($p, $names[$p->company_id] ?? ''))->all());
    }

    /** @return array<string, mixed> */
    public static function row(RecurringInvoice $p, string $company): array
    {
        return [
            ...$p->only(['id', 'company_id', 'title', 'months', 'in_advance', 'currency', 'periods_done', 'problem', 'lines']), 'company' => $company,
            'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on?->toDateString(), 'next_on' => $p->nextOn(),
            'net_minor' => array_sum(array_map(fn (array $l): int => Amount::line($l['quantity'], $l['unit_price'], $p->currency), $p->lines)),
        ];
    }
}
