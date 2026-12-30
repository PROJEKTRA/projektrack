<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Carbon\CarbonImmutable;
use Modules\ServiceDesk\Domain\ServiceTime;

/* The one place that counts service time (S-1899): when a target is due, and how many minutes have passed. */

/** An instant by the clock of Sarajevo. */
function serviceAt(string $local, string $zone = 'Europe/Sarajevo'): CarbonImmutable
{
    return CarbonImmutable::parse($local, $zone)->utc();
}

/** @param array<string, list<array{0: int, 1: int}>> $special */
function serviceOffice(array $special = [], array $holidays = []): ServiceTime
{
    // Monday to Friday, 08:00 to 16:00.
    return new ServiceTime('Europe/Sarajevo', array_fill(1, 5, [[480, 960]]), $special, fn (string $from, string $to): array => $holidays);
}

function serviceAlways(): ServiceTime
{
    return new ServiceTime('Europe/Sarajevo', array_fill(1, 7, [[0, 1440]]), [], fn (): array => []);
}

function serviceDue(ServiceTime $time, string $from, int $minutes): ?string
{
    return $time->due(serviceAt($from), $minutes)?->setTimezone('Europe/Sarajevo')->format('Y-m-d H:i');
}

it('counts only the hours of service', function (string $from, int $minutes, string $due) {
    expect(serviceDue(serviceOffice(), $from, $minutes))->toBe($due)
        // Both ways of counting are the same.
        ->and(serviceOffice()->minutes(serviceAt($from), serviceAt($due)))->toBe($minutes);
})->with([
    'over a weekend' => ['2027-01-08 15:30', 60, '2027-01-11 08:30'],
    'inside a day' => ['2027-01-08 09:00', 60, '2027-01-08 10:00'],
    'ends with the day' => ['2027-01-08 15:00', 60, '2027-01-08 16:00'],
    'arrives in the last minute of service' => ['2027-01-08 15:59', 60, '2027-01-11 08:59'],
    'arrives as service ends' => ['2027-01-08 16:00', 60, '2027-01-11 09:00'],
    'arrives in the evening' => ['2027-01-07 22:10', 60, '2027-01-08 09:00'],
    'arrives before service' => ['2027-01-08 05:00', 60, '2027-01-08 09:00'],
    'arrives on Sunday' => ['2027-01-10 12:00', 60, '2027-01-11 09:00'],
    'one minute' => ['2027-01-08 15:59', 1, '2027-01-08 16:00'],
    'three days of service' => ['2027-01-06 12:00', 1440, '2027-01-11 12:00'],
    'more than a week' => ['2027-01-04 08:00', 4800, '2027-01-15 16:00'],
]);

it('leaves out holidays, and days off and half days the company enters by hand', function () {
    $holiday = serviceOffice([], ['2027-03-01']);
    expect(serviceDue($holiday, '2027-02-26 15:30', 60))->toBe('2027-03-02 08:30')
        ->and($holiday->minutes(serviceAt('2027-02-26 15:30'), serviceAt('2027-03-02 08:30')))->toBe(60);
    // Christmas Eve until noon, the day after off.
    $half = serviceOffice(['2027-12-23' => [[480, 720]], '2027-12-24' => []]);
    expect(serviceDue($half, '2027-12-23 11:30', 60))->toBe('2027-12-27 08:30')
        ->and(serviceDue($half, '2027-12-23 13:00', 60))->toBe('2027-12-27 09:00');
    // What the company enters for a day wins over the holiday of the region: it works on it.
    $works = serviceOffice(['2027-03-01' => [[480, 960]]], ['2027-03-01']);
    expect(serviceDue($works, '2027-02-26 15:30', 60))->toBe('2027-03-01 08:30');
});

it('counts several spans of a day', function () {
    $time = new ServiceTime('Europe/Sarajevo', array_fill(1, 5, [[480, 720], [780, 1020]]), [], fn (): array => []);
    expect(serviceDue($time, '2027-01-08 11:30', 60))->toBe('2027-01-08 13:30')
        ->and(serviceDue($time, '2027-01-08 12:15', 30))->toBe('2027-01-08 13:30')
        ->and($time->minutes(serviceAt('2027-01-08 08:00'), serviceAt('2027-01-08 17:00')))->toBe(480);
});

it('counts minutes that have passed where the clock changes in the night', function () {
    // Forward: the night of 28 March 2027 has no hour from 2 to 3.
    expect(serviceDue(serviceAlways(), '2027-03-27 22:00', 480))->toBe('2027-03-28 07:00')
        ->and(serviceAlways()->minutes(serviceAt('2027-03-28 00:00'), serviceAt('2027-03-29 00:00')))->toBe(1380);
    // Back: the night of 31 October 2027 has it twice.
    expect(serviceDue(serviceAlways(), '2027-10-30 22:00', 480))->toBe('2027-10-31 05:00')
        ->and(serviceAlways()->minutes(serviceAt('2027-10-31 00:00'), serviceAt('2027-11-01 00:00')))->toBe(1500);
    // By day nothing changes: 08:00 is 08:00 before and after.
    expect(serviceDue(serviceOffice(), '2027-03-26 15:30', 60))->toBe('2027-03-29 08:30')
        ->and(serviceDue(serviceOffice(), '2027-10-29 15:30', 60))->toBe('2027-11-01 08:30');
});

it('counts in the time zone of the service, not of who asks', function () {
    $new = new ServiceTime('America/New_York', array_fill(1, 5, [[540, 1020]]), [], fn (): array => []);
    // Friday 23:30 in Sarajevo is 17:30 in New York: service has ended.
    expect($new->due(serviceAt('2027-01-08 23:30'), 60)?->setTimezone('America/New_York')->format('Y-m-d H:i'))->toBe('2027-01-11 10:00');
});

it('counts whole minutes: seconds of an instant are left out', function () {
    expect(serviceOffice()->due(CarbonImmutable::parse('2027-01-08 09:00:59', 'Europe/Sarajevo'), 60)?->toIso8601ZuluString())->toBe('2027-01-08T09:00:00Z')
        ->and(serviceOffice()->minutes(CarbonImmutable::parse('2027-01-08 09:00:59', 'Europe/Sarajevo'), CarbonImmutable::parse('2027-01-08 09:01:00', 'Europe/Sarajevo')))->toBe(1)
        ->and(serviceOffice()->minutes(serviceAt('2027-01-08 10:00'), serviceAt('2027-01-08 09:00')))->toBe(0);
});

it('says never where there is no service at all, and at once where nothing is left', function () {
    $none = new ServiceTime('Europe/Sarajevo', [], [], fn (): array => []);
    expect($none->due(serviceAt('2027-01-08 09:00'), 60))->toBeNull()
        ->and($none->minutes(serviceAt('2027-01-08 09:00'), serviceAt('2027-02-08 09:00')))->toBe(0)
        ->and(serviceDue(serviceOffice(), '2027-01-08 09:00', 0))->toBe('2027-01-08 09:00');
});

it('gives the same however the time is cut into parts', function () {
    // As with several pauses: what was used before and what is left come to the same.
    foreach ([1, 17, 230, 479, 480, 481] as $first) {
        $stop = serviceOffice()->due(serviceAt('2027-01-07 10:07'), $first);
        expect(serviceOffice()->due($stop, 1000 - $first)?->toIso8601ZuluString())->toBe(serviceOffice()->due(serviceAt('2027-01-07 10:07'), 1000)?->toIso8601ZuluString());
    }
});

it('counts an hour the clock skips once, also where one span ends in it and the next begins', function () {
    $night = new ServiceTime('Europe/Sarajevo', [7 => [[0, 150], [180, 360]]], [], fn (): array => []);
    // 28 March 2027 has no 02:30: midnight to two, and three to six.
    expect($night->minutes(serviceAt('2027-03-27 22:00'), serviceAt('2027-03-28 12:00')))->toBe(300)
        ->and(serviceDue($night, '2027-03-27 22:00', 300))->toBe('2027-03-28 06:00');
});

it('counts through both nights the clock changes in New York, two weeks before and one after Sarajevo', function (string $from, string $due) {
    $always = new ServiceTime('America/New_York', array_fill(1, 7, [[0, 1440]]), [], fn (): array => []);
    expect($always->due(serviceAt($from, 'America/New_York'), 480)?->setTimezone('America/New_York')->format('Y-m-d H:i T'))->toBe($due)
        ->and($always->minutes(serviceAt($from, 'America/New_York'), serviceAt(substr($due, 0, 16), 'America/New_York')))->toBe(480);
})->with([
    'forward' => ['2027-03-13 22:00', '2027-03-14 07:00 EDT'],
    'back' => ['2027-11-06 22:00', '2027-11-07 05:00 EST'],
]);

it('counts the leap day as a day of service', function () {
    expect(serviceDue(serviceOffice(), '2028-02-28 15:30', 60))->toBe('2028-02-29 08:30');
});
