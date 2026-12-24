<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Documents\Numbers;

// S-1711: how a counter value is printed.
it('prints a number in the chosen format', function (string $pattern, string $expected) {
    expect(Numbers::render($pattern, 'RE', '2026', 3))->toBe($expected);
})->with([
    'the format without a choice' => [Numbers::PATTERN, 'RE-2026-0003'],
    'three digits' => ['{prefix}-{year}-{number:3}', 'RE-2026-003'],
    'the short year' => ['{prefix}{yy}/{number:2}', 'RE26/03'],
    'no padding' => ['{number}/{year}', '3/2026'],
    'six digits' => ['{year}{number:6}', '2026000003'],
    'a prefix next to digits' => ['{prefix}{number:1}{year}', 'RE32026'],
]);

it('prints a value wider than the padding in full', function () {
    expect(Numbers::render('{prefix}-{year}-{number:3}', 'RE', '2026', 1000))->toBe('RE-2026-1000')
        ->and(Numbers::render('{number:4}', 'RE', '2026', 12345))->toBe('12345');
});

it('keeps the widest format the settings allow inside a column of 40 characters', function () {
    expect(strlen(Numbers::render('{prefix}{prefix}{year}{number}', 'ABCDEFGHIJ', '2026', 999999)))->toBeLessThanOrEqual(40);
});

it('turns a slash into a dash in a file name and leaves the rest', function () {
    expect(Numbers::fileName('3/2026'))->toBe('3-2026')->and(Numbers::fileName('INV-2026-0001'))->toBe('INV-2026-0001');
});
