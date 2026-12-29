<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\SecondLook\SecondLooks;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Quotes\Domain\CostingReader;
use Modules\Quotes\Domain\CostingSheet;
use Modules\Quotes\Domain\Deliveries;
use Modules\Quotes\Domain\DeliveryNote;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteChanged;
use Modules\Quotes\Domain\QuoteDoc;
use Modules\Quotes\Domain\QuoteFiles;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\QuotePdf;
use Modules\Quotes\Domain\Quotes;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QuoteApiController extends Controller
{
    private const array FROM_TO = ['type' => 'object', 'required' => ['from', 'to'], 'properties' => ['from' => ['type' => 'integer'], 'to' => ['type' => 'integer']]];

    private const array COSTING = ['type' => 'object', 'required' => ['seen', 'version', 'changes', 'extra', 'missing', 'unreadable', 'net_minor', 'cost_minor', 'cost_missing'], 'properties' => [
        'seen' => ['type' => 'string'], 'version' => ['type' => 'integer', 'description' => 'The version that is changed or that begins.'],
        'changes' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['key', 'position', 'description', 'both', 'taken', 'fields'], 'properties' => [
            'key' => ['type' => 'string'], 'position' => ['type' => ['integer', 'null'], 'description' => 'null for the discount on the total.'], 'description' => ['type' => 'string'],
            'both' => ['type' => 'boolean', 'description' => 'Changed in the file and, since the file was written, in the quote.'], 'taken' => ['type' => ['boolean', 'null'], 'description' => 'null while a choice in "take" is missing.'],
            'fields' => ['type' => 'object', 'description' => 'quantity, unit_cost, unit_price, discount (percent)', 'additionalProperties' => ['type' => 'object', 'required' => ['from', 'to'], 'properties' => ['from' => ['type' => ['string', 'null']], 'to' => ['type' => ['string', 'null']]]]],
        ]]],
        'extra' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Lines of the file that the quote does not have; left out.'], 'missing' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Lines of the quote that are not in the file; they stay.'],
        'unreadable' => ['type' => 'array', 'description' => 'Rows with a cell that holds no number that fits; left out.', 'items' => ['type' => 'object', 'required' => ['row', 'description', 'fields'], 'properties' => ['row' => ['type' => 'integer'], 'description' => ['type' => 'string'], 'fields' => ['type' => 'array', 'items' => ['type' => 'string']]]]],
        'net_minor' => self::FROM_TO, 'cost_minor' => self::FROM_TO, 'cost_missing' => ['type' => 'boolean'],
    ]];

    private const array ROW = [
        'type' => 'object',
        'required' => ['id', 'number', 'title', 'version', 'status'],
        'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'title' => ['type' => 'string'], 'company' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'version' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => ['draft', 'sent', 'accepted', 'declined', 'expired']], 'valid_until' => ['type' => 'string', 'format' => 'date'], 'net_minor' => ['type' => 'integer']],
    ];

    private const array LINE = [
        'type' => 'object',
        'required' => ['kind', 'description', 'quantity', 'unit', 'unit_price', 'rate_class', 'choice'],
        'properties' => [
            'id' => ['type' => ['string', 'null']], 'kind' => ['type' => 'string', 'enum' => QuoteLine::KINDS], 'job_role_id' => ['type' => ['string', 'null']], 'catalog_item_id' => ['type' => ['string', 'null'], 'description' => 'The catalogue item the line was taken from; the line keeps its own values.'], 'description' => ['type' => 'string'], 'quantity' => ['type' => 'string'],
            'unit' => ['type' => 'string', 'enum' => QuoteLine::UNITS], 'unit_price' => ['type' => 'string'], 'unit_cost' => ['type' => ['string', 'null']], 'discount' => ['type' => ['string', 'null']],
            'rate_class' => ['type' => 'string', 'enum' => QuoteLine::RATE_CLASSES], 'choice' => ['type' => 'string', 'enum' => QuoteLine::CHOICES],
        ],
    ];

    private const array LOOK = ['type' => 'object', 'required' => ['look'], 'properties' => ['look' => ['type' => ['string', 'null']]]];

    private const array FILES = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'bytes', 'infected'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'bytes' => ['type' => 'integer'], 'infected' => ['type' => 'boolean']]]]]];

    /** All that the editor of a draft holds: saved, or only previewed. */
    private const array INPUT = ['type' => 'object', 'required' => ['title', 'valid_until', 'lines'], 'properties' => ['title' => ['type' => 'string'], 'valid_until' => ['type' => 'string', 'format' => 'date'], 'discount' => ['type' => ['string', 'null']], 'intro' => ['type' => ['string', 'null']], 'closing' => ['type' => ['string', 'null']], 'lines' => ['type' => 'array', 'items' => self::LINE], 'seen' => ['type' => ['string', 'null'], 'description' => 'The value of "seen" the change starts from; refused when the quote changed since.']]];

    private const array DETAILS = ['type' => 'object', 'required' => ['id', 'number', 'version', 'status', 'lines'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'title' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'project_id' => ['type' => ['string', 'null']], 'version' => ['type' => 'integer'], 'seen' => ['type' => 'string'], 'status' => ['type' => 'string'], 'buyer' => ['type' => ['object', 'null'], 'properties' => ['name' => ['type' => 'string'], 'address' => ['type' => 'string']]], 'net_minor' => ['type' => 'integer'], 'looks' => SecondLooks::SCHEMA, 'lines' => ['type' => 'array', 'items' => self::LINE]]];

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

    #[ApiOperation(summary: 'Save the draft with all its lines, or start the next version from a sent one.', scope: 'quotes:write', permission: 'quotes.create', response: self::DETAILS, request: self::INPUT, tag: 'quotes')]
    public function update(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = Quote::query()->findOrFail($quote);
        $quotes->save($model, QuoteController::input($request), $user, self::costs($user), QuoteController::seen($request));

        return response()->json($this->answer($request, $model->refresh(), $quotes));
    }

    #[ApiOperation(summary: 'Choose the look of a quote whose latest version is a draft (the looks of GET /invoices/design); null for that of its customer, else of the company.', scope: 'quotes:write', permission: 'quotes.create', response: self::LOOK, request: self::LOOK, tag: 'quotes', notFound: true, invalid: true)]
    public function look(Request $request, string $quote, Quotes $quotes, DocumentBasis $basis): JsonResponse
    {
        return response()->json(['look' => QuoteController::chooseLook($request, $quote, $quotes, $basis, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'The files that go out with a quote: of the version asked for ("version"), else the latest. "infected" says that the virus scan locked it; it is neither mailed nor offered.', scope: 'quotes:read', permission: 'quotes.view', response: self::FILES, tag: 'quotes', notFound: true)]
    public function files(Request $request, string $quote): JsonResponse
    {
        return response()->json(['data' => QuoteController::filesOf(QuoteController::version($request, Quote::query()->findOrFail($quote)))]);
    }

    #[ApiOperation(summary: 'One of these files.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes', notFound: true)]
    public function attachment(string $quote, string $file, FileStore $store): StreamedResponse
    {
        return QuoteController::fileOf($quote, $file, $store);
    }

    #[ApiOperation(summary: 'Add a file to a draft (multipart/form-data, field "file", up to 25 MB, at most 10 files). After sending it is sealed with this version.', scope: 'quotes:write', permission: 'quotes.create', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], tag: 'quotes', notFound: true)]
    public function attach(Request $request, string $quote, QuoteFiles $files): JsonResponse
    {
        return response()->json(['id' => QuoteController::upload($request, $quote, $files, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'The order of the files of a draft: "files" names all of them.', scope: 'quotes:write', permission: 'quotes.create', response: self::FILES, request: ['type' => 'object', 'required' => ['files'], 'properties' => ['files' => ['type' => 'array', 'items' => ['type' => 'string']]]], tag: 'quotes', notFound: true)]
    public function orderFiles(Request $request, string $quote, QuoteFiles $files): JsonResponse
    {
        QuoteController::arrange($request, $quote, $files, $this->currentUser($request));

        return $this->files($request, $quote);
    }

    #[ApiOperation(summary: 'Take a file off a draft. An earlier version that was sent with it keeps it.', scope: 'quotes:write', permission: 'quotes.create', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], tag: 'quotes', notFound: true)]
    public function detach(Request $request, string $quote, string $file, QuoteFiles $files): JsonResponse
    {
        $files->remove(Quote::query()->findOrFail($quote), strtolower($file), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Throw away a quote that was never sent, or only the draft of the next version of a sent one; "removed" says whether the quote is gone.', scope: 'quotes:write', permission: 'quotes.create', response: ['type' => 'object', 'required' => ['removed'], 'properties' => ['removed' => ['type' => 'boolean']]], tag: 'quotes')]
    public function discard(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['removed' => ! $quotes->discard(Quote::query()->findOrFail($quote), $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Seal and offer the draft, and mail it: "recipients" (may be empty) get a link to accept it, "cc" and "bcc" the PDF only; at most 10 addresses in all. "subject" and "message" replace the standard text and may hold {number}, {title} and {seller}.', scope: 'quotes:write', permission: 'quotes.send', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['recipients' => ['type' => 'array', 'items' => ['type' => 'string']], 'cc' => ['type' => 'array', 'items' => ['type' => 'string']], 'bcc' => ['type' => 'array', 'items' => ['type' => 'string']], 'subject' => ['type' => ['string', 'null']], 'message' => ['type' => ['string', 'null']], 'save_contacts' => ['type' => 'boolean', 'description' => 'Keep the recipients as contacts; needs crm.contacts.manage and crm:write.'], 'seen' => ['type' => ['string', 'null'], 'description' => 'The value of "seen" of the quote as it was read. Required while the latest version is a draft (422 without); 409 when something it seals changed since, with "changed": quote, customer, seller, tax, total or document.']]], tag: 'quotes')]
    public function send(Request $request, string $quote, Quotes $quotes, CompanyDirectory $companies): JsonResponse
    {
        $model = Quote::query()->findOrFail($quote);
        // A contact is a customer record: the token needs the right to write those.
        abort_if($request->boolean('save_contacts') && ! $this->currentUser($request)->tokenCan('crm:write'), 403);
        try {
            QuoteController::dispatchQuote($request, $model, $quotes, $companies, $this->currentUser($request));
        } catch (QuoteChanged $e) {
            return response()->json(['message' => $e->getMessage(), 'changed' => $e->parts], 409);
        }

        return response()->json($this->answer($request, $model, $quotes));
    }

    #[ApiOperation(summary: 'Ask a second person for the approval the quote needs from the amount in the settings on ("seen" of the draft). Refused (422) when it needs none, when it was asked for already or when nobody else may give it.', scope: 'quotes:write', permission: 'quotes.send', response: self::DETAILS, request: ['type' => 'object', 'required' => ['seen'], 'properties' => ['seen' => ['type' => 'string']]], tag: 'quotes')]
    public function askLook(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $model = Quote::query()->findOrFail($quote);
        $quotes->askLook($model, $this->currentUser($request), QuoteController::seenOrFail($request));

        return response()->json($this->answer($request, $model, $quotes));
    }

    #[ApiOperation(summary: 'Approve or refuse a quote of somebody else. A changed quote has to be asked for again, and nobody approves what they wrote, changed last or asked for. Not for tokens of an app: a person decides.', scope: 'quotes:write', permission: 'quotes.approve', response: self::DETAILS, request: SecondLooks::ANSWER, tag: 'quotes')]
    public function decideLook(Request $request, string $quote, string $look, Quotes $quotes): JsonResponse
    {
        $model = Quote::query()->findOrFail($quote);
        QuoteController::answerLook($request, $model, $look, $quotes, $this->currentUser($request));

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

    #[ApiOperation(summary: 'Enter the decision of the customer: accept (with the positions of optional and alternative lines taken; an alternative replaces the included line above it) or decline.', scope: 'quotes:write', permission: 'quotes.send', response: self::DETAILS, request: ['type' => 'object', 'required' => ['decision', 'decided_on'], 'properties' => ['version' => ['type' => 'integer', 'description' => 'The version the customer decided on. With it, the decision is refused (422) when a newer one was sent meanwhile.'], 'decision' => ['type' => 'string', 'enum' => ['accept', 'decline']], 'decided_on' => ['type' => 'string', 'format' => 'date'], 'name' => ['type' => ['string', 'null']], 'note' => ['type' => ['string', 'null']], 'positions' => ['type' => 'array', 'items' => ['type' => 'integer']]]], tag: 'quotes')]
    public function decide(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $model = Quote::query()->findOrFail($quote);
        QuoteController::decision($request, $model, $quotes, $this->currentUser($request));

        return response()->json($this->answer($request, $model, $quotes));
    }

    #[ApiOperation(summary: 'Enter the acceptance of the customer (who and which day) and make the invoice draft in one step. Both are saved or none; a prospect becomes a client. Also needs the scope invoices:write.', scope: 'quotes:write', permission: 'quotes.send', response: ['type' => 'object', 'required' => ['invoice_id'], 'properties' => ['invoice_id' => ['type' => 'string']]], request: ['type' => 'object', 'required' => ['decided_on', 'name'], 'properties' => ['version' => ['type' => 'integer', 'description' => 'The version the customer decided on. With it, the decision is refused (422) when a newer one was sent meanwhile.'], 'decided_on' => ['type' => 'string', 'format' => 'date'], 'name' => ['type' => 'string', 'maxLength' => 191], 'note' => ['type' => 'string', 'maxLength' => 500], 'positions' => ['type' => 'array', 'items' => ['type' => 'integer']], 'service_from' => ['type' => 'string', 'format' => 'date'], 'service_to' => ['type' => 'string', 'format' => 'date']]], tag: 'quotes')]
    public function acceptInvoice(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['invoice_id' => QuoteController::acceptedInvoice($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request))], 201);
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

    #[ApiOperation(summary: 'A draft of a down payment for the accepted quote: "percent" of its net, or "amount". The quote stays open for its invoice, which takes the down payment off. Refused (422) when an invoice stands for the quote, or for a seller whose rules for down payments are not settled. Also needs the scope invoices:write.', scope: 'quotes:write', permission: 'quotes.convert', response: ['type' => 'object', 'required' => ['invoice_id'], 'properties' => ['invoice_id' => ['type' => 'string']]], request: ['type' => 'object', 'properties' => ['percent' => ['type' => 'string'], 'amount' => ['type' => 'string']]], status: 201, tag: 'quotes')]
    public function downPayment(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        return response()->json(['invoice_id' => QuoteController::newDownPayment($request, Quote::query()->findOrFail($quote), $quotes, $this->currentUser($request))], 201);
    }

    #[ApiOperation(
        summary: 'A draft with changes that are not saved, as the PDF it would print as, marked as a draft. The body is that of saving; nothing of it is stored, audited or numbered. One preview of a person at a time (429 with Retry-After). Only while the latest version is a draft (404 otherwise); 422 for input a save would refuse or while the draft cannot be rendered.',
        scope: 'quotes:write',
        permission: 'quotes.create',
        response: ['type' => 'string', 'contentMediaType' => 'application/pdf'],
        request: self::INPUT,
        tag: 'quotes',
    )]
    public function livePreview(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf): Response
    {
        $user = $this->currentUser($request);

        return QuoteController::liveFile($request, Quote::query()->findOrFail($quote), $quotes, $pdf, $user, self::costs($user));
    }

    #[ApiOperation(summary: 'The quote as PDF; a draft is marked as one.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes')]
    public function pdf(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit): Response
    {
        return QuoteController::pdfFile($request, Quote::query()->findOrFail($quote), $quotes, $pdf, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'The order confirmation of an accepted quote as PDF; before it is made a marked preview.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes', notFound: true)]
    public function confirmationPdf(Request $request, string $quote, Quotes $quotes, QuotePdf $pdf, AuditLog $audit): Response
    {
        return QuoteController::confirmationFile(Quote::query()->findOrFail($quote), $quotes, $pdf, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'Make the order confirmation of an accepted quote, once, with its own number.', scope: 'quotes:write', permission: 'quotes.convert', response: ['type' => 'object', 'required' => ['number', 'issued_on'], 'properties' => ['number' => ['type' => 'string'], 'issued_on' => ['type' => 'string', 'format' => 'date']]], status: 201, tag: 'quotes', notFound: true)]
    public function confirm(Request $request, string $quote, Quotes $quotes): JsonResponse
    {
        $made = $quotes->confirm(Quote::query()->findOrFail($quote), $this->currentUser($request));

        return response()->json(['number' => $made->number, 'issued_on' => $made->issued_on->toDateString()], 201);
    }

    #[ApiOperation(summary: 'The delivery notes of a quote and what is left to deliver of its accepted lines.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'object', 'required' => ['data', 'open'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'number', 'issued_on', 'cancelled'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'issued_on' => ['type' => 'string', 'format' => 'date'], 'cancelled' => ['type' => 'boolean']]]], 'open' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['position', 'description', 'unit', 'remaining'], 'properties' => ['position' => ['type' => 'integer'], 'description' => ['type' => 'string'], 'unit' => ['type' => 'string'], 'remaining' => ['type' => 'string']]]]]], tag: 'quotes', notFound: true)]
    public function deliveries(string $quote, Deliveries $deliveries): JsonResponse
    {
        $found = Quote::query()->findOrFail($quote);

        return response()->json(['data' => QuoteController::notesOf($found), 'open' => array_values($deliveries->open($found))]);
    }

    #[ApiOperation(summary: 'Take a wrong delivery note back with a reason; its quantities are open again.', scope: 'quotes:write', permission: 'quotes.convert', response: ['type' => 'object', 'required' => ['cancelled'], 'properties' => ['cancelled' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['reason'], 'properties' => ['reason' => ['type' => 'string', 'maxLength' => 500]]], tag: 'quotes', notFound: true)]
    public function cancelDelivery(Request $request, string $quote, string $note, Deliveries $deliveries): JsonResponse
    {
        $found = Quote::query()->findOrFail($quote);
        $row = DeliveryNote::query()->where('quote_id', $found->id)->findOrFail(strtolower($note));
        $deliveries->cancel($found, $row, QuoteController::reason($request), $this->currentUser($request));

        return response()->json(['cancelled' => true]);
    }

    #[ApiOperation(summary: 'A delivery note of the quote as PDF.', scope: 'quotes:read', permission: 'quotes.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'quotes', notFound: true)]
    public function deliveryPdf(Request $request, string $quote, string $note, QuotePdf $pdf, AuditLog $audit): Response
    {
        return QuoteController::deliveryFile(Quote::query()->findOrFail($quote), $note, $pdf, $audit, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'Deliver lines of an accepted quote, in parts if wanted: quantities by position. No prices are on a delivery note. Lines taken from catalogue items that keep stock lower it; 422 when it would go below zero and the item does not allow that.', scope: 'quotes:write', permission: 'quotes.convert', response: ['type' => 'object', 'required' => ['id', 'number'], 'properties' => ['id' => ['type' => 'string'], 'number' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['quantities'], 'properties' => ['quantities' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]], tag: 'quotes', notFound: true)]
    public function deliver(Request $request, string $quote, Deliveries $deliveries): JsonResponse
    {
        $found = Quote::query()->findOrFail($quote);
        $note = $deliveries->deliver($found, QuoteController::quantities($request), $this->currentUser($request));

        return response()->json(['id' => $note->id, 'number' => $note->number], 201);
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

    #[ApiOperation(summary: 'Take the quantities, costs, prices and discounts of a changed costing (GET of the same address) back into the quote: multipart/form-data field "file", XLSX, at most 2 MB. Its sums are never read. With "preview" set nothing is saved: the answer shows each line that would change and the new totals. To take the changes over, send the file again with "seen" of that answer. A line that changed in the file and in the quote needs a choice in "take". A sent quote gets a new version. Also needs the scope rates:read and the permission rates.view_cost.', scope: 'quotes:write', permission: 'quotes.create', response: self::COSTING, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], 'preview' => ['type' => 'boolean'], 'seen' => ['type' => 'string', 'description' => 'Required without "preview".'], 'take' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['file', 'quote']], 'description' => 'By the "key" of the line.']]], requestType: 'multipart/form-data', tag: 'quotes')]
    public function readCosting(Request $request, string $quote, CostingReader $reader): JsonResponse
    {
        return response()->json(QuoteController::costingRead($request, Quote::query()->findOrFail($quote), $reader, $this->currentUser($request)));
    }

    /** @return array<string, mixed> */
    private function answer(Request $request, Quote $quote, Quotes $quotes): array
    {
        return [...$quote->only(['id', 'number', 'title', 'currency', 'company_id', 'project_id']), ...QuoteController::details($quote, QuoteController::version($request, $quote), $quotes, self::costs($this->currentUser($request))), 'looks' => QuoteController::looksOf($quote, $quote->latest(), $quotes, $this->currentUser($request))];
    }

    /** Costs through a token need its rates scope too, as project figures do. */
    private static function costs(User $user): bool
    {
        return $user->can('rates.view_cost') && $user->tokenCan('rates:read');
    }
}
