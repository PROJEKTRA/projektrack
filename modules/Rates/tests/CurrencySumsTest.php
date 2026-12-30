<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Rates\Contracts\CurrencySums;
use Modules\Rates\Domain\ExchangeRate;

/*
 * S-2033: one sum of several currencies, with its rate beside it.
 */

beforeEach(function () {
    $this->travelTo('2027-03-31 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
});

/** @param list<array{0: string, 1: int, 2?: int}> $amounts */
function csSum(array $amounts, string $day = '2027-03-31', bool $complete = true): array
{
    return app(CurrencySums::class)->of(array_map(fn (array $a): array => ['currency' => $a[0], 'minor' => $a[1], 'base_minor' => $a[2] ?? null], $amounts), $day, $complete);
}

function csRate(string $from, string $to, string $rate, string $day): void
{
    ExchangeRate::query()->create(['from_currency' => $from, 'to_currency' => $to, 'rate' => $rate, 'rate_date' => $day, 'created_by' => User::query()->first()->id ?? User::factory()->create()->id]);
}

it('adds marks and euros at the fixed rate and says so', function () {
    $sum = csSum([['EUR', 100_000], ['BAM', 1_000_000]]);
    expect($sum)->toBe(['base' => 'BAM', 'day' => '2027-03-31', 'total_minor' => 1_195_583, 'converted' => true, 'sums' => [
        ['currency' => 'BAM', 'minor' => 1_000_000, 'sealed_minor' => 0, 'base_minor' => 1_000_000, 'rate' => null, 'rate_date' => null],
        ['currency' => 'EUR', 'minor' => 100_000, 'sealed_minor' => 0, 'base_minor' => 195_583, 'rate' => '1.95583', 'rate_date' => null],
    ], 'missing' => []]);
    expect(csSum([['BAM', 500]]))->toMatchArray(['total_minor' => 500, 'converted' => false])->and(csSum([]))->toMatchArray(['total_minor' => 0, 'converted' => false, 'sums' => []]);
});

it('converts the sum of a currency once, not row by row, and half up on both sides of zero', function () {
    // Three times 0.33 is 0.99: 1.94, not three times 0.65.
    expect(csSum([['EUR', 33], ['EUR', 33], ['EUR', 33]])['total_minor'])->toBe(194)
        ->and(csSum([['EUR', -33], ['EUR', -33], ['EUR', -33]])['total_minor'])->toBe(-194);
    csRate('USD', 'BAM', '1.5', '2027-03-30');
    // 1.5 and -1.5 minor units, away from zero.
    expect(csSum([['USD', 1]])['total_minor'])->toBe(2)->and(csSum([['USD', -1]])['total_minor'])->toBe(-2)
        ->and(csSum([['USD', 500], ['USD', -500]])['total_minor'])->toBe(0);
});

it('has no sum of all without a rate of the last 31 days, and names what is missing', function () {
    csRate('USD', 'BAM', '1.8', '2027-02-27');
    expect(csSum([['BAM', 1_000], ['USD', 50_000]]))->toMatchArray(['total_minor' => null, 'missing' => ['USD'], 'sums' => [
        ['currency' => 'BAM', 'minor' => 1_000, 'sealed_minor' => 0, 'base_minor' => 1_000, 'rate' => null, 'rate_date' => null],
        ['currency' => 'USD', 'minor' => 50_000, 'sealed_minor' => 0, 'base_minor' => null, 'rate' => null, 'rate_date' => null],
    ]]);
    csRate('USD', 'BAM', '1.8', '2027-02-28');
    expect(csSum([['BAM', 1_000], ['USD', 50_000]]))->toMatchArray(['total_minor' => 91_000, 'missing' => []])
        ->and(csSum([['USD', 1]])['sums'][0])->toMatchArray(['rate' => '1.8', 'rate_date' => '2027-02-28']);
});

it('takes the rate of the last day of a closed period and that of today of an open one', function () {
    expect(app(CurrencySums::class)->day('2027-02-28'))->toBe('2027-02-28')->and(app(CurrencySums::class)->day('2027-03-31'))->toBe('2027-03-31')->and(app(CurrencySums::class)->day('2027-06-30'))->toBe('2027-03-31');
    csRate('USD', 'BAM', '1.7', '2027-02-26');
    csRate('USD', 'BAM', '1.9', '2027-03-30');
    expect(csSum([['USD', 10_000]], '2027-02-28')['total_minor'])->toBe(17_000)->and(csSum([['USD', 10_000]])['total_minor'])->toBe(19_000);
    // Already the next day where the company is.
    $this->travelTo('2027-03-31 22:30:00');
    expect(app(CurrencySums::class)->day('2027-06-30'))->toBe('2027-04-01');
});

it('keeps the counter value sealed in an invoice, whatever the rate of today', function () {
    csRate('USD', 'BAM', '2', '2027-03-30');
    expect(csSum([['USD', 100_000, 195_583]]))->toMatchArray(['total_minor' => 195_583, 'converted' => true])
        ->and(csSum([['USD', 100_000, 195_583], ['USD', 1_000]])['sums'][0])->toMatchArray(['minor' => 101_000, 'sealed_minor' => 100_000, 'base_minor' => 197_583, 'rate' => '2'])
        // With values of their own only, no rate is needed.
        ->and(csSum([['GBP', 100, 230]]))->toMatchArray(['total_minor' => 230, 'missing' => []]);
});

it('gives no sum of all to who may not see one of the amounts, and uses no rate of another company', function () {
    expect(csSum([['BAM', 1_000], ['EUR', 1_000]], complete: false))->toMatchArray(['total_minor' => null, 'missing' => []]);
    $other = Tenant::factory()->create(['base_currency' => 'BAM']);
    app(TenantContext::class)->run($other, fn () => csRate('USD', 'BAM', '9', '2027-03-30'));
    expect(csSum([['USD', 1_000]]))->toMatchArray(['total_minor' => null, 'missing' => ['USD']]);
});

it('minds that a minor unit is not the same part of every currency', function () {
    csRate('JPY', 'BAM', '0.012', '2027-03-30');
    // 1,000 yen are 12.00 marks.
    expect(csSum([['JPY', 1_000]])['total_minor'])->toBe(1_200);
});

it('loses no digit with three digits or none behind the point, also as the currency of the company', function () {
    csRate('KWD', 'BAM', '6.1', '2027-03-30');
    csRate('JPY', 'BAM', '0.012', '2027-03-30');
    // 1.234 dinars are 7.5274 and 1,235 yen 14.82 marks.
    expect(csSum([['KWD', 1_234]])['total_minor'])->toBe(753)->and(csSum([['JPY', 1_235]])['total_minor'])->toBe(1_482);
    foreach (['KWD' => ['0.16', 1_602], 'JPY' => ['83', 831]] as $base => [$rate, $minor]) {
        app(TenantContext::class)->current()->update(['base_currency' => $base]);
        csRate('BAM', $base, $rate, '2027-03-30');
        // 10.01 marks: 1.6016 dinars, 830.83 yen.
        expect(csSum([['BAM', 1_001]]))->toMatchArray(['base' => $base, 'total_minor' => $minor]);
    }
});
