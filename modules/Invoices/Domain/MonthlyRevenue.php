<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Carbon\CarbonImmutable;
use Modules\Invoices\Contracts\IssuedIncome;

/**
 * Net invoiced per month for the dashboard chart, from the one sum of issued documents: credit notes and
 * cancellations take off in the month they were issued, so a month can be below zero (S-2047).
 */
final class MonthlyRevenue
{
    public const int MONTHS = 12;

    public function __construct(private readonly IssuedIncome $income) {}

    /**
     * @param  string  $today  local date of the tenant, Y-m-d
     * @return array{labels: list<string>, values: list<int>, any: bool, other: bool, converted: bool}
     */
    public function last(string $today, string $currency): array
    {
        $first = (CarbonImmutable::createFromFormat('!Y-m-d', $today, 'UTC') ?? CarbonImmutable::now('UTC'))->startOfMonth()->subMonths(self::MONTHS - 1);
        $labels = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $labels[] = $first->addMonths($i)->format('Y-m');
        }
        $values = array_fill(0, self::MONTHS, 0);
        $found = $this->income->inCurrency($first->toDateString(), $first->addMonths(self::MONTHS)->subDay()->toDateString(), $currency);
        foreach ($found['amounts'] as [$month, $minor]) {
            $index = array_search($month, $labels, true);
            if (is_int($index)) {
                $values[$index] += $minor;
            }
        }

        return ['labels' => $labels, 'values' => array_values($values), 'any' => $found['amounts'] !== [], 'other' => $found['other'], 'converted' => $found['converted']];
    }
}
