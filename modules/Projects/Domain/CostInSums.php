<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Figures\SmallGroups;

/**
 * Cost and margin for who may see them in sums only (S-2038): what one person costs must not be found out. A package
 * on which too few people worked says "few people", and so do as many others as it takes that it cannot be worked out
 * from the sum of the project. Contracts share the same time in another way, so they say nothing of cost. What was
 * bought is nobody's pay and stays.
 */
final class CostInSums
{
    /** Everything the cost of time can be worked out from. */
    private const array COST = ['planned_cost_minor', 'without_planned_cost', 'cost_minor', 'without_cost', 'cost_total_minor', 'deviation_cost_minor', 'deviation_cost_percent', 'margin_minor', 'margin_percent'];

    /**
     * @param  array{packages: array<string, array<string, int|null>>, contracts: array<string, array<string, int|null>>, project: array<string, int|null>}  $figures  with all cost
     * @param  array<string, list<string>>  $workers  by work package who has approved time on it
     * @return array{packages: array<string, array<string, int|null>>, contracts: array<string, array<string, int|null>>, project: array<string, int|null>}
     */
    public static function of(array $figures, array $workers, int $least): array
    {
        $hidden = SmallGroups::hidden($workers, $least);
        foreach ($hidden['groups'] as $package) {
            if (isset($figures['packages'][$package])) {
                $figures['packages'][$package] = self::few($figures['packages'][$package]);
            }
        }

        return [
            'packages' => $figures['packages'],
            'contracts' => array_map(self::without(...), $figures['contracts']),
            // Without anybody's time there is only what was bought.
            'project' => $hidden['all'] && $workers !== [] ? self::few($figures['project']) : $figures['project'],
        ];
    }

    /**
     * @param  array<string, int|null>  $row
     * @return array<string, int|null>
     */
    public static function few(array $row): array
    {
        return [...self::without($row), 'few_people' => 1];
    }

    /**
     * @param  array<string, int|null>  $row
     * @return array<string, int|null>
     */
    private static function without(array $row): array
    {
        return array_diff_key($row, array_flip([...self::COST, 'margin_from_invoices']));
    }
}
