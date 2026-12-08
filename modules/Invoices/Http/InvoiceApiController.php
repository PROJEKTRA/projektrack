<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\Invoices;

/** Invoice drafts from approved service reports (S-0961), as in the user interface. */
class InvoiceApiController extends Controller
{
    #[ApiOperation(
        summary: 'Draft an invoice from an approved, current service report version with amounts. "group_by": "package" (default) or "role"; one line per group and rate, each rounded once, to the amount total of the report. The time of the report is held by the draft; a version goes into one invoice only.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: [
            'type' => 'object',
            'required' => ['id', 'status', 'currency', 'net_minor', 'service_report_id', 'lines'],
            'properties' => [
                'id' => ['type' => 'string'], 'status' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'service_report_id' => ['type' => 'string'],
                'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['description', 'minutes', 'unit_price', 'net_minor'], 'properties' => ['description' => ['type' => 'string'], 'minutes' => ['type' => 'integer'], 'unit_price' => ['type' => 'string'], 'net_minor' => ['type' => 'integer']]]],
            ],
        ],
        status: 201,
        request: ['type' => 'object', 'required' => ['report_id'], 'properties' => ['report_id' => ['type' => 'string'], 'group_by' => ['type' => 'string', 'enum' => ['package', 'role']]]],
        tag: 'invoices',
    )]
    public function fromReport(Request $request, Invoices $invoices): JsonResponse
    {
        [$report, $groupBy] = InvoiceController::reportInput($request);
        $invoice = $invoices->draftFromReport($report, $groupBy, $this->currentUser($request));

        return response()->json([
            'id' => $invoice->id, 'status' => $invoice->status, 'currency' => $invoice->currency, 'net_minor' => $invoice->net_minor, 'service_report_id' => $invoice->service_report_id,
            'lines' => $invoice->lines()->get()->map(fn (InvoiceLine $l): array => ['description' => $l->description, 'minutes' => $l->minutes, 'unit_price' => $l->unit_price, 'net_minor' => $l->net_minor])->values()->all(),
        ], 201);
    }

    #[ApiOperation(
        summary: 'An issued invoice, cancellation or credit note as a Word file (DOCX), made from its sealed content. Drafts have none (404). The PDF and the e-invoice stay the documents of record. Every download is audited.',
        scope: 'invoices:read',
        permission: 'invoices.view',
        response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'],
        tag: 'invoices',
    )]
    public function docx(Request $request, string $invoice, InvoiceDoc $doc, AuditLog $audit): Response
    {
        return InvoiceController::wordFile(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $doc, $audit);
    }
}
