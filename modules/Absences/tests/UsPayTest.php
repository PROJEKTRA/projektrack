<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\I18n\UsStates;
use App\I18n\Week;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Absences\Domain\Accrual;
use Modules\Absences\Domain\Allowance;
use Modules\Absences\Domain\Holidays;
use Modules\Absences\Domain\Overtime;
use Modules\Absences\Domain\OvertimeLaw;
use Modules\Timesheets\Contracts\WorkedTime;

/*
 * PRD-US-01 week, PRD-US-06 holidays, vacation that accrues and overtime.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 15:00:00');
    $this->tenant->update(['country_code' => 'US', 'timezone' => 'America/New_York']);
    app(TenantModules::class)->enable('timesheets');
    app(TenantModules::class)->enable('absences');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->person = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->person, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();
});

it('knows the federal holidays and when they are observed', function () {
    // 4 July 2026 is a Saturday, 1 January 2028 too.
    expect(array_keys(Holidays::of('us', 2026)))->toBe(['2026-01-01', '2026-01-19', '2026-02-16', '2026-05-25', '2026-06-19', '2026-07-03', '2026-07-04', '2026-09-07', '2026-10-12', '2026-11-11', '2026-11-26', '2026-12-25'])
        ->and(Holidays::of('us', 2027))->toHaveKey('2027-12-31', 'new_year')->toHaveKey('2027-07-05', 'independence_us')
        ->and(Holidays::of('us_ca', 2026))->toHaveKey('2026-03-31', 'cesar_chavez')->toHaveKey('2026-11-27', 'after_thanksgiving')->not->toHaveKey('2026-10-12')->not->toHaveKey('2026-07-03')
        ->and(Holidays::of('us_ma', 2026))->toHaveKey('2026-04-20', 'patriots')
        ->and(Holidays::of('us_ny', 2026))->toHaveKey('2026-11-03', 'election')->toHaveKey('2026-02-12', 'lincoln');
});

it('knows the days on which the offices of a state close (S-1860)', function (string $region, string $of2026, string $of2027) {
    foreach ([2026 => $of2026, 2027 => $of2027] as $year => $days) {
        expect(array_map(fn (string $date): string => substr($date, 5), array_keys(Holidays::of($region, $year))))->toBe(explode(' ', $days), "{$region} {$year}");
    }
    expect(Holidays::REGIONS)->toContain($region);
})->with([
    // Never moved: no 3 July 2026, no 5 July 2027.
    'Texas' => ['us_tx', '01-01 01-19 02-16 05-25 07-04 09-07 11-11 11-26 11-27 12-24 12-25 12-26', '01-01 01-18 02-15 05-31 07-04 09-06 11-11 11-25 11-26 12-24 12-25 12-26'],
    'Florida' => ['us_fl', '01-01 01-19 05-25 07-03 07-04 09-07 11-11 11-26 11-27 12-25', '01-01 01-18 05-31 07-04 07-05 09-06 11-11 11-25 11-26 12-24 12-25 12-31'],
    // Election day in even years only.
    'Illinois' => ['us_il', '01-01 01-19 02-12 02-16 05-25 06-19 07-03 07-04 09-07 10-12 11-03 11-11 11-26 11-27 12-25', '01-01 01-18 02-12 02-15 05-31 06-18 06-19 07-04 07-05 09-06 10-11 11-11 11-25 11-26 12-24 12-25 12-31'],
    'Washington' => ['us_wa', '01-01 01-19 02-16 05-25 06-19 07-03 07-04 09-07 11-11 11-26 11-27 12-25', '01-01 01-18 02-15 05-31 06-18 06-19 07-04 07-05 09-06 11-11 11-25 11-26 12-24 12-25 12-31'],
    'Pennsylvania' => ['us_pa', '01-01 01-19 02-16 05-25 06-19 07-03 07-04 09-07 10-12 11-11 11-26 11-27 12-25', '01-01 01-18 02-15 05-31 06-18 06-19 07-04 07-05 09-06 10-11 11-11 11-25 11-26 12-24 12-25 12-31'],
    // The third Friday of June, not the 19th.
    'New Jersey' => ['us_nj', '01-01 01-19 02-16 04-03 05-25 06-19 07-03 07-04 09-07 10-12 11-03 11-11 11-26 12-25', '01-01 01-18 02-15 03-26 05-31 06-18 07-04 07-05 09-06 10-11 11-02 11-11 11-25 12-24 12-25 12-31'],
    // As before, but the day of the farmworkers is 10 April from 2027.
    'California' => ['us_ca', '01-01 01-19 02-16 03-31 05-25 07-04 09-07 11-11 11-26 11-27 12-25', '01-01 01-18 02-15 04-10 05-31 07-04 07-05 09-06 11-11 11-25 11-26 12-25'],
    'New York' => ['us_ny', '01-01 01-19 02-12 02-16 05-25 06-19 07-04 09-07 10-12 11-03 11-11 11-26 12-25', '01-01 01-18 02-12 02-15 05-31 06-19 07-04 07-05 09-06 10-11 11-02 11-11 11-25 12-25'],
    'Massachusetts' => ['us_ma', '01-01 01-19 02-16 04-20 05-25 06-19 07-04 09-07 10-12 11-11 11-26 12-25', '01-01 01-18 02-15 04-19 05-31 06-19 07-04 07-05 09-06 10-11 11-11 11-25 12-25'],
]);

it('moves the days of Illinois off the weekend in 2028, as the state published them (S-1860)', function () {
    expect(Holidays::of('us_il', 2028))->toHaveKeys(['2028-02-11', '2028-11-07', '2028-11-10']);
});

it('names the states of the federal rule and those that are not supported (S-1860)', function () {
    $states = $this->actingAs($this->admin)->get('/absences/overtime')->assertOk()->inertiaProps('states');
    expect($states['federal'])->toContain('Texas')->toContain('Kansas')->not->toContain('California')->not->toContain('Oregon')
        ->and($states['unsupported'])->toBe('Connecticut, Kentucky, Nevada, Oregon, Puerto Rico, Rhode Island')
        ->and([...OvertimeLaw::federalStates(), ...OvertimeLaw::UNSUPPORTED, 'CA', 'AK', 'CO'])->toEqualCanonicalizing(array_keys(UsStates::NAMES));
});

it('pays a week by the rules of the jurisdiction', function (string $rule, array $hours, array $paid) {
    expect(array_values(OvertimeLaw::week($rule, array_map(fn (int|float $h): int => (int) ($h * 60), $hours))))->toBe(array_map(fn (int $h): int => $h * 60, $paid));
})->with([
    'federal, 45 hours' => ['us', [0, 9, 9, 9, 9, 9, 0], [40, 5, 0]],
    'federal, long days within 40' => ['us', [0, 13, 13, 14, 0, 0, 0], [40, 0, 0]],
    'California by day' => ['us_ca', [0, 10, 13, 8, 0, 0, 0], [24, 6, 1]],
    'California by week' => ['us_ca', [0, 8, 8, 8, 8, 8, 8], [40, 8, 0]],
    'California, seventh day' => ['us_ca', [4, 4, 4, 4, 4, 4, 10], [24, 8, 2]],
    'Alaska' => ['us_ak', [0, 10, 10, 10, 10, 8, 0], [40, 8, 0]],
    'Colorado' => ['us_co', [0, 14, 8, 8, 8, 8, 0], [40, 6, 0]],
]);

it('earns vacation by month, stops at the cap and takes nothing away', function () {
    expect(Accrual::available(0, 40, 6, [], null))->toBe(20)
        ->and(Accrual::available(0, 41, 12, [], null))->toBe(41)
        ->and(Accrual::available(10, 24, 12, [], 20))->toBe(20)
        ->and(Accrual::available(30, 24, 3, [], 20))->toBe(30)
        ->and(Accrual::available(10, 24, 12, [12 => 4], 20))->toBe(18);
});

it('begins the week on Sunday in the United States unless set otherwise', function () {
    $day = CarbonImmutable::parse('2026-11-05', 'UTC');
    expect(Week::first($day)->toDateString())->toBe('2026-11-01');
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'week_start' => 'monday'], $this->admin);
    app()->forgetScopedInstances();
    expect(Week::first($day)->toDateString())->toBe('2026-11-02');
});

it('shows payroll the weeks of people with a status only', function () {
    $this->mock(WorkedTime::class, fn ($mock) => $mock->shouldReceive('minutesByDay')->andReturn(array_fill_keys(['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09'], 540)));
    app()->forgetScopedInstances();
    expect(app(Overtime::class)->weeks('2026-10-04', '2026-10-10'))->toBe([]);

    $this->actingAs($this->admin)->put(route('absences.overtime.update', $this->person), ['valid_from' => '2026-10-01', 'status' => 'nonexempt', 'rule' => 'us'])->assertSessionHasNoErrors();
    $this->get(route('absences.overtime.index', ['from' => '2026-10-04', 'to' => '2026-10-10']))->assertInertia(fn (AssertableInertia $p) => $p->component('Absences::Overtime', false)->has('rows', 1)->where('rows.0.regular', 2400)->where('rows.0.half', 300));
    expect($this->get(route('absences.overtime.export', ['from' => '2026-10-04', 'to' => '2026-10-10']))->assertOk()->getContent())->toContain('"40.00";"5.00";"0.00"');

    auth()->logout();
    $this->flushSession()->actingAs($this->person)->get(route('absences.overtime.index'))->assertForbidden();
});

it('carries what is left into the next year, up to the cap', function () {
    $this->travelTo('2026-12-07 15:00:00');
    $settings = app(Settings::class);
    $settings->save('absences', [...$settings->values('absences'), 'vacation_days' => 20, 'carry_cap' => 5], $this->admin);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin)->post(route('absences.carry'), ['year' => 2027])->assertSessionHasNoErrors();

    $row = Allowance::query()->where('user_id', $this->person->id)->where('year', 2027)->sole();
    expect([$row->halves, $row->carried_halves])->toBe([null, 10]);
});

it('tells the states also over the API, by their two letters (S-1860)', function () {
    Sanctum::actingAs($this->admin, ['absences:read']);
    $states = $this->getJson('/api/v1/absences/overtime')->assertOk()->json('states');
    expect($states)->toBe(['federal' => OvertimeLaw::federalStates(), 'unsupported' => ['CT', 'KY', 'NV', 'OR', 'PR', 'RI']])
        ->and($states['federal'])->toContain('TX')->toContain('KS')->not->toContain('CA');
});

it('gives the overtime as the file of the page over the API (S-1872)', function () {
    $this->mock(WorkedTime::class, fn ($mock) => $mock->shouldReceive('minutesByDay')->andReturn(array_fill_keys(['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09'], 540)));
    app()->forgetScopedInstances();
    $this->actingAs($this->admin)->put(route('absences.overtime.update', $this->person), ['valid_from' => '2026-10-01', 'status' => 'nonexempt', 'rule' => 'us'])->assertSessionHasNoErrors();
    $period = ['from' => '2026-10-04', 'to' => '2026-10-10'];
    $page = $this->get(route('absences.overtime.export', $period))->assertOk()->getContent();
    Sanctum::actingAs($this->admin, ['absences:read']);
    expect($this->get(route('api.v1.absences.overtime.export', $period))->assertOk()->getContent())->toBe($page)->and($page)->toContain('"40.00";"5.00";"0.00"');
    Sanctum::actingAs($this->admin, ['core:read']);
    $this->getJson(route('api.v1.absences.overtime.export', $period))->assertForbidden();
});
