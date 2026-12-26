<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\StoredFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\IncomingInvoices;
use Modules\EinvoiceInbound\Domain\Mailboxes;
use Modules\EinvoiceInbound\Domain\PaidInvoices;
use Modules\EinvoiceInbound\Domain\SameCosts;
use Modules\Projects\Contracts\ProjectDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IncomingInvoiceApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array INT = ['type' => 'integer'];

    private const array DATE = ['type' => ['string', 'null'], 'format' => 'date'];

    private const array BY_HAND = ['type' => 'boolean', 'description' => 'Typed in by a person, not read from an e-invoice.'];

    private const array PAYMENT = ['type' => ['string', 'null'], 'enum' => ['open', 'paid', null], 'description' => 'Paid by a confirmed payment of the bank or marked by hand, else open; null for what needs no payment.'];

    private const array SAME = ['type' => ['boolean', 'null']];

    private const array STATUS = ['type' => 'string', 'enum' => ['received', 'assigned', 'rejected']];

    private const array SHARE = ['type' => 'object', 'required' => ['work_package_id', 'cost_category', 'amount_minor'], 'properties' => ['work_package_id' => self::TEXT, 'cost_category' => ['type' => 'string', 'enum' => IncomingInvoices::CATEGORIES], 'amount_minor' => self::INT]];

    private const array ROW = ['type' => 'object', 'required' => ['id', 'number', 'supplier', 'kind', 'issue_date', 'currency', 'gross_minor', 'status'], 'properties' => ['id' => self::TEXT, 'number' => self::TEXT, 'supplier' => self::TEXT, 'kind' => ['type' => 'string', 'enum' => ['invoice', 'credit_note']], 'issue_date' => self::DATE, 'due_date' => self::DATE, 'currency' => self::TEXT, 'gross_minor' => self::INT, 'status' => self::STATUS, 'problems' => self::INT, 'by_hand' => self::BY_HAND, 'payment' => self::PAYMENT, 'paid_on' => self::DATE]];

    private const array PARTY = ['type' => 'object', 'properties' => ['name' => self::TEXT, 'vat_id' => self::TEXT, 'tax_number' => self::TEXT, 'address' => self::TEXT, 'email' => self::TEXT, 'iban' => self::TEXT]];

    private const array INVOICE = ['type' => 'object', 'required' => ['id', 'number', 'status', 'currency', 'net_minor', 'tax_minor', 'gross_minor', 'cost_minor', 'lines', 'allocations'], 'properties' => [
        'id' => self::TEXT, 'number' => self::TEXT, 'status' => self::STATUS, 'kind' => self::TEXT, 'syntax' => ['type' => 'string', 'enum' => ['cii', 'ubl', 'manual'], 'description' => '"manual": typed in by a person.'], 'issue_date' => self::DATE, 'due_date' => self::DATE, 'currency' => self::TEXT, 'seller' => self::PARTY, 'buyer' => self::PARTY,
        'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['position' => self::TEXT, 'description' => self::TEXT, 'quantity' => self::TEXT, 'unit' => self::TEXT, 'unit_price' => self::TEXT, 'net_minor' => self::INT, 'rate' => self::TEXT]]],
        'net_minor' => self::INT, 'tax_minor' => self::INT, 'gross_minor' => self::INT, 'cost_minor' => self::INT, 'supplier_company_id' => ['type' => ['string', 'null']], 'sha256' => ['type' => ['string', 'null'], 'description' => 'Fingerprint of the e-invoice; null when typed in.'], 'has_file' => ['type' => 'boolean'], 'payment' => self::PAYMENT, 'paid_on' => self::DATE, 'payment_note' => ['type' => ['string', 'null']], 'paid_by_hand' => ['type' => 'boolean'], 'sender' => ['type' => ['string', 'null']],
        'problems' => ['type' => 'array', 'items' => self::TEXT], 'twin_paid' => ['type' => ['object', 'null'], 'description' => 'Another copy of the same bill that is paid already.', 'properties' => ['id' => self::TEXT, 'number' => self::TEXT]], 'allocations' => ['type' => 'array', 'items' => self::SHARE],
        'same_costs' => ['type' => 'array', 'description' => 'Approved expenses of the same amount at most 10 days from the invoice, and those answered for: "same" is null while nobody said whether it is the same cost. Empty without the rights einvoice_inbound.assign and expenses.approve, for a token also without the scope expenses:read.', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'spent_on' => self::DATE, 'person' => self::TEXT, 'description' => self::TEXT, 'amount_minor' => self::INT, 'currency' => self::TEXT, 'same' => self::SAME]]],
    ]];

    #[ApiOperation(summary: 'The newest 300 incoming invoices, received as e-invoices or typed in by a person. With "open=1" only those still to be paid.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW]]], tag: 'einvoice_inbound')]
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => IncomingInvoiceController::rows($request->boolean('open'))]);
    }

    #[ApiOperation(summary: 'An incoming invoice as read or typed in, with what does not add up and its allocations. Amounts of a credit note are negative.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.view', response: self::INVOICE, tag: 'einvoice_inbound')]
    public function show(Request $request, string $invoice, IncomingInvoices $invoices, ProjectDirectory $projects): JsonResponse
    {
        return response()->json(IncomingInvoiceController::details(IncomingInvoice::query()->findOrFail($invoice), $invoices, $projects, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'The file as it was received.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'einvoice_inbound')]
    public function original(Request $request, string $invoice, FileStore $files, AuditLog $audit): StreamedResponse
    {
        $model = IncomingInvoice::query()->whereNotNull('file_id')->findOrFail($invoice);
        $audit->record('einvoice_inbound.downloaded', $model, ['number' => $model->number], $this->currentUser($request));

        return $files->download(StoredFile::query()->whereKey($model->file_id)->firstOrFail(), false);
    }

    #[ApiOperation(summary: 'The mailbox for e-invoices, whether the last check went well, and what became of the last 50 mails. It is set up only on the screen, because it holds a password.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.mailbox.manage', response: ['type' => 'object', 'required' => ['mailbox', 'mails'], 'properties' => [
        'mailbox' => ['type' => ['object', 'null'], 'properties' => ['host' => self::TEXT, 'checked_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'error' => ['type' => ['string', 'null']]]],
        'mails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'received_at' => ['type' => 'string', 'format' => 'date-time'], 'sender' => self::TEXT, 'subject' => self::TEXT, 'results' => ['type' => ['array', 'null'], 'items' => ['type' => 'object', 'properties' => ['file' => self::TEXT, 'invoice' => ['type' => ['string', 'null']], 'error' => ['type' => ['string', 'null']]]]]]]],
    ]], tag: 'einvoice_inbound')]
    public function mailbox(Mailboxes $mailboxes): JsonResponse
    {
        $state = MailboxController::state($mailboxes);
        // Half of the access data: only on the screen, after the password was confirmed.
        unset($state['mailbox']['username']);

        return response()->json($state);
    }

    #[ApiOperation(summary: 'Take in an e-invoice: XRechnung (CII or UBL) as XML, or ZUGFeRD/Factur-X as PDF. The same file is taken only once.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.receive', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]], status: 201, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], requestType: 'multipart/form-data', tag: 'einvoice_inbound')]
    public function store(Request $request, IncomingInvoices $invoices): JsonResponse
    {
        return response()->json(['id' => IncomingInvoiceController::take($request, $invoices, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Enter an invoice of a supplier that came on paper or as a plain PDF. Net plus tax must be gross, in minor units. "country" (ISO, two letters) decides with the tax status of the company whether the tax is a cost; left out, it is the country of the supplier in the customer list, else the own one. The file (PDF, PNG, JPEG or WebP, up to 10 MB, as multipart/form-data) is optional. When an invoice of the same supplier with the same number exists, nothing is saved and the error "twin" says so; send "confirmed" to save it anyway.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.receive', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]], status: 201, request: ['type' => 'object', 'required' => ['supplier', 'number', 'issue_date', 'currency', 'net_minor', 'tax_minor', 'gross_minor'], 'properties' => ['supplier' => self::TEXT, 'number' => self::TEXT, 'country' => ['type' => ['string', 'null']], 'issue_date' => ['type' => 'string', 'format' => 'date'], 'due_date' => self::DATE, 'currency' => self::TEXT, 'net_minor' => self::INT, 'tax_minor' => self::INT, 'gross_minor' => self::INT, 'confirmed' => ['type' => 'boolean'], 'file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], requestType: 'multipart/form-data', tag: 'einvoice_inbound')]
    public function enter(Request $request, IncomingInvoices $invoices): JsonResponse
    {
        return response()->json(['id' => IncomingInvoiceController::typed($request, $invoices, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Book an incoming invoice as a cost of work packages, replacing what was booked before. The sum is at most cost_minor; the rest belongs to no project.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['status'], 'properties' => ['status' => self::STATUS]], request: ['type' => 'object', 'required' => ['allocations'], 'properties' => ['supplier_company_id' => ['type' => ['string', 'null']], 'allocations' => ['type' => 'array', 'items' => self::SHARE]]], tag: 'einvoice_inbound')]
    public function assign(Request $request, string $invoice, IncomingInvoices $invoices, CompanyDirectory $companies): JsonResponse
    {
        IncomingInvoiceController::book($request, $invoice, $invoices, $companies, $this->currentUser($request));

        return response()->json(['status' => 'assigned']);
    }

    #[ApiOperation(summary: 'Mark invoices of suppliers paid that the bank here does not see (cash, card, another account): at most 300, always the whole open amount, all of them or none. The day is not in the future in the time zone of the company. No money is moved.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['paid'], 'properties' => ['paid' => self::INT]], request: ['type' => 'object', 'required' => ['ids', 'paid_on'], 'properties' => ['ids' => ['type' => 'array', 'items' => self::TEXT], 'paid_on' => ['type' => 'string', 'format' => 'date'], 'note' => ['type' => ['string', 'null'], 'maxLength' => 120]]], tag: 'einvoice_inbound', notFound: true)]
    public function markPaid(Request $request, PaidInvoices $paid): JsonResponse
    {
        return response()->json(['paid' => IncomingInvoiceController::pay($request, $paid, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Take back that an invoice was marked paid by hand: it is open again, the record stays. A payment confirmed at the bank is taken back there.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['payment'], 'properties' => ['payment' => self::PAYMENT]], tag: 'einvoice_inbound', invalid: true)]
    public function undoPaid(Request $request, string $invoice, PaidInvoices $paid): JsonResponse
    {
        $paid->unmark($invoice, $this->currentUser($request));

        return response()->json(['payment' => 'open']);
    }

    #[ApiOperation(summary: 'Say whether an approved expense is the same cost as this invoice, so that only the invoice counts in the result of the period: "same" true or false; null takes the answer back. Neither record changes. Also needs the right expenses.approve and the scope expenses:read.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['same'], 'properties' => ['same' => self::SAME]], request: ['type' => 'object', 'required' => ['expense_id', 'same'], 'properties' => ['expense_id' => self::TEXT, 'same' => self::SAME]], tag: 'einvoice_inbound', invalid: true)]
    public function sameCost(Request $request, string $invoice, SameCosts $same): JsonResponse
    {
        return response()->json(['same' => IncomingInvoiceController::compare($request, $invoice, $same, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Reject an incoming invoice with a reason. Its file is kept. One that is paid is refused until the payment is taken back.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['status'], 'properties' => ['status' => self::STATUS]], request: ['type' => 'object', 'required' => ['reason'], 'properties' => ['reason' => self::TEXT]], tag: 'einvoice_inbound')]
    public function reject(Request $request, string $invoice, IncomingInvoices $invoices): JsonResponse
    {
        IncomingInvoiceController::refuse($request, $invoice, $invoices, $this->currentUser($request));

        return response()->json(['status' => 'rejected']);
    }
}
