<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Domain\Money\Amount;
use App\Files\FileStore;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * Expenses on projects (S-0999): entering, the same approval as for time, and
 * giving back what was approved by mistake.
 *
 * @phpstan-type ExpenseData array{project_id: string, type: string, spent_on: string, description: string, quantity: string|null, rate_id: string|null, amount: string|null, tax: string|null, currency: string|null, rebillable: bool}
 */
final class Expenses
{
    public function __construct(
        private readonly ProjectDirectory $projects,
        private readonly Permissions $permissions,
        private readonly FileStore $files,
        private readonly BilledExpenses $billed,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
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
            $own->update([...$this->values($user, $data), 'status' => 'draft', 'reject_reason' => null]);
            $this->attach($own, $receipt, $user);

            return $own;
        }, 3);
    }

    public function remove(Expense $expense, User $user): void
    {
        DB::transaction(function () use ($expense, $user): void {
            $own = $this->ownDraft($expense, $user);
            $file = $own->receipt_id;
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
                $row->update(['status' => 'submitted', 'submitted_at' => now(), 'reject_reason' => null, 'decided_by' => null, 'decided_at' => null]);
            }

            return $rows->count();
        }, 3);
    }

    /** @return Builder<Expense> expenses of others on projects the user decides on */
    public function decidableBy(User $approver): Builder
    {
        $query = Expense::query()->where('user_id', '!=', $approver->id)->where('status', '!=', 'draft');
        if ($this->permissions->allows($approver, 'expenses.approve')) {
            return $query;
        }
        $ids = Expense::query()->where('status', '!=', 'draft')->distinct()->get(['project_id'])->map(fn (Expense $e): string => $e->project_id)
            ->filter(fn (string $id): bool => $this->permissions->allows($approver, 'expenses.approve', $id));

        return $query->whereIn('project_id', $ids->values());
    }

    /** @param list<string> $ids */
    public function approve(User $approver, array $ids): int
    {
        return DB::transaction(function () use ($approver, $ids): int {
            $rows = $this->decidableBy($approver)->where('status', 'submitted')->whereIn('id', $ids)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $row->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now()]);
                $this->audit->record('expenses.approved', $row, ['type' => $row->type, 'amount_minor' => $row->amount_minor, 'currency' => $row->currency, 'receipt' => $row->receipt_id !== null], $approver);
            }

            return $rows->count();
        }, 3);
    }

    /**
     * Sends waiting expenses back, or approved ones no invoice holds.
     *
     * @param  list<string>  $ids
     */
    public function giveBack(User $approver, array $ids, string $reason): int
    {
        $rows = DB::transaction(function () use ($approver, $ids, $reason): Collection {
            $rows = $this->decidableBy($approver)->whereIn('status', ['submitted', 'approved'])->whereIn('id', $ids)->lockForUpdate()->get();
            if ($this->billed->invoices(array_values($rows->map(fn (Expense $e): string => $e->id)->all())) !== []) {
                throw ValidationException::withMessages(['ids' => __('expenses:errors.billed')]);
            }
            foreach ($rows as $row) {
                $was = $row->status;
                $row->update(['status' => 'rejected', 'reject_reason' => $reason, 'decided_by' => $approver->id, 'decided_at' => now()]);
                $this->audit->record('expenses.rejected', $row, ['was' => $was, 'amount_minor' => $row->amount_minor, 'currency' => $row->currency], $approver);
            }

            return $rows;
        }, 3);
        foreach ($rows as $row) {
            User::query()->find($row->user_id)?->notify(new ExpenseReturned($reason, $row->spent_on->toDateString()));
        }

        return $rows->count();
    }

    /** The receipt, for the person and for who decides on the expense. */
    public function receipt(Expense $expense, User $user): StoredFile
    {
        abort_unless($expense->user_id === $user->id || $this->decidableBy($user)->whereKey($expense->id)->exists(), 404);

        return StoredFile::query()->findOrFail($expense->receipt_id ?? abort(404));
    }

    /**
     * @param  ExpenseData  $data
     * @return array<string, mixed>
     */
    private function values(User $user, array $data): array
    {
        if ($data['spent_on'] > $this->today()) {
            throw ValidationException::withMessages(['spent_on' => __('expenses:errors.future')]);
        }
        if (! isset($this->projectsOf($user, $data['spent_on'])[$data['project_id']])) {
            throw ValidationException::withMessages(['project_id' => __('expenses:errors.project')]);
        }
        $common = ['project_id' => $data['project_id'], 'type' => $data['type'], 'spent_on' => $data['spent_on'], 'description' => $data['description'], 'rebillable' => $data['rebillable']];
        if (in_array($data['type'], Expense::RATED, true)) {
            $rates = $this->rates($data['spent_on'], $data['type']);
            $rate = $data['rate_id'] === null ? ($rates->count() === 1 ? $rates->first() : null) : $rates->firstWhere('id', $data['rate_id']);
            if ($rate === null) {
                throw ValidationException::withMessages(['rate_id' => __('expenses:errors.rate')]);
            }
            if ($data['quantity'] === null) {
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
        // No country taxes a purchase with half of its price or more.
        if ($tax * 2 >= $amount) {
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
        $this->drop($old, $user);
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
