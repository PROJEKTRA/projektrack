<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\TimeApproved;
use Modules\Timesheets\Contracts\TimeEntryDropped;
use Modules\Timesheets\Contracts\TimeEntryState;

/**
 * Finds the rate of an hour and freezes the value of approved time.
 */
final class Rates
{
    /** A stored rate has 15 digits before the point (DECIMAL(19,4)). */
    private const string RATE_LIMIT = '1000000000000000';

    /** @var array<string, true> */
    private array $tooLarge = [];

    public function __construct(
        private readonly ProjectDirectory $projects,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly ExchangeRates $exchange,
        private readonly TimeEntryState $entries,
        private readonly Surcharges $surcharges,
    ) {}

    /** The most specific rule in force on the day, with the contract the work package has now. */
    public function resolve(string $userId, string $workPackageId, string $date, string $kind = 'sales'): ?RateRule
    {
        return $this->resolveOn($userId, $workPackageId, $this->projects->contractOf($workPackageId), $date, $kind);
    }

    /**
     * The most specific rule in force on the day for time booked on the contract given
     * (null: none). Time is valued by the terms of the contract it was booked on (P-4, FIN-12 of 0.11).
     */
    public function resolveOn(string $userId, string $workPackageId, ?string $contractId, string $date, string $kind = 'sales', ?string $jobRoleId = null): ?RateRule
    {
        $package = $this->projects->workPackages([$workPackageId])[$workPackageId];
        // The job the time was worked in, else the job role of the person on the day (BL-113).
        $role = $jobRoleId ?? $this->jobRole($userId, $date);
        $scopes = [
            'work_package' => $workPackageId,
            'contract' => $contractId,
            'project' => $package['project_id'],
            'company' => $package['company_id'],
            'user' => $userId,
            'job_role' => $role,
        ];
        $rules = RateRule::query()->where('kind', $kind)->whereDate('valid_from', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            // A rule for one job role holds only for people in it (BL-038).
            ->where(fn (Builder $q) => $q->whereNull('job_role_id')->when($role !== null, fn (Builder $q) => $q->orWhere('job_role_id', $role)))
            ->where(function (Builder $q) use ($scopes): void {
                $q->where('scope', 'tenant');
                foreach (array_filter($scopes) as $scope => $id) {
                    $q->orWhere(fn (Builder $one) => $one->where('scope', $scope)->where('scope_id', $id));
                }
            })->orderBy('valid_from')->get();

        foreach (RateRule::SCOPES as $scope) {
            // Within a level the rule of the person's job role comes before the one for everybody.
            $level = $rules->where('scope', $scope);
            $rule = $level->whereNotNull('job_role_id')->last() ?? $level->last();
            if ($rule instanceof RateRule) {
                return $rule;
            }
        }

        return null;
    }

    private function jobRole(string $userId, string $date): ?string
    {
        return UserJobRole::query()->where('user_id', $userId)->whereDate('valid_from', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))->orderByDesc('valid_from')->first()?->job_role_id;
    }

    /** Listener of the approval: no rate means no value, shown as a warning later. */
    public function value(TimeApproved $event): void
    {
        $this->valueAs('sales', $event, $event->billableMinutes);
        // Every worked minute costs, billable or not.
        $this->valueAs('cost', $event, $event->minutes);
    }

    /**
     * Entries of this request left without a sales value because it was too large.
     *
     * @return list<string>
     */
    public function tooLargeEntries(): array
    {
        return array_keys($this->tooLarge);
    }

    /** Left without a value: logged, so the reason is not lost. */
    private function tooLarge(string $kind, TimeApproved $event): void
    {
        Log::warning('Time left without a value.', ['reason' => 'too_large', 'kind' => $kind, 'entry' => $event->entryId]);
        if ($kind === 'sales') {
            $this->tooLarge[$event->entryId] = true;
        }
    }

    private function valueAs(string $kind, TimeApproved $event, int $minutes): void
    {
        if (Valuation::query()->where('kind', $kind)->where('time_entry_id', $event->entryId)->exists()) {
            return;
        }
        $original = $event->corrects === null ? null : Valuation::query()->where('kind', $kind)->where('time_entry_id', $event->corrects)->first();
        if ($event->corrects !== null && $original === null) {
            return;
        }
        $rule = $original === null ? $this->resolveOn($event->userId, $event->workPackageId, $event->contractId, $event->date, $kind, $kind === 'sales' ? $event->jobRoleId : null) : null;
        // The rate set for this one entry wins over every rule (BL-038).
        $own = $original === null && $kind === 'sales' ? EntryRate::query()->where('time_entry_id', $event->entryId)->first() : null;
        if ($own !== null) {
            $rule = new RateRule(['kind' => 'sales', 'scope' => 'entry', 'rate' => $own->rate, 'currency' => $own->currency]);
        }
        if ($original === null && $rule === null) {
            return;
        }
        // A correction is valued like the entry it corrects, whatever the rates say today.
        $rate = $original->rate ?? $rule->rate ?? '0';
        $currency = $original->currency ?? $rule->currency ?? '';
        $fx = null;
        $base = $original?->base_rate;
        $frozen = $original?->surcharges;
        if ($rule !== null) {
            // In the currency of the project, so it can be billed; without a rate of the day it waits.
            $target = $this->projects->projects([$event->projectId])[$event->projectId]['currency'] ?? '';
            $factor = $this->exchange->on($rule->currency, $target, $event->date);
            if ($factor === null) {
                return;
            }
            if ($target !== $rule->currency) {
                $fx = (string) $factor->toScale(10, RoundingMode::HalfUp);
                $rate = (string) BigRational::of($rule->rate)->multipliedBy($factor)->toScale(4, RoundingMode::HalfUp);
            }
            // Surcharges raise the sales rate (PRD-RATE-05); a rate set for this one entry is meant as it is.
            $applied = $kind === 'sales' && $own === null ? $this->surcharges->on($event->userId, $event->workPackageId, $event->date) : [];
            if ($applied !== []) {
                $raised = $this->surcharges->raise(BigRational::of($rule->rate)->multipliedBy($factor), $applied, $target, $event->date);
                if ($raised === null) {
                    return;
                }
                [$base, $rate, $frozen] = [$rate, (string) $raised->toScale(4, RoundingMode::HalfUp), Surcharges::frozen($applied)];
            }
            // More than a rate can hold: no value, shown as missing like a missing rate of the day.
            if (BigDecimal::of($rate)->isGreaterThanOrEqualTo(self::RATE_LIMIT)) {
                $this->tooLarge($kind, $event);

                return;
            }
            $currency = $target;
        }
        try {
            $amount = Amount::time($minutes, $rate, $currency);
        } catch (MathException) {
            $amount = null;
        }
        if ($amount === null || abs($amount) > Amount::MAX_MINOR) {
            $this->tooLarge($kind, $event);

            return;
        }

        Valuation::query()->create([
            'kind' => $kind,
            'time_entry_id' => $event->entryId,
            'rate_rule_id' => $original->rate_rule_id ?? $rule?->id,
            'source' => $original->source ?? $rule->scope ?? 'tenant',
            'rate' => $rate,
            'currency' => $currency,
            'minutes_valued' => $minutes,
            'amount_minor' => $amount,
            'valued_at' => now(),
            'rule_rate' => $fx === null ? null : $rule->rate,
            'rule_currency' => $fx === null ? null : $rule->currency,
            'fx_rate' => $fx,
            'base_rate' => $base,
            'surcharges' => $frozen,
        ]);
    }

    /**
     * Value approved time that got no value at its approval, by its work date.
     * Values that exist are never touched.
     *
     * @param  list<TimeApproved>  $entries  originals before their corrections
     */
    public function valueMissing(array $entries, User $actor): int
    {
        return DB::transaction(function () use ($entries, $actor): int {
            // One after the other: what another request has just valued is seen here, not met at the unique index.
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $ids = array_map(fn (TimeApproved $e): string => $e->entryId, $entries);
            $valued = fn (): int => Valuation::query()->whereIn('time_entry_id', $ids)->count();
            $before = $valued();
            foreach ($entries as $entry) {
                $this->value($entry);
            }
            $count = $valued() - $before;
            if ($count > 0) {
                $this->audit->record('rates.valued_later', null, ['entries' => $count], $actor);
                foreach (array_unique(array_map(fn (TimeApproved $e): string => $e->projectId, $entries)) as $project) {
                    // Asked for here: what watches the budgets needs the values of this class.
                    app(BudgetWatch::class)->spent($project);
                }
            }

            return $count;
        }, 3);
    }

    /**
     * Add a rate from a day on. The rule in force before ends the day before;
     * a rule that starts on the same day or later is not overwritten.
     */
    public function add(string $scope, ?string $scopeId, string $rate, string $currency, string $validFrom, User $actor, string $kind = 'sales', ?string $jobRoleId = null): RateRule
    {
        return DB::transaction(function () use ($scope, $scopeId, $rate, $currency, $validFrom, $actor, $kind, $jobRoleId): RateRule {
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            // A role deleted meanwhile gets no rate (S-1746).
            $named = $jobRoleId ?? ($scope === 'job_role' ? $scopeId : null);
            if ($named !== null && JobRole::hold([$named]) === []) {
                throw ValidationException::withMessages([$jobRoleId === null ? 'scope_id' : 'job_role_id' => __('rates:errors.scope')]);
            }
            $same = fn (): Builder => RateRule::query()->where('kind', $kind)->where('scope', $scope)->where('scope_id', $scopeId)->where('job_role_id', $jobRoleId);
            if ($same()->whereDate('valid_from', '>=', $validFrom)->exists()) {
                throw ValidationException::withMessages(['valid_from' => __('rates:errors.later_rule')]);
            }
            $same()->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $validFrom))
                ->update(['valid_to' => CarbonImmutable::parse($validFrom, 'UTC')->subDay()->toDateString()]);
            $rule = RateRule::query()->create(['kind' => $kind, 'scope' => $scope, 'scope_id' => $scopeId, 'rate' => $rate, 'currency' => $currency, 'valid_from' => $validFrom, 'job_role_id' => $jobRoleId]);
            $this->audit->record('rates.rule.added', $rule, ['scope' => $scope, 'valid_from' => $validFrom, ...($jobRoleId === null ? [] : ['job_role' => $jobRoleId])], $actor);

            return $rule;
        }, 3);
    }

    /** End a rule; the past stays as it was. */
    public function end(RateRule $rule, string $lastDay, User $actor): void
    {
        if ($lastDay < $rule->valid_from->toDateString()) {
            throw ValidationException::withMessages(['valid_to' => __('rates:errors.end_before_start')]);
        }
        DB::transaction(function () use ($rule, $lastDay, $actor): void {
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $next = RateRule::query()->where('kind', $rule->kind)->where('scope', $rule->scope)->where('scope_id', $rule->scope_id)->where('job_role_id', $rule->job_role_id)->whereDate('valid_from', '>', $rule->valid_from->toDateString())->whereDate('valid_from', '<=', $lastDay)->exists();
            if ($next) {
                throw ValidationException::withMessages(['valid_to' => __('rates:errors.later_rule')]);
            }
            $rule->update(['valid_to' => $lastDay]);
            $this->audit->record('rates.rule.ended', $rule, ['valid_to' => $lastDay], $actor);
        });
    }

    /**
     * The sales rate of one entry, only before its approval (BL-038); afterwards its value is frozen.
     */
    public function setEntryRate(string $entryId, string $rate, string $currency, string $reason, User $actor): EntryRate
    {
        return DB::transaction(function () use ($entryId, $rate, $currency, $reason, $actor): EntryRate {
            // Takes the owner and the entry for writing, as an approval does: an approval waits for this one or ends first.
            $state = $this->entries->state($entryId);
            abort_if($state === null, 404);
            $refuse = function () use ($entryId): void {
                if ($this->entries->state($entryId) === 'approved' || Valuation::query()->where('time_entry_id', $entryId)->exists()) {
                    throw ValidationException::withMessages(['rate' => __('rates:errors.entry_approved')]);
                }
            };
            $refuse();
            $values = ['rate' => $rate, 'currency' => $currency, 'reason' => $reason, 'set_by' => $actor->id];
            $old = EntryRate::query()->where('time_entry_id', $entryId)->lockForUpdate()->first();
            // Two first rates at once: the later insert finds the row of the other and changes it; if it cannot, the person tries again.
            try {
                $row = $old ?? EntryRate::query()->createOrFirst(['time_entry_id' => $entryId], $values);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['rate' => __('rates:errors.entry_rate_busy')]);
            }
            if (! $row->wasRecentlyCreated) {
                $row->update($values);
            }
            // Checked again after the write, so a rate never stands next to a value made without it.
            $refuse();
            $this->audit->record('rates.entry_rate.set', $row, ['entry' => $entryId, 'rate' => $rate, 'currency' => $currency, 'reason' => $reason, 'from' => $old === null ? null : ['rate' => $old->rate, 'currency' => $old->currency]], $actor);

            return $row;
        }, 3);
    }

    /** The rate of an entry goes with the entry, never onto other minutes; the audit keeps what it was (BL-038). */
    public function dropEntryRate(TimeEntryDropped $event): void
    {
        $row = EntryRate::query()->where('time_entry_id', $event->entryId)->lockForUpdate()->first();
        if ($row === null) {
            return;
        }
        $row->delete();
        $this->audit->record('rates.entry_rate.dropped', $row, ['entry' => $event->entryId, 'cause' => $event->cause, 'rate' => $row->rate, 'currency' => $row->currency, 'reason' => $row->reason]);
        // Whoever agreed on the rate decides whether it was meant for all minutes; the approver sees the usual one now.
        if ($event->of !== null) {
            User::query()->whereNull('deactivated_at')->find($row->set_by)?->notify(new EntryRateEnded($event->of['user'], $event->of['date']));
        }
    }

    /** A job role ends on a day; the past keeps its values (BL-038). */
    public function endJobRole(UserJobRole $assignment, string $lastDay, User $actor): void
    {
        DB::transaction(function () use ($assignment, $lastDay, $actor): void {
            $locked = UserJobRole::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->valid_to?->toDateString();
            if ($lastDay < $locked->valid_from->toDateString() || ($previous !== null && $lastDay > $previous)) {
                throw ValidationException::withMessages(['valid_to' => __('rates:errors.end_before_start')]);
            }
            $locked->update(['valid_to' => $lastDay]);
            $this->audit->record('rates.job_role.ended', $locked, ['user' => $locked->user_id, 'role' => $locked->job_role_id, 'valid_to' => $lastDay, 'previous_valid_to' => $previous], $actor);
        }, 3);
    }
}
