<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Http;

use App\Http\Controllers\Controller;
use App\Modules\TenantModules;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankAccount;
use Modules\Bank\Domain\BankMatch;
use Modules\Bank\Domain\BankStatement;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Matching;
use Modules\Bank\Domain\StatementRefused;
use Modules\Bank\Domain\Statements;
use Modules\Invoices\Contracts\InvoicePayments;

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
        /** @var array{name: string, currency: string, iban?: string|null, domestic_number?: string|null} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'currency' => ['required', 'string', 'size:3'],
            'iban' => ['nullable', 'string', 'max:42'],
            'domestic_number' => ['nullable', 'string', 'max:34'],
        ]);
        $account = $accounts->create($data, $this->currentUser($request));

        return to_route('bank.accounts.show', $account->id);
    }

    public function show(Request $request, string $account, TenantModules $modules): Response
    {
        $user = $this->currentUser($request);
        $row = BankAccount::query()->findOrFail($account);
        $transactions = BankTransaction::query()->where('account_id', $row->id)->orderByDesc('booked_on')->orderByDesc('id')->limit(500)->get();
        // Matching needs invoices and the right to match; without either, nothing is proposed.
        $canMatch = $user->can('bank.match') && $user->can('invoices.payments.record') && $user->can('invoices.view') && $modules->isEnabled('invoices') && app()->bound(InvoicePayments::class);
        $matching = $canMatch ? app(Matching::class) : null;
        $returned = $matching?->returned($row) ?? [];
        $matches = [];
        foreach (BankMatch::query()->whereIn('transaction_id', array_map(static fn (BankTransaction $t): string => $t->id, $transactions->all()))->whereNull('reversed_at')->orderBy('id')->get() as $m) {
            $matches[$m->transaction_id][] = ['id' => $m->id, 'amount' => self::amount($m->amount_minor, $row->currency)];
        }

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
                'negative' => $t->amount_minor < 0,
                'currency' => $t->currency,
                'counterparty' => $t->counterparty_name,
                'reference' => $t->reference,
                'status' => $t->status,
                'matches' => $matches[$t->id] ?? [],
                'returned' => isset($returned[$t->id]),
            ])->all(),
            'proposals' => $matching !== null ? array_map(fn (array $p): array => [...$p, 'amount' => self::amount($p['amount_minor'], $row->currency), 'open' => self::amount($p['open_minor'], $row->currency)], $matching->proposals($row)) : [],
            'can' => ['import' => $user->can('bank.import'), 'match' => $canMatch],
        ]);
    }

    public function import(Request $request, string $account, Statements $statements): RedirectResponse
    {
        $row = BankAccount::query()->findOrFail($account);
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => __('core:files.error_empty')]);
        }

        try {
            $result = $statements->import($row, $file, $this->currentUser($request));
        } catch (StatementRefused $refused) {
            throw ValidationException::withMessages(['file' => __("bank:refused.{$refused->reason}", $refused->values)]);
        }
        $message = $result['statements'] === 0
            ? __('bank:toast.already', ['count' => $result['duplicates']])
            : __('bank:toast.imported', ['added' => $result['added'], 'duplicates' => $result['duplicates']]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('bank.accounts.show', $row->id);
    }

    /** Confirms a proposal: the amount and the rank are the ones the system proposes now, never what the browser sends. */
    public function match(Request $request, string $transaction, Matching $matching): RedirectResponse
    {
        $user = $this->currentUser($request);
        abort_unless($user->can('invoices.payments.record') && $user->can('invoices.view'), 403);
        $request->validate(['invoice_id' => ['required', 'string', 'size:26']]);
        $row = BankTransaction::query()->findOrFail($transaction);
        $account = BankAccount::query()->findOrFail($row->account_id);
        $invoice = $request->string('invoice_id')->toString();
        $chosen = null;
        foreach ($matching->proposals($account, $row->id) as $p) {
            if ($p['invoice_id'] === $invoice) {
                $chosen = $p;
            }
        }
        if ($chosen === null) {
            throw ValidationException::withMessages(['invoice_id' => __('bank:matching.not_open')]);
        }
        $matching->confirm($row->id, [['invoice_id' => $invoice, 'amount_minor' => $chosen['amount_minor']]], [$invoice => $chosen['rank']], $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.matched')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    public function undo(Request $request, string $match, Matching $matching): RedirectResponse
    {
        abort_unless($this->currentUser($request)->can('invoices.payments.record'), 403);
        $row = BankMatch::query()->findOrFail($match);
        $account = BankTransaction::query()->findOrFail($row->transaction_id)->account_id;
        $matching->undo($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.undone')]);

        return to_route('bank.accounts.show', $account);
    }

    public function ignore(Request $request, string $transaction, Matching $matching): RedirectResponse
    {
        $row = BankTransaction::query()->findOrFail($transaction);
        $matching->ignore($row->id, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('bank:toast.ignored')]);

        return to_route('bank.accounts.show', $row->account_id);
    }

    /** Only the last four characters of an account number are shown in lists. */
    private static function masked(?string $number): ?string
    {
        return $number === null ? null : str_repeat('•', max(0, strlen($number) - 4)).substr($number, -4);
    }

    private static function amount(int $minor, string $currency): string
    {
        return Money::ofMinor($minor, $currency)->getAmount()->__toString();
    }
}
