<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

/**
 * Vacation earned month by month, in halves (PRD-US-06). With a cap nothing is
 * earned while the person holds that much; what was earned is never taken away.
 */
final class Accrual
{
    /**
     * @param  int  $months  complete months of the year, 0 to 12
     * @param  array<int, int>  $taken  halves by month, 1 to 12, also later ones
     * @param  int  $unit  parts of a half everything but $entitled is given in (S-1854)
     */
    public static function available(int $carried, int $entitled, int $months, array $taken, ?int $cap, int $unit = 1): int
    {
        $balance = $carried;
        for ($month = 1; $month <= 12; $month++) {
            $balance -= $taken[$month] ?? 0;
            if ($month <= $months) {
                // Whole halves; the rest of a month comes with a later one.
                $earned = (intdiv($entitled * $month, 12) - intdiv($entitled * ($month - 1), 12)) * $unit;
                $balance = $cap === null ? $balance + $earned : max($balance, min($cap, $balance + $earned));
            }
        }

        return $balance;
    }
}
