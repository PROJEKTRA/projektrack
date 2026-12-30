<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Domain\Money\Amount;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/*
 * FIN-11: the value of minutes at one rate, rounded once, split over parts
 * (the contracts the time was booked on) so that the parts add up to it.
 */

it('splits the value of time rounded once over its parts, the cent left to the largest remainder (FIN-11)', function () {
    // 2 minutes at 100.00 are 3.33; each minute alone would be 1.67.
    expect(Amount::timeParts(['a' => 1, 'b' => 1], '100', 'EUR'))->toBe(['a' => 167, 'b' => 166])
        ->and(Amount::timeParts(['a' => 1, 'b' => 2], '100', 'EUR'))->toBe(['a' => 167, 'b' => 333])
        ->and(array_sum(Amount::timeParts(['a' => 1, 'b' => 1, 'c' => 1], '100', 'EUR')))->toBe(Amount::time(3, '100', 'EUR'))
        ->and(Amount::timeParts(['only' => 10], '95', 'EUR'))->toBe(['only' => Amount::time(10, '95', 'EUR')]);
});

it('splits negative parts of corrections as well, and the parts still add up to the value rounded once (FIN-11)', function () {
    expect(Amount::timeParts(['a' => 10, 'b' => -3], '95', 'EUR'))->toBe(['a' => 1583, 'b' => -475])
        ->and(Amount::timeParts(['a' => 1, 'b' => 1, 'c' => -1], '100', 'EUR'))->toBe(['a' => 167, 'b' => 167, 'c' => -167])
        ->and(Amount::timeParts(['a' => -1, 'b' => -1], '100', 'EUR'))->toBe(['a' => -166, 'b' => -167])
        ->and(Amount::timeParts(['a' => 0, 'b' => 0], '100', 'EUR'))->toBe(['a' => 0, 'b' => 0]);
    foreach ([[7, -2, 5], [1, -1], [13, 29, -41, 3], [-5, -7, -11]] as $minutes) {
        expect(array_sum(Amount::timeParts($minutes, '97.35', 'EUR')))->toBe(Amount::time((int) array_sum($minutes), '97.35', 'EUR'))
            ->and(array_sum(Amount::timeParts($minutes, '1000', 'JPY')))->toBe(Amount::time((int) array_sum($minutes), '1000', 'JPY'));
    }
});

it('gives a tie of the document discount to the larger group (ADR-0004, finance review)', function () {
    expect(Amount::discountParts(['reduced' => 1010, 'standard' => 3030], 50_000))->toBe(['reduced' => 50, 'standard' => 152]);
});

it('gives for minutes at a rate exactly the fraction rounded once, over many rates, minutes and currencies (S-2046)', function () {
    $exact = fn (int $minutes, string $rate, int $digits): int => BigRational::of($rate)->multipliedBy($minutes)->dividedBy(60)->multipliedBy(10 ** $digits)->toScale(0, RoundingMode::HalfUp)->toInt();
    $rates = ['0', '0.0001', '0.0050', '0.3', '1', '19.99', '47.4950', '95', '97.35', '100.0000', '1234.5678', '99999.9999', '-40.0000'];
    $minutes = [...range(-61, 121), 479, 480, 481, 1_380, 6_240, 99_999, 8_730_455, -8_730_455];
    // The same numbers in every run.
    mt_srand(2046);
    for ($i = 0; $i < 60; $i++) {
        $rates[] = number_format(mt_rand(1, 9_999_999) / 10_000, 4, '.', '');
        $minutes[] = mt_rand(-50_000, 500_000);
    }
    mt_srand();
    $different = [];
    foreach (['BAM' => 2, 'EUR' => 2, 'JPY' => 0, 'KWD' => 3] as $currency => $digits) {
        foreach ($rates as $rate) {
            foreach ($minutes as $m) {
                $value = $exact($m, $rate, $digits);
                if (Amount::time($m, $rate, $currency) !== $value || Amount::timeParts(['only' => $m], $rate, $currency) !== ['only' => $value]) {
                    $different[] = "{$m} min at {$rate} {$currency}";
                }
            }
        }
    }
    // Half a cent goes away from zero on both sides.
    expect($different)->toBe([])->and(Amount::time(3, '0.10', 'EUR'))->toBe(1)->and(Amount::time(-3, '0.10', 'EUR'))->toBe(-1);
});
