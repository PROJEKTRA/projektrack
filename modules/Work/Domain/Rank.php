<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

/**
 * Places in an order as text, so something moves between two others without
 * touching them. Only digits and small letters: the column sorts by signs, also on a PostgreSQL database that has the
 * rules of a language (migration sort_ranks_alike).
 */
final class Rank
{
    private const string DIGITS = '0123456789abcdefghijklmnopqrstuvwxyz';

    private const int WIDTH = 6;

    public const string FIRST = 'i00000';

    /** Longer ones mean that the order is worn out and has to be written anew. */
    public const int MAX = 60;

    /** The place after the last one: a step further, so a long list does not make long texts. */
    public static function after(string $last): string
    {
        return self::step($last, 1);
    }

    public static function before(string $first): string
    {
        return self::step($first, -1);
    }

    /** A place between two others, the first one smaller. */
    public static function between(string $a, string $b): string
    {
        $out = '';
        $open = false;
        for ($i = 0; ; $i++) {
            $x = isset($a[$i]) ? (int) strpos(self::DIGITS, $a[$i]) : 0;
            $y = match (true) {
                $open => 36,
                isset($b[$i]) => (int) strpos(self::DIGITS, $b[$i]),
                default => 0,
            };
            if ($y - $x > 1) {
                return $out.self::DIGITS[intdiv($x + $y, 2)];
            }
            $out .= self::DIGITS[$x];
            $open = $open || $x !== $y;
        }
    }

    private static function step(string $rank, int $by): string
    {
        $number = (int) base_convert(str_pad(substr($rank, 0, self::WIDTH), self::WIDTH, '0'), 36, 10);

        return str_pad(base_convert((string) ($number + $by), 10, 36), self::WIDTH, '0', STR_PAD_LEFT);
    }
}
