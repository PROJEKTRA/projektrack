<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\Exception\MathException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Recurring invoices (PRD-INV-01): a plan with lines and a rhythm, and one
 * draft per period that a person checks and issues.
 *
 * @phpstan-import-type LineData from Invoices
 *
 * @phpstan-type PlanData array{company_id: string, title: string, starts_on: string, months: int, ends_on: string|null, in_advance: bool, lines: list<LineData>, contract_id?: string|null}
 */
final class RecurringInvoices
{
    /** A plan that begins in the past catches up at most this many periods a run. */
    private const int AT_ONCE = 12;

    public function __construct(
        private readonly Invoices $invoices,
        private readonly CompanyDirectory $companies,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly ProjectDirectory $projects,
    ) {}

    /** @param PlanData $data */
    public function create(array $data, User $actor): RecurringInvoice
    {
        $company = $this->companies->isActive($data['company_id']) ? $this->companies->billing($data['company_id'], $data['starts_on']) : null;
        if ($company === null) {
            throw ValidationException::withMessages(['company_id' => __('invoices:recurring.error_company')]);
        }
        $plan = new RecurringInvoice([...$data, 'currency' => $company['currency'], 'periods_done' => 0, 'created_by' => $actor->id]);
        $this->check($plan);
        $this->checkContract($plan);

        try {
            return DB::transaction(function () use ($plan, $actor): RecurringInvoice {
                $plan->save();
                $this->audit->record('invoices.recurring_created', $plan, $this->facts($plan), $actor);

                return $plan;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract_taken')]);
        }
    }

    /**
     * Title, lines and end can change at any time. The customer never, because
     * the currency is theirs; first day and rhythm only before the first draft,
     * because the periods are counted from them.
     *
     * @param  PlanData  $data
     */
    public function change(RecurringInvoice $plan, array $data, User $actor): RecurringInvoice
    {
        return DB::transaction(function () use ($plan, $data, $actor): RecurringInvoice {
            $locked = RecurringInvoice::query()->lockForUpdate()->findOrFail($plan->id);
            $moved = $data['starts_on'] !== $locked->starts_on->toDateString() || $data['months'] !== $locked->months || $data['in_advance'] !== $locked->in_advance;
            if ($data['company_id'] !== $locked->company_id || ($locked->periods_done > 0 && $moved)) {
                throw ValidationException::withMessages(['starts_on' => __('invoices:recurring.error_fixed')]);
            }
            // A plan made by hand can be linked to its contract once; after that the contract stays (S-1722).
            $locked->fill([...$data, 'contract_id' => $locked->contract_id ?? ($data['contract_id'] ?? null), 'problem' => null]);
            $this->check($locked);
            if ($locked->isDirty('contract_id')) {
                $this->checkContract($locked);
            } elseif ($locked->isDirty('starts_on')) {
                $this->checkStart($locked);
            }
            $locked->save();
            $this->audit->record('invoices.recurring_changed', $locked, $this->facts($locked), $actor);

            return $locked;
        }, 3);
    }

    public function delete(RecurringInvoice $plan, User $actor): void
    {
        DB::transaction(function () use ($plan, $actor): void {
            $plan->delete();
            $this->audit->record('invoices.recurring_deleted', $plan, $this->facts($plan), $actor);
        }, 3);
    }

    /** Makes the drafts of every period that is due. @return int how many */
    public function run(): int
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        $made = [];
        foreach (RecurringInvoice::query()->orderBy('id')->get(['id', 'tenant_id', 'title', 'problem', 'created_by']) as $plan) {
            for ($i = 0; $i < self::AT_ONCE; $i++) {
                try {
                    $owner = $this->next($plan->id, $today);
                } catch (ValidationException|HttpException $e) {
                    // Tried again with every run; the list says why.
                    RecurringInvoice::query()->whereKey($plan->id)->update(['problem' => mb_substr($e instanceof ValidationException ? $e->getMessage() : __('invoices:recurring.error_company'), 0, 500)]);
                    Log::warning('A recurring invoice has no draft', ['tenant_id' => $this->tenant->id(), 'recurring_invoice_id' => $plan->id]);
                    // Once, not every night.
                    if ($plan->problem === null) {
                        Notification::send($this->responsible($plan->created_by), new RecurringProblem($plan->title));
                    }
                    break;
                }
                if ($owner === null) {
                    break;
                }
                $made[] = $owner;
            }
        }
        foreach (array_count_values($made) as $user => $count) {
            Notification::send($this->responsible($user), new RecurringDrafted($count));
        }

        return count($made);
    }

    /**
     * Who set the plan up; once that person left or may not any more, everybody who makes invoices.
     *
     * @return list<User>
     */
    private function responsible(string $owner): array
    {
        $may = fn (User $u): bool => $u->can('invoices.create');
        $user = User::query()->whereNull('deactivated_at')->find($owner);
        if ($user !== null && $may($user)) {
            return [$user];
        }

        return array_values(User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->get()->filter($may)->all());
    }

    /** One draft in one transaction with the count of the plan, so no period is billed twice. @return string|null who to tell */
    private function next(string $id, string $today): ?string
    {
        return DB::transaction(function () use ($id, $today): ?string {
            $plan = RecurringInvoice::query()->lockForUpdate()->find($id);
            $on = $plan?->nextOn();
            if ($plan === null || $on === null || $on > $today) {
                return null;
            }
            [$from, $to] = $plan->period($plan->periods_done);
            $this->stillAgreed($plan, $from->toDateString(), $to->toDateString());
            $company = $this->companies->isActive($plan->company_id) ? $this->companies->billing($plan->company_id, $to->toDateString()) : null;
            if ($company === null) {
                throw ValidationException::withMessages(['company_id' => __('invoices:recurring.error_company')]);
            }
            if ($company['currency'] !== $plan->currency) {
                throw ValidationException::withMessages(['company_id' => __('invoices:recurring.error_currency', ['currency' => $plan->currency])]);
            }
            $invoice = $this->invoices->draft($plan->company_id, $from->toDateString(), $to->toDateString(), $plan->lines, null);
            $invoice->update(['contract_number' => $plan->contract_id === null ? null : $this->projects->contract($plan->contract_id)['number'] ?? null, 'recurring_invoice_id' => $plan->id, 'billed_in_advance' => $plan->in_advance]);
            $plan->update(['periods_done' => $plan->periods_done + 1, 'problem' => null]);
            // Whoever may say yes is asked at once; what is still missing is asked about later, by a person (S-1891).
            if ($this->invoices->needsLook($invoice->refresh())) {
                DB::afterCommit(fn () => $this->askLook($invoice));
            }
            $this->audit->record('invoices.recurring_drafted', $invoice, ['recurring_invoice' => $plan->id, 'title' => $plan->title, 'from' => $from->toDateString(), 'to' => $to->toDateString()]);

            return $plan->created_by;
        }, 3);
    }

    private function askLook(Invoice $invoice): void
    {
        try {
            $this->invoices->askLook($invoice, 'finalize', ['seen' => (string) $this->invoices->preview(clone $invoice)['seen']], null);
        } catch (ValidationException) {
            // The draft shows what is missing, and that nobody was asked yet.
        }
    }

    /** A new plan names only an active retainer or maintenance contract of its own client, one plan per contract (S-1722). */
    private function checkContract(RecurringInvoice $plan): void
    {
        if ($plan->contract_id === null) {
            return;
        }
        $contract = $this->projects->retainers([$plan->contract_id])[$plan->contract_id] ?? null;
        if ($contract === null || ! $contract['active'] || $contract['company_id'] !== $plan->company_id) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract')]);
        }
        if (RecurringInvoice::query()->where('contract_id', $plan->contract_id)->when($plan->exists, fn ($q) => $q->whereKeyNot($plan->id))->exists()) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract_taken')]);
        }
        // A plan that has billed already keeps its first day; the run looks at each period (stillAgreed).
        if ($plan->periods_done === 0) {
            $this->checkStart($plan);
        }
    }

    /** Nothing is billed for the time before the contract began (S-1722). */
    private function checkStart(RecurringInvoice $plan): void
    {
        $start = $plan->contract_id === null ? null : ($this->projects->retainers([$plan->contract_id])[$plan->contract_id]['start_date'] ?? null);
        if ($start !== null && $plan->starts_on->toDateString() < $start) {
            throw ValidationException::withMessages(['starts_on' => __('invoices:recurring.error_contract_start', ['date' => $start])]);
        }
    }

    /**
     * A draft is made only for a period inside the agreed term of the contract of the plan's client (S-1722).
     * A closed contract still gets the periods that ended by its end date; without one it gets none.
     * No half period is billed.
     */
    private function stillAgreed(RecurringInvoice $plan, string $firstDay, string $lastDay): void
    {
        if ($plan->contract_id === null) {
            return;
        }
        $contract = $this->projects->retainers([$plan->contract_id])[$plan->contract_id] ?? null;
        if ($contract === null || (! $contract['active'] && ($contract['end_date'] === null || $lastDay > $contract['end_date']))) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract_closed')]);
        }
        if ($contract['company_id'] !== $plan->company_id) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract')]);
        }
        if ($contract['start_date'] !== null && $firstDay < $contract['start_date']) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract_start', ['date' => $contract['start_date']])]);
        }
        if ($contract['end_date'] !== null && $lastDay > $contract['end_date']) {
            throw ValidationException::withMessages(['contract_id' => __('invoices:recurring.error_contract_ended', ['date' => $contract['end_date']])]);
        }
    }

    /** Half periods are never billed, and lines no invoice can hold are refused now, not at night. */
    private function check(RecurringInvoice $plan): void
    {
        if ($plan->lines === []) {
            throw ValidationException::withMessages(['lines' => __('invoices:recurring.error_lines')]);
        }
        if ($plan->ends_on !== null) {
            $end = $plan->ends_on->toDateString();
            $periods = 1;
            while (($last = $plan->period($periods - 1)[1]->toDateString()) < $end) {
                $periods++;
            }
            if ($last !== $end) {
                throw ValidationException::withMessages(['ends_on' => __('invoices:recurring.error_end', ['date' => $last])]);
            }
            if ($periods < $plan->periods_done) {
                throw ValidationException::withMessages(['ends_on' => __('invoices:recurring.error_billed')]);
            }
        }
        $sum = 0;
        foreach ($plan->lines as $line) {
            try {
                $net = Amount::line($line['quantity'], $line['unit_price'], $plan->currency);
            } catch (MathException) {
                $net = PHP_INT_MAX;
            }
            // Checked before it is added, so the sum never leaves the whole numbers.
            if (abs($net) > Amount::MAX_MINOR || abs($sum += $net) > Amount::MAX_MINOR) {
                throw ValidationException::withMessages(['lines' => __('invoices:errors.too_large')]);
            }
        }
    }

    /** @return array<string, mixed> for the audit log */
    private function facts(RecurringInvoice $plan): array
    {
        return ['contract_id' => $plan->contract_id, 'title' => $plan->title, 'starts_on' => $plan->starts_on->toDateString(), 'ends_on' => $plan->ends_on?->toDateString(), 'months' => $plan->months, 'in_advance' => $plan->in_advance, 'lines' => $plan->lines];
    }
}
