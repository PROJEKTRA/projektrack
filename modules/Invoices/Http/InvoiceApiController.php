<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\SecondLook\SecondLooks;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\InvoiceMails;
use Modules\Invoices\Domain\InvoicePayment;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Originals;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * The invoice life cycle of the screen over the API (S-0961, BL-075). Input is read by the
 * helpers of InvoiceController and every change is made by Invoices, so the API checks and
 * does exactly what the screen does. Money in integer minor units with its currency.
 */
class InvoiceApiController extends Controller
{
    private const array MAIL_MONTHS = ['type' => 'object', 'required' => ['mail_months', 'least', 'most'], 'properties' => ['mail_months' => ['type' => ['integer', 'null']], 'least' => ['type' => 'integer'], 'most' => ['type' => 'integer']]];

    private const array SUMS = ['type' => 'object', 'required' => ['currency', 'net_minor', 'gross_minor'], 'properties' => ['currency' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'gross_minor' => ['type' => ['integer', 'null']]]];

    private const array LINE = [
        'type' => 'object',
        'required' => ['position', 'description', 'minutes', 'quantity', 'unit', 'unit_price', 'net_minor'],
        'properties' => [
            'position' => ['type' => 'integer'], 'description' => ['type' => 'string'], 'minutes' => ['type' => ['integer', 'null']], 'quantity' => ['type' => 'string'],
            'billed_minutes' => ['type' => ['integer', 'null'], 'description' => 'Minutes of a line of time that was copied: net_minor is counted from them, not from the rounded quantity. Only of a draft.'],
            'unit' => ['type' => 'string'], 'unit_price' => ['type' => 'string'], 'rate_class' => ['type' => 'string'], 'tax_case' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'],
            'expense_id' => ['type' => ['string', 'null'], 'description' => 'A line of an expense: not sent back when the draft is changed.'],
            'discount_ppm' => ['type' => 'integer', 'description' => 'Discount of the line in millionths.'],
            'allowance_minor' => ['type' => 'integer'], 'discount_share_minor' => ['type' => 'integer', 'description' => 'Share of the discount on the whole; creditable is net_minor less this.'],
        ],
    ];

    private const array SUMMARY = [
        'type' => 'object',
        'required' => ['id', 'kind', 'number', 'status', 'payment_status', 'company_id', 'currency', 'net_minor', 'gross_minor', 'paid_minor', 'open_minor'],
        'properties' => [
            'id' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['invoice', 'cancellation', 'credit_note']], 'number' => ['type' => ['string', 'null']],
            'status' => ['type' => 'string', 'enum' => ['draft', 'finalized', 'cancelled']], 'payment_status' => ['type' => 'string'], 'company_id' => ['type' => 'string'], 'currency' => ['type' => 'string'],
            'net_minor' => ['type' => 'integer'], 'gross_minor' => ['type' => ['integer', 'null']], 'paid_minor' => ['type' => 'integer'], 'open_minor' => ['type' => 'integer'],
            'issue_date' => ['type' => ['string', 'null']], 'due_date' => ['type' => ['string', 'null']], 'overdue_days' => ['type' => 'integer'],
        ],
    ];

    private const array INVOICE = [
        'type' => 'object',
        'required' => ['id', 'kind', 'number', 'status', 'payment_status', 'company_id', 'currency', 'net_minor', 'tax_minor', 'gross_minor', 'lines'],
        'properties' => [
            ...self::SUMMARY['properties'],
            'project_id' => ['type' => ['string', 'null']], 'service_report_id' => ['type' => ['string', 'null']], 'service_from' => ['type' => 'string'], 'service_to' => ['type' => 'string'],
            'tax_minor' => ['type' => ['integer', 'null']], 'credited_minor' => ['type' => 'integer'], 'fiscal_reference' => ['type' => ['string', 'null']], 'override_case' => ['type' => ['string', 'null']],
            'official_check' => ['type' => ['string', 'null'], 'enum' => ['passed', 'missing', null], 'description' => 'What the official rules for e-invoices said at the issue; "missing" when the service gave no answer, null when nobody was asked.'],
            // Of a draft as entered, of an issued document as sealed.
            'po_number' => ['type' => ['string', 'null']], 'contract_number' => ['type' => ['string', 'null'], 'maxLength' => 60, 'description' => 'The contract the invoice is for, also in the e-invoice (BT-12).'], 'ship_to' => ['type' => ['object', 'null'], 'properties' => ['line1' => ['type' => 'string'], 'line2' => ['type' => ['string', 'null']], 'postal_code' => ['type' => ['string', 'null']], 'city' => ['type' => 'string'], 'region' => ['type' => ['string', 'null']], 'country_code' => ['type' => 'string']]],
            'exchange_from' => ['type' => ['string', 'null']], 'exchange_to' => ['type' => ['string', 'null']], 'exchange_rate' => ['type' => ['string', 'null']], 'exchange_date' => ['type' => ['string', 'null']],
            'bank_charges' => ['type' => ['string', 'null'], 'enum' => ['payer', 'shared', 'payee', null], 'description' => 'Who bears the costs of the bank transfer; null states nothing.'],
            // Of a draft as entered; an issued document says it with its due date.
            'payment_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 365, 'description' => 'Term of payment of the draft in days from the day of issue; null takes the one of the customer.'],
            'down_payment' => ['type' => 'boolean', 'description' => 'A down payment, which a final invoice takes off.'],
            'taken_off_by_id' => ['type' => ['string', 'null'], 'description' => 'The final invoice that takes this down payment off.'],
            'down_payments' => ['type' => 'array', 'description' => 'Of a draft those it can take off, "taken" where it does; of an issued invoice those it took off.', 'items' => ['type' => 'object', 'required' => ['id', 'number', 'date', 'net_minor', 'tax_minor', 'gross_minor', 'open_minor', 'taken'], 'properties' => ['id' => ['type' => ['string', 'null']], 'number' => ['type' => 'string'], 'date' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer'], 'gross_minor' => ['type' => 'integer'], 'open_minor' => ['type' => 'integer'], 'taken' => ['type' => 'boolean']]]],
            'before_down_payments' => ['type' => ['object', 'null'], 'description' => 'The whole before the down payments; net_minor, tax_minor and gross_minor of the invoice are what is left of it.', 'properties' => ['net_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer'], 'gross_minor' => ['type' => 'integer'], 'groups' => ['type' => 'array', 'items' => ['type' => 'object']]]],
            'replaces_id' => ['type' => ['string', 'null']], 'copied_from_id' => ['type' => ['string', 'null']], 'intro' => ['type' => ['string', 'null']], 'closing' => ['type' => ['string', 'null']], 'internal_note' => ['type' => ['string', 'null']], 'discount_ppm' => ['type' => 'integer', 'description' => 'Discount on the whole in millionths; set with PUT discount, in percent.'], 'discount_minor' => ['type' => 'integer'], 'cancels_id' => ['type' => ['string', 'null']], 'credits_id' => ['type' => ['string', 'null']],
            'lines' => ['type' => 'array', 'items' => self::LINE],
            'fields' => ['type' => ['object', 'array']],
            'looks' => SecondLooks::SCHEMA,
            'payments' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'paid_on', 'amount_minor'], 'properties' => ['id' => ['type' => 'string'], 'paid_on' => ['type' => 'string'], 'amount_minor' => ['type' => 'integer'], 'note' => ['type' => ['string', 'null']]]]],
        ],
    ];

    private const array DRAFT_INPUT = [
        'type' => 'object',
        'required' => ['service_from', 'service_to'],
        'properties' => [
            'service_from' => ['type' => 'string', 'format' => 'date'], 'service_to' => ['type' => 'string', 'format' => 'date'],
            'lines' => ['type' => 'array', 'maxItems' => 200, 'items' => [
                'type' => 'object',
                'required' => ['description', 'quantity', 'unit', 'unit_price', 'rate_class'],
                'properties' => [
                    'description' => ['type' => 'string'], 'quantity' => ['type' => 'string'], 'unit' => ['type' => 'string', 'enum' => ['piece', 'hour', 'day', 'flat']],
                    'unit_price' => ['type' => 'string'], 'rate_class' => ['type' => 'string', 'enum' => ['standard', 'reduced', 'goods', 'exempt']],
                    'discount' => ['type' => ['string', 'null'], 'description' => 'Discount of the line in percent, up to two decimals.'],
                ],
            ]],
        ],
    ];

    private const array DOWN_PAYMENTS = ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string'], 'description' => 'The ids of the down payments the draft takes off, all of them; left out, they stay as they are.'];

    /** All that the editor of a draft holds, for its preview. */
    private const array EDITOR_INPUT = [
        'type' => 'object',
        'required' => ['service_from', 'service_to'],
        'properties' => [
            ...self::DRAFT_INPUT['properties'],
            'intro' => ['type' => ['string', 'null']], 'closing' => ['type' => ['string', 'null']],
            'discount' => ['type' => ['string', 'null'], 'description' => 'Discount on the whole draft in percent, up to two decimals.'],
            'po_number' => ['type' => ['string', 'null']], 'contract_number' => ['type' => ['string', 'null'], 'maxLength' => 60, 'description' => 'The contract the invoice is for, also in the e-invoice (BT-12).'], 'bank_charges' => ['type' => ['string', 'null'], 'enum' => ['payer', 'shared', 'payee', null]],
            'payment_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 365, 'description' => 'Term of payment of the draft in days from the day of issue; null takes the one of the customer.'],
            'ship_to' => ['type' => ['object', 'null'], 'properties' => ['line1' => ['type' => 'string'], 'line2' => ['type' => ['string', 'null']], 'postal_code' => ['type' => ['string', 'null']], 'city' => ['type' => 'string'], 'region' => ['type' => ['string', 'null']], 'country_code' => ['type' => 'string']]],
            'values' => ['type' => 'object', 'description' => 'Own fields, key => value.'],
            'down_payments' => self::DOWN_PAYMENTS,
            'fiscal_reference' => ['type' => ['string', 'null'], 'description' => 'Needs the right to issue.'],
        ],
    ];

    #[ApiOperation(summary: 'The filtered invoices as a file ("format": csv or xlsx; filters as for the list), at most 5,000 rows, amounts in minor units. The export is audited.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'invoices')]
    public function export(Request $request, CompanyDirectory $companies, TenantContext $tenant, AuditLog $audit): Response
    {
        return InvoiceController::exportFile($request, $companies, $tenant, $audit, $this->currentUser($request));
    }

    #[ApiOperation(
        summary: 'Invoices, cancellations and credit notes: drafts first, then by number, 50 per page ("page", "status": draft, finalized or cancelled, "company_id"). Filters: "q" (number, customer), "status" (draft, finalized, cancelled, open, overdue, paid), "company_id", "from", "to" (issue date), "sort" (number, net, due_date), "dir".',
        scope: 'invoices:read',
        permission: 'invoices.view',
        response: ['type' => 'object', 'required' => ['data', 'page', 'pages'], 'properties' => ['data' => ['type' => 'array', 'items' => self::SUMMARY], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]],
        tag: 'invoices',
    )]
    public function index(Request $request, CompanyDirectory $companies, TenantContext $tenant): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
        $query = InvoiceController::filtered(InvoiceController::filters($request), $companies, $tenant);
        $page = $query->paginate(50);
        $today = self::today($tenant);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Invoice $i): array => self::summary($i, $today))->values()->all(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
        ]);
    }

    #[ApiOperation(
        summary: 'One invoice with its lines, totals and payments. An issued document shows its sealed lines; a draft its lines now, with tax and gross as the preview computes them (null while the preview has a problem). "status" is draft, finalized or cancelled; "payment_status" as in the list (open, partially_paid, paid, credited).',
        scope: 'invoices:read',
        permission: 'invoices.view',
        response: self::INVOICE,
        tag: 'invoices',
    )]
    public function show(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);

        return response()->json([...self::describe($model, $invoices, $tenant), 'looks' => InvoiceController::looksOf($model, $invoices, $this->currentUser($request))]);
    }

    #[ApiOperation(
        summary: 'What a draft would be issued as: "problems" (keys of invoices:problem.*) block issuing, "warnings" (keys of invoices:warning.*) never do, "notices" are the legal texts as printed. "seen" is the hash of all of it; finalize needs it and refuses it when anything changed since. Issued documents have no preview (404).',
        scope: 'invoices:read',
        permission: 'invoices.view',
        response: [
            'type' => 'object',
            'required' => ['problems', 'problem_details', 'warnings', 'notices', 'totals', 'seen'],
            'properties' => [
                'problems' => ['type' => 'array', 'items' => ['type' => 'string']],
                'problem_details' => ['type' => 'array', 'description' => 'Every problem in words, also those of the e-invoice, which "problems" does not name. Nothing is issued while one of them stops it.', 'items' => ['type' => 'object', 'required' => ['code', 'field', 'text', 'stops'], 'properties' => ['code' => ['type' => 'string', 'description' => 'A key of "problems", or the code of the rule of the format.'], 'field' => ['type' => 'string', 'description' => 'Where it is solved: seller.* in the settings of the company, buyer.* at the customer, draft.* on the invoice; empty when no field is known.'], 'text' => ['type' => 'string'], 'stops' => ['type' => 'boolean', 'description' => 'False for a hint: the format only warns of it.']]]],
                'warnings' => ['type' => 'array', 'items' => ['type' => 'string']], 'notices' => ['type' => 'array', 'items' => ['type' => 'string']],
                'totals' => ['type' => ['object', 'null'], 'properties' => ['currency' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer'], 'gross_minor' => ['type' => 'integer'], 'groups' => ['type' => 'array', 'items' => ['type' => 'object']]]],
                'to_pay_minor' => ['type' => ['integer', 'null'], 'description' => 'What the down payments that are taken off leave of the total.'],
                'seen' => ['type' => ['string', 'null']],
            ],
        ],
        tag: 'invoices',
    )]
    public function preview(string $invoice, Invoices $invoices): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        abort_unless($model->isDraft(), 404);
        $preview = $invoices->preview($model);
        $totals = $preview['totals'];

        return response()->json([
            'problems' => $preview['problems'],
            'problem_details' => $invoices->problems($model, $preview),
            'warnings' => [...$preview['warnings'], ...($invoices->agreedTime($model) === null ? [] : ['agreed_time']), ...($invoices->agreedHeld($model) === null ? [] : ['agreed_time_held'])],
            'notices' => $invoices->noticeTexts($preview),
            'totals' => $totals === null ? null : ['currency' => $model->currency, 'net_minor' => $totals->netMinor, 'tax_minor' => $totals->taxMinor, 'gross_minor' => $totals->grossMinor(), 'groups' => $totals->groups],
            'to_pay_minor' => $preview['rest']['gross_minor'] ?? $totals?->grossMinor(),
            'seen' => $preview['seen'],
        ]);
    }

    #[ApiOperation(
        summary: 'Check a draft as the e-invoice it would become: the schema, the rules of Projektrack and, where the operator has set a service, the official rules. Nothing is stored. "steps" is empty for a customer who gets plain PDFs. Only drafts (404 otherwise).',
        scope: 'invoices:read',
        permission: 'invoices.create',
        response: [
            'type' => 'object', 'required' => ['steps', 'problems'],
            'properties' => [
                'steps' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['step', 'state'], 'properties' => ['step' => ['type' => 'string', 'enum' => ['schema', 'rules', 'official']], 'state' => ['type' => 'string', 'enum' => ['passed', 'failed', 'not_run', 'off', 'unavailable'], 'description' => 'not_run: an earlier step failed; off: no service is set; unavailable: the service gave no answer, the invoice can still be issued.']]]],
                'problems' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['code', 'field', 'text', 'stops'], 'properties' => ['code' => ['type' => 'string'], 'field' => ['type' => 'string'], 'text' => ['type' => 'string'], 'stops' => ['type' => 'boolean', 'description' => 'False for a hint.']]]],
            ],
        ],
        tag: 'invoices',
    )]
    public function check(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        return app(InvoiceController::class)->check($request, $invoice, $invoices);
    }

    #[ApiOperation(
        summary: 'An issued invoice, cancellation or credit note as the PDF it was issued as, never rendered anew. Drafts have none (404). Every download is audited.',
        scope: 'invoices:read',
        permission: 'invoices.view',
        response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'],
        tag: 'invoices',
    )]
    public function pdf(Request $request, string $invoice, Originals $originals, AuditLog $audit): Response
    {
        return InvoiceController::pdfFile(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $originals, $audit);
    }

    #[ApiOperation(
        summary: 'A draft invoice as a PDF under a "Draft" mark, to look at before issuing: stored nowhere, no number used, nothing audited as a document. Only drafts of invoices (404 otherwise); 422 while the draft cannot be rendered, for example no tax case.',
        scope: 'invoices:read',
        permission: 'invoices.create',
        response: ['type' => 'string', 'contentMediaType' => 'application/pdf'],
        tag: 'invoices',
    )]
    public function draftPreview(Request $request, string $invoice, Invoices $invoices, InvoicePdf $pdf): Response
    {
        return InvoiceController::draftFile(Invoice::query()->findOrFail($invoice), $invoices, $pdf);
    }

    #[ApiOperation(
        summary: 'A draft with changes that are not saved, as the PDF it would print as, under a "Draft" mark. The body is all that the editor of the draft holds; nothing of it is stored, audited or numbered. PUT of the draft stores only its period and lines: texts, discount, references, own fields and the fiscal number are saved through their own routes. One preview of a person at a time (429 with Retry-After). Only drafts of invoices (404 otherwise); 422 for input a save would refuse or while the draft cannot be rendered.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: ['type' => 'string', 'contentMediaType' => 'application/pdf'],
        request: self::EDITOR_INPUT,
        tag: 'invoices',
    )]
    public function livePreview(Request $request, string $invoice, Invoices $invoices, InvoicePdf $pdf): Response
    {
        return InvoiceController::liveFile($request, Invoice::query()->findOrFail($invoice), $this->currentUser($request), $invoices, $pdf);
    }

    #[ApiOperation(
        summary: 'What a draft with changes that are not saved adds up to: the net of each free line, discount, net, tax by rate and total, as a save would bring them. The body is that of the preview; nothing is stored. While the tax can not be decided, "tax_minor" and "gross_minor" are null and "undecided" says why. One at a time for a person (429 with Retry-After); 404 for anything but a draft of an invoice, 422 for input a save would refuse.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: [
            'type' => 'object',
            'required' => ['line_nets', 'discount_minor', 'net_minor', 'groups', 'tax_minor', 'gross_minor', 'undecided'],
            'properties' => [
                'line_nets' => ['type' => 'array', 'items' => ['type' => 'integer']], 'discount_minor' => ['type' => 'integer'], 'net_minor' => ['type' => 'integer'],
                'groups' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['case' => ['type' => 'string'], 'category' => ['type' => 'string'], 'rate_ppm' => ['type' => 'integer'], 'net_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer']]]],
                'tax_minor' => ['type' => ['integer', 'null']], 'gross_minor' => ['type' => ['integer', 'null']], 'undecided' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ],
        request: self::EDITOR_INPUT,
        tag: 'invoices',
    )]
    public function liveTotals(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        return response()->json(InvoiceController::liveSums($request, Invoice::query()->findOrFail($invoice), $this->currentUser($request), $invoices));
    }

    #[ApiOperation(
        summary: 'The XML of an issued e-invoice, byte for byte as archived and checked against its hash. Drafts and documents without an XML have none (404). Every download is audited.',
        scope: 'invoices:read',
        permission: 'invoices.view',
        response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'],
        tag: 'invoices',
        notFound: true,
    )]
    public function xml(Request $request, string $invoice, Originals $originals, AuditLog $audit): Response
    {
        return InvoiceController::xmlFile(Invoice::query()->findOrFail($invoice), $this->currentUser($request), $originals, $audit);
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

    #[ApiOperation(
        summary: 'A manual draft for an active customer, with free lines. Quantities and prices are decimal strings ("1.5", "99.90"); the net amounts follow, each line rounded once.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        status: 201,
        request: ['type' => 'object', 'required' => ['company_id', 'service_from', 'service_to'], 'properties' => ['company_id' => ['type' => 'string'], ...self::DRAFT_INPUT['properties']]],
        tag: 'invoices',
        notFound: true,
    )]
    public function store(Request $request, Invoices $invoices, CompanyDirectory $companies, TenantContext $tenant): JsonResponse
    {
        [$company, $from, $to, $lines] = InvoiceController::draftInput($request, $companies);

        return response()->json(self::describe($invoices->draft($company, $from, $to, $lines, $this->currentUser($request))->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'A draft of a down payment for a customer or a project: "percent" of "base", or "amount", all net. It is an invoice of its own with a number of the same series, and a final invoice takes it off once with "down_payments". Refused (422, "down_payment") for a seller whose rules for it are not settled.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        status: 201,
        request: ['type' => 'object', 'properties' => [
            'company_id' => ['type' => 'string', 'description' => 'The customer; left out with "project_id", which brings its own.'], 'project_id' => ['type' => 'string'],
            'amount' => ['type' => 'string'], 'percent' => ['type' => 'string'], 'base' => ['type' => 'string', 'description' => 'The net sum the percent is of.'],
            'rate_class' => ['type' => 'string', 'enum' => ['standard', 'reduced', 'goods', 'exempt'], 'default' => 'standard'], 'reference' => ['type' => 'string', 'maxLength' => 120, 'description' => 'The contract or order it is for, printed in the line.'],
        ]],
        tag: 'invoices',
        notFound: true,
    )]
    public function downPayment(Request $request, Invoices $invoices, CompanyDirectory $companies, ProjectDirectory $projects, TenantContext $tenant): JsonResponse
    {
        return response()->json(self::describe($invoices->downPayment(...[...InvoiceController::downPaymentInput($request, $companies, $projects), $this->currentUser($request)])->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'A draft from the approved, billable time of a project in a period, at the rates of the time. The time is held by the draft and billed once.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        status: 201,
        request: ['type' => 'object', 'required' => ['project_id', 'period_from', 'period_to'], 'properties' => ['project_id' => ['type' => 'string'], 'period_from' => ['type' => 'string', 'format' => 'date'], 'period_to' => ['type' => 'string', 'format' => 'date']]],
        tag: 'invoices',
        notFound: true,
    )]
    public function fromTime(Request $request, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        [$project, $from, $to] = InvoiceController::timeInput($request);

        return response()->json(self::describe($invoices->draftFromTime($project, $from, $to, $this->currentUser($request))->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'Draft an invoice from an approved, current service report version with amounts. "group_by": "package" (default) or "role"; one line per group and rate, each rounded once, to the amount total of the report. The time of the report is held by the draft; a version goes into one invoice only. A report with hours of a contract with an agreed price is refused (422 on report_id, with the contract and the way out).',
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
        summary: 'Change a draft: its period and its free lines, which replace the free lines it has; lines of time and of expenses stay and are not sent. An issued document never changes (422).',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => self::DRAFT_INPUT['required'], 'properties' => [...self::DRAFT_INPUT['properties'], 'down_payments' => self::DOWN_PAYMENTS]],
        tag: 'invoices',
    )]
    public function update(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        [$from, $to, $lines] = InvoiceController::content($request);
        $advances = InvoiceController::advancesInput($request);
        $user = $this->currentUser($request);
        DB::transaction(function () use ($invoices, $model, $from, $to, $lines, $advances, $user): void {
            $invoices->change($model, $from, $to, $lines, $user);
            if ($advances !== null) {
                $invoices->takeOff($model, $advances, $user);
            }
        }, 3);

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Throw a draft away; its time and service report version can be billed again and no number was used. An issued document is never deleted (422).',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: ['type' => 'object'],
        status: 204,
        tag: 'invoices',
    )]
    public function discard(Request $request, string $invoice, Invoices $invoices): Response
    {
        $invoices->discard(Invoice::query()->findOrFail($invoice), $this->currentUser($request));

        return response()->noContent();
    }

    #[ApiOperation(
        summary: 'A new draft with the lines of an invoice (draft, issued or cancelled) as plain lines, never with its time or service report. Cancellations and credit notes are not copied (422).',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        status: 201,
        tag: 'invoices',
    )]
    public function copy(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        return response()->json(self::describe($invoices->copy(Invoice::query()->findOrFail($invoice), $this->currentUser($request))->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'Take the tax out of the unit prices of a draft whose prices were entered with it. Lines from time and expenses and lines without tax stay. Call it once: it counts from the prices as they are.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        tag: 'invoices',
    )]
    public function taxOut(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->taxOutOfPrices($model, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'A discount on the whole draft in percent ("5" or "2.5", empty removes it), rounded once on the sum of the lines and split over the tax groups.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['discount'], 'properties' => ['discount' => ['type' => ['string', 'null']]]],
        tag: 'invoices',
    )]
    public function discount(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->setDiscount($model, InvoiceController::discountInput($request), $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Opening and closing text of a draft, up to 5000 characters each. Empty means none; the text of the document design is the default. Printed, sealed on issue and part of the e-invoice (BT-22).',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'properties' => ['intro' => ['type' => ['string', 'null']], 'closing' => ['type' => ['string', 'null']]]],
        tag: 'invoices',
    )]
    public function texts(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        [$intro, $closing] = InvoiceController::textsInput($request);
        $invoices->setTexts($model, $intro, $closing, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'The internal note, also after issue. Never printed and not part of the e-invoice. Audited.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'properties' => ['internal_note' => ['type' => ['string', 'null']]]],
        tag: 'invoices',
    )]
    public function note(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $note = InvoiceController::noteInput($request);
        $invoices->setInternalNote($model, $note, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Purchase order number, contract number, ship to, bank costs and term of payment of a draft; a value that is not sent is kept, null takes it off. In the United States the ship to address decides the sales tax.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'properties' => ['payment_days' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 365, 'description' => 'Term of payment of the draft in days from the day of issue; null takes the one of the customer.'], 'bank_charges' => ['type' => ['string', 'null'], 'enum' => ['payer', 'shared', 'payee', null]], 'po_number' => ['type' => ['string', 'null']], 'contract_number' => ['type' => ['string', 'null'], 'maxLength' => 60, 'description' => 'The contract the invoice is for, also in the e-invoice (BT-12).'], 'ship_to' => ['type' => ['object', 'null'], 'required' => ['line1', 'city', 'country_code'], 'properties' => ['line1' => ['type' => 'string'], 'line2' => ['type' => ['string', 'null']], 'postal_code' => ['type' => ['string', 'null']], 'city' => ['type' => 'string'], 'region' => ['type' => ['string', 'null']], 'country_code' => ['type' => 'string']]]]],
        tag: 'invoices',
    )]
    public function references(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $changes = InvoiceController::referencesInput($request);
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->setReferences($model, $changes, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'The own fields of a draft, field key => value; the fields are those of GET /invoices/design. An empty value takes a field off. Printed ones are on the document once issued.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['values'], 'properties' => ['values' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']]]]],
        tag: 'invoices',
    )]
    public function fields(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->setCustomValues($model, InvoiceController::fieldsInput($request), $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'What another currency would do to a draft: the rate and its day, how many lines are converted and how many get their old price back, and the totals before and after. Nothing is stored. "rate" is null when every line gets its old price back; the gross amounts are null while the tax is not decided. "agreed" says that the price comes from a quote or a recurring invoice.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: ['type' => 'object', 'required' => ['currency', 'rate', 'restored', 'converted', 'agreed', 'before', 'after'], 'properties' => [
            'currency' => ['type' => 'string'],
            'rate' => ['type' => ['object', 'null'], 'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date']]],
            'restored' => ['type' => 'integer'], 'converted' => ['type' => 'integer'], 'agreed' => ['type' => 'boolean'],
            'before' => self::SUMS, 'after' => self::SUMS,
        ]],
        request: ['type' => 'object', 'required' => ['currency'], 'properties' => ['currency' => ['type' => 'string', 'enum' => ['BAM', 'EUR', 'USD']]]],
        tag: 'invoices',
    )]
    public function currencyPreview(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        return response()->json(InvoiceController::conversion(Invoice::query()->findOrFail($invoice), InvoiceController::currencyInput($request), $this->currentUser($request), $invoices));
    }

    #[ApiOperation(
        summary: 'Another currency for a draft of plain lines, its unit prices converted at the rate of today and rounded once; the rate is printed on the document. A line whose price nobody changed since a conversion gets back the one it had in that currency (S-1830). A draft of time, of a service report, of expenses or of an order keeps its currency (422).',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['currency'], 'properties' => ['currency' => ['type' => 'string', 'enum' => ['BAM', 'EUR', 'USD']]]],
        tag: 'invoices',
    )]
    public function currency(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->changeCurrency($model, InvoiceController::currencyInput($request), $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Approved expenses the customer pays for that no invoice holds and that can go on this draft, with their net amounts, at most 500. Needs the scope expenses:read as well.',
        scope: 'invoices:read',
        permission: 'invoices.create',
        response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'date', 'description', 'net_minor', 'currency'], 'properties' => ['id' => ['type' => 'string'], 'date' => ['type' => 'string', 'format' => 'date'], 'person' => ['type' => 'string'], 'description' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string']]]]]],
        tag: 'invoices',
    )]
    public function expenses(string $invoice, Invoices $invoices): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);

        return response()->json(['data' => $model->isDraft() && $model->kind === 'invoice' ? $invoices->openExpenses($model) : []]);
    }

    #[ApiOperation(
        summary: 'Add approved expenses to a draft, one line each with its net amount, converted at the rate of its day into the currency of the draft.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['ids'], 'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => 'string']], 'rate_class' => ['type' => 'string', 'enum' => ['standard', 'reduced', 'goods', 'exempt']]]],
        tag: 'invoices',
    )]
    public function addExpenses(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        [$ids, $class] = InvoiceController::expensesInput($request);
        $invoices->addExpenses($model, $ids, $class, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Take an expense off a draft; it can be billed again.',
        scope: 'invoices:write',
        permission: 'invoices.create',
        response: self::INVOICE,
        tag: 'invoices',
    )]
    public function removeExpense(Request $request, string $invoice, string $expense, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->removeExpense($model, $expense, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Record a payment of an issued invoice: "amount" as a decimal string in its currency, negative for money paid back, "paid_on" a date.',
        scope: 'invoices:write',
        permission: 'invoices.payments.record',
        response: self::INVOICE,
        status: 201,
        request: ['type' => 'object', 'required' => ['amount', 'paid_on'], 'properties' => ['amount' => ['type' => 'string'], 'paid_on' => ['type' => 'string', 'format' => 'date'], 'note' => ['type' => ['string', 'null']]]],
        tag: 'invoices',
    )]
    public function pay(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        Invoice::query()->findOrFail($invoice);
        [$model, $paidOn, $amount, $note] = InvoiceController::paymentInput($request, $invoice);
        $invoices->pay($model, $paidOn, $amount, $note, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'Choose the tax case of a draft against the rules, only a case of the country pack and only with a reason of 20 characters or more; "case": null lets the rules decide again.',
        scope: 'invoices:write',
        permission: 'invoices.tax_override',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['reason'], 'properties' => ['case' => ['type' => ['string', 'null'], 'description' => 'A tax case of the country pack of the tenant, for example DE_DOMESTIC_REDUCED.'], 'reason' => ['type' => 'string', 'minLength' => 20, 'maxLength' => 500]]],
        tag: 'invoices',
    )]
    public function taxCase(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        [$case, $reason] = InvoiceController::taxCaseInput($request);
        $invoices->override($model, $case, $reason, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Issue a draft with the next number of the tenant. "seen" is the hash of the preview the caller checked; when anything changed since, or the preview has a problem, nothing is issued (422). The scope invoices:issue stands for the fresh password the screen asks.',
        scope: 'invoices:issue',
        permission: 'invoices.finalize',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['seen'], 'properties' => ['seen' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64]]],
        tag: 'invoices',
    )]
    public function finalize(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $issued = $invoices->finalize($model, $this->currentUser($request), InvoiceController::seenInput($request));

        return response()->json(self::describe($issued->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Ask a second person for the approval an invoice, a cancellation or a credit note needs from the amount in the settings on: "action" and what that action takes ("seen", "reason", "lines"). Refused (422) when it needs none, when it was asked for already or when nobody else may give it. Needs invoices.finalize or, for a cancellation or a credit note, invoices.cancel.',
        scope: 'invoices:issue',
        permission: 'invoices.view',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['action'], 'properties' => ['action' => ['type' => 'string', 'enum' => ['finalize', 'cancel', 'credit']], 'seen' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 500], 'lines' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']]]]],
        tag: 'invoices',
    )]
    public function askLook(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        InvoiceController::askFor($request, $model, $invoices, $this->currentUser($request));

        return response()->json([...self::describe($model->refresh(), $invoices, $tenant), 'looks' => InvoiceController::looksOf($model, $invoices, $this->currentUser($request))]);
    }

    #[ApiOperation(
        summary: 'Approve or refuse what somebody else asked for. A changed draft has to be asked for again, and nobody approves what they wrote, changed or asked for. Not for tokens of an app: a person decides.',
        scope: 'invoices:issue',
        permission: 'invoices.approve',
        response: self::INVOICE,
        request: SecondLooks::ANSWER,
        tag: 'invoices',
    )]
    public function decideLook(Request $request, string $invoice, string $look, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        InvoiceController::answerLook($request, $model, $look, $invoices, $this->currentUser($request));

        return response()->json([...self::describe($model->refresh(), $invoices, $tenant), 'looks' => InvoiceController::looksOf($model, $invoices, $this->currentUser($request))]);
    }

    #[ApiOperation(
        summary: 'Cancel an issued invoice or take a credit note back by a document of its own with its own number; the answer is that document. Taking a credit note back needs a "reason". Paid or credited invoices are refused (422).',
        scope: 'invoices:issue',
        permission: 'invoices.cancel',
        response: self::INVOICE,
        status: 201,
        request: ['type' => 'object', 'properties' => ['reason' => ['type' => ['string', 'null'], 'maxLength' => 500]]],
        tag: 'invoices',
    )]
    public function cancel(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);

        return response()->json(self::describe($invoices->cancel($model, $this->currentUser($request), InvoiceController::cancelReason($request, $model))->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'A credit note for part of an issued invoice: "lines" maps a line position to the net amount to give back as a decimal string, with a "reason". The answer is the credit note.',
        scope: 'invoices:issue',
        permission: 'invoices.cancel',
        response: self::INVOICE,
        status: 201,
        request: ['type' => 'object', 'required' => ['reason', 'lines'], 'properties' => ['reason' => ['type' => 'string', 'maxLength' => 500], 'lines' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null']]]]],
        tag: 'invoices',
    )]
    public function credit(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        Invoice::query()->findOrFail($invoice);
        [$model, $credits, $reason] = InvoiceController::creditInput($request, $invoice);

        return response()->json(self::describe($invoices->credit($model, $credits, $reason, $this->currentUser($request))->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'Correct an issued invoice: its cancellation and a new draft with its lines, which holds its time and names the invoice it replaces. The answer is the new draft. Needs invoices.cancel and invoices.create.',
        scope: 'invoices:issue',
        permission: 'invoices.cancel',
        response: self::INVOICE,
        status: 201,
        tag: 'invoices',
    )]
    public function correct(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        return response()->json(self::describe($invoices->correct(Invoice::query()->findOrFail($invoice), $this->currentUser($request))->refresh(), $invoices, $tenant), 201);
    }

    #[ApiOperation(
        summary: 'Set the reference of the fiscal device on a draft (empty takes it away). An issued document is refused (422): that is "fiscal-reference", with the scope invoices:issue.',
        scope: 'invoices:write',
        permission: 'invoices.finalize',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['fiscal_reference'], 'properties' => ['fiscal_reference' => ['type' => ['string', 'null'], 'maxLength' => 120]]],
        tag: 'invoices',
    )]
    public function draftFiscal(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $invoices->setFiscalReference($model, InvoiceController::fiscalInput($request)[0], null, $this->currentUser($request), draftOnly: true);

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Set the reference a fiscal device or tax office gave a document. Set on a draft it is printed on the issued document; on an issued document a reference that is set changes only with a "reason".',
        scope: 'invoices:issue',
        permission: 'invoices.finalize',
        response: self::INVOICE,
        request: ['type' => 'object', 'required' => ['fiscal_reference'], 'properties' => ['fiscal_reference' => ['type' => 'string', 'maxLength' => 120], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 500]]],
        tag: 'invoices',
    )]
    public function fiscal(Request $request, string $invoice, Invoices $invoices, TenantContext $tenant): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        [$reference, $reason] = InvoiceController::fiscalInput($request);
        $invoices->setFiscalReference($model, $reference, $reason, $this->currentUser($request));

        return response()->json(self::describe($model->refresh(), $invoices, $tenant));
    }

    #[ApiOperation(
        summary: 'Mail an issued document: to any address, with cc, bcc, an own subject and message (placeholders {number}, {seller}) and, as multipart/form-data, one extra "attachment" of up to 10 MB (PDF, PNG, JPEG, CSV, XLSX, DOCX). At most 10 addresses, each in its own mail; 200 a day per user. Queued; drafts are refused (422).',
        scope: 'invoices:issue',
        permission: 'invoices.finalize',
        response: ['type' => 'object', 'required' => ['queued'], 'properties' => ['queued' => ['type' => 'integer']]],
        status: 202,
        request: ['type' => 'object', 'required' => ['recipients'], 'properties' => ['recipients' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string']], 'confirmed_recipients' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Addresses that never got an invoice of the customer and are no contact of theirs, or only since the last 24 hours, have to be named here as well (422 without).'], 'cc' => ['type' => 'array', 'items' => ['type' => 'string']], 'bcc' => ['type' => 'array', 'items' => ['type' => 'string']], 'subject' => ['type' => ['string', 'null']], 'message' => ['type' => ['string', 'null']]]],
        tag: 'invoices',
    )]
    public function send(Request $request, string $invoice, AuditLog $audit, FileStore $files): JsonResponse
    {
        $queued = InvoiceController::queueSending($request, Invoice::query()->findOrFail($invoice), $audit, $files, $this->currentUser($request));

        return response()->json(['queued' => $queued], 202);
    }

    #[ApiOperation(summary: 'After how many months the texts and extra files of mailed invoices are deleted; null keeps them. Invoices, their XML and that they were sent always stay.', scope: 'invoices:read', permission: 'core.settings.manage', response: self::MAIL_MONTHS, tag: 'invoices')]
    public function retention(InvoiceMails $mails): JsonResponse
    {
        return response()->json(['mail_months' => $mails->months(), 'least' => $mails->least(), 'most' => $mails->most()]);
    }

    #[ApiOperation(summary: 'Choose after how many months the texts and extra files of mailed invoices are deleted, counted from the end of the year ("least" to "most" of the country), or null to keep them.', scope: 'core:admin', permission: 'core.settings.manage', response: self::MAIL_MONTHS, request: ['type' => 'object', 'required' => ['mail_months'], 'properties' => ['mail_months' => ['type' => ['integer', 'null']]]], tag: 'invoices')]
    public function setRetention(Request $request, InvoiceMails $mails, Settings $settings): JsonResponse
    {
        $request->validate(['mail_months' => ['present', 'nullable', 'integer', "min:{$mails->least()}", "max:{$mails->most()}"]]);
        $settings->save('invoices', ['mail_months' => $request->filled('mail_months') ? $request->integer('mail_months') : null], $this->currentUser($request), only: true);

        return $this->retention($mails);
    }

    #[ApiOperation(summary: 'Note that an issued document was handed over in a portal of the customer or on paper: the day (not before the issue, not in the future) and a reference. Nothing is sent; drafts are refused (422).', scope: 'invoices:issue', permission: 'invoices.finalize', response: ['type' => 'object', 'required' => ['delivered_on'], 'properties' => ['delivered_on' => ['type' => 'string', 'format' => 'date']]], status: 201, request: ['type' => 'object', 'required' => ['channel', 'delivered_on'], 'properties' => ['channel' => ['type' => 'string', 'enum' => InvoiceDelivery::BY_HAND], 'delivered_on' => ['type' => 'string', 'format' => 'date'], 'reference' => ['type' => ['string', 'null'], 'maxLength' => 120]]], tag: 'invoices')]
    public function handOver(Request $request, string $invoice, AuditLog $audit, TenantContext $tenant): JsonResponse
    {
        InvoiceController::recordHandover($request, Invoice::query()->findOrFail($invoice), $audit, $tenant, $this->currentUser($request));

        return response()->json(['delivered_on' => $request->string('delivered_on')->toString()], 201);
    }

    #[ApiOperation(summary: 'Queue a failed mail of this document again, as it was (422 unless it failed).', scope: 'invoices:issue', permission: 'invoices.finalize', response: ['type' => 'object', 'required' => ['queued'], 'properties' => ['queued' => ['type' => 'integer']]], status: 202, request: ['type' => 'object', 'properties' => ['confirmed_recipients' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The address of the mail, where it is still new for the customer (422 without).']]], tag: 'invoices')]
    public function retry(Request $request, string $invoice, string $delivery, AuditLog $audit, InvoiceMails $mails): JsonResponse
    {
        $request->validate(['confirmed_recipients' => ['nullable', 'list', 'max:20'], 'confirmed_recipients.*' => ['string', 'max:254']]);
        $found = Invoice::query()->findOrFail($invoice);
        $again = InvoiceDelivery::query()->where('invoice_id', $found->id)->findOrFail($delivery);
        if ($again->status === 'failed') {
            $mails->ensureConfirmed($mails->unknown($found->company_id, [$again->recipient]), Lists::strings($request->array('confirmed_recipients')));
        }
        InvoiceController::queueAgain($found, $delivery, $audit, $this->currentUser($request));

        return response()->json(['queued' => 1], 202);
    }

    private static function today(TenantContext $tenant): CarbonImmutable
    {
        return CarbonImmutable::parse(now($tenant->current()->timezone)->toDateString(), 'UTC');
    }

    /** @return array<string, mixed> */
    private static function summary(Invoice $i, CarbonImmutable $today): array
    {
        $row = InvoiceController::row($i, $today);
        unset($row['advance']);

        return [...$row, 'down_payment' => $i->advance, 'status' => $i->status, 'payment_status' => $row['status'], 'company_id' => $i->company_id];
    }

    /** @return array<string, mixed> the invoice as the screen shows it */
    private static function describe(Invoice $i, Invoices $invoices, TenantContext $tenant): array
    {
        $preview = $i->isDraft() ? $invoices->preview($i) : null;
        $content = $i->isDraft() ? null : $i->content();
        // Sealed lines with the declared fields only, so the answer never follows the snapshot (security review L1).
        $lines = is_array($content['lines'] ?? null)
            ? array_map(fn (mixed $l): array => Arr::only(is_array($l) ? $l : [], array_keys(self::LINE['properties'])), $content['lines'])
            : $i->lines()->get()->map(fn (InvoiceLine $l): array => $l->only(['position', 'description', 'minutes', 'billed_minutes', 'quantity', 'unit', 'unit_price', 'rate_class', 'net_minor', 'expense_id', 'discount_ppm']))->all();

        return [
            ...self::summary($i, self::today($tenant)),
            ...$i->only(['project_id', 'service_report_id', 'credited_minor', 'fiscal_reference', 'official_check', 'override_case', 'exchange_from', 'exchange_to', 'replaces_id', 'copied_from_id', 'cancels_id', 'credits_id', 'intro', 'closing', 'internal_note']),
            'down_payment' => $i->advance, 'taken_off_by_id' => $i->taken_off_by_id, 'down_payments' => InvoiceController::advances($i, $content),
            'before_down_payments' => $content === null ? (($preview['rest'] ?? null) === null || $preview['totals'] === null ? null : ['net_minor' => $preview['totals']->netMinor, 'tax_minor' => $preview['totals']->taxMinor, 'gross_minor' => $preview['totals']->grossMinor(), 'groups' => $preview['totals']->groups]) : ($content['before_advances'] ?? null),
            'po_number' => $content === null ? $i->po_number : ($content['po_number'] ?? null), 'contract_number' => $content === null ? $i->contract_number : ($content['contract_number'] ?? null),
            'ship_to' => $content === null ? $i->ship_to : ($content['ship_to'] ?? null),
            'discount_ppm' => $content === null ? $i->discount_ppm : ($content['discount_ppm'] ?? 0),
            'discount_minor' => $preview === null ? ($content['discount_minor'] ?? 0) : array_sum(array_column($preview['totals']->groups ?? [], 'discount_minor')),
            'service_from' => $i->service_from->toDateString(), 'service_to' => $i->service_to->toDateString(),
            'exchange_rate' => $i->exchange_rate, 'exchange_date' => $i->exchange_date?->toDateString(),
            'bank_charges' => $content === null ? $i->bank_charges : ($content['bank_charges'] ?? null),
            'payment_days' => $i->payment_days,
            'tax_minor' => $preview === null ? $i->tax_minor : $preview['rest']['tax_minor'] ?? $preview['totals']?->taxMinor,
            'gross_minor' => $preview === null ? $i->gross_minor : $preview['rest']['gross_minor'] ?? $preview['totals']?->grossMinor(),
            'lines' => array_values($lines),
            // Own fields filled in (BL-068): of a draft field key => value, of an issued invoice as sealed.
            'fields' => $i->isDraft() ? (object) ($i->custom_values ?? []) : array_values(array_filter(is_array($content['fields'] ?? null) ? $content['fields'] : [], is_array(...))),
            'payments' => InvoicePayment::query()->where('invoice_id', $i->id)->orderBy('paid_on')->orderBy('created_at')->get()->map(fn (InvoicePayment $p): array => ['id' => $p->id, 'paid_on' => $p->paid_on->toDateString(), 'amount_minor' => $p->amount_minor, 'note' => $p->note])->all(),
        ];
    }
}
