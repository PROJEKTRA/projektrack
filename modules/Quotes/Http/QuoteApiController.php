<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Quotes\Domain\CostingSheet;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteDoc;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\QuotePdf;
use Modules\Quotes\Domain\Quotes;

class QuoteApiController extends Controller
{
    private const array ROW = [
        'type' => 'object',
        'required' => ['id', 'number', 'title', 'version', 'status'],
        'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'title' => ['type' => 'string'], 'company' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'version' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['draft', 'sent', 'accepted', 'declined', 'expired']], 'valid_until' => ['type' => 'string', 'format' => 'date'], 'net_minor' => ['type' => 'integer']],
    ];

    private const array LINE = [
        'type' => 'object',
        'required' => ['kind', 'description', 'quantity', 'unit', 'unit_price', 'rate_class', 'choice'],
        'properties' => [
            'id' => ['type' => ['string', 'null']], 'kind' => ['type' => 'string', 'enum' => QuoteLine::KINDS], 'job_role_id' => ['type' => ['string', 'null']], 'description' => ['type' => 'string'], 'quantity' => ['type' => 'string'],
            'unit' => ['type' => 'string', 'enum' => QuoteLine::UNITS], 'unit_price' => ['type' => 'string'], 'unit_cost' => ['type' => ['string', 'null']], 'discount' => ['type' => ['string', 'null']],
            'rate_class' => ['type' => 'string', 'enum' => QuoteLine::RATE_CLASSES], 'choice' => ['type' => 'string', 'enum' => QuoteLine::CHOICES],
        ],
    ];

    private const array DETAILS = ['type' => 'object', 'required' => ['id', 'number', 'version', 'status', 'lines'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'title' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'project_id' => ['type' => ['string', 'null']], 'version' => ['type' => 'integer'], 'seen' => ['type' => 'string'], 'status' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'lines' => ['type' => 'array', 'items' => self::LINE]]];

    #[ApiOperation(summary: 'The filtered quotes as a file ("format": csv or xlsx; filters as for the list), at most 5,000 rows, amounts in minor units. The export is audited.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes')]
    public function export(Request $request, Quotes $quotes, CompanyDirectory $companies, TenantContext $tenant, AuditLog $audit): Response
    {
        return QuoteController::exportFile($request, $quotes, $companies, $tenant, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'Quotes, newest first, with their latest version. Filters: "q" (number, title, customer), "status", "company_id", "from", "to" (day of creation), "sort" (number, net, valid_until), "dir".', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW], 'next_page' => ['type' => ['integer', 'null']]]], tag: 'quotes')]
    public function index(Request $request, Quotes $quotes, CompanyDirectory $companies, TenantContext $tenant): JsonResponse
    {
        $page = QuoteController::filtered(QuoteController::filters($request), $companies, $quotes, $tenant)->paginate(50);

        return response()->json(['data' => QuoteController::rows($page->items(), $companies, $quotes->today()), 'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null]);
    }

    #[ApiOperation(summary: 'One quote: the version asked for ("version"), else the latest. Costs and margin only with rates.view_cost and the scope rates:read.', scope: 'quotes:read', permission: 'quotes.view', response: self::DETAILS, tag: 'quotes')]
    public function show(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json($this->answer($request, Quote::query()->findOrFail($quote), $quotes));
    }

    #[ApiOperation(summary: 'Start a quote for a customer ("company_id" and "title"), in the currency of the customer, or for somebody new ("prospect", needs crm.prospects.create).', scope: 'quotes:write', permission: 'quotes.create', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['company_id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'prospect' => ['type' => 'object', 'required' => ['name', 'email', 'country_code', 'business', 'line1', 'city'], 'properties' => ['name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'country_code' => ['type' => 'string'], 'business' => ['type' => 'boolean'], 'vat_id' => ['type' => ['string', 'null']], 'contact_name' => ['type' => ['string', 'null']], 'line1' => ['type' => 'string'], 'region' => ['type' => ['string', 'null'], 'description' => 'Required in the US, as is the ZIP.'], 'postal_code' => ['type' => ['string', 'null']], 'city' => ['type' => 'string'], 'document_locale' => ['type' => ['string', 'null']]]]]], tag: 'quotes')]
    public function store(Request $request, Quotes $quotes): JsonResponse
    {
        // Somebody new is a customer record: the token needs the right to write those.
        abort_if($request->has('prospect') && ! $this->currentUser($request)->tokenCan('crm:write'), 403);

        return response()->json($this->answer($request, QuoteController::newQuote($request, $quotes, $this->currentUser($request)), $quotes));
    }

    #[ApiOperation(summary: 'Start a new draft from the latest version of a quote, for the same customer or another one of the same currency ("company_id").', scope: 'quotes:write', permission: 'quotes.create', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['company_id' => ['type' => ['string', 'null']]]], tag: 'quotes')]
    public function duplicate(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $copy = QuoteController::copy($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request));

        return response()->json($this->answer($request, $copy, $quotes));
    }

    #[ApiOperation(summary: 'Save the draft with all its lines, or start the next version from a sent one.', scope: 'quotes:write', permission: 'quotes.create', response: self::DETAILS, request: ['type' => 'object', 'required' => ['title', 'valid_until', 'lines'], 'properties' => ['title' => ['type' => 'string'], 'valid_until' => ['type' => 'string', 'format' => 'date'], 'discount' => ['type' => ['string', 'null']], 'intro' => ['type' => ['string', 'null']], 'closing' => ['type' => ['string', 'null']], 'lines' => ['type' => 'array', 'items' => self::LINE], 'seen' => ['type' => ['string', 'null'], 'description' => 'The value of "seen" the change starts from; refused when the quote changed since.']]], tag: 'quotes')]
    public function update(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = Quote::query()->findOrFail($quote);
        $quotes->save($model, QuoteController::input($request), $user, self::costs($user), QuoteController::seen($request));

        return response()->json($this->answer($request, $model->refresh(), $quotes));
    }

    #[ApiOperation(summary: 'Throw away a quote that was never sent, or only the draft of the next version of a sent one; "removed" says whether the quote is gone.', scope: 'quotes:write', permission: 'quotes.create', response: ['type' => 'object', 'required' => ['removed'], 'properties' => ['removed' => ['type' => 'boolean']]], tag: 'quotes')]
    public function discard(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['removed' => ! $quotes->discard(Quote::query()->findOrFail($quote), $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Seal and offer the draft, and mail it: "recipients" (may be empty) get a link to accept it, "cc" and "bcc" the PDF only; at most 10 addresses in all. "subject" and "message" replace the standard text and may hold {number}, {title} and {seller}.', scope: 'quotes:write', permission: 'quotes.send', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['recipients' => ['type' => 'array', 'items' => ['type' => 'string']], 'cc' => ['type' => 'array', 'items' => ['type' => 'string']], 'bcc' => ['type' => 'array', 'items' => ['type' => 'string']], 'subject' => ['type' => ['string', 'null']], 'message' => ['type' => ['string', 'null']], 'save_contacts' => ['type' => 'boolean', 'description' => 'Keep the recipients as contacts; needs crm.contacts.manage and crm:write.'], 'seen' => ['type' => ['string', 'null'], 'description' => 'The value of "seen" the change starts from; refused when the quote changed since.']]], tag: 'quotes')]
    public function send(Request $request, string $quote, Quotes $quotes, CompanyDirectory $companies): JsonResponse
    {
        $model = Quote::query()->findOrFail($quote);
        // A contact is a customer record: the token needs the right to write those.
        abort_if($request->boolean('save_contacts') && ! $this->currentUser($request)->tokenCan('crm:write'), 403);
        QuoteController::dispatchQuote($request, $model, $quotes, $companies, $this->currentUser($request));

        return response()->json($this->answer($request, $model, $quotes));
    }

    #[ApiOperation(summary: 'A new link for the customer to view, accept or decline the sent quote. It is shown only here. While the policy for external sharing is on, "recipient" names the address the link is meant for.', scope: 'quotes:write', permission: 'quotes.send', response: ['type' => 'object', 'required' => ['url', 'until'], 'properties' => ['url' => ['type' => 'string'], 'until' => ['type' => 'string', 'format' => 'date']]], request: ['type' => 'object', 'properties' => ['recipient' => ['type' => 'string', 'format' => 'email']]], tag: 'quotes')]
    public function link(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(QuoteController::newLink($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'End every link to the quote, also those in mails.', scope: 'quotes:write', permission: 'quotes.send', response: ['type' => 'object', 'required' => ['ended'], 'properties' => ['ended' => ['type' => 'integer']]], tag: 'quotes')]
    public function endLinks(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['ended' => $quotes->endLinks(Quote::query()->findOrFail($quote), $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Enter the decision of the customer: accept (with the positions of optional and alternative lines taken; an alternative replaces the included line above it) or decline.', scope: 'quotes:write', permission: 'quotes.send', response: self::DETAILS, request: ['type' => 'object', 'required' => ['decision', 'decided_on'], 'properties' => ['decision' => ['type' => 'string', 'enum' => ['accept', 'decline']], 'decided_on' => ['type' => 'string', 'format' => 'date'], 'name' => ['type' => ['string', 'null']], 'note' => ['type' => ['string', 'null']], 'positions' => ['type' => 'array', 'items' => ['type' => 'integer']]]], tag: 'quotes')]
    public function decide(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $model = Quote::query()->findOrFail($quote);
        QuoteController::decision($request, $model, $quotes, $this->currentUser($request));

        return response()->json($this->answer($request, $model, $quotes));
    }

    #[ApiOperation(summary: 'Make a project with contract, budget, work packages and agreed rates from the accepted quote. Also needs the scopes projects:write and rates:write.', scope: 'quotes:write', permission: 'quotes.convert', response: ['type' => 'object', 'required' => ['project_id'], 'properties' => ['project_id' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['name', 'start_date'], 'properties' => ['name' => ['type' => 'string'], 'start_date' => ['type' => 'string', 'format' => 'date'], 'fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'The own fields of the company by field id; every required one is asked, and a required restricted one the token user may not see refuses the start.']]], tag: 'quotes')]
    public function project(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['project_id' => QuoteController::newProject($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request))->project_id]);
    }

    #[ApiOperation(summary: 'An invoice draft with the accepted lines and discounts; its net is the accepted net, the tax is computed for the invoice. With a project, hours are left to be billed from booked time. Refused (422) when an invoice stands for the quote or the company is still a prospect. Also needs the scope invoices:write.', scope: 'quotes:write', permission: 'quotes.convert', response: ['type' => 'object', 'required' => ['invoice_id'], 'properties' => ['invoice_id' => ['type' => 'string']]], request: ['type' => 'object', 'properties' => ['service_from' => ['type' => 'string', 'format' => 'date', 'description' => 'Service period of the invoice; today when left out.'], 'service_to' => ['type' => 'string', 'format' => 'date']]], status: 201, tag: 'quotes')]
    public function invoice(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['invoice_id' => QuoteController::newInvoice($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request))], 201);
    }

    #[ApiOperation(summary: 'The quote as PDF; a draft is marked as one.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes')]
    public function pdf(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit): Response
    {
        return QuoteController::pdfFile($request, Quote::query()->findOrFail($quote), $quotes, $pdf, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'A sent quote as Word file.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes')]
    public function docx(Request $request, string $quote, QuoteDoc $doc, AuditLog $audit): Response
    {
        return QuoteController::wordFile($request, Quote::query()->findOrFail($quote), $doc, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'The costing as XLSX with formulas. Also needs the scope rates:read.', scope: 'quotes:read', permission: 'rates.view_cost', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes')]
    public function costing(Request $request, string $quote, CostingSheet $sheet, AuditLog $audit): Response
    {
        return QuoteController::costingFile($request, Quote::query()->findOrFail($quote), $sheet, $audit, $this->currentUser($request));
    }

    /** @return array<string, mixed> */
    private function answer(Request $request, Quote $quote, Quotes $quotes): array
    {
        return [...$quote->only(['id', 'number', 'title', 'currency', 'company_id', 'project_id']), ...QuoteController::details($quote, QuoteController::version($request, $quote), $quotes, self::costs($this->currentUser($request)))];
    }

    /** Costs through a token need its rates scope too, as project figures do. */
    private static function costs(User $user): bool
    {
        return $user->can('rates.view_cost') && $user->tokenCan('rates:read');
    }
}
