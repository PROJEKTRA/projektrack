<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Testing\TestResponse;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Timesheets\Domain\Utilization;
use Tests\Support\WebsiteExample;

/*
 * S-1919: the own utilization, from hours as they were worked. Week of 8.3.2027, Monday to Sunday.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->emir = $this->site->emir;
    app(WorkingTimes::class)->set($this->emir, '2027-01-01', [480, 480, 480, 480, 480, 0, 0], WebsiteExample::person('admin', 'Amra'));
});

/** @return array<string, mixed> */
function utOf(string $from = '2027-03-08', string $to = '2027-03-14', ?User $user = null): array
{
    WebsiteExample::fresh();
    $id = ($user ?? test()->emir)->id;

    return app(Utilization::class)->of([$id], $from, $to)[$id];
}

function utOff(string ...$days): void
{
    foreach ($days as $day) {
        $request = AbsenceRequest::query()->create(['user_id' => test()->emir->id, 'type' => 'vacation', 'start_date' => $day, 'end_date' => $day, 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'approved']);
        AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => test()->emir->id, 'day' => $day, 'halves' => 2]);
    }
}

it('divides what was worked by what was available', function () {
    utOff('2027-03-12');
    foreach (['2027-03-08', '2027-03-09', '2027-03-10'] as $day) {
        $this->site->time($this->site->build, $day, 480);
    }
    $this->site->time($this->site->build, '2027-03-11', 240, billable: false);
    $this->site->time($this->site->build, '2027-03-13', 120, billable: false);
    expect(utOf())->toBe(['available_minutes' => 1_920, 'assumed' => false, 'booked_minutes' => 1_800, 'customer_minutes' => 1_440, 'customer_open_minutes' => 0, 'open_minutes' => 0, 'booked_percent' => 94, 'utilization_percent' => 75]);
    // In a locked month the booked hours are the approved entries.
    expect(utOf('2027-03-01', '2027-03-31')['booked_minutes'])->toBe((int) TimeEntry::query()->where('user_id', $this->emir->id)->where('status', 'approved')->sum('duration_minutes'));
});

it('counts hours as worked, not as rounded for the customer', function () {
    $this->site->contract->update(['rounding_minutes' => 60]);
    $entry = $this->site->time($this->site->build, '2027-03-08', 50);
    expect($entry->billable_minutes)->toBe(60)->and(utOf())->toMatchArray(['booked_minutes' => 50, 'customer_minutes' => 50, 'utilization_percent' => 2]);
    // Ten minutes more change nothing on the bill and still were worked for the customer.
    app(Timesheets::class)->correct($this->site->lejla, $entry, 60, 'Ten minutes forgotten');
    expect(TimeEntry::query()->whereNotNull('corrects_id')->sole()->billable_minutes)->toBe(0)->and(utOf())->toMatchArray(['booked_minutes' => 60, 'customer_minutes' => 60]);
});

it('counts a correction in the week of the work', function () {
    $entry = $this->site->time($this->site->build, '2027-03-08', 480);
    app(Timesheets::class)->correct($this->site->lejla, $entry, 360, 'Two hours too many');
    expect(utOf())->toMatchArray(['booked_minutes' => 360, 'customer_minutes' => 360, 'utilization_percent' => 15])->and(utOf('2027-03-29', '2027-04-04')['booked_minutes'])->toBe(0);
});

it('knows no share where nothing was available, and the week does not pull the month down', function () {
    utOff('2027-03-08', '2027-03-09', '2027-03-10', '2027-03-11', '2027-03-12');
    expect(utOf())->toMatchArray(['available_minutes' => 0, 'booked_percent' => null, 'utilization_percent' => null]);
    foreach (['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04', '2027-03-05'] as $day) {
        $this->site->time($this->site->design, $day, 480);
    }
    expect(utOf('2027-03-01', '2027-03-14'))->toMatchArray(['available_minutes' => 2_400, 'utilization_percent' => 100]);
});

it('goes above 100 percent, and names what is not approved yet', function () {
    utOff('2027-03-12');
    foreach (['2027-03-08', '2027-03-09', '2027-03-10', '2027-03-11'] as $day) {
        $this->site->time($this->site->build, $day, 480);
    }
    $this->site->open($this->site->build, '2027-03-13', 480);
    expect(utOf())->toMatchArray(['booked_minutes' => 2_400, 'open_minutes' => 480, 'utilization_percent' => 125]);
});

it('takes eight hours from Monday to Friday where no working time is set and says so', function () {
    expect(utOf(user: $this->site->selma))->toMatchArray(['available_minutes' => 2_400, 'assumed' => true]);
    app(TenantModules::class)->disable('absences');
    $this->site->time($this->site->build, '2027-03-08', 480);
    expect(utOf())->toMatchArray(['available_minutes' => null, 'booked_minutes' => 480, 'utilization_percent' => null]);
});

it('shows the own one only, on the page and by API', function () {
    $this->site->time($this->site->build, '2027-03-08', 480);
    $page = fn (string $query = ''): TestResponse => $this->actingAs($this->emir->fresh())->get("/timesheets/utilization{$query}");
    // Without days it is this month: 23 working days in March 2027.
    expect($page()->assertOk()->inertiaProps())->toMatchArray(['from' => '2027-03-01', 'to' => '2027-03-31'])
        ->and($page()->inertiaProps('share'))->toMatchArray(['available_minutes' => 11_040, 'booked_minutes' => 480, 'utilization_percent' => 4]);
    expect($page()->inertiaProps('periods')[3])->toBe(['key' => 'last_quarter', 'from' => '2026-10-01', 'to' => '2026-12-31']);
    $page("?user_id={$this->site->selma->id}")->assertNotFound();
    $page('?from=2027-01-01&to=2028-01-01')->assertSessionHasErrors('to');
    // A leap year has a day more.
    $page('?from=2028-01-01&to=2028-12-31')->assertOk();

    WebsiteExample::api($this->emir, ['timesheets:read', 'projects:read']);
    $url = '/api/v1/timesheets/utilization?from=2027-03-08&to=2027-03-14';
    $this->getJson($url)->assertOk()->assertJson(['available_minutes' => 2_400, 'utilization_percent' => 20]);
    $this->getJson("{$url}&user_id={$this->emir->id}")->assertOk();
    $this->getJson("{$url}&user_id={$this->site->selma->id}")->assertNotFound();
    // The list of all figures has it for oneself as well (S-2044).
    expect($this->getJson('/api/v1/figures/values?figures=utilization,available_minutes&by=month&from=2027-03-08&to=2027-03-14')->assertOk()->json('data.*.value'))->toBe([20, 2_400]);
    WebsiteExample::api($this->site->lejla, ['timesheets:read', 'projects:read', 'rates:read', 'invoices:read']);
    $this->getJson("{$url}&user_id={$this->emir->id}")->assertNotFound();
    expect($this->getJson('/api/v1/figures/values?figures=customer_minutes&by=person&from=2027-03-08&to=2027-03-14')->assertOk()->json('data.*.person.name'))->toBe(['Lejla']);
    WebsiteExample::api($this->emir, ['projects:read']);
    $this->getJson($url)->assertForbidden();

    // Somebody of another company finds nothing of him.
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => expect(app(Utilization::class)->of([$this->emir->id], '2027-03-08', '2027-03-14')[$this->emir->id])->toMatchArray(['booked_minutes' => 0]));
});

it('counts the available hours of a period that still runs up to today only', function () {
    foreach (['01', '02', '05', '06', '07', '08', '09', '12', '13', '14'] as $day) {
        $this->site->time($this->site->build, "2027-04-{$day}", 480);
    }
    $this->travelTo('2027-04-14 09:00:00');
    // Ten working days of April are over with today, not the 22 of the month.
    expect(utOf('2027-04-01', '2027-04-30'))->toMatchArray(['available_minutes' => 4_800, 'customer_minutes' => 4_800, 'utilization_percent' => 100, 'booked_percent' => 100]);
    WebsiteExample::api($this->emir, ['projects:read', 'timesheets:read']);
    WebsiteExample::fresh();
    expect($this->getJson('/api/v1/figures/values?figures=utilization&by=month&from=2027-04-01&to=2027-04-30')->assertOk()->json('data.0.value'))->toBe(100);
    // Days that are all to come are there as planned.
    expect(utOf('2027-04-19', '2027-04-23')['available_minutes'])->toBe(2_400);
});
