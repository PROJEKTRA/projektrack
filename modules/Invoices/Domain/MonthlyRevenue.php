<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Carbon\CarbonImmutable;

/**
 * Net invoiced per month for the dashboard chart: standing invoices in one
 * currency by issue date, the last months up to the current one. Cancelled
 * invoices drop out; credit notes are not subtracted.
 */
final class MonthlyRevenue
{
    public const int MONTHS = 12;

    /**
     * @param  string  $today  local date of the tenant, Y-m-d
     * @return array{labels: list<string>, values: list<int>}
     */
    public function last(string $today, string $currency): array
    {
        $first = (CarbonImmutable::createFromFormat('!Y-m-d', $today, 'UTC') ?? CarbonImmutable::now('UTC'))->startOfMonth()->subMonths(self::MONTHS - 1);
        $labels = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $labels[] = $first->addMonths($i)->format('Y-m');
        }
        $values = array_fill(0, self::MONTHS, 0);

        $rows = Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->where('currency', $currency)
            ->whereDate('issue_date', '>=', $first->toDateString())->whereDate('issue_date', '<=', $first->addMonths(self::MONTHS)->subDay()->toDateString())
            ->get(['issue_date', 'net_minor']);
        foreach ($rows as $row) {
            $index = array_search($row->issue_date?->format('Y-m'), $labels, true);
            if (is_int($index)) {
                $values[$index] += $row->net_minor;
            }
        }

        return ['labels' => $labels, 'values' => array_values($values)];
    }
}
