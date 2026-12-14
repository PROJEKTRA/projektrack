<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Domain\Money\Amount;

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
