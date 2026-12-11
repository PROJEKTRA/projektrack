<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

/**
 * Hours of a work week as the law of the United States or of a state pays
 * them (PRD-US-06): regular, at one and a half and at double the rate. Whole
 * minutes. Rules that look at single shifts or at the size of the employer
 * are not known here; payroll decides in the end.
 */
final class OvertimeLaw
{
    /** Federal, California, Alaska, Colorado. */
    public const array RULES = ['us', 'us_ca', 'us_ak', 'us_co'];

    private const int WEEK = 2400;

    /**
     * @param  list<int>  $days  minutes worked on the seven days of the work week
     * @return array{regular: int, half: int, double: int}
     */
    public static function week(string $rule, array $days): array
    {
        [$regular, $half, $double] = [0, 0, 0];
        $seventh = count($days) === 7 && min($days) > 0;
        foreach ($days as $i => $minutes) {
            // California: the seventh day in a row is overtime from the first hour.
            [$normal, $extra] = match ($rule) {
                'us_ca' => $seventh && $i === 6 ? [0, 480] : [480, 720],
                'us_ak' => [480, PHP_INT_MAX],
                'us_co' => [720, PHP_INT_MAX],
                default => [PHP_INT_MAX, PHP_INT_MAX],
            };
            $regular += min($minutes, $normal);
            $half += max(0, min($minutes, $extra) - $normal);
            $double += max(0, $minutes - $extra);
        }
        // More than 40 hours; hours paid as overtime of the day count once.
        $beyond = max(0, $regular - self::WEEK);

        return ['regular' => $regular - $beyond, 'half' => $half + $beyond, 'double' => $double];
    }
}
