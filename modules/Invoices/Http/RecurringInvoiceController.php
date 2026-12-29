<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\RecurringInvoices;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * @phpstan-import-type PlanData from RecurringInvoices
 */
class RecurringInvoiceController extends Controller
{
    public function index(Request $request, CompanyDirectory $companies, ProjectDirectory $projects, TenantContext $tenant): Response
    {
        $plans = self::plans($companies);
        $numbers = $projects->retainers(self::contractIds($plans));
        $uncovered = $this->currentUser($request)->can('invoices.create') ? self::uncovered($projects, $companies, $plans, $tenant) : [];
        $asked = $request->string('contract')->lower()->toString();

        return Inertia::render('Invoices::Recurring', [
            'plans' => array_map(fn (array $p): array => [...$p, 'contract' => is_string($p['contract_id']) ? ($numbers[$p['contract_id']]['number'] ?? null) : null], $plans),
            // Retainer and maintenance contracts that have no monthly invoice yet (S-1722).
            'uncovered' => $uncovered,
            // The contract page asked to set one up.
            'setUp' => in_array($asked, array_column($uncovered, 'id'), true) ? $asked : null,
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
            'canCreate' => $this->currentUser($request)->can('invoices.create'),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     * @return list<string>
     */
    private static function contractIds(array $plans): array
    {
        return array_values(array_filter(array_column($plans, 'contract_id'), is_string(...)));
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     * @return list<array<string, mixed>>
     */
    private static function uncovered(ProjectDirectory $projects, CompanyDirectory $companies, array $plans, TenantContext $tenant): array
    {
        $open = array_diff_key($projects->retainers(), array_flip(self::contractIds($plans)));
        $names = $companies->names(array_values(array_unique(array_column($open, 'company_id'))));

        $today = now($tenant->current()->timezone)->toDateString();
        $billing = [];
        foreach (array_unique(array_column($open, 'company_id')) as $company) {
            $billing[$company] = $companies->billing($company, $today);
        }

        return array_values(array_map(fn (array $c): array => [...$c, 'company' => $names[$c['company_id']] ?? '',
            // The amounts of the plan are in the client's currency; the dialog says which.
            'currency' => $billing[$c['company_id']]['currency'] ?? null,
            // In the language of the client: it is printed on every invoice of the plan.
            'line' => __('invoices:recurring.contract_line', ['number' => $c['number']], $billing[$c['company_id']]['document_locale'] ?? null)], $open));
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
            'contract_id' => ['nullable', 'ulid'],
        ]);

        return [
            'company_id' => $request->string('company_id')->lower()->toString(), 'title' => $request->string('title')->toString(), 'starts_on' => $request->string('starts_on')->toString(), 'months' => $request->integer('months'),
            'ends_on' => $request->filled('ends_on') ? $request->string('ends_on')->toString() : null, 'in_advance' => $request->boolean('in_advance'), 'lines' => InvoiceController::lines($request),
            'contract_id' => $request->filled('contract_id') ? $request->string('contract_id')->lower()->toString() : null,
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
            ...$p->only(['id', 'company_id', 'title', 'months', 'in_advance', 'currency', 'periods_done', 'problem', 'lines', 'contract_id']), 'company' => $company,
            'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on?->toDateString(), 'next_on' => $p->nextOn(),
            'net_minor' => array_sum(array_map(fn (array $l): int => Amount::line($l['quantity'], $l['unit_price'], $p->currency), $p->lines)),
        ];
    }
}
