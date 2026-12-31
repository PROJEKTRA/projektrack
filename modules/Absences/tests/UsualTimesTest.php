<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Http\Middleware\GuardApiRequest;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\RegionChange;
use Modules\Absences\Domain\UserRegion;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\UsualWeek;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;

/*
 * S-1788: the holidays and the usual week of the company count from a day on, and the past does not move.
 */

const FULL_WEEK = [480, 480, 480, 480, 480, 0, 0];

beforeEach(function () {
    app(TenantModules::class)->enable('absences');
    app(TenantModules::class)->enable('timesheets');
    $this->tenant->update(['country_code' => 'BA', 'timezone' => 'Europe/Sarajevo']);
    app(TenantContext::class)->set($this->tenant->fresh());
    $this->travelTo('2026-12-01 09:00:00');
    $this->admin = usualPerson('admin');
    $this->employee = usualPerson('employee');
    $this->usual = app(UsualTimes::class);
    usualRegion('none');
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function usualPerson(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** The holidays from the beginning, as in a company that starts. */
function usualRegion(string $region): void
{
    app(Settings::class)->save('absences', ['region' => $region, 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], test()->admin, only: true);
}

/** Target minutes of a month, seen after its end. */
function usualTarget(string $month, ?User $person = null): int
{
    test()->travelTo(now()->parse("{$month}-01")->addMonth()->addDays(3)->setTime(9, 0));
    $year = app(WorkingTimes::class)->year(($person ?? test()->employee)->id, (int) substr($month, 0, 4));

    return array_column($year['months'], 'target', 'month')[$month] ?? 0;
}

/** Hours of the employee in this state. */
function usualHours(string $day, string $status): TimeEntry
{
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);

    return TimeEntry::query()->create(['user_id' => test()->employee->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => $day, 'duration_minutes' => 480, 'billable_minutes' => 480, 'status' => $status, 'billable' => true]);
}

/** A leave the employee asks for. */
function usualLeave(string $from, string $to, bool $halfStart = false): AbsenceRequest
{
    test()->actingAs(test()->employee)->post('/absences', ['type' => 'vacation', 'start_date' => $from, 'end_date' => $to, 'half_start' => $halfStart])->assertSessionHasNoErrors();

    return AbsenceRequest::query()->latest('id')->firstOrFail();
}

it('counts the usual week from its first day', function (array $weeks, string $region, string $month, int $target) {
    usualRegion($region);
    foreach ($weeks as $from => $minutes) {
        $this->usual->setWeek($from, $minutes, $this->admin);
    }

    expect(usualTarget($month))->toBe($target);
})->with([
    'a whole month' => [['2027-01-04' => FULL_WEEK], 'none', '2027-02', 9600],
    'from the middle of a month' => [['2027-02-15' => FULL_WEEK], 'none', '2027-02', 4800],
    'from the middle of a week' => [['2027-02-17' => FULL_WEEK], 'none', '2027-02', 3840],
    'fewer hours from the middle of a month' => [['2027-01-04' => FULL_WEEK, '2027-02-17' => [462, 462, 462, 462, 462, 0, 0]], 'none', '2027-02', 9456],
    'a leap year' => [['2027-01-04' => FULL_WEEK], 'none', '2028-02', 10080],
    'a holiday on a Monday' => [['2027-01-04' => FULL_WEEK], 'ba_fbih', '2027-03', 10560],
]);

it('gives holidays on a weekend as the law of the region does', function (string $region, int $monday) {
    usualRegion($region);
    $this->usual->setWeek('2027-05-03', FULL_WEEK, $this->admin);

    $this->travelTo('2027-05-04 09:00:00');
    expect(app(WorkingTimes::class)->year($this->employee->id, 2027)['months'][0]['target'])->toBe($monday);
})->with([['ba_fbih', 0], ['ba_rs', 0], ['de_bw', 480]]);

it('keeps the own hours of a person, and starts nobody before they were here', function () {
    $emir = usualPerson('employee');
    app(WorkingTimes::class)->set($emir, '2027-01-04', [240, 240, 240, 240, 240, 0, 0], $this->admin);
    $this->usual->setWeek('2027-01-04', FULL_WEEK, $this->admin);
    $this->travelTo('2027-02-15 09:00:00');
    $new = usualPerson('employee');

    expect(usualTarget('2027-02', $emir))->toBe(4800)
        ->and(usualTarget('2027-02', $new))->toBe(4800)
        ->and(app(WorkingTimes::class)->year($new->id, 2027)['months'])->toHaveCount(2);
});

it('lets own hours follow the usual week from their first day', function () {
    $this->usual->setWeek('2027-02-01', FULL_WEEK, $this->admin);
    app(WorkingTimes::class)->set($this->employee, '2027-02-15', [240, 240, 240, 240, 240, 0, 0], $this->admin);

    expect(usualTarget('2027-02'))->toBe(4800 + 2400);
});

it('changes the holidays from a day on and leaves the days before', function () {
    $this->usual->setWeek('2027-01-04', FULL_WEEK, $this->admin);
    $this->travelTo('2027-03-10 09:00:00');
    expect(fn () => $this->usual->setRegion(null, 'ba_fbih', null, $this->admin))->toThrow(ValidationException::class);
    $this->usual->setRegion(null, 'ba_fbih', '2027-03-15', $this->admin);

    // The first of March was a working day in the old region.
    expect(usualTarget('2027-03'))->toBe(11040)
        ->and(app(PublicHolidays::class)->isHoliday(null, '2027-03-01'))->toBeFalse()
        ->and(app(PublicHolidays::class)->isHoliday($this->employee->id, '2027-03-01'))->toBeFalse()
        ->and(app(PublicHolidays::class)->isHoliday(null, '2027-05-01'))->toBeTrue();
});

it('leaves the holidays of the old country with a move, also planned ones', function (string $now, ?string $planned) {
    usualRegion($now);
    usualHours('2026-11-16', 'submitted');
    if ($planned !== null) {
        $this->usual->setRegion(null, $planned, '2027-01-04', $this->admin);
    }
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin)->put('/setup/basics', ['country' => 'DE'])->assertRedirect()->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect($this->tenant->fresh()->country_code)->toBe('DE')->and(app(WorkCalendar::class)->region())->toBe('none');
})->with([['ba_fbih', null], ['none', 'ba_fbih'], ['ba_rs', 'ba_fbih']]);

it('changes the holidays of one person from a day on, also back to those of the company', function () {
    usualRegion('ba_fbih');
    $this->usual->setWeek('2027-01-04', FULL_WEEK, $this->admin);
    $this->travelTo('2027-02-10 09:00:00');
    $page = ['year' => 2027, 'halves' => 40, 'carried_halves' => 0];
    $this->actingAs($this->admin)->put("/absences/people/{$this->employee->id}", [...$page, 'region' => 'de_bw'])->assertSessionHasErrors('region_from');
    $this->put("/absences/people/{$this->employee->id}", [...$page, 'region' => 'de_bw', 'region_from' => '2027-04-01'])->assertSessionHasNoErrors()->assertRedirect();

    $off = app(WorkCalendar::class)->off([$this->employee->id, $this->admin->id], '2027-03-01', '2027-04-30');
    // The Federation until the end of March, then Easter Monday of Germany (Good Friday is still in March).
    expect(array_keys($off[$this->employee->id]))->toBe(['2027-03-01'])->and(array_keys($off[$this->admin->id]))->toBe(['2027-03-01']);
    expect(array_keys(app(WorkCalendar::class)->off([$this->employee->id], '2027-05-01', '2027-05-31')[$this->employee->id]))->toContain('2027-05-06');

    $this->put("/absences/people/{$this->employee->id}", [...$page, 'region' => null, 'region_from' => '2027-06-01'])->assertSessionHasNoErrors();
    $calendar = app(WorkCalendar::class);
    expect(UserRegion::query()->count())->toBe(0)
        ->and(array_keys($calendar->off([$this->employee->id], '2027-05-01', '2027-05-31')[$this->employee->id]))->toContain('2027-05-06')
        ->and($calendar->off([$this->employee->id], '2027-10-01', '2027-10-31')[$this->employee->id])->toBe([])
        ->and($calendar->off([$this->employee->id], '2027-11-25', '2027-11-25')[$this->employee->id])->toHaveCount(1);
});

it('refuses a day hours were handed in for, or in a locked month', function (Closure $settle, string $earliest) {
    $settle();
    $before = date('Y-m-d', (int) strtotime("{$earliest} -1 day"));

    expect(fn () => $this->usual->setWeek($before, FULL_WEEK, $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => $this->usual->setRegion(null, 'ba_fbih', $before, $this->admin))->toThrow(ValidationException::class);
    $this->usual->setWeek($earliest, FULL_WEEK, $this->admin);
    $this->usual->setRegion(null, 'ba_fbih', $earliest, $this->admin);
    expect(UsualWeek::query()->count())->toBe(1)->and(app(WorkCalendar::class)->region())->toBe('ba_fbih');
})->with([
    'submitted' => [fn () => usualHours('2026-12-09', 'submitted'), '2026-12-10'],
    'approved' => [fn () => usualHours('2026-12-09', 'approved'), '2026-12-10'],
    'a locked month' => [fn () => TimePeriod::query()->create(['month' => '2026-12', 'locked' => true]), '2027-01-01'],
]);

it('does not mind drafts, or hours of somebody it does not concern', function () {
    usualHours('2026-12-09', 'submitted');
    app(WorkingTimes::class)->set($this->employee, '2026-12-01', FULL_WEEK, $this->admin);
    UserRegion::query()->create(['user_id' => $this->employee->id, 'region' => 'de_bw']);

    expect($this->usual->earliestWeek('2026-12-02'))->toBeNull()->and($this->usual->earliestRegion())->toBeNull();
    TimeEntry::query()->update(['status' => 'draft']);
    expect($this->usual->earliestRegion($this->employee))->toBeNull();
});

it('counts absences anew from the first day, and tells whose', function () {
    usualRegion('ba_fbih');
    $march = usualLeave('2027-03-10', '2027-03-19');
    $short = usualLeave('2027-02-26', '2027-03-02', halfStart: true);
    // The Monday between is Independence Day.
    expect($march->halves)->toBe(16)->and($short->halves)->toBe(3);

    $this->usual->setWeek('2027-03-15', [600, 600, 600, 600, 0, 0, 0], $this->admin);

    expect($march->refresh()->halves)->toBe(14)->and($short->refresh()->halves)->toBe(3)
        ->and(AppNotification::query()->where('user_id', $this->employee->id)->count())->toBe(1);
    $this->usual->setRegion(null, 'none', '2027-01-01', $this->admin);
    expect($short->refresh()->halves)->toBe(5)
        ->and(AuditEntry::query()->where('action', 'absences.region.set')->sole()->contextData()['recounted'])->toEqual([$short->id => ['was' => 3, 'now' => 5]]);
});

it('credits half a day rounded down, and a leave with its holiday', function () {
    usualRegion('ba_fbih');
    $this->usual->setWeek('2027-01-04', FULL_WEEK, $this->admin);
    usualLeave('2027-02-26', '2027-03-02', halfStart: true)->update(['status' => 'approved']);
    $this->travelTo('2027-03-10 09:00:00');
    expect(array_sum(array_column(app(WorkingTimes::class)->year($this->employee->id, 2027)['months'], 'absent')))->toBe(720);

    app(WorkingTimes::class)->set($this->employee, '2027-01-04', [495, 495, 495, 495, 495, 0, 0], $this->admin);
    expect(array_sum(array_column(app(WorkingTimes::class)->year($this->employee->id, 2027)['months'], 'absent')))->toBe(247 + 495);
});

it('gives the hours of the usual week to other modules', function () {
    $this->usual->setWeek('2026-12-07', [360, 360, 360, 360, 360, 0, 0], $this->admin);

    expect(app(TeamHours::class)->between([$this->employee->id], '2026-12-07', '2026-12-11'))->toBe(['full' => 1800, 'free' => 1800]);
});

it('corrects a week or takes it back, and a change of holidays on its own day', function () {
    $week = $this->usual->setWeek('2026-12-07', FULL_WEEK, $this->admin);
    $this->usual->setWeek('2026-12-07', [600, 600, 600, 600, 0, 0, 0], $this->admin);
    expect(UsualWeek::query()->sole()->minutes)->toBe([600, 600, 600, 600, 0, 0, 0]);
    $this->usual->setRegion(null, 'ba_fbih', '2026-12-14', $this->admin);
    expect(fn () => $this->usual->setRegion(null, 'ba_rs', '2026-12-07', $this->admin))->toThrow(ValidationException::class);
    $this->usual->setRegion(null, 'none', '2026-12-14', $this->admin);
    expect(RegionChange::query()->count())->toBe(0)->and(app(WorkCalendar::class)->region())->toBe('none');

    $this->actingAs($this->admin)->delete("/absences/usual/weeks/{$week->id}")->assertSessionHasNoErrors()->assertRedirect();
    expect(UsualWeek::query()->count())->toBe(0);
    $week = $this->usual->setWeek('2026-12-07', FULL_WEEK, $this->admin);
    usualHours('2026-12-08', 'approved');
    $this->delete("/absences/usual/weeks/{$week->id}")->assertSessionHasErrors('valid_from');
    expect(UsualWeek::query()->count())->toBe(1);
});

it('offers the regions of the country with their next holidays', function () {
    $this->actingAs($this->admin)->get('/absences/usual')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Absences::UsualTimes', false)
        ->where('known', true)->where('needsDay', false)->where('regions.0.value', 'none')->where('regions.0.next', [])
        ->where('regions', fn ($regions): bool => collect($regions)->pluck('value')->all() === ['none', 'ba_fbih', 'ba_rs'])
        ->where('regions.1.next', fn ($next): bool => collect($next)->pluck('date')->all() === ['2027-01-01', '2027-01-02', '2027-03-01'])
        ->where('suggested.week', '2026-12-07'));

    $this->tenant->update(['country_code' => 'AT']);
    $this->get('/absences/usual')->assertInertia(fn (AssertableInertia $p) => $p->where('known', false)->has('regions', 1));
    $this->tenant->update(['country_code' => 'US']);
    $this->get('/absences/usual')->assertInertia(fn (AssertableInertia $p) => $p->where('known', true)->has('regions', 11));
});

it('is a step of the setup while absences are switched on', function () {
    $steps = fn (): array => array_column($this->actingAs($this->admin)->get('/dashboard')->inertiaProps('steps'), 'done', 'label');
    expect($steps()['absences:dashboard.step'])->toBeFalse();
    $this->put('/absences/usual/week', ['valid_from' => '2026-12-07', 'minutes' => FULL_WEEK])->assertSessionHasNoErrors()->assertRedirect();
    expect($steps()['absences:dashboard.step'])->toBeTrue();
    app(TenantModules::class)->disable('absences');
    expect($steps())->not->toHaveKey('absences:dashboard.step');
});

it('sends the page of all settings to this one once something was counted', function () {
    $save = fn (string $region) => $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->put('/admin/settings/absences', [...app(Settings::class)->values('absences'), 'region' => $region]);
    $save('ba_fbih')->assertSessionHasNoErrors()->assertRedirect();
    $this->usual->setWeek('2026-12-01', FULL_WEEK, $this->admin);
    $save('ba_rs')->assertSessionHasErrors('region');
    // The other settings of the page still save.
    $save('ba_fbih')->assertSessionHasNoErrors()->assertRedirect();
});

it('keeps this to who sets up the company, and inside of it', function () {
    foreach (['controller', 'employee'] as $role) {
        $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs(usualPerson($role));
        $this->get('/absences/usual')->assertForbidden();
        $this->put('/absences/usual/region', ['region' => 'ba_rs'])->assertForbidden();
        $this->put('/absences/usual/week', ['valid_from' => '2026-12-07', 'minutes' => FULL_WEEK])->assertForbidden();
    }
    $other = Tenant::factory()->create();
    $strange = app(TenantContext::class)->run($other, fn (): string => UsualWeek::query()->create(['valid_from' => '2026-12-07', 'minutes' => FULL_WEEK, 'created_by' => User::factory()->create()->id])->id);
    $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin)->delete("/absences/usual/weeks/{$strange}")->assertNotFound();
    $this->put('/absences/usual/week', ['valid_from' => '2026-12-07', 'minutes' => [0, 0, 0, 0, 0, 0, 0]])->assertSessionHasErrors('minutes');
    $this->put('/absences/usual/week', ['valid_from' => '2026-12-07', 'minutes' => [1441, 0, 0, 0, 0, 0, 0]])->assertSessionHasErrors('minutes.0');
    $this->put('/absences/usual/region', ['region' => 'xx'])->assertSessionHasErrors('region');
    expect(UsualWeek::query()->count())->toBe(0);
});

it('does the same over the API', function () {
    $this->withToken(app(ApiTokens::class)->create($this->admin, 't', ['absences:read', 'core:admin'])['secret']);

    $this->putJson('/api/v1/absences/usual/region', ['region' => 'ba_fbih'])->assertOk()->assertJsonPath('region', 'ba_fbih')->assertJsonPath('region_changes', []);
    $id = $this->putJson('/api/v1/absences/usual/week', ['valid_from' => '2026-12-07', 'minutes' => FULL_WEEK])->assertOk()->assertJsonPath('weeks.0.minutes', FULL_WEEK)->json('weeks.0.id');
    $this->putJson('/api/v1/absences/usual/region', ['region' => 'ba_rs', 'region_from' => '2026-12-14'])->assertOk()->assertJsonPath('region_changes.0', ['from' => '2026-12-14', 'before' => 'ba_fbih']);
    $this->getJson('/api/v1/absences/usual')->assertOk()->assertJsonPath('region', 'ba_rs');
    $this->deleteJson("/api/v1/absences/usual/weeks/{$id}")->assertOk()->assertJsonPath('weeks', []);
});

it('asks for a fresh password, and lets no connected app change what counts for everybody (security review)', function () {
    $this->flushSession()->actingAs($this->admin)->get('/absences/usual')->assertRedirect(route('password.confirm'));
    $this->put('/absences/usual/week', ['valid_from' => '2026-12-07', 'minutes' => FULL_WEEK])->assertRedirect(route('password.confirm'));
    expect(UsualWeek::query()->count())->toBe(0);
    auth()->logout();
    $this->flushSession()->withToken(app(ApiTokens::class)->create($this->admin, 't', ['absences:read', 'absences:write'])['secret'])->putJson('/api/v1/absences/usual/region', ['region' => 'ba_fbih'])->assertForbidden();
    expect(GuardApiRequest::needsPerson(Route::getRoutes()->getByName('api.v1.absences.usual.region')))->toBeTrue();
});

it('names the holidays of the company for many days as for each day, also after the region changed (R35-202)', function () {
    usualRegion('de_by');
    $this->usual->setWeek('2026-12-07', FULL_WEEK, $this->admin);
    $this->travelTo('2027-03-10 09:00:00');
    $this->usual->setRegion(null, 'ba_fbih', '2027-04-01', $this->admin);
    $this->usual->setRegion(null, 'de_by_augsburg', '2027-07-01', $this->admin);
    $this->actingAs($this->admin)->post('/absences/company-days', ['day' => '2027-06-14', 'name' => 'Trip'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $holidays = app(PublicHolidays::class);
    foreach ([['2026-12-20', '2028-01-10'], ['2027-05-01', '2027-05-01'], ['2027-04-01', '2027-06-30']] as [$from, $to]) {
        $each = array_values(array_filter(WorkCalendar::dates($from, $to), fn (string $day): bool => $holidays->isHoliday(null, $day)));
        $all = $holidays->ofCompany($from, $to);
        sort($all);
        expect($each)->not->toBe([])->and($all)->toBe($each);
    }
});

it('gives one person the holidays of their town, with the surcharge of a holiday, and counts a day of the company once (S-1856)', function () {
    usualRegion('de_by');
    $this->usual->setWeek('2026-12-07', FULL_WEEK, $this->admin);
    // In 2028 the festival is a Tuesday.
    $this->travelTo('2028-03-01 09:00:00');
    $page = ['year' => 2028, 'halves' => 40, 'carried_halves' => 0];
    $this->actingAs($this->admin)->put("/absences/people/{$this->employee->id}", [...$page, 'region' => 'de_by_augsburg', 'region_from' => '2028-07-01'])->assertSessionHasNoErrors()->assertRedirect();
    [$calendar, $holidays] = [app(WorkCalendar::class), app(PublicHolidays::class)];
    $off = $calendar->off([$this->employee->id, $this->admin->id], '2028-08-01', '2028-08-31');
    expect(array_keys($off[$this->employee->id]))->toBe(['2028-08-08', '2028-08-15'])->and($off[$this->admin->id])->toBe([])
        ->and($holidays->isHoliday($this->employee->id, '2028-08-08'))->toBeTrue()
        ->and($holidays->isHoliday($this->admin->id, '2028-08-08'))->toBeFalse()
        // Before July as in the rest of Bavaria.
        ->and(array_keys($calendar->off([$this->employee->id], '2028-01-01', '2028-06-30')[$this->employee->id]))->toBe(array_keys($calendar->off([$this->admin->id], '2028-01-01', '2028-06-30')[$this->admin->id]));

    $this->post('/absences/company-days', ['day' => '2028-08-08', 'name' => 'Town festival'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(WorkCalendar::class)->off([$this->employee->id, $this->admin->id], '2028-08-08', '2028-08-08'))->each->toHaveCount(1);
    expect(usualTarget('2028-08'))->toBe(21 * 480)->and(usualTarget('2028-08', $this->admin))->toBe(22 * 480);
});
