<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\ExpenseCosts;
use Modules\Expenses\Contracts\ReplacedExpenses;

/**
 * One purchase that is here as an expense and as an invoice of the supplier counts once, with the invoice, but
 * only after a person said so (S-1833).
 */
final class SameCosts implements ReplacedExpenses
{
    /** How far the day of the expense and the day of the invoice may lie apart. */
    private const int DAYS = 10;

    public function __construct(private readonly ExpenseCosts $expenses, private readonly PaidInvoices $rights, private readonly TenantModules $modules, private readonly AuditLog $audit) {}

    /**
     * The expenses that look the same and those already answered for.
     *
     * @return list<array{id: string, spent_on: string, person: string, description: string, amount_minor: int, currency: string, same: bool|null}> same: null while nobody answered
     */
    public function of(IncomingInvoice $invoice, User $by): array
    {
        if (! $this->rights->writable($by) || ! $this->expenses->visible($by)) {
            return [];
        }
        $answers = SameCost::query()->where('incoming_invoice_id', $invoice->id)->get()->keyBy('expense_id');
        // One that does not count, as it is rejected or for another company, stands for no expense.
        $asks = $invoice->payable() && ! in_array('buyer', $invoice->problems, true) && ! $answers->contains('same', true);
        $known = array_values($answers->map(fn (SameCost $s): string => $s->expense_id)->all());
        $found = $this->expenses->alike($by, $invoice->gross_minor, $invoice->currency, $invoice->issue_date->subDays(self::DAYS)->toDateString(), $invoice->issue_date->addDays(self::DAYS)->toDateString(), $known);
        // One that counts with another invoice already is not asked for again.
        $taken = SameCost::query()->whereIn('active_key', array_column($found, 'id'))->pluck('active_key')->all();
        $rows = [];
        foreach ($found as $expense) {
            $answer = $answers->get($expense['id']);
            if ($answer !== null || ($asks && ! in_array($expense['id'], $taken, true))) {
                $rows[] = [...$expense, 'same' => $answer?->same];
            }
        }

        return $rows;
    }

    /** @param bool|null $same null takes the answer back */
    public function answer(string $invoiceId, string $expenseId, ?bool $same, User $by): void
    {
        if (! $this->rights->writable($by) || ! $this->expenses->visible($by)) {
            throw new AuthorizationException;
        }
        try {
            DB::transaction(function () use ($invoiceId, $expenseId, $same, $by): void {
                $invoice = IncomingInvoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                $asked = array_find($this->of($invoice, $by), fn (array $row): bool => $row['id'] === $expenseId);
                // An answer can be taken back also while its expense is not to be seen.
                $takesBack = $same === null && SameCost::query()->where('incoming_invoice_id', $invoice->id)->where('expense_id', $expenseId)->exists();
                if (! $takesBack && ($asked === null || ($same !== null && $asked['same'] !== null))) {
                    self::refuse('same_cost_gone');
                }
                SameCost::query()->where('incoming_invoice_id', $invoice->id)->where('expense_id', $expenseId)->delete();
                if ($same !== null) {
                    SameCost::query()->create(['incoming_invoice_id' => $invoice->id, 'expense_id' => $expenseId, 'same' => $same, 'active_key' => $same ? $expenseId : null, 'decided_by' => $by->id]);
                }
                $this->audit->record('einvoice_inbound.same_cost', $invoice, ['number' => $invoice->number, 'expense' => $expenseId, 'same' => $same], $by);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            self::refuse('same_cost_taken');
        }
    }

    public function amounts(bool $assigned = false): array
    {
        if (! $this->modules->isEnabled('einvoice_inbound')) {
            return [];
        }

        return SameCost::query()->where('same', true)->when($assigned, fn (Builder $q) => $q->whereIn('incoming_invoice_id', IncomingAllocation::query()->select('incoming_invoice_id')))->with('invoice:id,tenant_id,gross_minor,currency')->get()
            ->mapWithKeys(fn (SameCost $s): array => [$s->expense_id => [$s->invoice->gross_minor, $s->invoice->currency]])->all();
    }

    private static function refuse(string $why): never
    {
        throw ValidationException::withMessages(['expense_id' => __("einvoice_inbound:errors.{$why}")]);
    }
}
