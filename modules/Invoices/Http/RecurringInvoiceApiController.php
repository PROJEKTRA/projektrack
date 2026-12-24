<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\RecurringInvoices;

class RecurringInvoiceApiController extends Controller
{
    private const array DATE = ['type' => 'string', 'format' => 'date'];

    private const array LINES = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['description', 'quantity', 'unit', 'unit_price', 'rate_class'], 'properties' => ['description' => ['type' => 'string'], 'quantity' => ['type' => 'string'], 'unit' => ['type' => 'string', 'enum' => ['piece', 'hour', 'day', 'flat']], 'unit_price' => ['type' => 'string'], 'rate_class' => ['type' => 'string', 'enum' => ['standard', 'reduced']]]]];

    private const array INPUT = ['type' => 'object', 'required' => ['company_id', 'title', 'starts_on', 'months', 'in_advance', 'lines'], 'properties' => ['company_id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'starts_on' => self::DATE, 'months' => ['type' => 'integer', 'enum' => [1, 3, 6, 12]], 'ends_on' => ['type' => ['string', 'null'], 'format' => 'date'], 'in_advance' => ['type' => 'boolean'], 'lines' => self::LINES, 'contract_id' => ['type' => ['string', 'null']]]];

    private const array PLAN = ['type' => 'object', 'required' => ['id', 'company_id', 'title', 'starts_on', 'months', 'in_advance', 'currency', 'net_minor', 'periods_done', 'lines'], 'properties' => ['id' => ['type' => 'string'], 'company_id' => ['type' => 'string'], 'company' => ['type' => 'string'], 'title' => ['type' => 'string'], 'starts_on' => self::DATE, 'months' => ['type' => 'integer'], 'ends_on' => ['type' => ['string', 'null'], 'format' => 'date'], 'in_advance' => ['type' => 'boolean'], 'currency' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'periods_done' => ['type' => 'integer'], 'next_on' => ['type' => ['string', 'null'], 'format' => 'date'], 'problem' => ['type' => ['string', 'null']], 'lines' => self::LINES, 'contract_id' => ['type' => ['string', 'null']]]];

    #[ApiOperation(summary: 'Recurring invoices with the day the next draft is made.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::PLAN]]], tag: 'invoices')]
    public function index(CompanyDirectory $companies): JsonResponse
    {
        return response()->json(['data' => RecurringInvoiceController::plans($companies)]);
    }

    #[ApiOperation(summary: 'A new recurring invoice. Every period gets one draft; nothing is issued by itself.', scope: 'invoices:write', permission: 'invoices.create', response: self::PLAN, status: 201, request: self::INPUT, tag: 'invoices')]
    public function store(Request $request, RecurringInvoices $recurring, CompanyDirectory $companies): JsonResponse
    {
        return response()->json(self::describe($recurring->create(RecurringInvoiceController::input($request), $this->currentUser($request)), $companies), 201);
    }

    #[ApiOperation(summary: 'Change a recurring invoice. After the first draft only title, lines and end.', scope: 'invoices:write', permission: 'invoices.create', response: self::PLAN, request: self::INPUT, tag: 'invoices', notFound: true)]
    public function update(Request $request, string $plan, RecurringInvoices $recurring, CompanyDirectory $companies): JsonResponse
    {
        return response()->json(self::describe($recurring->change(RecurringInvoice::query()->findOrFail($plan), RecurringInvoiceController::input($request), $this->currentUser($request)), $companies));
    }

    #[ApiOperation(summary: 'Delete a recurring invoice. Its drafts and invoices stay.', scope: 'invoices:write', permission: 'invoices.create', response: ['type' => 'object', 'required' => ['deleted'], 'properties' => ['deleted' => ['type' => 'boolean']]], tag: 'invoices', notFound: true)]
    public function destroy(Request $request, string $plan, RecurringInvoices $recurring): JsonResponse
    {
        $recurring->delete(RecurringInvoice::query()->findOrFail($plan), $this->currentUser($request));

        return response()->json(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    private static function describe(RecurringInvoice $plan, CompanyDirectory $companies): array
    {
        return RecurringInvoiceController::row($plan, $companies->names([$plan->company_id])[$plan->company_id] ?? '');
    }
}
