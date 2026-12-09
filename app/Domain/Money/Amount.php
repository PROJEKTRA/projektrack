<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * The rounding points of ADR-0004: exact until here, then once, half up (away
 * from zero), to the minor units of the currency. Never float.
 */
final class Amount
{
    /** The largest value, line or total in minor units; sums of many stay far below the integer limit. */
    public const int MAX_MINOR = 1_000_000_000_000;

    /** Quantity times unit price, in minor units. */
    public static function line(string $quantity, string $unitPrice, string $currency): int
    {
        return self::minor(BigRational::of($quantity)->multipliedBy(BigRational::of($unitPrice)), $currency);
    }

    /** Minutes at an hourly rate, in minor units. */
    public static function time(int $minutes, string $hourlyRate, string $currency): int
    {
        return self::minor(BigRational::of($hourlyRate)->multipliedBy($minutes)->dividedBy(60), $currency);
    }

    /**
     * Minutes of several parts at one hourly rate (FIN-11 of 0.11): the value of
     * all of them rounded once, as time() rounds it, split over the parts by
     * their exact values. Each part is rounded down; the minor units left go
     * one each to the parts with the largest remainder, the first part first.
     * Negative parts (corrections) are split the same way. The parts always add
     * up to time() of all the minutes.
     *
     * @template K of array-key
     *
     * @param  array<K, int>  $minutes
     * @return array<K, int>
     */
    public static function timeParts(array $minutes, string $hourlyRate, string $currency): array
    {
        $total = self::time(array_sum($minutes), $hourlyRate, $currency);
        $unit = BigDecimal::ten()->power(Currency::of($currency)->getDefaultFractionDigits());
        $parts = [];
        $remainders = [];
        foreach ($minutes as $key => $part) {
            $exact = BigRational::of($hourlyRate)->multipliedBy($part)->dividedBy(60)->multipliedBy($unit);
            $parts[$key] = $exact->toScale(0, RoundingMode::Floor)->toInt();
            $remainders[$key] = $exact->minus($parts[$key]);
        }
        // Rounded half up, the total lies between the sum of the parts rounded down and that sum plus one per part.
        $order = array_keys($remainders);
        // A stable sort: of equal remainders the first part comes first.
        usort($order, fn (int|string $a, int|string $b): int => $remainders[$b]->compareTo($remainders[$a]));
        foreach (array_slice($order, 0, max(0, $total - array_sum($parts))) as $key) {
            $parts[$key]++;
        }

        return $parts;
    }

    /** A share in parts per million of an amount in minor units. */
    public static function share(int $minor, int $ppm): int
    {
        return BigRational::of($minor)->multipliedBy($ppm)->dividedBy(1_000_000)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /** Minor units converted with a stored exchange rate. */
    public static function convert(int $minor, string $from, string $to, string $rate): int
    {
        return self::minor(Money::ofMinor($minor, $from)->getAmount()->toBigRational()->multipliedBy(BigRational::of($rate)), $to);
    }

    /** As a plain decimal, for example "1234.50". */
    public static function decimal(int $minor, string $currency): string
    {
        return (string) Money::ofMinor($minor, $currency)->getAmount();
    }

    public static function isCurrency(string $code): bool
    {
        try {
            Currency::of($code);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function minor(BigRational $amount, string $currency): int
    {
        $scale = Currency::of($currency)->getDefaultFractionDigits();

        return $amount->multipliedBy(BigDecimal::ten()->power($scale))->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
