<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\I18n\UsStates;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Invoices\Domain\Ledger;
use Modules\Invoices\Domain\SalesTaxes;
use Modules\Invoices\Domain\SalesTaxRate;

/**
 * Where the company collects US sales tax and at what rates (PRD-US-02). A
 * rate is never changed, only ended or followed by a newer one.
 */
class SalesTaxController extends Controller
{
    private const array RATE = ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'state' => ['type' => 'string'], 'level' => ['type' => 'string', 'enum' => SalesTaxRate::LEVELS], 'name' => ['type' => 'string'], 'postal_codes' => ['type' => ['string', 'null']], 'rate_ppm' => ['type' => 'integer'], 'taxes_services' => ['type' => 'boolean'], 'valid_from' => ['type' => 'string', 'format' => 'date'], 'valid_to' => ['type' => ['string', 'null'], 'format' => 'date']]];

    public function index(Request $request, Ledger $ledger): Response
    {
        return Inertia::render('Invoices::SalesTax', [
            'rates' => self::rates(), 'states' => UsStates::NAMES, 'levels' => SalesTaxRate::LEVELS, 'today' => $ledger->today(),
            'canManage' => $this->currentUser($request)->can('invoices.sales_tax.manage'),
        ]);
    }

    public function store(Request $request, SalesTaxes $taxes): RedirectResponse
    {
        self::add($request, $taxes, $this->currentUser($request));

        return to_route('invoices.sales_tax.index');
    }

    public function end(Request $request, string $rate, SalesTaxes $taxes): RedirectResponse
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d']]);
        $taxes->end($rate, $request->string('valid_to')->toString(), $this->currentUser($request));

        return to_route('invoices.sales_tax.index');
    }

    public function destroy(Request $request, string $rate, SalesTaxes $taxes): RedirectResponse
    {
        $taxes->delete($rate, $this->currentUser($request));

        return to_route('invoices.sales_tax.index');
    }

    #[ApiOperation(summary: 'Sales tax rates by jurisdiction. A rate of the level "state" says that the company has nexus there.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => self::RATE]]], tag: 'invoices')]
    public function apiIndex(): JsonResponse
    {
        return response()->json(['data' => self::rates()]);
    }

    #[ApiOperation(summary: 'Add a rate. "rate" is a percentage such as "6.25"; "postal_codes" are ZIP codes or their first digits and are needed for counties, cities and districts. A newer rate of the same jurisdiction replaces the older one from its first day.', scope: 'invoices:write', permission: 'invoices.sales_tax.manage', response: self::RATE, request: ['type' => 'object', 'required' => ['state', 'level', 'name', 'rate', 'valid_from'], 'properties' => ['state' => ['type' => 'string'], 'level' => ['type' => 'string', 'enum' => SalesTaxRate::LEVELS], 'name' => ['type' => 'string'], 'postal_codes' => ['type' => ['string', 'null']], 'rate' => ['type' => 'string'], 'taxes_services' => ['type' => 'boolean'], 'valid_from' => ['type' => 'string', 'format' => 'date']]], status: 201, tag: 'invoices')]
    public function apiStore(Request $request, SalesTaxes $taxes): JsonResponse
    {
        return response()->json(self::row(self::add($request, $taxes, $this->currentUser($request))), 201);
    }

    #[ApiOperation(summary: 'End a rate on a day (valid_to).', scope: 'invoices:write', permission: 'invoices.sales_tax.manage', response: self::RATE, request: ['type' => 'object', 'required' => ['valid_to'], 'properties' => ['valid_to' => ['type' => 'string', 'format' => 'date']]], tag: 'invoices')]
    public function apiEnd(Request $request, string $rate, SalesTaxes $taxes): JsonResponse
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d']]);

        return response()->json(self::row($taxes->end($rate, $request->string('valid_to')->toString(), $this->currentUser($request))));
    }

    #[ApiOperation(summary: 'Take a rate out that was entered by mistake. Issued documents keep the tax they have; drafts are counted anew without it, so ask for their preview again before issuing; a rate that ended is ended with valid_to instead.', scope: 'invoices:write', permission: 'invoices.sales_tax.manage', status: 204)]
    public function apiDestroy(Request $request, string $rate, SalesTaxes $taxes): HttpResponse
    {
        $taxes->delete($rate, $this->currentUser($request));

        return response()->noContent();
    }

    private static function add(Request $request, SalesTaxes $taxes, User $user): SalesTaxRate
    {
        $request->validate([
            'state' => ['required', 'string', Rule::in(array_keys(UsStates::NAMES))], 'level' => ['required', Rule::in(SalesTaxRate::LEVELS)], 'name' => ['required', 'string', 'max:120'],
            // At most five digits each, and only where the jurisdiction is smaller than the state.
            'postal_codes' => [Rule::requiredIf(fn (): bool => $request->input('level') !== 'state'), 'nullable', 'string', 'max:20000', 'regex:/^\d{3,5}([\s,;]+\d{3,5})*[\s,;]*\z/'],
            'rate' => ['required', 'string', 'regex:/^\d{1,2}([.,]\d{1,4})?\z/'], 'taxes_services' => ['boolean'], 'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2100-01-01'],
        ]);
        [$whole, $part] = [...preg_split('/[.,]/', $request->string('rate')->toString()) ?: [], '0'];
        $codes = preg_split('/[\s,;]+/', $request->string('postal_codes')->trim(" \t\r\n,;")->toString()) ?: [];
        $state = $request->string('level')->toString() === 'state';

        return $taxes->add([
            'state' => $request->string('state')->toString(), 'level' => $request->string('level')->toString(), 'name' => $request->string('name')->trim()->toString(),
            'postal_codes' => $state ? null : implode(' ', array_unique($codes)), 'rate_ppm' => (int) $whole * 10_000 + (int) str_pad($part, 4, '0'),
            'taxes_services' => $state && $request->boolean('taxes_services'), 'valid_from' => $request->string('valid_from')->toString(),
        ], $user);
    }

    /** @return list<array<string, mixed>> */
    private static function rates(): array
    {
        $order = array_flip(SalesTaxRate::LEVELS);

        return array_values(SalesTaxRate::query()->orderBy('state')->orderBy('name')->orderByDesc('valid_from')->limit(2000)->get()
            ->sortBy(fn (SalesTaxRate $r): string => $r->state.($order[$r->level] ?? 9).$r->name)->values()->map(self::row(...))->all());
    }

    /** @return array<string, mixed> */
    private static function row(SalesTaxRate $r): array
    {
        return [...$r->only(['id', 'state', 'level', 'name', 'postal_codes', 'rate_ppm', 'taxes_services']), 'valid_from' => $r->valid_from->toDateString(), 'valid_to' => $r->valid_to?->toDateString()];
    }
}
