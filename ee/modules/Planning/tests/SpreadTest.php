<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Modules\Absences\Domain\CompanyDay;
use Modules\Planning\Domain\Spread;
use Modules\Timesheets\Contracts\TeamHours;

require_once __DIR__.'/world.php';

/*
 * S-1926: how planned hours get to their days. Every number is worked out by hand.
 */

beforeEach(function () {
    plWorld();
    $this->of = function (string $from, string $to, int $minutes, ?int $perWeek = null, bool $person = true): array {
        app()->forgetScopedInstances();
        $hours = $person ? app(TeamHours::class)->days([$this->emir->id], $from, $to, $this->amra)[$this->emir->id] ?? [] : null;

        return app(Spread::class)->days($from, $to, $minutes, $perWeek, $hours);
    };
});

it('puts 80 hours on ten working days, eight hours each', function () {
    // Monday 15.3. to Friday 26.3.2027: 80:00 / 10 = 8:00.
    $days = ($this->of)('2027-03-15', '2027-03-26', 4800);
    expect($days)->toHaveCount(10)->and(array_unique(array_values($days)))->toBe([480])->and(array_keys($days))->not->toContain('2027-03-20', '2027-03-21');
});

it('gives minutes that do not divide to the first days', function () {
    expect(($this->of)('2027-03-15', '2027-03-17', 1000))->toBe(['2027-03-15' => 334, '2027-03-16' => 333, '2027-03-17' => 333])
        // Fewer minutes than days: the first two have one, the third has none.
        ->and(($this->of)('2027-03-15', '2027-03-17', 2))->toBe(['2027-03-15' => 1, '2027-03-16' => 1])
        ->and(Spread::over(5, []))->toBe([]);
});

it('leaves out days on which the person is away, and keeps the hours', function () {
    plAway($this->emir, '2027-03-16');
    plAway($this->emir, '2027-03-24');
    // 80:00 / 8 = 10:00.
    $days = ($this->of)('2027-03-15', '2027-03-26', 4800);
    expect($days)->toHaveCount(8)->and(array_unique(array_values($days)))->toBe([600])->and($days)->not->toHaveKeys(['2027-03-16', '2027-03-24']);
});

it('counts half a day of absence as a day, and work from home as well', function () {
    plAway($this->emir, '2027-03-15', halves: 1);
    plAway($this->emir, '2027-03-16', type: 'home_office');
    expect(array_keys(($this->of)('2027-03-15', '2027-03-17', 900)))->toBe(['2027-03-15', '2027-03-16', '2027-03-17']);
});

it('puts part time on its own days, and nothing on public holidays and company days', function () {
    plWeek($this->emir, [480, 0, 480, 0, 480, 0, 0]);
    CompanyDay::query()->create(['day' => '2027-03-17', 'name' => 'Day off']);
    // Monday, Wednesday and Friday, without Wednesday the 17th: 15., 19., 22., 24., 26.
    expect(($this->of)('2027-03-15', '2027-03-26', 2000))->toBe(['2027-03-15' => 400, '2027-03-19' => 400, '2027-03-22' => 400, '2027-03-24' => 400, '2027-03-26' => 400]);
});

it('knows the first and the last day of a person, a leap day, and the days when the clock changes', function () {
    $this->emir->forceFill(['first_day' => '2027-03-17', 'last_day' => '2027-03-23'])->save();
    // A last day still to come is for who manages people; for others the days go on.
    expect(array_keys(($this->of)('2027-03-15', '2027-03-26', 600)))->toBe(['2027-03-17', '2027-03-18', '2027-03-19', '2027-03-22', '2027-03-23', '2027-03-24', '2027-03-25', '2027-03-26']);
    app(RoleManager::class)->grant(Role::query()->where('key', 'pl_amra')->firstOrFail(), ['core.users.manage']);
    // 17., 18., 19., 22. and 23.
    expect(array_keys(($this->of)('2027-03-15', '2027-03-26', 600)))->toBe(['2027-03-17', '2027-03-18', '2027-03-19', '2027-03-22', '2027-03-23']);
    $this->emir->forceFill(['first_day' => null, 'last_day' => null])->save();
    // Tuesday, 29.2.2028.
    expect(($this->of)('2028-02-28', '2028-03-01', 900))->toBe(['2028-02-28' => 300, '2028-02-29' => 300, '2028-03-01' => 300])
        // Sunday, 28.3.2027 has 23 hours where the company is.
        ->and(($this->of)('2027-03-26', '2027-03-30', 900))->toBe(['2027-03-26' => 300, '2027-03-29' => 300, '2027-03-30' => 300]);
});

it('never refuses because the person is away: the hours stand on the days that would be worked', function () {
    foreach (['2027-03-15', '2027-03-16'] as $day) {
        plAway($this->emir, $day);
    }
    expect(($this->of)('2027-03-15', '2027-03-16', 960))->toBe(['2027-03-15' => 480, '2027-03-16' => 480])
        // A Saturday, on which nobody works.
        ->and(($this->of)('2027-03-20', '2027-03-20', 60))->toBe(['2027-03-20' => 60]);
    // Only a Friday, on which the person never works: the day of the company.
    plWeek($this->emir, [480, 480, 480, 480, 0, 0, 0]);
    expect(($this->of)('2027-03-19', '2027-03-19', 480))->toBe(['2027-03-19' => 480]);
});

it('gives each week its hours, and a cut week its share by the days of the company', function () {
    // 20:00 a week from Wednesday 17.3. to Tuesday 30.3.: 3/5 of 20:00 = 12:00 on three days, 20:00 on five, 2/5 = 8:00 on two.
    $days = ($this->of)('2027-03-17', '2027-03-30', 0, 1200);
    expect($days)->toBe([
        '2027-03-17' => 240, '2027-03-18' => 240, '2027-03-19' => 240, '2027-03-22' => 240, '2027-03-23' => 240, '2027-03-24' => 240, '2027-03-25' => 240, '2027-03-26' => 240, '2027-03-29' => 240, '2027-03-30' => 240,
    ]);
    // The sum is the same whatever hours the person works: it tells nothing about them.
    plWeek($this->emir, [480, 480, 0, 0, 0, 0, 0]);
    $own = ($this->of)('2027-03-17', '2027-03-30', 0, 1200);
    expect(array_sum($own))->toBe(2400)->and(array_sum(($this->of)('2027-03-17', '2027-03-30', 0, 1200, false)))->toBe(2400)
        // In the first week he works on none of the days, so the days of the company have the hours; then Monday and Tuesday.
        ->and($own)->toBe(['2027-03-17' => 240, '2027-03-18' => 240, '2027-03-19' => 240, '2027-03-22' => 600, '2027-03-23' => 600, '2027-03-29' => 240, '2027-03-30' => 240]);
});

it('gives a week the company is closed no hours, and a weekend alone none', function () {
    foreach (['2027-03-22', '2027-03-23', '2027-03-24', '2027-03-25', '2027-03-26'] as $day) {
        CompanyDay::query()->create(['day' => $day, 'name' => 'Closed']);
    }
    expect(array_sum(($this->of)('2027-03-15', '2027-04-02', 0, 1200)))->toBe(2400)->and(($this->of)('2027-03-20', '2027-03-21', 0, 1200))->toBe([]);
});

it('begins the week as the company does', function () {
    plWeek($this->emir, [480, 480, 480, 480, 480, 0, 480]);
    // Sunday 21.3. to Tuesday 23.3.: from Monday on it is a day of the week before, which the company does not work, and 2/5 of the next.
    expect(array_sum(($this->of)('2027-03-21', '2027-03-23', 0, 1200)))->toBe(480);
    app(TenantContext::class)->current()->update(['country_code' => 'US']);
    expect(app(Settings::class)->get('core.week_start'))->not->toBe('monday')
        // From Sunday on it is one week, and the hours stand on three days on which he works.
        ->and(($this->of)('2027-03-21', '2027-03-23', 0, 1200))->toBe(['2027-03-21' => 160, '2027-03-22' => 160, '2027-03-23' => 160]);
});

it('spreads by the company alone where the person is not to be told of', function () {
    plAway($this->emir, '2027-03-16');
    expect(($this->of)('2027-03-15', '2027-03-17', 900, null, false))->toBe(['2027-03-15' => 300, '2027-03-16' => 300, '2027-03-17' => 300]);
});
