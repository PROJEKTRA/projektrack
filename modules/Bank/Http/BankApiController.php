<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Support\Lists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankAccount;
use Modules\Bank\Domain\BankMatch;
use Modules\Bank\Domain\BankReceipt;
use Modules\Bank\Domain\BankStatement;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Matching;
use Modules\Bank\Domain\Payouts;
use Modules\Bank\Domain\Receipts;
use Modules\Bank\Domain\Statements;
use Modules\Bank\Domain\SupplierPayouts;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Bank accounts, statements and matching over the API (S-1727, S-1728). Amounts are integer minor units. */
class BankApiController extends Controller
{
    private const array ACCOUNT = ['type' => 'object', 'required' => ['id', 'name', 'currency'], 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'currency' => ['type' => 'string'], 'account_number' => ['type' => ['string', 'null'], 'description' => 'Masked: only the last four characters.']]];

    private const array TRANSACTION = ['type' => 'object', 'required' => ['id', 'booked_on', 'amount_minor', 'currency', 'status'], 'properties' => ['id' => ['type' => 'string'], 'booked_on' => ['type' => 'string', 'format' => 'date'], 'value_on' => ['type' => ['string', 'null'], 'format' => 'date'], 'amount_minor' => ['type' => 'integer', 'description' => 'Signed: a payment received is positive.'], 'currency' => ['type' => 'string'], 'counterparty' => ['type' => ['string', 'null']], 'reference' => ['type' => ['string', 'null']], 'status' => ['type' => 'string', 'enum' => ['open', 'partial', 'matched', 'ignored']], 'source' => ['type' => 'string', 'enum' => ['camt053', 'mt940', 'csv'], 'description' => 'The format of the file it came from. A CSV file carries no balances and no account number: it is unverified.']]];

    private const array PROPOSAL = ['type' => 'object', 'required' => ['transaction_id', 'invoice_id', 'number', 'rank', 'amount_minor', 'open_minor'], 'properties' => ['transaction_id' => ['type' => 'string'], 'invoice_id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'customer' => ['type' => 'string'], 'rank' => ['type' => 'string', 'enum' => ['clear', 'number', 'rule', 'amount'], 'description' => '"rule": the account of the payer was remembered as this customer and one open invoice of it has the amount.'], 'amount_minor' => ['type' => 'integer', 'description' => 'Money of the payment.'], 'open_minor' => ['type' => 'integer', 'description' => 'Open on the invoice, in its currency.'], 'currency' => ['type' => 'string', 'description' => 'Currency of the invoice.'], 'invoice_amount_minor' => ['type' => 'integer', 'description' => 'What confirming books on the invoice, in its currency.'], 'rate' => ['type' => ['string', 'null'], 'description' => 'BAM for one EUR when the payment and the invoice differ in currency, else null. Converted proposals are confirmed one by one, on the booking day.'], 'can_remember' => ['type' => 'boolean', 'description' => 'The bank named the account of the payer and it is not remembered for this customer.'], 'together' => ['type' => 'boolean', 'description' => 'Clear, and no other clear proposal claims the invoice: it may be confirmed with others at once.']]];

    private const array PAYOUT = ['type' => 'object', 'required' => ['transaction_id', 'user_id', 'rank', 'amount_minor', 'count', 'expense_ids'], 'properties' => ['transaction_id' => ['type' => 'string'], 'user_id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'rank' => ['type' => 'string', 'enum' => ['clear', 'name', 'amount']], 'amount_minor' => ['type' => 'integer', 'description' => 'The money paid out, positive.'], 'count' => ['type' => 'integer'], 'expense_ids' => ['type' => 'array', 'items' => ['type' => 'string']]]];

    private const array SUPPLIER_PROPOSAL = ['type' => 'object', 'required' => ['transaction_id', 'invoice_id', 'number', 'supplier', 'amount_minor'], 'properties' => ['transaction_id' => ['type' => 'string'], 'invoice_id' => ['type' => 'string'], 'number' => ['type' => 'string'], 'supplier' => ['type' => 'string'], 'amount_minor' => ['type' => 'integer', 'description' => 'The money paid out, positive.']]];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    #[ApiOperation(summary: 'The bank accounts of the company. The account number is masked.', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ACCOUNT]]], tag: 'bank')]
    public function accounts(): JsonResponse
    {
        return response()->json(['data' => BankAccount::query()->orderBy('name')->get()->map(self::account(...))->all()]);
    }

    #[ApiOperation(summary: 'Add a bank account to import statements for, with an "iban" or a "domestic_number". The answer shows the last four characters only. An account the company has already is refused (422).', scope: 'bank:write', permission: 'bank.accounts.manage', status: 201, response: self::ACCOUNT, request: ['type' => 'object', 'required' => ['name', 'currency'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 80], 'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3], 'iban' => ['type' => ['string', 'null'], 'maxLength' => 42], 'domestic_number' => ['type' => ['string', 'null'], 'maxLength' => 34]]], tag: 'bank')]
    public function store(Request $request, Accounts $accounts): JsonResponse
    {
        return response()->json(self::account(BankController::made($request, $accounts, $this->currentUser($request))), 201);
    }

    #[ApiOperation(summary: 'The statements of an account, the one with the latest last day first, at most 500. "file" says whether the original of the bank is kept.', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'format', 'from', 'to', 'file'], 'properties' => ['id' => ['type' => 'string'], 'format' => ['type' => 'string'], 'from' => ['type' => 'string', 'format' => 'date'], 'to' => ['type' => 'string', 'format' => 'date'], 'file' => ['type' => 'boolean']]]]]], tag: 'bank', notFound: true)]
    public function statements(string $account): JsonResponse
    {
        $row = BankAccount::query()->findOrFail($account);

        return response()->json(['data' => BankStatement::query()->where('account_id', $row->id)->orderByDesc('to_on')->orderByDesc('id')->limit(500)->get()->map(fn (BankStatement $s): array => ['id' => $s->id, 'format' => $s->format, 'from' => $s->from_on->toDateString(), 'to' => $s->to_on->toDateString(), 'file' => $s->file_id !== null])->all()]);
    }

    #[ApiOperation(summary: 'The original of a statement as the bank gave it. It names everybody who paid: with a token of a person only, never for an app (403). Every download is audited.', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'bank', notFound: true)]
    public function file(Request $request, string $statement, FileStore $files, AuditLog $audit): StreamedResponse
    {
        return BankController::original(BankStatement::query()->findOrFail($statement), $this->currentUser($request), $files, $audit);
    }

    /** @return array{id: string, name: string, currency: string, account_number: string|null} */
    private static function account(BankAccount $a): array
    {
        return ['id' => $a->id, 'name' => $a->name, 'currency' => $a->currency, 'account_number' => BankController::masked($a->iban() ?? $a->domestic_number)];
    }

    #[ApiOperation(summary: 'The transactions of an account as the bank reported them, the latest first, at most 500, with the names and references of the other side. "status" narrows them (open, partial, matched, ignored).', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::TRANSACTION]]], tag: 'bank')]
    public function transactions(Request $request, string $account, Receipts $receipts): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'string', 'in:open,partial,matched,ignored']]);
        $row = BankAccount::query()->findOrFail($account);
        $formats = BankStatement::query()->where('account_id', $row->id)->pluck('format', 'id')->all();
        $rows = BankTransaction::query()->where('account_id', $row->id)->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))->orderByDesc('booked_on')->orderByDesc('id')->limit(500)->get();

        $of = $receipts->of(Lists::strings($rows->pluck('id')));

        return response()->json(['data' => $rows->map(fn (BankTransaction $t): array => ['id' => $t->id, 'booked_on' => $t->booked_on->toDateString(), 'value_on' => $t->value_on?->toDateString(), 'amount_minor' => $t->amount_minor, 'currency' => $t->currency, 'counterparty' => $t->counterparty_name, 'reference' => $t->reference, 'status' => $t->status, 'source' => $formats[$t->statement_id] ?? '', 'receipts' => $of[$t->id] ?? []])->all()]);
    }

    #[ApiOperation(summary: 'Import a statement file (CAMT.053, MT940 or CSV) as multipart/form-data field "file". A CSV file also needs "mapping" (date, amount or debit and credit, date_format, decimal, header), or the columns remembered for the account are used. The file is refused with 422 and a reason when it does not fit the account or the balances.', scope: 'bank:write', permission: 'bank.import', response: ['type' => 'object', 'required' => ['statements', 'added', 'duplicates'], 'properties' => ['statements' => ['type' => 'integer'], 'added' => ['type' => 'integer'], 'duplicates' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], 'mapping' => ['type' => 'object']]], requestType: 'multipart/form-data', tag: 'bank')]
    public function import(Request $request, string $account, Statements $statements): JsonResponse
    {
        return response()->json(BankController::importFile($request, BankAccount::query()->findOrFail($account), $statements, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Attach a receipt (PDF or image, multipart field "receipt") to a transaction. A receipt is kept: it can not be changed or removed.', scope: 'bank:write', permission: 'bank.match', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], status: 201, request: ['type' => 'object', 'required' => ['receipt'], 'properties' => ['receipt' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], requestType: 'multipart/form-data', tag: 'bank', notFound: true)]
    public function addReceipt(Request $request, string $transaction, Receipts $receipts): JsonResponse
    {
        $added = $receipts->add(BankTransaction::query()->findOrFail($transaction), BankController::upload($request), $this->currentUser($request));

        return response()->json(['id' => $added->id], 201);
    }

    #[ApiOperation(summary: 'A receipt file.', scope: 'bank:read', permission: 'bank.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'bank', notFound: true)]
    public function receipt(Request $request, string $receipt, Receipts $receipts, FileStore $files): StreamedResponse
    {
        return $files->download($receipts->file(BankReceipt::query()->findOrFail($receipt), $this->currentUser($request)), false);
    }

    #[ApiOperation(summary: 'Proposed matches of received payments to open invoices of the account currency, and across BAM and EUR where the payment names the invoice number; nothing is booked by asking. Needs the rights to match and to record payments on invoices, and the scopes bank:read and invoices:read.', scope: 'bank:read', permission: 'bank.match', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::PROPOSAL]]], tag: 'bank')]
    public function proposals(Request $request, string $account, Matching $matching): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_unless($user->can('invoices.payments.record') && $user->can('invoices.view'), 403);

        return response()->json(['data' => $matching->proposals(BankAccount::query()->findOrFail($account))]);
    }

    #[ApiOperation(summary: 'Confirm the proposal of one invoice for a transaction: the invoice is paid with the amount of the proposal and the booking day of the bank. With "remember" the account of the payer is kept as the customer of the invoice, for later proposals only. To split a payment by hand send "allocations" instead: up to 50 invoices of the currency of the account, each with its amount in minor units; all are booked or none, never more than the payment or than is open. Between BAM and EUR (1 EUR = 1.95583 BAM) "amount_minor" is the part of the payment: what reaches the converted open amount settles the invoice and the rest stays unallocated, less is converted and leaves at least 0.01 open. The token needs the scopes bank:write and invoices:write.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, request: ['type' => 'object', 'properties' => ['invoice_id' => ['type' => 'string'], 'remember' => ['type' => 'boolean'], 'allocations' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['invoice_id', 'amount_minor'], 'properties' => ['invoice_id' => ['type' => 'string'], 'amount_minor' => ['type' => 'integer']]]]]], tag: 'bank')]
    public function match(Request $request, string $transaction, Matching $matching): JsonResponse
    {
        BankController::confirmMatch($request, BankTransaction::query()->findOrFail($transaction), $matching, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Confirm several clear proposals at once, as listed to the person: at most 50 of those marked "together", each with its transaction, invoice and amount. Each is checked and booked by itself; one that is no longer clear or differs is not booked and counted as refused. The token needs the scopes bank:write and invoices:write.', scope: 'bank:write', permission: 'bank.match', response: ['type' => 'object', 'required' => ['booked', 'refused'], 'properties' => ['booked' => ['type' => 'integer'], 'refused' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['items'], 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['transaction_id', 'invoice_id', 'amount_minor'], 'properties' => ['transaction_id' => ['type' => 'string'], 'invoice_id' => ['type' => 'string'], 'amount_minor' => ['type' => 'integer']]]]]], tag: 'bank')]
    public function matchClear(Request $request, string $account, Matching $matching): JsonResponse
    {
        return response()->json($matching->confirmClear(BankAccount::query()->findOrFail($account), BankController::seen($request), $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Forget which customer the account of the payer of this payment stands for. Nothing booked changes.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, tag: 'bank')]
    public function forget(Request $request, string $transaction, Matching $matching): JsonResponse
    {
        $matching->forget(BankTransaction::query()->findOrFail($transaction)->id, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Set aside a received payment that pays no invoice (a loan, a return); only one without a match.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, tag: 'bank')]
    public function ignore(Request $request, string $transaction, Matching $matching): JsonResponse
    {
        $matching->ignore(BankTransaction::query()->findOrFail($transaction)->id, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Take a confirmed match back with a negative payment on the invoice; both stay in the history. The token needs the scopes bank:write and invoices:write.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, tag: 'bank')]
    public function undo(Request $request, string $match, Matching $matching): JsonResponse
    {
        $matching->undo(BankMatch::query()->findOrFail($match)->id, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Proposed matches of outgoing payments to approved expenses not paid back yet, of the account currency; nothing is marked by asking. Needs the rights to match and to approve expenses for the company, and the scopes bank:read and expenses:read.', scope: 'bank:read', permission: 'bank.match', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::PAYOUT]]], tag: 'bank')]
    public function payoutProposals(Request $request, string $account, Payouts $payouts): JsonResponse
    {
        return response()->json(['data' => $payouts->proposals(BankAccount::query()->findOrFail($account), $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Confirm the proposal for an outgoing payment: exactly the expenses of the proposal are marked paid back on the booking day of the bank. The token needs the scopes bank:write and expenses:write.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, request: ['type' => 'object', 'required' => ['expense_ids'], 'properties' => ['expense_ids' => ['type' => 'array', 'items' => ['type' => 'string']]]], tag: 'bank')]
    public function payout(Request $request, string $transaction, Payouts $payouts): JsonResponse
    {
        $ids = BankController::expenseIds($request);
        $payouts->confirm(BankTransaction::query()->findOrFail($transaction)->id, $ids, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Take the payout of a transaction back: the paid marks are removed from the expenses, the record of the match stays. The token needs the scopes bank:write and expenses:write.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, tag: 'bank', invalid: true)]
    public function undoPayout(Request $request, string $transaction, Payouts $payouts): JsonResponse
    {
        $payouts->undo(BankTransaction::query()->findOrFail($transaction)->id, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Proposed matches of outgoing payments to unpaid invoices of suppliers: the payment names the number of exactly one invoice and is its whole open amount in the currency of the account. Nothing is marked by asking. Needs a module that keeps the invoices of suppliers, the right to decide on them there and its scope to read them, besides bank:read.', scope: 'bank:read', permission: 'bank.match', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::SUPPLIER_PROPOSAL]]], tag: 'bank')]
    public function supplierProposals(Request $request, string $account, SupplierPayouts $payouts): JsonResponse
    {
        return response()->json(['data' => $payouts->proposals(BankAccount::query()->findOrFail($account), $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Confirm the proposal for an outgoing payment: the supplier invoice of the proposal is paid on the booking day of the bank. The token needs the scope bank:write and the scopes to read and write of the module that keeps the invoice.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, request: ['type' => 'object', 'required' => ['invoice_id'], 'properties' => ['invoice_id' => ['type' => 'string']]], tag: 'bank')]
    public function paySupplier(Request $request, string $transaction, SupplierPayouts $payouts): JsonResponse
    {
        $request->validate(['invoice_id' => ['required', 'string', 'size:26']]);
        $payouts->confirm(BankTransaction::query()->findOrFail($transaction)->id, $request->string('invoice_id')->toString(), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Take the payment of a supplier invoice back: the invoice and the transaction are open again, the records stay. The token needs the scope bank:write and the scopes to read and write of the module that keeps the invoice.', scope: 'bank:write', permission: 'bank.match', response: self::DONE, tag: 'bank', invalid: true)]
    public function undoSupplier(Request $request, string $transaction, SupplierPayouts $payouts): JsonResponse
    {
        $payouts->undo(BankTransaction::query()->findOrFail($transaction)->id, $this->currentUser($request));

        return response()->json(['done' => true]);
    }
}
