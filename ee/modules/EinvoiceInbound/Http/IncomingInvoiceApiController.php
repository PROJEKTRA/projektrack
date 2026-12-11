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
use Modules\Projects\Contracts\ProjectDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IncomingInvoiceApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array INT = ['type' => 'integer'];

    private const array DATE = ['type' => ['string', 'null'], 'format' => 'date'];

    private const array STATUS = ['type' => 'string', 'enum' => ['received', 'assigned', 'rejected']];

    private const array SHARE = ['type' => 'object', 'required' => ['work_package_id', 'cost_category', 'amount_minor'], 'properties' => ['work_package_id' => self::TEXT, 'cost_category' => ['type' => 'string', 'enum' => IncomingInvoices::CATEGORIES], 'amount_minor' => self::INT]];

    private const array ROW = ['type' => 'object', 'required' => ['id', 'number', 'supplier', 'kind', 'issue_date', 'currency', 'gross_minor', 'status'], 'properties' => ['id' => self::TEXT, 'number' => self::TEXT, 'supplier' => self::TEXT, 'kind' => ['type' => 'string', 'enum' => ['invoice', 'credit_note']], 'issue_date' => self::DATE, 'due_date' => self::DATE, 'currency' => self::TEXT, 'gross_minor' => self::INT, 'status' => self::STATUS, 'problems' => self::INT]];

    private const array PARTY = ['type' => 'object', 'properties' => ['name' => self::TEXT, 'vat_id' => self::TEXT, 'tax_number' => self::TEXT, 'address' => self::TEXT, 'email' => self::TEXT, 'iban' => self::TEXT]];

    private const array INVOICE = ['type' => 'object', 'required' => ['id', 'number', 'status', 'currency', 'net_minor', 'tax_minor', 'gross_minor', 'cost_minor', 'lines', 'allocations'], 'properties' => [
        'id' => self::TEXT, 'number' => self::TEXT, 'status' => self::STATUS, 'kind' => self::TEXT, 'syntax' => self::TEXT, 'issue_date' => self::DATE, 'due_date' => self::DATE, 'currency' => self::TEXT, 'seller' => self::PARTY, 'buyer' => self::PARTY,
        'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['position' => self::TEXT, 'description' => self::TEXT, 'quantity' => self::TEXT, 'unit' => self::TEXT, 'unit_price' => self::TEXT, 'net_minor' => self::INT, 'rate' => self::TEXT]]],
        'net_minor' => self::INT, 'tax_minor' => self::INT, 'gross_minor' => self::INT, 'cost_minor' => self::INT, 'supplier_company_id' => ['type' => ['string', 'null']], 'sha256' => self::TEXT, 'sender' => ['type' => ['string', 'null']],
        'problems' => ['type' => 'array', 'items' => self::TEXT], 'allocations' => ['type' => 'array', 'items' => self::SHARE],
    ]];

    #[ApiOperation(summary: 'The newest 300 incoming e-invoices.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ROW]]], tag: 'einvoice_inbound')]
    public function index(): JsonResponse
    {
        return response()->json(['data' => IncomingInvoiceController::rows()]);
    }

    #[ApiOperation(summary: 'An incoming e-invoice as read, with what does not add up and its allocations. Amounts of a credit note are negative.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.view', response: self::INVOICE, tag: 'einvoice_inbound')]
    public function show(string $invoice, IncomingInvoices $invoices, ProjectDirectory $projects): JsonResponse
    {
        return response()->json(IncomingInvoiceController::details(IncomingInvoice::query()->findOrFail($invoice), $invoices, $projects));
    }

    #[ApiOperation(summary: 'The file as it was received.', scope: 'einvoice_inbound:read', permission: 'einvoice_inbound.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'einvoice_inbound')]
    public function original(Request $request, string $invoice, FileStore $files, AuditLog $audit): StreamedResponse
    {
        $model = IncomingInvoice::query()->findOrFail($invoice);
        $audit->record('einvoice_inbound.downloaded', $model, ['number' => $model->number], $this->currentUser($request));

        return $files->download(StoredFile::query()->findOrFail($model->file_id), false);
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

    #[ApiOperation(summary: 'Book an incoming invoice as a cost of work packages, replacing what was booked before. The sum is at most cost_minor; the rest belongs to no project.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['status'], 'properties' => ['status' => self::STATUS]], request: ['type' => 'object', 'required' => ['allocations'], 'properties' => ['supplier_company_id' => ['type' => ['string', 'null']], 'allocations' => ['type' => 'array', 'items' => self::SHARE]]], tag: 'einvoice_inbound')]
    public function assign(Request $request, string $invoice, IncomingInvoices $invoices, CompanyDirectory $companies): JsonResponse
    {
        IncomingInvoiceController::book($request, $invoice, $invoices, $companies, $this->currentUser($request));

        return response()->json(['status' => 'assigned']);
    }

    #[ApiOperation(summary: 'Reject an incoming invoice with a reason. Its file is kept.', scope: 'einvoice_inbound:write', permission: 'einvoice_inbound.assign', response: ['type' => 'object', 'required' => ['status'], 'properties' => ['status' => self::STATUS]], request: ['type' => 'object', 'required' => ['reason'], 'properties' => ['reason' => self::TEXT]], tag: 'einvoice_inbound')]
    public function reject(Request $request, string $invoice, IncomingInvoices $invoices): JsonResponse
    {
        IncomingInvoiceController::refuse($request, $invoice, $invoices, $this->currentUser($request));

        return response()->json(['status' => 'rejected']);
    }
}
