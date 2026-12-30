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

    /**
     * What a person may type as an amount: no more decimals than the currency has, so that nothing is
     * rounded without a word; without a currency at most two.
     */
    public static function pattern(?string $currency): string
    {
        $digits = $currency === null ? 2 : Currency::of($currency)->getDefaultFractionDigits();

        return '/^\d{1,9}'.($digits === 0 ? '' : "([.,]\d{1,{$digits}})?").'\z/';
    }

    /** Quantity times unit price, in minor units. */
    public static function line(string $quantity, string $unitPrice, string $currency): int
    {
        return self::minor(BigRational::of($quantity)->multipliedBy(BigRational::of($unitPrice)), $currency);
    }

    /** Minutes at an hourly rate, in minor units. */
    public static function time(int $minutes, string $hourlyRate, string $currency): int
    {
        // Rounded once, by the division; the shortest exact way, as figures of many projects take it thousands of times.
        $unit = BigDecimal::ten()->power(Currency::of($currency)->getDefaultFractionDigits());

        return BigDecimal::of($hourlyRate)->multipliedBy($minutes)->multipliedBy($unit)->dividedBy(60, 0, RoundingMode::HalfUp)->toInt();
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
        // One part is all of it, there is nothing to split.
        if (count($minutes) === 1) {
            return array_map(fn (int $only): int => self::time($only, $hourlyRate, $currency), $minutes);
        }
        $unit = BigDecimal::ten()->power(Currency::of($currency)->getDefaultFractionDigits());

        return self::largestRemainder(array_map(fn (int $part): BigRational => BigRational::of($hourlyRate)->multipliedBy($part)->dividedBy(60)->multipliedBy($unit), $minutes), self::time(array_sum($minutes), $hourlyRate, $currency));
    }

    /**
     * Parts in minor units of one converted amount, so together they are the amount converted once.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, int>  $minor
     * @return array<TKey, int>
     */
    public static function convertParts(array $minor, string $from, string $to, string $rate): array
    {
        $unit = BigRational::of($rate)->multipliedBy(BigDecimal::ten()->power(Currency::of($to)->getDefaultFractionDigits()))->dividedBy(BigDecimal::ten()->power(Currency::of($from)->getDefaultFractionDigits()));

        return self::largestRemainder(array_map(fn (int $part): BigRational => $unit->multipliedBy($part), $minor), self::convert(array_sum($minor), $from, $to, $rate));
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, BigRational>  $exact
     * @return array<TKey, int>
     */
    private static function largestRemainder(array $exact, int $total): array
    {
        $parts = [];
        $remainders = [];
        foreach ($exact as $key => $part) {
            $parts[$key] = $part->toScale(0, RoundingMode::Floor)->toInt();
            $remainders[$key] = $part->minus($parts[$key]);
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

    /**
     * A discount on a whole document over its parts (ADR-0004 2.2): rounded
     * once on the sum, each part rounded down, the minor units left one each to
     * the largest remainders, the first part first. They add up to share() of the sum.
     *
     * @template K of array-key
     *
     * @param  array<K, int>  $sums
     * @return array<K, int>
     */
    public static function discountParts(array $sums, int $ppm): array
    {
        $exact = array_map(fn (int $sum): BigRational => BigRational::of($sum)->multipliedBy($ppm)->dividedBy(1_000_000), $sums);

        return self::spread(self::share(array_sum($sums), $ppm), $exact);
    }

    /**
     * An amount over weights in proportion, by the largest remainders.
     *
     * @template K of array-key
     *
     * @param  array<K, int>  $weights
     * @return array<K, int>
     */
    public static function split(int $minor, array $weights): array
    {
        $all = array_sum($weights);
        $exact = array_map(fn (int $weight): BigRational => $all === 0 ? BigRational::zero() : BigRational::of($minor)->multipliedBy($weight)->dividedBy($all), $weights);

        return self::spread($all === 0 ? 0 : $minor, $exact);
    }

    /**
     * @template K of array-key
     *
     * @param  array<K, BigRational>  $exact
     * @return array<K, int>
     */
    private static function spread(int $total, array $exact): array
    {
        $parts = array_map(fn (BigRational $e): int => $e->toScale(0, RoundingMode::Floor)->toInt(), $exact);
        $rest = [];
        foreach ($exact as $key => $e) {
            $rest[$key] = $e->minus($parts[$key]);
        }
        // ADR-0004: a tie goes to the larger part.
        uksort($rest, fn (int|string $a, int|string $b): int => $rest[$b]->compareTo($rest[$a]) ?: $exact[$b]->abs()->compareTo($exact[$a]->abs()));
        foreach (array_slice(array_keys($rest), 0, max(0, $total - array_sum($parts))) as $key) {
            $parts[$key]++;
        }

        return $parts;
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

    /** A rate in parts per million as a percentage, "8.8750". */
    public static function percent(int $ppm): string
    {
        return (string) BigDecimal::ofUnscaledValue($ppm, 4);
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
