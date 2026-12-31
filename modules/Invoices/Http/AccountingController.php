<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Documents\Pdf;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Support\TextTable;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Domain\Ledger;

/**
 * For bookkeeping: exports, statements of account and the sales tax report
 * (PRD-US-03, PRD-US-05).
 */
class AccountingController extends Controller
{
    private const array PERIOD = ['from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date']];

    public function index(Request $request, Ledger $ledger, CompanyDirectory $companies, TenantContext $tenant): Response
    {
        [$from, $to] = self::period($request, $ledger);
        $us = $tenant->current()->country_code === 'US';

        return Inertia::render('Invoices::Accounting', [
            'from' => $from, 'to' => $to,
            'fileTypes' => [...TextTable::FORMATS, 'iif'],
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
            'salesTax' => $us ? $ledger->salesTax($from, $to) : null,
            'currency' => $tenant->current()->base_currency,
        ]);
    }

    public function export(Request $request, Ledger $ledger, AuditLog $audit): HttpResponse
    {
        $request->validate(['format' => ['required', Rule::in([...TextTable::FORMATS, 'iif'])]]);
        [$from, $to] = self::period($request, $ledger);
        $format = $request->string('format')->toString();
        if ($format === 'iif') {
            $response = new HttpResponse($ledger->iif($from, $to), 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => "attachment; filename=\"accounting-{$from}-{$to}.iif\"", 'Cache-Control' => 'private, no-store']);
        } else {
            $table = $ledger->table($from, $to);
            $response = TextTable::response("accounting-{$from}-{$to}", $format, $table['head'], $table['rows']);
        }
        $audit->record('invoices.accounting_exported', null, ['from' => $from, 'to' => $to, 'format' => $format], $this->currentUser($request));

        return $response;
    }

    #[ApiOperation(summary: 'Issued documents and payments of a period (from, to) as a file for bookkeeping, as the page gives it ("format": csv, xlsx or iif). Amounts are decimals with a point, not minor units as in the export of the list; payments and credits are negative; heads and kinds are words in the language of the person. For a program the entries as JSON are the better way. The period is the fiscal year to date when left out. Every download is audited.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], invalid: true)]
    public function apiExport(Request $request, Ledger $ledger, AuditLog $audit): HttpResponse
    {
        return $this->export($request, $ledger, $audit);
    }

    /** The statement of account of a customer, in its document language. */
    public function statement(Request $request, Ledger $ledger, CompanyDirectory $companies, DocumentBasis $basis, Pdf $pdf, AuditLog $audit): HttpResponse
    {
        [$company, $from, $to] = self::statementInput($request, $ledger);
        $buyer = $companies->billing($company, $to) ?? abort(404);
        $file = $pdf->render('invoices::statement', ['seller' => $basis->seller(), 'logo' => $basis->logo(), 'colors' => $basis->colors(companyId: $company), 'buyer' => $buyer, 'from' => $from, 'to' => $to, 'accounts' => $ledger->statement($company, $from, $to)], app(TenantLanguages::class)->official($buyer['document_locale']), $buyer['number']);
        $audit->record('invoices.statement_downloaded', null, ['company' => $buyer['number'], 'from' => $from, 'to' => $to], $this->currentUser($request));

        return new HttpResponse($file, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$buyer['number']}-{$to}.pdf\"", 'Cache-Control' => 'private, no-store']);
    }

    #[ApiOperation(summary: 'Statement of account of a customer (company_id, from, to): the balance before the period, every document and payment in it with the running balance, and the balance after it, for each currency. The period is the fiscal year to date when left out.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'properties' => [...self::PERIOD, 'accounts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['currency' => ['type' => 'string'], 'opening_minor' => ['type' => 'integer'], 'closing_minor' => ['type' => 'integer'], 'entries' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['date' => ['type' => 'string'], 'type' => ['type' => 'string'], 'number' => ['type' => 'string'], 'due_date' => ['type' => ['string', 'null']], 'amount_minor' => ['type' => 'integer'], 'balance_minor' => ['type' => 'integer']]]]]]]]], tag: 'invoices')]
    public function apiStatement(Request $request, Ledger $ledger): JsonResponse
    {
        [$company, $from, $to] = self::statementInput($request, $ledger);

        return response()->json(['from' => $from, 'to' => $to, 'accounts' => $ledger->statement($company, $from, $to)]);
    }

    #[ApiOperation(summary: 'Issued documents and payments of a period (from, to), for bookkeeping. Payments and credits are negative. The period is the fiscal year to date when left out.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'properties' => [...self::PERIOD, 'entries' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['date' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => ['invoice', 'credit_note', 'cancellation', 'payment']], 'number' => ['type' => 'string'], 'company_id' => ['type' => 'string'], 'net_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer'], 'gross_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string'], 'due_date' => ['type' => ['string', 'null']], 'down_payment' => ['type' => 'boolean', 'description' => 'An invoice that asks for a part before the work; a payment has none.']]]]]], tag: 'invoices')]
    public function apiEntries(Request $request, Ledger $ledger): JsonResponse
    {
        [$from, $to] = self::period($request, $ledger);

        return response()->json(['from' => $from, 'to' => $to, 'entries' => $ledger->entries($from, $to)]);
    }

    #[ApiOperation(summary: 'US sales tax of the documents issued in a period (from, to) by jurisdiction, for the returns of the states.', scope: 'invoices:read', permission: 'invoices.view', response: ['type' => 'object', 'properties' => [...self::PERIOD, 'jurisdictions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['state' => ['type' => 'string'], 'name' => ['type' => 'string'], 'level' => ['type' => 'string'], 'rate_ppm' => ['type' => 'integer'], 'net_minor' => ['type' => 'integer'], 'tax_minor' => ['type' => 'integer']]]]]], tag: 'invoices')]
    public function apiSalesTax(Request $request, Ledger $ledger): JsonResponse
    {
        [$from, $to] = self::period($request, $ledger);

        return response()->json(['from' => $from, 'to' => $to, 'jurisdictions' => $ledger->salesTax($from, $to)]);
    }

    /** @return array{0: string, 1: string} the fiscal year to date unless chosen */
    private static function period(Request $request, Ledger $ledger): array
    {
        // Sent but empty is a day somebody has not finished, not a period of our choice.
        $request->validate(['from' => ['sometimes', 'required', 'date_format:Y-m-d'], 'to' => ['sometimes', 'required', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])]]);
        $to = $request->filled('to') ? $request->string('to')->toString() : $ledger->today();
        if ($request->filled('from') && $request->string('from')->toString() > $to) {
            throw ValidationException::withMessages(['from' => __('validation.before_or_equal', ['attribute' => __('validation.attributes.from'), 'date' => $to])]);
        }

        return [$request->filled('from') ? $request->string('from')->toString() : $ledger->fiscalYearStart($to), $to];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private static function statementInput(Request $request, Ledger $ledger): array
    {
        $request->validate(['company_id' => ['required', 'ulid']]);

        return [strtolower($request->string('company_id')->toString()), ...self::period($request, $ledger)];
    }
}
