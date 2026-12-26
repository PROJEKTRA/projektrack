<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SavedViews;

use Carbon\CarbonImmutable;

/** The month in the address of a list: a fixed one ("2026-06"), or one that moves on with the day ("this", "last"; S-1852). */
final class MovingMonth
{
    public const string RULE = 'regex:/^(20\d\d-(0[1-9]|1[0-2])|this|last)\z/';

    /** @return string|null YYYY-MM on the day given; null for anything else */
    public static function of(mixed $value, string $today): ?string
    {
        return match (true) {
            $value === 'this' => substr($today, 0, 7),
            $value === 'last' => CarbonImmutable::parse(substr($today, 0, 7).'-01', 'UTC')->subMonth()->format('Y-m'),
            is_string($value) && preg_match('/^20\d\d-(0[1-9]|1[0-2])\z/', $value) === 1 => $value,
            default => null,
        };
    }
}
