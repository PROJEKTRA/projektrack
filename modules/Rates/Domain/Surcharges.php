<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Audit\AuditLog;
use App\Documents\Pdf;
use App\I18n\Strings;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\PublicHolidays;

/**
 * Surcharges on the sales rate (PRD-RATE-05): percent of the rate or an amount
 * per hour. Percentages are all taken from the rate itself, never from each other.
 *
 * @phpstan-type Applied array{rule: string, kind: string, mode: string, value: string, currency: string|null}
 * @phpstan-type SurchargeData array{kind: string, scope: string, scope_id: string|null, mode: string, value: string, currency: string|null, valid_from: string}
 */
final class Surcharges
{
    public function __construct(
        private readonly ProjectDirectory $projects,
        private readonly PublicHolidays $holidays,
        private readonly ExchangeRates $exchange,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly Strings $strings,
    ) {}

    /**
     * What applies to time of a person on a work package on a day. Of each kind the
     * most specific rule; a holiday rule replaces the one of Saturday or Sunday;
     * night and on-call come on top. A rule of 0 means none for its customer or project.
     *
     * @return list<SurchargeRule>
     */
    public function on(string $userId, string $workPackageId, string $date): array
    {
        $package = $this->projects->workPackages([$workPackageId])[$workPackageId];
        $scopes = ['work_package' => $workPackageId, 'project' => $package['project_id'], 'company' => $package['company_id']];
        $rules = SurchargeRule::query()->whereDate('valid_from', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->where(function (Builder $q) use ($scopes): void {
                $q->where('scope', 'tenant');
                foreach ($scopes as $scope => $id) {
                    $q->orWhere(fn (Builder $one) => $one->where('scope', $scope)->where('scope_id', $id));
                }
            })->orderBy('valid_from')->get();
        if ($rules->isEmpty()) {
            return [];
        }
        $pick = function (string $kind) use ($rules): ?SurchargeRule {
            foreach (SurchargeRule::SCOPES as $scope) {
                $rule = $rules->where('kind', $kind)->where('scope', $scope)->last();
                if ($rule !== null) {
                    return $rule;
                }
            }

            return null;
        };
        $day = CarbonImmutable::parse($date, 'UTC');
        $holiday = $pick('holiday');
        $found = [
            $holiday !== null && $this->holidays->isHoliday($userId, $date) ? $holiday : ($day->isSaturday() ? $pick('saturday') : ($day->isSunday() ? $pick('sunday') : null)),
            ...array_map($pick, SurchargeRule::BY_PACKAGE),
        ];

        return array_values(array_filter($found, fn (?SurchargeRule $r): bool => $r !== null && ! BigDecimal::of($r->value)->isZero()));
    }

    /**
     * The rate with its surcharges, exact; null when an amount has no exchange rate of the day.
     *
     * @param  list<SurchargeRule>  $rules
     */
    public function raise(BigRational $rate, array $rules, string $currency, string $date): ?BigRational
    {
        $sum = $rate;
        foreach ($rules as $rule) {
            if ($rule->mode === 'percent') {
                $sum = $sum->plus($rate->multipliedBy($rule->value)->dividedBy(100));

                continue;
            }
            $factor = $this->exchange->on((string) $rule->currency, $currency, $date);
            if ($factor === null) {
                return null;
            }
            $sum = $sum->plus($factor->multipliedBy($rule->value));
        }

        return $sum;
    }

    /**
     * @param  list<SurchargeRule>  $rules
     * @return list<Applied>|null as frozen with the value
     */
    public static function frozen(array $rules): ?array
    {
        return $rules === [] ? null : array_map(fn (SurchargeRule $r): array => ['rule' => $r->id, 'kind' => $r->kind, 'mode' => $r->mode, 'value' => $r->value, 'currency' => $r->currency], $rules);
    }

    /** @param list<Applied> $applied */
    public function label(array $applied, string $locale): string
    {
        return implode(', ', array_map(fn (array $a): string => $this->strings->get("rates:surcharge.kind.{$a['kind']}", [], $locale)
            .($a['mode'] === 'percent' ? ' +'.Pdf::decimal($a['value'], 0, $locale).' %' : ' +'.Pdf::decimal($a['value'], 2, $locale)." {$a['currency']}/h"), $applied));
    }

    /**
     * From a day on; the rule before ends the day before.
     *
     * @param  SurchargeData  $data  checked by the caller
     */
    public function add(array $data, User $actor): SurchargeRule
    {
        return DB::transaction(function () use ($data, $actor): SurchargeRule {
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $same = fn (): Builder => SurchargeRule::query()->where('kind', $data['kind'])->where('scope', $data['scope'])->where('scope_id', $data['scope_id']);
            if ($same()->whereDate('valid_from', '>=', $data['valid_from'])->exists()) {
                throw ValidationException::withMessages(['valid_from' => __('rates:errors.later_surcharge')]);
            }
            $same()->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $data['valid_from']))
                ->update(['valid_to' => CarbonImmutable::parse($data['valid_from'], 'UTC')->subDay()->toDateString()]);
            $rule = SurchargeRule::query()->create($data);
            $this->audit->record('rates.surcharge.added', $rule, $data, $actor);

            return $rule;
        }, 3);
    }

    /** The last day of a rule; frozen values keep it. */
    public function end(SurchargeRule $rule, string $lastDay, User $actor): void
    {
        DB::transaction(function () use ($rule, $lastDay, $actor): void {
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $locked = SurchargeRule::query()->findOrFail($rule->id);
            if ($lastDay < $locked->valid_from->toDateString() || ($locked->valid_to !== null && $lastDay > $locked->valid_to->toDateString())) {
                throw ValidationException::withMessages(['valid_to' => __('rates:errors.end_before_start')]);
            }
            $locked->update(['valid_to' => $lastDay]);
            $this->audit->record('rates.surcharge.ended', $locked, ['valid_to' => $lastDay], $actor);
        }, 3);
    }
}
