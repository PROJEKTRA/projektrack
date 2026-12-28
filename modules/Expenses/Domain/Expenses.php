<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Audit\AuditLog;
use App\Authorization\OnBehalf;
use App\Authorization\Permissions;
use App\Domain\Money\Amount;
use App\Files\FileStore;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\OwnApproval;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * Expenses on projects (S-0999): entering, the same approval as for time, and
 * giving back what was approved by mistake, and marking what was paid back to the person.
 *
 * @phpstan-type ExpenseData array{project_id: string, type: string, spent_on: string, description: string, quantity: string|null, rate_id: string|null, amount: string|null, tax: string|null, currency: string|null, rebillable: bool}
 */
final class Expenses
{
    private const string APPROVE = 'expenses.approve';

    public function __construct(
        private readonly ProjectDirectory $projects,
        private readonly Permissions $permissions,
        private readonly FileStore $files,
        private readonly BilledExpenses $billed,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly OwnApproval $own,
        private readonly OnBehalf $behalf,
        private readonly BudgetWatch $budgets,
    ) {}

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /** @return array<string, array{id: string, name: string}> projects the person may book on that day */
    public function projectsOf(User $user, string $on): array
    {
        $result = [];
        foreach ($this->projects->bookable($user->id, $on) as $package) {
            $result[$package['project_id']] ??= ['id' => $package['project_id'], 'name' => $package['project']];
        }

        return $result;
    }

    /** @return Collection<int, ExpenseRate> */
    public function rates(string $on, ?string $type = null): Collection
    {
        return ExpenseRate::query()->when($type !== null, fn (Builder $q) => $q->where('type', $type))->whereDate('valid_from', '<=', $on)
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $on))->orderBy('type')->orderBy('name')->orderBy('id')->get();
    }

    /** @param ExpenseData $data */
    public function enter(User $user, array $data, ?UploadedFile $receipt): Expense
    {
        return DB::transaction(function () use ($user, $data, $receipt): Expense {
            $expense = Expense::query()->create([...$this->values($user, $data), 'user_id' => $user->id, 'status' => 'draft']);
            $this->attach($expense, $receipt, $user);

            return $expense;
        }, 3);
    }

    /** @param ExpenseData $data */
    public function change(Expense $expense, User $user, array $data, ?UploadedFile $receipt): Expense
    {
        return DB::transaction(function () use ($expense, $user, $data, $receipt): Expense {
            $own = $this->ownDraft($expense, $user);
            $was = ['amount_minor' => $own->amount_minor, 'currency' => $own->currency, 'receipt_id' => $own->receipt_id];
            $own->update([...$this->values($user, $data, $own), 'status' => 'draft', 'reject_reason' => null]);
            $this->attach($own, $receipt, $user);
            $this->record('changed', $own, $user, ['was' => $was]);

            return $own;
        }, 3);
    }

    public function remove(Expense $expense, User $user): void
    {
        DB::transaction(function () use ($expense, $user): void {
            $own = $this->ownDraft($expense, $user);
            // What was approved once may be paid or booked already.
            if ($own->approved_at !== null) {
                throw ValidationException::withMessages(['expense' => __('expenses:errors.kept')]);
            }
            $file = $own->receipt_id;
            $this->record('removed', $own, $user);
            $own->delete();
            $this->drop($file, $user);
        }, 3);
    }

    /**
     * Hands the own drafts in.
     *
     * @param  list<string>  $ids
     */
    public function submit(User $user, array $ids): int
    {
        return DB::transaction(function () use ($user, $ids): int {
            $rows = Expense::query()->where('user_id', $user->id)->whereIn('id', $ids)->whereIn('status', Expense::EDITABLE)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $row->update(['status' => 'submitted', 'submitted_at' => now(), 'reject_reason' => null, 'decided_by' => null, 'decided_for' => null, 'decided_at' => null]);
                $this->record('submitted', $row, $user);
            }
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.none')]);
            }

            // Nobody else could decide (S-1822).
            if ($this->own->on($user)) {
                $this->approve($user, array_values($rows->map(fn (Expense $e): string => $e->id)->all()));
            }

            return $rows->count();
        }, 3);
    }

    /** Whether the user approves expenses, also only as the deputy of somebody who is away (S-1844). */
    public function decides(User $user): bool
    {
        return $this->behalf->decides($user, self::APPROVE);
    }

    /**
     * What waits for the user, with what waits for who is away and whose deputy they are (S-1844). A deputy decides
     * on what waits, and gets no part in what is approved or paid.
     *
     * @return Builder<Expense>
     */
    public function waitingFor(User $approver): Builder
    {
        return $this->behalf->query($approver, self::APPROVE, Expense::query()->where('status', 'submitted'), $this->waiting(...));
    }

    /**
     * @param  Collection<int, Expense>  $expenses
     * @return array<string, User> for whom a deputy decides on each expense; own decisions are left out
     */
    public function decidesFor(User $approver, Collection $expenses): array
    {
        return $this->behalf->of($approver, self::APPROVE, array_values($expenses->map(fn (Expense $e): string => $e->id)->all()), $this->waiting(...));
    }

    /** @return Builder<Expense> */
    private function waiting(User $approver): Builder
    {
        return $this->decidableBy($approver)->where('status', 'submitted');
    }

    /**
     * Expenses of others on projects the user decides on, and the own ones in a company of one person (S-1822). Who decides only on a project does
     * not decide on others who do, so two leads cannot approve each other; that takes the role
     * in the company.
     *
     * @return Builder<Expense>
     */
    public function decidableBy(User $approver): Builder
    {
        $all = fn (): Builder => Expense::query()->where('status', '!=', 'draft')->when(! $this->own->on($approver), fn (Builder $q) => $q->where('user_id', '!=', $approver->id));
        $query = $all();
        if ($this->permissions->allows($approver, 'expenses.approve')) {
            return $query;
        }
        $people = $all()->distinct()->get(['project_id', 'user_id'])->groupBy('project_id')
            ->filter(fn (Collection $rows, string $id): bool => $this->permissions->allows($approver, 'expenses.approve', $id));
        $users = User::query()->whereIn('id', $people->flatMap(fn (Collection $rows): array => $rows->pluck('user_id')->all())->unique()->values())->get()->keyBy('id');

        return $query->where(function (Builder $any) use ($people, $users, $approver): void {
            $any->whereRaw('1 = 0');
            foreach ($people as $id => $rows) {
                $decide = $rows->map(fn (Expense $e): string => $e->user_id)->filter(fn (string $user): bool => $user !== $approver->id && (($found = $users->get($user)) === null || $this->permissions->allows($found, 'expenses.approve', (string) $id)));
                $any->orWhere(fn (Builder $q) => $q->where('project_id', $id)->whereNotIn('user_id', $decide->values()));
            }
        });
    }

    /**
     * @param  list<string>  $ids
     * @param  CarbonInterface|null  $seen  when the list was read; what was handed in again since is left out
     */
    public function approve(User $approver, array $ids, ?CarbonInterface $seen = null): int
    {
        return DB::transaction(function () use ($approver, $ids, $seen): int {
            $rows = $this->waitingFor($approver)->whereIn('id', $ids)->when($seen !== null, fn (Builder $q) => $q->where('submitted_at', '<=', $seen))->lockForUpdate()->get();
            $for = $this->decidesFor($approver, $rows);
            foreach ($rows as $row) {
                $row->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_for' => $for[$row->id]->id ?? null, 'decided_at' => now(), 'approved_at' => $row->approved_at ?? now()]);
                $this->record('approved', $row, $approver, [...self::alone($row, $approver), ...self::behalf($for[$row->id] ?? null)]);
            }
            $rows->where('rebillable', true)->unique('project_id')->each(fn (Expense $e) => $this->budgets->spent($e->project_id));

            return $rows->count();
        }, 3);
    }

    /**
     * Sends waiting expenses back, or approved ones no invoice holds and that were not paid back.
     *
     * @param  list<string>  $ids
     */
    public function giveBack(User $approver, array $ids, string $reason): int
    {
        $rows = DB::transaction(function () use ($approver, $ids, $reason): Collection {
            $rows = Expense::query()->whereIn('id', $ids)->where(fn (Builder $q) => $q
                // The status of the locked row itself: the lists inside are read as they were before the lock (S-1844).
                ->where(fn (Builder $w) => $w->where('status', 'submitted')->whereIn('id', $this->waitingFor($approver)->select('id')))
                ->orWhere(fn (Builder $a) => $a->where('status', 'approved')->whereIn('id', $this->decidableBy($approver)->select('id'))))->lockForUpdate()->get();
            $for = $this->decidesFor($approver, $rows);
            if ($this->billed->invoices(array_values($rows->map(fn (Expense $e): string => $e->id)->all())) !== []) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.billed')]);
            }
            // Read as it is now, not as it was before the rows were locked.
            if (ExpensePayment::query()->whereIn('expense_id', $rows->modelKeys())->sharedLock()->first() !== null) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.paid_back')]);
            }
            foreach ($rows as $row) {
                $was = $row->status;
                $row->update(['status' => 'rejected', 'reject_reason' => $reason, 'decided_by' => $approver->id, 'decided_for' => $for[$row->id]->id ?? null, 'decided_at' => now()]);
                $this->audit->record('expenses.rejected', $row, ['was' => $was, 'amount_minor' => $row->amount_minor, 'currency' => $row->currency, ...self::alone($row, $approver), ...self::behalf($for[$row->id] ?? null)], $approver);
            }

            return $rows;
        }, 3);
        // One notice per person, not one per expense.
        foreach ($rows->groupBy('user_id') as $user => $returned) {
            User::query()->find($user)?->notify(new ExpenseReturned($reason, (string) $returned->min(fn (Expense $e): string => $e->spent_on->toDateString()), $returned->count()));
        }

        return $rows->count();
    }

    /** Money goes back through the company roles, not through a project lead of one project. */
    public function mayPayBack(User $user): bool
    {
        return $this->permissions->allows($user, 'expenses.approve');
    }

    /**
     * Marks approved expenses of others as paid back to the person on a day. The expense does not
     * change, the mark lies next to it. Ids that are not approved, not of a person the user decides on or
     * paid back already are skipped, the count says how many were marked; none of them left is refused.
     * Of the ones left, all or none: one approved after the day refuses all, as does a mark another
     * request made meanwhile.
     *
     * @param  list<string>  $ids
     * @param  string|null  $reference  free text of the payer, such as the reference of the bank transfer
     */
    public function payBack(User $user, array $ids, string $on, ?string $reference = null): int
    {
        abort_unless($this->mayPayBack($user), 403);
        if ($on > $this->today()) {
            throw ValidationException::withMessages(['paid_back_on' => __('expenses:errors.paid_future')]);
        }

        try {
            return $this->mark($user, $ids, $on, $reference);
        } catch (UniqueConstraintViolationException) {
            // Marked by a second request between the check and the insert: nothing of this one stays.
            throw ValidationException::withMessages(['ids' => __('expenses:errors.none_pay')]);
        }
    }

    /** @param list<string> $ids */
    private function mark(User $user, array $ids, string $on, ?string $reference): int
    {
        return DB::transaction(function () use ($user, $ids, $on, $reference): int {
            $rows = $this->decidableBy($user)->where('status', 'approved')->whereIn('id', $ids)->whereDoesntHave('payment')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.none_pay')]);
            }
            foreach ($rows as $row) {
                $approved = $row->decided_at ?? $row->approved_at;
                if ($approved !== null && $on < $approved->clone()->setTimezone($this->tenant->current()->timezone)->toDateString()) {
                    throw ValidationException::withMessages(['paid_back_on' => __('expenses:errors.paid_before')]);
                }
            }
            foreach ($rows as $row) {
                ExpensePayment::query()->create(['expense_id' => $row->id, 'paid_back_on' => $on, 'paid_by' => $user->id, 'reference' => $reference]);
                $this->record('paid_back', $row, $user, ['paid_back_on' => $on, ...($reference === null ? [] : ['reference' => $reference]), ...self::alone($row, $user)]);
            }

            return $rows->count();
        }, 3);
    }

    /**
     * Takes the mark back, with a reason. The payment stays in the records as undone, with who, when and why (S-1832).
     *
     * @param  list<string>  $ids
     */
    public function undoPayBack(User $user, array $ids, string $reason): int
    {
        abort_unless($this->mayPayBack($user), 403);

        return DB::transaction(function () use ($user, $ids, $reason): int {
            $rows = $this->decidableBy($user)->where('status', 'approved')->whereIn('id', $ids)->whereHas('payment')->with('payment')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.none_undo')]);
            }
            foreach ($rows as $row) {
                $payment = $row->payment;
                if ($payment === null) {
                    continue;
                }
                UndoneExpensePayment::query()->create([...$payment->only(['id', 'expense_id', 'paid_back_on', 'paid_by', 'reference']), 'paid_at' => $payment->created_at, 'undone_by' => $user->id, 'undone_at' => now(), 'reason' => $reason]);
                $this->record('paid_back_undone', $row, $user, ['paid_back_on' => $payment->paid_back_on->toDateString(), 'paid_by' => $payment->paid_by, 'reason' => $reason, ...($payment->reference === null ? [] : ['reference' => $payment->reference]), ...self::alone($row, $user)]);
                $payment->delete();
            }

            return $rows->count();
        }, 3);
    }

    /** The receipt, for the person and for who decides on the expense. */
    public function receipt(Expense $expense, User $user): StoredFile
    {
        abort_unless($expense->user_id === $user->id || $this->decidableBy($user)->whereKey($expense->id)->exists() || $this->waitingFor($user)->whereKey($expense->id)->exists(), 404);
        $file = StoredFile::query()->findOrFail($expense->receipt_id ?? abort(404));
        if ($expense->user_id !== $user->id) {
            $this->record('receipt_opened', $expense, $user);
        }

        return $file;
    }

    /** Whether the person has an expense of the same day and amount: a receipt given twice. */
    public function isThere(User $user, string $day, string $amount, string $currency): bool
    {
        return Amount::isCurrency($currency) && preg_match(Amount::pattern($currency), $amount) === 1
            && Expense::query()->where('user_id', $user->id)->whereDate('spent_on', $day)->where('currency', $currency)->where('amount_minor', Money::of($amount, $currency)->getMinorAmount()->toInt())->exists();
    }

    /**
     * @param  ExpenseData  $data
     * @param  Expense|null  $before  the expense as it was; on its own project and day it can be corrected after the project ended
     * @return array<string, mixed>
     */
    private function values(User $user, array $data, ?Expense $before = null): array
    {
        if ($data['spent_on'] > $this->today()) {
            throw ValidationException::withMessages(['spent_on' => __('expenses:errors.future')]);
        }
        $same = $before !== null && $before->project_id === $data['project_id'] && $before->spent_on->toDateString() === $data['spent_on'];
        if (! $same && ! isset($this->projectsOf($user, $data['spent_on'])[$data['project_id']])) {
            throw ValidationException::withMessages(['project_id' => __('expenses:errors.project')]);
        }
        $common = ['project_id' => $data['project_id'], 'type' => $data['type'], 'spent_on' => $data['spent_on'], 'description' => $data['description'], 'rebillable' => $data['rebillable']];
        if (in_array($data['type'], Expense::RATED, true)) {
            $rates = $this->rates($data['spent_on'], $data['type']);
            $rate = $data['rate_id'] === null ? ($rates->count() === 1 ? $rates->first() : null) : $rates->firstWhere('id', $data['rate_id']);
            if ($rate === null) {
                throw ValidationException::withMessages(['rate_id' => __($user->can('expenses.types.manage') ? 'expenses:errors.rate_own' : 'expenses:errors.rate')]);
            }
            if ($data['quantity'] === null || trim($data['quantity'], '0.') === '') {
                throw ValidationException::withMessages(['quantity' => __('expenses:errors.quantity')]);
            }

            return [...$common, 'quantity' => $data['quantity'], 'rate_id' => $rate->id, 'unit_rate' => $rate->rate, 'currency' => $rate->currency, 'tax_minor' => 0, 'amount_minor' => $this->positive(fn (): int => Amount::line($data['quantity'], $rate->rate, $rate->currency), 'quantity')];
        }
        $currency = $data['currency'] ?? $this->tenant->current()->base_currency;
        if (! Amount::isCurrency($currency)) {
            throw ValidationException::withMessages(['currency' => __('expenses:errors.currency')]);
        }
        $minor = fn (string $value): int => Money::of($value, $currency, roundingMode: RoundingMode::Unnecessary)->getMinorAmount()->toInt();
        $amount = $this->positive(fn (): int => $minor($data['amount'] ?? '0'), 'amount');
        $tax = $this->checked(fn (): int => $minor($data['tax'] ?? '0'), 'tax');
        // The highest rate in Europe is 27 %, which is 21.3 % of the price paid.
        if ($tax * 100 > $amount * 22) {
            throw ValidationException::withMessages(['tax' => __('expenses:errors.tax')]);
        }

        return [...$common, 'quantity' => null, 'rate_id' => null, 'unit_rate' => null, 'currency' => $currency, 'amount_minor' => $amount, 'tax_minor' => $tax];
    }

    /** @param Closure(): int $of */
    private function positive(Closure $of, string $field): int
    {
        $minor = $this->checked($of, $field);
        if ($minor <= 0) {
            throw ValidationException::withMessages([$field => __('expenses:errors.amount')]);
        }

        return $minor;
    }

    /** @param Closure(): int $of */
    private function checked(Closure $of, string $field): int
    {
        try {
            $minor = $of();
        } catch (MathException) {
            $minor = -1;
        }
        if ($minor < 0 || $minor > Amount::MAX_MINOR) {
            throw ValidationException::withMessages([$field => __('expenses:errors.amount')]);
        }

        return $minor;
    }

    private function ownDraft(Expense $expense, User $user): Expense
    {
        $own = Expense::query()->whereKey($expense->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
        if (! in_array($own->status, Expense::EDITABLE, true)) {
            throw ValidationException::withMessages(['expense' => __('expenses:errors.locked')]);
        }

        return $own;
    }

    private function attach(Expense $expense, ?UploadedFile $receipt, User $user): void
    {
        if ($receipt === null) {
            return;
        }
        $old = $expense->receipt_id;
        $expense->update(['receipt_id' => $this->files->store($receipt, 'receipts', $user, 'receipt')->id]);
        // The receipt somebody approved stays, the audit log names it.
        if ($expense->approved_at === null) {
            $this->drop($old, $user);
        }
    }

    /** @param array<string, mixed> $more */
    private function record(string $what, Expense $expense, User $actor, array $more = []): void
    {
        $this->audit->record("expenses.{$what}", $expense, ['type' => $expense->type, 'amount_minor' => $expense->amount_minor, 'currency' => $expense->currency, 'receipt' => $expense->receipt_id !== null, ...$more], $actor);
    }

    /** @return array<string, bool> the mark of a decision on what is one's own (S-1822) */
    private static function alone(Expense $expense, User $actor): array
    {
        return $expense->user_id === $actor->id ? ['approved_without_second_person' => true] : [];
    }

    /** @return array<string, string> the mark of a decision a deputy made (S-1844) */
    private static function behalf(?User $person): array
    {
        return $person === null ? [] : ['stands_in_for' => $person->id];
    }

    private function drop(?string $file, User $user): void
    {
        $stored = $file === null ? null : StoredFile::query()->find($file);
        if ($stored !== null) {
            // Only once the change is saved; a rolled back one keeps its receipt.
            DB::afterCommit(fn () => $this->files->delete($stored, $user));
        }
    }
}
