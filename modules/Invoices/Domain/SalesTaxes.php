<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Domain\Tax\SalesTax;
use App\I18n\UsStates;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * Looks up and keeps the sales tax rates of the company (PRD-US-02). Rates are
 * entered by the company; none are shipped, since they change all the time.
 */
final class SalesTaxes
{
    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly AuditLog $audit,
    ) {}

    /**
     * What applies at an address on a day; null when its state is not known.
     *
     * @param  array{postal_code: string|null, region: string|null, country_code: string, ...}|null  $address
     */
    public function at(?array $address, string $companyId, string $date): ?SalesTax
    {
        $state = $address === null || $address['country_code'] !== 'US' ? null : UsStates::code($address['region']);
        if ($address === null || $state === null) {
            return null;
        }
        $zip = substr((string) preg_replace('/\D/', '', (string) $address['postal_code']), 0, 5);
        $rates = [];
        $rows = SalesTaxRate::query()->where('state', $state)->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->orderByDesc('valid_from')->orderBy('name')->get();
        foreach ($rows as $row) {
            // The newest rate of each jurisdiction.
            $rates[$row->level.'|'.$row->name] ??= $row;
        }
        $rates = array_filter($rates, fn (SalesTaxRate $r): bool => $r->covers($zip));
        usort($rates, fn (SalesTaxRate $a, SalesTaxRate $b): int => [array_search($a->level, SalesTaxRate::LEVELS, true), $a->name] <=> [array_search($b->level, SalesTaxRate::LEVELS, true), $b->name]);
        $own = array_values(array_filter($rates, fn (SalesTaxRate $r): bool => $r->level === 'state'))[0] ?? null;

        return new SalesTax(
            $state,
            $own !== null,
            $own->taxes_services ?? false,
            $own === null ? [] : array_map(self::part(...), array_values(array_filter($rates, fn (SalesTaxRate $r): bool => $r->rate_ppm > 0))),
            $this->companies->exemption($companyId, $state, $date) !== null,
        );
    }

    /** @param array{state: string, level: string, name: string, postal_codes: string|null, rate_ppm: int, taxes_services: bool, valid_from: string} $data */
    public function add(array $data, User $actor): SalesTaxRate
    {
        return DB::transaction(function () use ($data, $actor): SalesTaxRate {
            $same = SalesTaxRate::query()->where('state', $data['state'])->where('level', $data['level'])->where('name', $data['name']);
            if ((clone $same)->whereDate('valid_from', $data['valid_from'])->exists()) {
                throw ValidationException::withMessages(['valid_from' => __('invoices:sales_tax.error.twice')]);
            }
            if ($data['level'] === 'state' && SalesTaxRate::query()->where('state', $data['state'])->where('level', 'state')->where('name', '!=', $data['name'])->exists()) {
                throw ValidationException::withMessages(['name' => __('invoices:sales_tax.error.one_state')]);
            }
            $rate = SalesTaxRate::query()->create($data);
            $this->audit->record('invoices.sales_tax.added', $rate, self::facts($rate), $actor);

            return $rate;
        }, 3);
    }

    /** From the day after, the rate counts no more; documents that used it keep it. */
    public function end(string $id, string $on, User $actor): SalesTaxRate
    {
        return DB::transaction(function () use ($id, $on, $actor): SalesTaxRate {
            $rate = SalesTaxRate::query()->lockForUpdate()->findOrFail($id);
            if ($on < $rate->valid_from->toDateString()) {
                throw ValidationException::withMessages(['valid_to' => __('invoices:sales_tax.error.end')]);
            }
            $rate->update(['valid_to' => $on]);
            $this->audit->record('invoices.sales_tax.ended', $rate, [...self::facts($rate), 'valid_to' => $on], $actor);

            return $rate;
        }, 3);
    }

    /** One entered by mistake. Issued documents hold their rates themselves. */
    public function delete(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $rate = SalesTaxRate::query()->lockForUpdate()->findOrFail($id);
            $this->audit->record('invoices.sales_tax.deleted', $rate, self::facts($rate), $actor);
            $rate->delete();
        }, 3);
    }

    /** @return array{name: string, level: string, rate_ppm: int} */
    private static function part(SalesTaxRate $rate): array
    {
        return ['name' => $rate->name, 'level' => $rate->level, 'rate_ppm' => $rate->rate_ppm];
    }

    /** @return array<string, mixed> */
    private static function facts(SalesTaxRate $rate): array
    {
        return [...$rate->only(['state', 'level', 'name', 'postal_codes', 'rate_ppm', 'taxes_services']), 'valid_from' => $rate->valid_from->toDateString(), 'valid_to' => $rate->valid_to?->toDateString()];
    }
}
