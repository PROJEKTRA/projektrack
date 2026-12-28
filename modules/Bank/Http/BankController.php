<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Http;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\StoredFile;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Bank\Contracts\SupplierInvoices;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankAccount;
use Modules\Bank\Domain\BankMatch;
use Modules\Bank\Domain\BankPayout;
use Modules\Bank\Domain\BankReceipt;
use Modules\Bank\Domain\BankStatement;
use Modules\Bank\Domain\BankSupplierPayout;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Csv;
use Modules\Bank\Domain\Matching;
use Modules\Bank\Domain\Payouts;
use Modules\Bank\Domain\Receipts;
use Modules\Bank\Domain\StatementRefused;
use Modules\Bank\Domain\Statements;
use Modules\Bank\Domain\SupplierPayouts;
use Modules\Bank\Domain\Transfers;
use Modules\Expenses\Contracts\ExpensePayables;
use Modules\Expenses\Contracts\ExpensePayouts;
use Modules\Invoices\Contracts\InvoicePayments;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bank accounts, the import of statements and the list of transactions (S-1727).
 */
class BankController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Bank::Accounts', [
            'accounts' => BankAccount::query()->orderBy('name')->get()->map(fn (BankAccount $a): array => [
                'id' => $a->id,
                'name' => $a->name,
                'currency' => $a->currency,
                'iban' => self::masked($a->iban() ?? $a->domestic_number),
            ])->all(),
            'can' => ['manage' => $user->can('bank.accounts.manage')],
        ]);
    }

    public function store(Request $request, Accounts $accounts): RedirectResponse
    {
        return to_route('bank.accounts.show', self::made($request, $accounts, $this->currentUser($request))->id);
    }

    /** Shared by the web route and the API. */
    public static function made(Request $request, Accounts $accounts, User $user): BankAccount
    {
        /** @var array{name: string, currency: string, iban?: string|null, domestic_number?: string|null} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'currency' => ['required', 'string', 'size:3'],
            'iban' => ['nullable', 'string', 'max:42'],
            'domestic_number' => ['nullable', 'string', 'max:34'],
        ]);

        return $accounts->create($data, $user);
    }

    public function show(Request $request, string $account, TenantModules $modules): Response
    {
        $user = $this->currentUser($request);
        $row = BankAccount::query()->findOrFail($account);
        // Payments without a receipt are chosen here, so also the old ones are found (S-1732).
        $missing = $request->boolean('missing');
        $transactions = BankTransaction::query()->where('account_id', $row->id)
            ->when($missing, fn ($q) => $q->where('amount_minor', '<', 0)->whereNotIn('id', BankReceipt::query()->select('transaction_id')))
            ->orderByDesc('booked_on')->orderByDesc('id')->limit(500)->get();
        // Matching needs invoices and the right to match; without either, nothing is proposed.
        $canMatch = $user->can('bank.match') && $user->can('invoices.payments.record') && $user->can('invoices.view') && $modules->isEnabled('invoices') && app()->bound(InvoicePayments::class);
        $matching = $canMatch ? app(Matching::class) : null;
        $remembered = $matching?->remembered($transactions) ?? [];
        // Paying back expenses needs expenses, not invoices.
        $payouts = app()->bound(ExpensePayouts::class) ? app(Payouts::class) : null;
        $canPayout = $payouts?->allowed($user) ?? false;
        // Invoices of suppliers need a module that keeps them (S-1749).
        $suppliers = $user->can('bank.match') && app(SupplierInvoices::class)->allowed($user) ? app(SupplierPayouts::class) : null;
        $returned = $canMatch || $canPayout || $suppliers !== null ? app(Matching::class)->returned($row) : [];
        $formats = BankStatement::query()->where('account_id', $row->id)->pluck('format', 'id')->all();
        $matches = [];
        foreach (BankMatch::query()->whereIn('transaction_id', array_map(static fn (BankTransaction $t): string => $t->id, $transactions->all()))->whereNull('reversed_at')->orderBy('id')->get() as $m) {
            $matches[$m->transaction_id][] = ['id' => $m->id, 'amount' => self::amount($m->amount_minor, $row->currency), 'amount_minor' => $m->amount_minor];
        }

        $paid = [];
        foreach (BankPayout::query()->whereIn('transaction_id', Lists::strings($transactions->pluck('id')))->whereNull('reversed_at')->get() as $p) {
            $paid[$p->transaction_id] = ['amount_minor' => ($paid[$p->transaction_id]['amount_minor'] ?? 0) + $p->amount_minor, 'count' => ($paid[$p->transaction_id]['count'] ?? 0) + 1];
        }

        $bills = [];
        foreach (BankSupplierPayout::query()->whereIn('transaction_id', Lists::strings($transactions->pluck('id')))->whereNull('reversed_at')->get() as $p) {
            $bills[$p->transaction_id] = ['amount_minor' => $p->amount_minor];
        }

        $receipts = app(Receipts::class)->of(Lists::strings($transactions->pluck('id')));

        // A transfer file needs expenses, the right to pay back and an account of the bank with an IBAN.
        $transfers = $user->can('bank.view') && $row->iban() !== null && $modules->isEnabled('expenses') && app()->bound(ExpensePayables::class) && app(ExpensePayables::class)->allowed($user) ? app(Transfers::class)->plan($row, $user) : null;

        return Inertia::render('Bank::Account', [
            'account' => ['id' => $row->id, 'name' => $row->name, 'currency' => $row->currency, 'iban' => self::masked($row->iban() ?? $row->domestic_number)],
            'statements' => BankStatement::query()->where('account_id', $row->id)->orderByDesc('to_on')->limit(50)->get()->map(fn (BankStatement $s): array => [
                'id' => $s->id,
                'from_on' => $s->from_on->toDateString(),
                'to_on' => $s->to_on->toDateString(),
                'opening' => $s->opening_minor !== null ? self::amount($s->opening_minor, $row->currency) : null,
                'closing' => $s->closing_minor !== null ? self::amount($s->closing_minor, $row->currency) : null,
            ])->all(),
            'transactions' => $transactions->map(fn (BankTransaction $t): array => [
                'id' => $t->id,
                'booked_on' => $t->booked_on->toDateString(),
                'amount' => self::amount($t->amount_minor, $t->currency),
                // The page writes money in the format of the person; the text above is the plain decimal.
                'amount_minor' => $t->amount_minor,
                'negative' => $t->amount_minor < 0,
                'reversal' => $t->reversal,
                'currency' => $t->currency,
                'counterparty' => $t->counterparty_name,
                'reference' => $t->reference,
                'status' => $t->status,
                'matches' => $matches[$t->id] ?? [],
                'payout' => $paid[$t->id] ?? null,
                'supplier' => $bills[$t->id] ?? null,
                'receipts' => $receipts[$t->id] ?? [],
                'returned' => isset($returned[$t->id]),
                'remembered' => isset($remembered[$t->id]),
                'unverified' => ($formats[$t->statement_id] ?? '') === 'csv',
            ])->all(),
            'proposals' => $matching !== null ? self::shown(array_map(fn (array $p): array => [...$p, 'amount' => self::amount($p['amount_minor'], $row->currency), 'open' => self::amount($p['open_minor'], $row->currency)], $matching->proposals($row)), $transactions, $formats) : [],
            'payouts' => $canPayout ? $payouts->proposals($row, $user) : [],
            'supplierPayouts' => $suppliers?->proposals($row, $user) ?? [],
            // Read only when the person splits a payment by hand (S-1728).
            'openInvoices' => Inertia::optional(fn (): array => $canMatch ? array_map(static fn (array $i): array => ['id' => $i['id'], 'number' => $i['number'], 'customer' => $i['customer'], 'open_minor' => $i['open_minor'], ...($i['currency'] === $row->currency ? [] : ['currency' => $i['currency'], 'due_minor' => $i['due_minor'], 'rate' => Matching::RATE])], app(Matching::class)->payable($row->currency)) : []),
            'csvMapping' => $row->csv_mapping,
            'transfer' => $transfers === null ? null : ['ready' => array_map(fn (array $p): array => [...$p, 'amount' => self::amount($p['amount_minor'], $row->currency)], $transfers['ready']), 'missing' => array_map(fn (array $p): array => [...$p, 'amount' => self::amount($p['amount_minor'], $row->currency)], $transfers['missing']), 'sepa' => $row->currency === 'EUR'],
            // Attaching a receipt needs no invoicing module.
            'can' => ['import' => $user->can('bank.import'), 'match' => $canMatch, 'payout' => $canPayout, 'supplier' => $suppliers !== null, 'receipts' => $user->can('bank.match')],
            'missing' => $missing,
        ]);
    }

    public function import(Request $request, string $account, Statements $statements): RedirectResponse
    {
        $row = BankAccount::query()->findOrFail($account);
        $result = self::importFile($request, $row, $statements, $this->currentUser($request));
        $message = $result['statements'] === 0
            ? __('bank:toast.already', ['count' => $result['duplicates']])
            : __('bank:toast.imported', ['added' => $result['added'], 'duplicates' => $result['duplicates']]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('bank.accounts.show', $row->id);
    }

    /**
     * The file of the request into the account; a refusal of the file is a validation error of the field "file". Shared with the API.
     *
     * @return array{statements: int, added: int, duplicates: int}
     */
    public static function importFile(Request $request, BankAccount $account, Statements $statements, User $by): array
    {
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => __('core:files.error_empty')]);
        }

        try {
            return $statements->import($account, $file, $by, $request->has('mapping') ? self::mapping($request) : null);
        } catch (StatementRefused $refused) {
            throw ValidationException::withMessages(['file' => __("bank:refused.{$refused->reason}", $refused->values)]);
        }
    }

    public function match(Request $request, string $transaction, Matching $matching): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        self::confirmMatch($request, $row, $matching, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.matched')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    /** The proposal of one invoice, or the invoices and amounts the person chose by hand. Shared with the API. */
    public static function confirmMatch(Request $request, BankTransaction $transaction, Matching $matching, User $by): void
    {
        if (! $request->has('allocations')) {
            $request->validate(['invoice_id' => ['required', 'string', 'size:26'], 'remember' => ['nullable', 'boolean']]);
            $matching->confirmProposal($transaction->id, $request->string('invoice_id')->toString(), $by, $request->boolean('remember'));

            return;
        }
        /** @var array{allocations: array<array{invoice_id: string, amount_minor: int|string}>} $data */
        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1', 'max:'.Matching::TOGETHER],
            'allocations.*.invoice_id' => ['required', 'string', 'size:26', 'distinct'],
            'allocations.*.amount_minor' => ['required', 'integer', 'min:1'],
        ]);
        $matching->confirmByHand($transaction->id, array_values(array_map(static fn (array $a): array => ['invoice_id' => $a['invoice_id'], 'amount_minor' => (int) $a['amount_minor']], $data['allocations'])), $by);
    }

    public function matchClear(Request $request, string $account, Matching $matching): RedirectResponse
    {
        $row = BankAccount::query()->findOrFail($account);
        $result = $matching->confirmClear($row, self::seen($request), $this->currentUser($request));
        Inertia::flash('toast', $result['refused'] === 0
            ? ['type' => 'success', 'message' => __('bank:toast.matched_clear', ['booked' => $result['booked']])]
            : ['type' => 'warning', 'message' => __('bank:toast.matched_clear_some', ['booked' => $result['booked'], 'refused' => $result['refused']])]);

        return to_route('bank.accounts.show', $row->id);
    }

    /**
     * The proposals with what is read before booking several at once: day, text and whether the file was CSV.
     *
     * @param  array<int, array{transaction_id: string, ...}>  $proposals
     * @param  Collection<int, BankTransaction>  $transactions
     * @param  array<array-key, mixed>  $formats
     * @return array<int, array<string, mixed>>
     */
    private static function shown(array $proposals, Collection $transactions, array $formats): array
    {
        $by = [];
        foreach ($transactions as $transaction) {
            $by[$transaction->id] = $transaction;
        }

        return array_map(function (array $p) use ($by, $formats): array {
            // A filtered list may not hold it.
            $t = $by[$p['transaction_id']] ?? BankTransaction::query()->findOrFail($p['transaction_id']);

            return [...$p, 'booked_on' => $t->booked_on->toDateString(), 'reference' => $t->reference, 'unverified' => ($formats[$t->statement_id] ?? '') === 'csv'];
        }, $proposals);
    }

    /**
     * The proposals the person saw in the list. Shared with the API.
     *
     * @return list<array{transaction_id: string, invoice_id: string, amount_minor: int}>
     */
    public static function seen(Request $request): array
    {
        /** @var array{items: array<array{transaction_id: string, invoice_id: string, amount_minor: int|string}>} $data */
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.Matching::TOGETHER],
            'items.*.transaction_id' => ['required', 'string', 'size:26', 'distinct'],
            'items.*.invoice_id' => ['required', 'string', 'size:26'],
            'items.*.amount_minor' => ['required', 'integer', 'min:1'],
        ]);

        return array_values(array_map(static fn (array $i): array => ['transaction_id' => $i['transaction_id'], 'invoice_id' => $i['invoice_id'], 'amount_minor' => (int) $i['amount_minor']], $data['items']));
    }

    public function forget(Request $request, string $transaction, Matching $matching): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        $matching->forget($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.forgotten')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    /** The statement file as the bank gave it. Whoever sees the statements may take it, with a recent password; the audit says who. */
    public function file(Request $request, string $statement, FileStore $files, AuditLog $audit): StreamedResponse
    {
        return self::original(BankStatement::query()->findOrFail($statement), $this->currentUser($request), $files, $audit);
    }

    /** Shared by the web route and the API. */
    public static function original(BankStatement $row, User $user, FileStore $files, AuditLog $audit): StreamedResponse
    {
        $stored = StoredFile::query()->findOrFail($row->file_id ?? abort(404));
        $audit->record('bank.statement_downloaded', $row, ['statement' => $row->id, 'account' => $row->account_id], $user);

        return $files->download($stored, false);
    }

    /** The transfer file for the people chosen: nothing is marked paid, the payment is seen in the statement. */
    public function transfer(Request $request, string $account, Transfers $transfers, TenantModules $modules): HttpResponse
    {
        $user = $this->currentUser($request);
        abort_unless($modules->isEnabled('expenses') && app()->bound(ExpensePayables::class) && app(ExpensePayables::class)->allowed($user), 403);
        $row = BankAccount::query()->findOrFail($account);
        $request->validate(['user_ids' => ['required', 'array', 'min:1', 'max:'.Transfers::MAX], 'user_ids.*' => ['string', 'size:26'], 'execution_date' => ['required', 'regex:/^\d{4}-\d{2}-\d{2}$/', 'date_format:Y-m-d']]);
        $file = $transfers->make($row, array_values(array_filter($request->array('user_ids'), is_string(...))), $request->string('execution_date')->toString(), $user, $request->boolean('again'));

        return response($file['content'], 200, ['Content-Type' => $file['mime'].'; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"', 'Cache-Control' => 'no-store']);
    }

    public function undo(Request $request, string $match, Matching $matching): RedirectResponse
    {
        $row = BankMatch::query()->findOrFail($match);
        $account = BankTransaction::query()->findOrFail($row->transaction_id)->account_id;
        $matching->undo($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.undone')]);

        return to_route('bank.accounts.show', $account);
    }

    public function payout(Request $request, string $transaction, Payouts $payouts): RedirectResponse
    {
        $ids = self::expenseIds($request);
        $row = BankTransaction::query()->findOrFail($transaction);
        $payouts->confirm($row->id, $ids, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.paid_out')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    public function undoPayout(Request $request, string $transaction, Payouts $payouts): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        $payouts->undo($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.payout_undone')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    public function paySupplier(Request $request, string $transaction, SupplierPayouts $payouts): RedirectResponse
    {
        $request->validate(['invoice_id' => ['required', 'string', 'size:26']]);
        $row = BankTransaction::query()->findOrFail($transaction);
        $payouts->confirm($row->id, $request->string('invoice_id')->toString(), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.supplier_paid')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    public function undoSupplier(Request $request, string $transaction, SupplierPayouts $payouts): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        $payouts->undo($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.supplier_undone')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    /**
     * The expenses the person saw in the proposal. Shared with the API.
     *
     * @return list<string>
     */
    public static function expenseIds(Request $request): array
    {
        $request->validate(['expense_ids' => ['required', 'array', 'min:1', 'max:500'], 'expense_ids.*' => ['string', 'size:26', 'distinct']]);

        return array_values(array_filter($request->array('expense_ids'), is_string(...)));
    }

    public function addReceipt(Request $request, string $transaction, Receipts $receipts): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        $receipts->add($row, self::upload($request), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.receipt_added')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    public function receipt(Request $request, string $receipt, Receipts $receipts, FileStore $files): StreamedResponse
    {
        return $files->download($receipts->file(BankReceipt::query()->findOrFail($receipt), $this->currentUser($request)), false);
    }

    /** Shared by the web route and the API. */
    public static function upload(Request $request): UploadedFile
    {
        $request->validate(['receipt' => ['required', 'file']]);
        $file = $request->file('receipt');
        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }

    public function ignore(Request $request, string $transaction, Matching $matching): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        $matching->ignore($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.ignored')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    /**
     * The columns the person chose for a CSV file; the numbers arrive as text from the form.
     *
     * @return array<string, mixed>
     */
    private static function mapping(Request $request): array
    {
        $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.date' => ['required', 'integer', 'min:0', 'max:59'],
            'mapping.amount' => ['nullable', 'integer', 'min:0', 'max:59'],
            'mapping.debit' => ['nullable', 'integer', 'min:0', 'max:59'],
            'mapping.credit' => ['nullable', 'integer', 'min:0', 'max:59'],
            'mapping.reference' => ['nullable', 'integer', 'min:0', 'max:59'],
            'mapping.counterparty' => ['nullable', 'integer', 'min:0', 'max:59'],
            'mapping.date_format' => ['required', 'string', Rule::in(Csv::DATE_FORMATS)],
            'mapping.decimal' => ['required', 'string', Rule::in([',', '.'])],
            'mapping.header' => ['required', 'boolean'],
        ]);
        $in = (array) $request->input('mapping');
        $col = static fn (string $key): ?int => isset($in[$key]) && is_numeric($in[$key]) ? (int) $in[$key] : null;

        return ['date' => $col('date'), 'amount' => $col('amount'), 'debit' => $col('debit'), 'credit' => $col('credit'), 'reference' => $col('reference'), 'counterparty' => $col('counterparty'), 'date_format' => $request->string('mapping.date_format')->toString(), 'decimal' => $request->string('mapping.decimal')->toString(), 'header' => $request->boolean('mapping.header')];
    }

    /** Only the last four characters of an account number are shown in lists. */
    public static function masked(?string $number): ?string
    {
        return $number === null ? null : str_repeat('•', max(0, strlen($number) - 4)).substr($number, -4);
    }

    public static function amount(int $minor, string $currency): string
    {
        return Money::ofMinor($minor, $currency)->getAmount()->__toString();
    }
}
