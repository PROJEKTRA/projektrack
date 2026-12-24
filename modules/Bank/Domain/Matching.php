<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Contracts\InvoicePayments;

/**
 * Matches the payments received to the invoices they pay (S-1728). The system proposes, a person confirms:
 * nothing is booked on an invoice without a confirmation. Money is integer minor units, a payment above what is
 * open stays on the transaction as unallocated. A payment in another currency than the invoice is matched only
 * between BAM and EUR, at the fixed rate, by the number or by hand, one at a time.
 * "amount_minor" is money of the payment; "open_minor" and "invoice_amount_minor" are money of the invoice.
 *
 * @phpstan-type Found array{transaction_id: string, invoice_id: string, number: string, customer: string, counterparty: string, rank: string, amount_minor: int, open_minor: int, currency: string, invoice_amount_minor: int, rate: string|null, can_remember: bool}
 * @phpstan-type Proposal array{transaction_id: string, invoice_id: string, number: string, customer: string, counterparty: string, rank: string, amount_minor: int, open_minor: int, currency: string, invoice_amount_minor: int, rate: string|null, can_remember: bool, together: bool}
 */
final class Matching
{
    private const int LIMIT = 200;

    /** The most proposals confirmed in one go: a list that a person can look through. */
    public const int TOGETHER = 50;

    /** The contract gives at most this many open invoices: with that many the list may be cut, so an amount alone proves nothing. */
    private const int OPEN_LIMIT = 1000;

    /** BAM for one EUR (currency board, ADR-0004). */
    public const string RATE = '1.95583';

    /** The only currencies a payment may cross: each pays invoices of the other. */
    private const array PEGGED = ['BAM' => 'EUR', 'EUR' => 'BAM'];

    public function __construct(private readonly InvoicePayments $invoices, private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    /**
     * One proposal at most per transaction: the invoice whose number is in the reference and whose open amount is
     * the money received is clear; a number with another amount comes next; an amount alone counts only when it
     * fits exactly one open invoice, the text names no invoice that is known, the payment is not partly matched
     * yet and was not booked before the invoice was issued. A credit the bank took back is never proposed.
     * For a payer a person had remembered, the amount counts only among the open invoices of that customer.
     * "together" marks the clear ones that may be confirmed at once: of two payments that claim one invoice, none,
     * and none that is converted.
     *
     * @return list<Proposal>
     */
    public function proposals(BankAccount $account, ?string $transactionId = null): array
    {
        $open = $this->payable($account->currency);
        $numbers = $this->invoices->numbers();
        $returned = $this->returned($account);
        $transactions = BankTransaction::query()->where('account_id', $account->id)->where('amount_minor', '>', 0)->where('reversal', false)
            ->whereIn('status', ['open', 'partial'])->when($transactionId !== null, fn ($q) => $q->whereKey($transactionId))->orderBy('booked_on')->orderBy('id')->limit(self::LIMIT)->get();
        $allocated = $this->allocated(array_values(array_map(static fn (BankTransaction $t): string => $t->id, $transactions->all())));
        $rules = [];
        foreach (BankRule::query()->get() as $rule) {
            $rules[$rule->iban_hash] = $rule->company_id;
        }
        $proposals = [];
        foreach ($transactions as $transaction) {
            $left = $transaction->amount_minor - ($allocated[$transaction->id] ?? 0);
            if ($left <= 0 || isset($returned[$transaction->id])) {
                continue;
            }
            $payer = $rules === [] ? null : self::payer($transaction);
            $found = self::propose($transaction, $left, $open, $numbers, isset($allocated[$transaction->id]), $payer === null ? null : ($rules[$payer] ?? null));
            if ($found !== null) {
                $proposals[] = $found;
            }
        }
        $claims = array_count_values(array_column(array_filter($proposals, static fn (array $p): bool => $p['rank'] === 'clear'), 'invoice_id'));
        // A payment that names two open invoices is for a person to look at, not to book with the others.
        $text = [];
        foreach ($transactions as $transaction) {
            $text[$transaction->id] = (string) $transaction->reference;
        }
        $namesOne = static fn (string $reference): bool => count(array_filter($open, static fn (array $i): bool => $i['open_minor'] > 0 && self::names($reference, $i['number']))) < 2;

        return array_map(static fn (array $p): array => [...$p, 'together' => $p['rank'] === 'clear' && $p['rate'] === null && $claims[$p['invoice_id']] === 1 && $namesOne($text[$p['transaction_id']])], $proposals);
    }

    /**
     * The open invoices a payment of this currency may pay: its own first, then between BAM and EUR those of the
     * other. "due_minor" is what pays one in full, in money of the payment.
     *
     * @return list<array{id: string, number: string, company_id: string, customer: string, currency: string, issue_date: string, gross_minor: int, open_minor: int, due_minor: int}>
     */
    public function payable(string $currency): array
    {
        $payable = [];
        foreach ($this->invoices->open($currency) as $invoice) {
            $payable[] = [...$invoice, 'due_minor' => $invoice['open_minor']];
        }
        if (isset(self::PEGGED[$currency])) {
            foreach ($this->invoices->open(self::PEGGED[$currency]) as $invoice) {
                $payable[] = [...$invoice, 'due_minor' => self::exchange($invoice['open_minor'], $invoice['currency'])];
            }
        }

        return $payable;
    }

    /** EUR to BAM or BAM to EUR, half up to the minor unit; both have two decimals. */
    private static function exchange(int $minor, string $from): int
    {
        $amount = BigDecimal::of($minor);

        return ($from === 'EUR' ? $amount->multipliedBy(self::RATE)->toScale(0, RoundingMode::HalfUp) : $amount->dividedBy(self::RATE, 0, RoundingMode::HalfUp))->toInt();
    }

    /**
     * What a part of a payment does to an invoice of the other currency: what reaches the due amount settles
     * what is open and no more is used; less is converted and always leaves at least 0.01 open.
     *
     * @return array{int, int} the money of the payment used, the money booked on the invoice
     */
    private static function converted(int $part, int $due, int $open, string $currency): array
    {
        return $part >= $due ? [$due, $open] : [$part, min(self::exchange($part, $currency), $open - 1)];
    }

    /**
     * The payments that the bank took back with a reversal of the same amount on the same day or later: a
     * credit by a debit, a debit by a credit. The one of the same account or name of the other side, else the
     * latest; where nothing tells them apart, all of them. A match made on such a payment stays as it
     * is: the invoice or the expenses need a person's look.
     *
     * @return array<string, true> by transaction id
     */
    public function returned(BankAccount $account): array
    {
        $paired = [];
        // The newest reversals, taken in the order they happened.
        foreach (BankTransaction::query()->where('account_id', $account->id)->where('reversal', true)->orderByDesc('booked_on')->orderByDesc('id')->limit(self::LIMIT)->get()->reverse() as $reversal) {
            $before = BankTransaction::query()->where('account_id', $account->id)->where('reversal', false)->where('amount_minor', -$reversal->amount_minor)
                ->where('booked_on', '<=', $reversal->booked_on->toDateString())->whereNotIn('id', array_keys($paired) ?: [''])->orderByDesc('booked_on')->orderByDesc('id')->limit(self::LIMIT)->get();
            // Compared here: the other side is stored encrypted.
            $iban = $reversal->counterpartyIban();
            $same = $iban === null ? $before->take(0) : $before->filter(fn (BankTransaction $t): bool => $t->counterpartyIban() === $iban);
            if ($same->isEmpty() && $reversal->counterparty_name !== null) {
                $same = $before->where('counterparty_name', $reversal->counterparty_name);
            }
            foreach ($same->isEmpty() ? $before : $same->take(1) as $taken) {
                $paired[$taken->id] = true;
            }
        }

        return $paired;
    }

    /** Whether the text of a payment names this number, as a word of its own. */
    private static function names(string $text, string $number): bool
    {
        return $number !== '' && preg_match('/(?<![A-Za-z0-9])'.preg_quote($number, '/').'(?![A-Za-z0-9])/i', $text) === 1;
    }

    /**
     * @param  list<array{id: string, number: string, company_id: string, customer: string, currency: string, issue_date: string, open_minor: int, due_minor: int, ...}>  $open
     * @param  list<string>  $numbers
     * @param  string|null  $company  the customer remembered for the account of the payer
     * @return Found|null
     */
    private static function propose(BankTransaction $transaction, int $left, array $open, array $numbers, bool $partly, ?string $company): ?array
    {
        $text = (string) $transaction->reference;
        $named = static fn (string $number): bool => self::names($text, $number);
        $best = null;
        foreach ($open as $invoice) {
            if ($invoice['open_minor'] <= 0 || ! $named($invoice['number'])) {
                continue;
            }
            $rank = $invoice['due_minor'] === $left ? 'clear' : 'number';
            if ($best === null || ($rank === 'clear' && $best['rank'] !== 'clear')) {
                $best = self::row($transaction, $invoice, $rank, min($left, $invoice['due_minor']), $company);
            }
        }
        if ($best !== null) {
            return $best;
        }
        // An amount alone never crosses a currency.
        $open = array_filter($open, static fn (array $i): bool => $i['currency'] === $transaction->currency);
        if ($partly || count($open) >= self::OPEN_LIMIT) {
            return null;
        }
        foreach ($numbers as $number) {
            if ($named($number)) {
                return null;
            }
        }
        // A remembered payer: the amount of somebody else's invoice says nothing.
        if ($company !== null) {
            $open = array_filter($open, static fn (array $i): bool => $i['company_id'] === $company);
        }
        $same = array_values(array_filter($open, static fn (array $i): bool => $i['open_minor'] === $left && $i['issue_date'] <= $transaction->booked_on->toDateString()));
        $sameAmount = array_filter($open, static fn (array $i): bool => $i['open_minor'] === $left);

        return count($sameAmount) === 1 && count($same) === 1 ? self::row($transaction, $same[0], $company === null ? 'amount' : 'rule', $left, $company) : null;
    }

    /**
     * @param  array{id: string, number: string, company_id: string, customer: string, currency: string, open_minor: int, due_minor: int, ...}  $invoice
     * @return Found
     */
    private static function row(BankTransaction $transaction, array $invoice, string $rank, int $amount, ?string $company): array
    {
        $foreign = $invoice['currency'] !== $transaction->currency;
        $booked = $foreign ? self::converted($amount, $invoice['due_minor'], $invoice['open_minor'], $transaction->currency)[1] : $amount;

        return ['transaction_id' => $transaction->id, 'invoice_id' => $invoice['id'], 'number' => $invoice['number'], 'customer' => $invoice['customer'], 'counterparty' => (string) $transaction->counterparty_name, 'rank' => $rank, 'amount_minor' => $amount, 'open_minor' => $invoice['open_minor'], 'currency' => $invoice['currency'], 'invoice_amount_minor' => $booked, 'rate' => $foreign ? self::RATE : null, 'can_remember' => $transaction->counterparty_iban_enc !== null && $company !== $invoice['company_id']];
    }

    /**
     * Confirms what the person agreed to: some invoices and the part of the transaction each one is paid with.
     * For an invoice of the other currency (BAM and EUR) the booked amount follows from that part.
     *
     * @param  list<array{invoice_id: string, amount_minor: int}>  $allocations
     * @param  array<string, string>  $ranks  the rank of the proposal per invoice id, 'manual' where there was none
     * @param  bool  $remember  keep the account of the payer as this customer; only with one invoice
     */
    public function confirm(string $transactionId, array $allocations, array $ranks, User $by, bool $remember = false): void
    {
        DB::transaction(function () use ($transactionId, $allocations, $ranks, $by, $remember): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if ($transaction->amount_minor <= 0 || $transaction->reversal || ! in_array($transaction->status, ['open', 'partial'], true)) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.not_open')]);
            }
            if (isset($this->returned(BankAccount::query()->findOrFail($transaction->account_id))[$transaction->id])) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.returned')]);
            }
            // A booked day in the future cannot be a day of payment.
            if ($transaction->booked_on->toDateString() > now($this->tenant->current()->timezone)->toDateString()) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.future')]);
            }
            // The same order everywhere, so that two confirmations at once cannot wait for each other.
            usort($allocations, static fn (array $x, array $y): int => $x['invoice_id'] <=> $y['invoice_id']);
            $sum = 0;
            $ids = [];
            foreach ($allocations as $a) {
                if ($a['amount_minor'] <= 0 || in_array($a['invoice_id'], $ids, true)) {
                    throw ValidationException::withMessages(['amount' => __('bank:matching.amount')]);
                }
                $ids[] = $a['invoice_id'];
                $sum += $a['amount_minor'];
            }
            $left = $transaction->amount_minor - ($this->allocated([$transaction->id])[$transaction->id] ?? 0);
            if ($allocations === [] || $sum > $left) {
                throw ValidationException::withMessages(['amount' => __('bank:matching.amount')]);
            }
            $open = [];
            foreach ($this->payable($transaction->currency) as $invoice) {
                $open[$invoice['id']] = $invoice;
            }
            $note = 'Bank '.($transaction->bank_ref ?? $transaction->booked_on->toDateString());
            $payer = self::payer($transaction);
            $rule = in_array('rule', $ranks, true) ? BankRule::query()->where('iban_hash', $payer)->value('id') : null;
            $taken = 0;
            $booking = [];
            foreach ($allocations as $a) {
                $invoice = $open[$a['invoice_id']] ?? throw ValidationException::withMessages(['invoice' => __('bank:matching.invoice_gone')]);
                $foreign = $invoice['currency'] !== $transaction->currency;
                [$used, $booked] = $foreign ? self::converted($a['amount_minor'], $invoice['due_minor'], $invoice['open_minor'], $transaction->currency) : [$a['amount_minor'], $a['amount_minor']];
                if ($booked <= 0 || $booked > $invoice['open_minor']) {
                    throw ValidationException::withMessages(['amount' => __('bank:matching.amount')]);
                }
                $payment = $this->invoices->record($invoice['id'], $invoice['currency'], $transaction->booked_on->toDateString(), $booked, $note, $by);
                $conversion = $foreign ? ['invoice_amount_minor' => $booked, 'invoice_currency' => $invoice['currency'], 'rate' => self::RATE, 'rate_on' => $transaction->booked_on->toDateString()] : [];
                $match = BankMatch::query()->create(['transaction_id' => $transaction->id, 'invoice_id' => $invoice['id'], 'payment_id' => $payment, 'amount_minor' => $used, 'rank' => $ranks[$invoice['id']] ?? 'manual', 'confirmed_on' => now($this->tenant->current()->timezone)->toDateString(), 'confirmed_by' => $by->id, ...$conversion]);
                $taken += $used;
                $booking[] = ['id' => $invoice['id'], 'amount_minor' => $used, 'rank' => $ranks[$invoice['id']] ?? 'manual', ...$conversion];
                if ($remember && $payer !== null && count($allocations) === 1) {
                    BankRule::query()->updateOrCreate(['iban_hash' => $payer], ['company_id' => $invoice['company_id'], 'match_id' => $match->id, 'created_by' => $by->id]);
                    $this->audit->record('bank.payer_remembered', $transaction, ['company' => $invoice['company_id']], $by);
                }
            }
            $transaction->update(['status' => $taken === $left ? 'matched' : 'partial']);
            $this->audit->record('bank.match_confirmed', $transaction, ['invoices' => $booking, 'amount_minor' => $taken, ...($rule === null ? [] : ['rule' => $rule])], $by);
        }, 3);
    }

    /** Confirms the proposal for one invoice: the amount and the rank are what the system proposes now, never what the caller sends. */
    public function confirmProposal(string $transactionId, string $invoiceId, User $by, bool $remember = false): void
    {
        $this->mayBook($by);
        $transaction = BankTransaction::query()->findOrFail($transactionId);
        $chosen = null;
        foreach ($this->proposals(BankAccount::query()->findOrFail($transaction->account_id), $transaction->id) as $p) {
            if ($p['invoice_id'] === $invoiceId) {
                $chosen = $p;
            }
        }
        if ($chosen === null) {
            throw ValidationException::withMessages(['invoice_id' => __('bank:matching.not_open')]);
        }
        $this->confirm($transaction->id, [['invoice_id' => $invoiceId, 'amount_minor' => $chosen['amount_minor']]], [$invoiceId => $chosen['rank']], $by, $remember);
    }

    /**
     * Confirms what the person chose by hand: several invoices or a part of one, each ranked "manual".
     *
     * @param  list<array{invoice_id: string, amount_minor: int}>  $allocations
     */
    public function confirmByHand(string $transactionId, array $allocations, User $by): void
    {
        $this->mayBook($by);
        $this->confirm($transactionId, $allocations, [], $by);
    }

    /**
     * Confirms several clear proposals the person looked at. Each one is looked at again and booked by itself, as
     * a single confirmation is: what is no longer clear, or not what the person saw, is left and counted.
     *
     * @param  list<array{transaction_id: string, invoice_id: string, amount_minor: int}>  $seen
     * @return array{booked: int, refused: int}
     */
    public function confirmClear(BankAccount $account, array $seen, User $by): array
    {
        $this->mayBook($by);
        // Looked up once; each booking checks its invoice and amount again under a lock.
        $listed = [];
        foreach ($this->proposals($account) as $p) {
            if ($p['together']) {
                $listed[$p['transaction_id']] = [$p['invoice_id'], $p['amount_minor']];
            }
        }
        $booked = 0;
        foreach ($seen as $item) {
            if (($listed[$item['transaction_id']] ?? null) !== [$item['invoice_id'], $item['amount_minor']]) {
                continue;
            }
            try {
                $this->confirm($item['transaction_id'], [['invoice_id' => $item['invoice_id'], 'amount_minor' => $item['amount_minor']]], [$item['invoice_id'] => 'clear'], $by);
                $booked++;
            } catch (ValidationException) {
                // Nothing of this one is booked; the others go on.
            }
        }

        return ['booked' => $booked, 'refused' => count($seen) - $booked];
    }

    /**
     * The payments of these whose payer is remembered.
     *
     * @param  iterable<BankTransaction>  $transactions
     * @return array<string, true> by transaction id
     */
    public function remembered(iterable $transactions): array
    {
        $known = BankRule::query()->pluck('iban_hash')->flip();
        $found = [];
        foreach ($known->isEmpty() ? [] : $transactions as $transaction) {
            if ($transaction->amount_minor > 0 && ($payer = self::payer($transaction)) !== null && $known->has($payer)) {
                $found[$transaction->id] = true;
            }
        }

        return $found;
    }

    /** Forgets whom the account of this payment's payer stands for; nothing booked changes. */
    public function forget(string $transactionId, User $by): void
    {
        DB::transaction(function () use ($transactionId, $by): void {
            $transaction = BankTransaction::query()->findOrFail($transactionId);
            $payer = self::payer($transaction);
            $rule = $payer === null ? null : BankRule::query()->where('iban_hash', $payer)->first();
            if ($rule !== null) {
                $rule->delete();
                $this->audit->record('bank.payer_forgotten', $transaction, ['rule' => $rule->id, 'company' => $rule->company_id], $by);
            }
        }, 3);
    }

    /** A credit that is no payment of an invoice (a loan, a return) is set aside; only one without a match. */
    public function ignore(string $transactionId, User $by): void
    {
        DB::transaction(function () use ($transactionId, $by): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if ($transaction->status !== 'open' || $transaction->amount_minor <= 0) {
                throw ValidationException::withMessages(['transaction' => __('bank:matching.not_open')]);
            }
            $transaction->update(['status' => 'ignored', 'ignore_reason' => 'not_invoice']);
            $this->audit->record('bank.transaction_ignored', $transaction, ['amount_minor' => $transaction->amount_minor], $by);
        }, 3);
    }

    /** Takes a confirmed match back with a negative payment; both stay in the history. */
    public function undo(string $matchId, User $by): void
    {
        if (! $by->can('invoices.payments.record')) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($matchId, $by): void {
            $match = BankMatch::query()->lockForUpdate()->findOrFail($matchId);
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($match->transaction_id);
            if ($match->reversed_at !== null) {
                throw ValidationException::withMessages(['match' => __('bank:matching.already_undone')]);
            }
            $today = now($this->tenant->current()->timezone);
            // The stored amount and currency of the invoice, never converted again. An invoice cancelled after
            // its money was given back takes no payment: the match alone comes free.
            $payment = $this->invoices->isClosed($match->invoice_id) ? null : $this->invoices->record($match->invoice_id, $match->invoice_currency ?? $transaction->currency, $today->toDateString(), -($match->invoice_amount_minor ?? $match->amount_minor), 'Bank '.($transaction->bank_ref ?? $transaction->booked_on->toDateString()).' undone', $by);
            $match->update(['reversed_at' => $today, 'reversed_by' => $by->id, 'reversal_payment_id' => $payment]);
            // What was learned from this match goes with it.
            BankRule::query()->where('match_id', $match->id)->delete();
            $left = $transaction->amount_minor - ($this->allocated([$transaction->id])[$transaction->id] ?? 0);
            $transaction->update(['status' => $left === $transaction->amount_minor ? 'open' : 'partial']);
            $this->audit->record('bank.match_undone', $transaction, ['match' => $match->id, 'invoice' => $match->invoice_id, 'payment' => $match->payment_id, 'reversal_payment' => $payment, 'amount_minor' => $match->amount_minor], $by);
        }, 3);
    }

    /**
     * The part of each transaction that is paid out to invoices now.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    public function allocated(array $ids): array
    {
        $sums = [];
        foreach (BankMatch::query()->whereIn('transaction_id', $ids)->whereNull('reversed_at')->get(['transaction_id', 'amount_minor']) as $m) {
            $sums[$m->transaction_id] = ($sums[$m->transaction_id] ?? 0) + $m->amount_minor;
        }

        return $sums;
    }

    private function mayBook(User $by): void
    {
        if (! $by->can('invoices.payments.record') || ! $by->can('invoices.view')) {
            throw new AuthorizationException;
        }
    }

    /** The account of the other side as a keyed hash, the way the module finds an IBAN again. */
    private static function payer(BankTransaction $transaction): ?string
    {
        $iban = $transaction->counterpartyIban();

        // With the company in it, so the same payer of two companies cannot be linked in the database.
        return $iban === null ? null : BankAccount::hash($transaction->tenant_id.'|'.$iban);
    }
}
