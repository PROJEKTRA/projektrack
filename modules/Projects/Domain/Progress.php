<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

/**
 * How far each work package is (S-1828). One with packages below it takes the
 * percent of the ones at the bottom, weighted by their planned hours. One
 * without planned hours weighs as much as the others do on average, so it is
 * never forgotten; without any planned hours each counts the same.
 */
final class Progress
{
    /**
     * @param  iterable<WorkPackage>  $packages  every one of a project
     * @return array<string, int> work package id => percent, rounded down so 100 means done
     */
    public static function of(iterable $packages): array
    {
        $below = [];
        $all = [];
        foreach ($packages as $p) {
            $all[$p->id] = $p;
            if ($p->parent_id !== null) {
                $below[$p->parent_id][] = $p->id;
            }
        }
        $result = [];
        foreach ($all as $id => $package) {
            $result[$id] = isset($below[$id]) ? self::together($below[$id], $below, $all) : $package->percent_complete;
        }

        return $result;
    }

    /**
     * How far a whole project is (S-1917), counted the same way.
     *
     * @param  iterable<WorkPackage>  $packages  every one of a project
     */
    public static function ofProject(iterable $packages): int
    {
        $below = [];
        $all = [];
        foreach ($packages as $p) {
            $all[$p->id] = $p;
            $below[$p->parent_id ?? ''][] = $p->id;
        }

        return $all === [] ? 0 : self::together($below[''] ?? [], $below, $all);
    }

    /**
     * @param  list<string>  $open  packages to take together
     * @param  array<string, list<string>>  $below  work package id => those right below it
     * @param  array<string, WorkPackage>  $all
     */
    private static function together(array $open, array $below, array $all): int
    {
        $sum = $planned = $count = $unplanned = $loose = 0;
        while ($open !== []) {
            $at = array_pop($open);
            if (isset($below[$at])) {
                array_push($open, ...$below[$at]);

                continue;
            }
            $minutes = (int) $all[$at]->planned_minutes;
            $sum += $minutes * $all[$at]->percent_complete;
            $planned += $minutes;
            $minutes > 0 ? $count++ : $unplanned++;
            $loose += $minutes > 0 ? 0 : $all[$at]->percent_complete;
        }
        // The average weight of the planned ones, or 1, for each without a plan; multiplied by $count to stay in whole numbers.
        [$weight, $times] = $count === 0 ? [1, 1] : [$planned, $count];

        return $count + $unplanned === 0 ? 0 : intdiv($sum * $times + $loose * $weight, $planned * $times + $unplanned * $weight);
    }
}
