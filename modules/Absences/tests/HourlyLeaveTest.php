<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\I18n\Formats;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\InAppChannel;
use App\Privacy\PersonalRecords;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceNotice;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\Allowance;
use Modules\Absences\Domain\CarryOver;
use Modules\Absences\Domain\DayParts;
use Modules\Absences\Domain\HoursOfTeam;
use Modules\Absences\Domain\OutOfOffice;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\WorkingTime;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Timesheets\Contracts\DaysOff;

/*
 * S-1854: leave by the hour. A day stays the unit of every balance; hours are the part of the day of the person.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('absences');
    app(TenantModules::class)->enable('timesheets');
    $this->tenant->update(['timezone' => 'Europe/Berlin']);
    app(TenantContext::class)->set($this->tenant);
    // A Friday.
    $this->travelTo('2026-11-13 09:00:00');
    $this->boss = hourPerson('controller', [480, 480, 480, 480, 480, 0, 0]);
    $this->emir = hourPerson('employee', [480, 480, 480, 480, 480, 0, 0]);
    $this->lena = hourPerson('employee', [360, 360, 360, 360, 360, 0, 0]);
    hourSettings();
    app()->forgetScopedInstances();
});

/** @param list<int>|null $week */
function hourPerson(string $role, ?array $week): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'created_at' => '2025-01-01 08:00:00']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    if ($week !== null) {
        WorkingTime::query()->create(['user_id' => $user->id, 'valid_from' => '2025-01-01', 'minutes' => $week]);
    }

    return $user;
}

/** @param array<string, mixed> $more */
function hourSettings(array $more = []): void
{
    app(Settings::class)->save('absences', ['hourly' => true, 'vacation_days' => 20, ...$more], test()->boss, only: true);
}

/** @param array<string, mixed> $more */
function hourAsk(User $user, string $day, ?string $from, ?string $to, array $more = []): TestResponse
{
    app()->forgetScopedInstances();
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return test()->actingAs($user)->post('/absences', ['type' => 'vacation', 'start_date' => $day, 'end_date' => $day, 'from_time' => $from, 'to_time' => $to, ...$more]);
}

/** @return array<string, mixed> */
function hourLeft(User $user, int $year = 2026): array
{
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
    $balance = app(Absences::class)->balance($user->id, $year);

    return ['left' => $balance['left'], 'minutes' => $balance['minutes']['left'] ?? 0];
}

it('takes two hours from the balance and shows days and hours', function () {
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors()->assertRedirect();
    // 20 days less 2 hours of 8: 19 days and 6 hours.
    expect(hourLeft($this->emir))->toBe(['left' => 39, 'minutes' => 120]);
    $page = $this->actingAs($this->emir)->get('/absences')->assertOk();
    expect($page->inertiaProps('balance.minutes'))->toBe(['requested' => 120, 'left' => 120])->and($page->inertiaProps('balance.day_minutes'))->toBe(480)
        ->and($page->inertiaProps('absences.0'))->toMatchArray(['halves' => 0, 'minutes' => 120, 'from_time' => '09:00', 'to_time' => '11:00'])
        ->and($page->inertiaProps('hourly'))->toBe(['vacation', 'personal', 'overtime']);
    // Three times more, and half a day is gone; then nothing is left over.
    hourAsk($this->emir, '2026-11-18', '09:00', '11:00')->assertSessionHasNoErrors();
    expect(hourLeft($this->emir))->toBe(['left' => 39, 'minutes' => 0]);
    app(TenantContext::class)->set($this->tenant);
    expect(app(Absences::class)->balance($this->emir->id, 2026))->not->toHaveKey('minutes.left');
});

it('counts the own day: six hours are a whole day of who works six', function () {
    hourAsk($this->lena, '2026-11-17', '08:00', '14:00')->assertSessionHasNoErrors();
    expect(hourLeft($this->lena))->toBe(['left' => 38, 'minutes' => 0]);
    // 5:12 of a day of 5:12, taken in three odd parts: no rest of rounding.
    $odd = hourPerson('employee', [312, 312, 312, 312, 312, 0, 0]);
    foreach ([['08:00', '08:07'], ['09:00', '10:41'], ['11:00', '14:24']] as [$from, $to]) {
        hourAsk($odd, '2026-11-17', $from, $to)->assertSessionHasNoErrors();
    }
    expect(hourLeft($odd))->toBe(['left' => 38, 'minutes' => 0]);
});

it('changes no balance of days and half days', function () {
    Allowance::query()->create(['user_id' => $this->emir->id, 'year' => 2026, 'halves' => 41, 'carried_halves' => 3]);
    hourAsk($this->emir, '2026-11-17', null, null, ['half_start' => true])->assertSessionHasNoErrors();
    hourAsk($this->emir, '2026-11-18', null, null, ['end_date' => '2026-11-19'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(app(Absences::class)->balance($this->emir->id, 2026))->toBe(['entitled' => 41, 'carried' => 3, 'approved' => 0, 'requested' => 5, 'left' => 39]);
});

it('refuses more than the day has and two absences at the same time', function (Closure $before, array $ask, string $field, string $why, array $args = []) {
    $before();
    [$day, $from, $to, $more] = [$ask[0], $ask[1], $ask[2], $ask[3] ?? []];
    hourAsk($this->emir, $day, $from, $to, $more)->assertSessionHasErrors([$field => __("absences:errors.{$why}", $args, 'en')]);
})->with([
    'more hours than the day' => [fn () => null, ['2026-11-17', '08:00', '16:01'], 'to_time', 'hours_long', ['hours' => '8:00']],
    'the end before the start' => [fn () => null, ['2026-11-17', '11:00', '09:00'], 'to_time', 'hours_order'],
    'no end' => [fn () => null, ['2026-11-17', '11:00', null], 'to_time', 'hours_order'],
    'no start' => [fn () => null, ['2026-11-17', null, '11:00'], 'to_time', 'hours_order'],
    'two days' => [fn () => null, ['2026-11-17', '09:00', '11:00', ['end_date' => '2026-11-18']], 'end_date', 'hours_day'],
    'half a day as well' => [fn () => null, ['2026-11-17', '09:00', '11:00', ['half_start' => true]], 'half_start', 'hours_day'],
    'a free day' => [fn () => null, ['2026-11-15', '09:00', '11:00'], 'end_date', 'no_working_day'],
    'ill by the hour' => [fn () => null, ['2026-11-17', '09:00', '11:00', ['type' => 'sick']], 'type', 'hours_type'],
    'the same hours again' => [fn () => hourAsk(test()->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors(), ['2026-11-17', '10:59', '12:00'], 'start_date', 'overlap'],
    'more than what is left of the day' => [fn () => hourAsk(test()->emir, '2026-11-17', '09:00', '14:00')->assertSessionHasNoErrors(), ['2026-11-17', '14:00', '17:01'], 'start_date', 'overlap'],
    'more than half beside half a day' => [fn () => hourAsk(test()->emir, '2026-11-17', null, null, ['half_start' => true])->assertSessionHasNoErrors(), ['2026-11-17', '13:00', '17:01'], 'start_date', 'overlap'],
    'the whole day over hours' => [fn () => hourAsk(test()->emir, '2026-11-17', '09:00', '09:01')->assertSessionHasNoErrors(), ['2026-11-17', null, null], 'start_date', 'overlap'],
    'half a day over more than half' => [fn () => hourAsk(test()->emir, '2026-11-17', '09:00', '13:01')->assertSessionHasNoErrors(), ['2026-11-17', null, null, ['half_start' => true]], 'start_date', 'overlap'],
    'switched off' => [fn () => hourSettings(['hourly' => false]), ['2026-11-17', '09:00', '11:00'], 'from_time', 'hours_off'],
]);

it('takes hours beside half a day, one after the other, and again after they were taken back', function () {
    hourAsk($this->emir, '2026-11-17', null, null, ['half_start' => true])->assertSessionHasNoErrors();
    hourAsk($this->emir, '2026-11-17', '13:00', '15:00')->assertSessionHasNoErrors();
    hourAsk($this->emir, '2026-11-17', '15:00', '17:00')->assertSessionHasNoErrors();
    expect(hourLeft($this->emir))->toBe(['left' => 38, 'minutes' => 0]);
    app(TenantContext::class)->set($this->tenant);
    $first = AbsenceRequest::query()->where('from_time', '13:00')->firstOrFail();
    $this->post("/absences/{$first->id}/cancel")->assertSessionHasNoErrors()->assertRedirect();
    hourAsk($this->emir, '2026-11-17', '13:30', '15:00')->assertSessionHasNoErrors();
    expect(hourLeft($this->emir))->toBe(['left' => 38, 'minutes' => 30]);
});

it('needs a known working time and no deputy for hours', function () {
    $new = hourPerson('employee', null);
    hourAsk($new, '2026-11-17', '09:00', '11:00')->assertSessionHasErrors(['from_time' => __('absences:errors.hours_unknown', [], 'en')]);
    // A deputy decides for a whole day; for two hours at the dentist nobody gets that right.
    hourAsk($this->boss, '2026-11-17', '09:00', '11:00', ['deputy_id' => $this->lena->id])->assertSessionHasErrors(['deputy_id' => __('absences:errors.hours_deputy', [], 'en')]);
});

it('counts the hours that really pass when the clock changes', function () {
    $night = hourPerson('employee', [480, 480, 480, 480, 480, 480, 480]);
    // 29 March 2026: two becomes three. 25 October 2026: three becomes two.
    hourAsk($night, '2026-03-29', '01:00', '04:00')->assertSessionHasNoErrors();
    hourAsk($night, '2026-10-25', '01:00', '04:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(AbsenceRequest::query()->orderBy('start_date')->pluck('minutes')->all())->toBe([120, 240]);
});

it('counts a leap year and each year for itself', function () {
    $this->travelTo('2028-02-01 09:00:00');
    hourAsk($this->emir, '2028-02-29', '09:00', '13:00')->assertSessionHasNoErrors();
    expect(hourLeft($this->emir, 2028))->toBe(['left' => 39, 'minutes' => 0])->and(hourLeft($this->emir, 2027))->toBe(['left' => 40, 'minutes' => 0]);
});

it('lowers the target of the day, and overtime is counted by it', function () {
    $this->travelTo('2026-11-20 09:00:00');
    $before = app(WorkingTimes::class)->year($this->emir->id, 2026);
    foreach (['vacation' => '2026-11-17', 'overtime' => '2026-11-18'] as $type => $day) {
        hourAsk($this->emir, $day, '09:00', '11:30', ['type' => $type])->assertSessionHasNoErrors();
    }
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    $after = app(WorkingTimes::class)->year($this->emir->id, 2026);
    // Hours of leave count as worked; time off for overtime uses the overtime up.
    expect($after['balance'] - $before['balance'])->toBe(150)->and(last($after['months'])['absent'])->toBe(150)
        ->and(app(HoursOfTeam::class)->between([$this->emir->id], '2026-11-16', '2026-11-20'))->toBe(['full' => 2400, 'free' => 2100]);
});

it('keeps days as days when the working time changes, and shows the balance before', function () {
    Notification::fake();
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    hourAsk($this->emir, '2026-12-08', '09:00', '13:00')->assertSessionHasNoErrors();
    hourAsk($this->emir, '2026-12-09', '08:00', '14:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    // 20 days less 2 + 4 + 6 of 8 hours.
    expect(hourLeft($this->emir))->toBe(['left' => 37, 'minutes' => 0]);
    $change = ['valid_from' => '2026-12-01', 'minutes' => [240, 240, 240, 240, 240, 0, 0]];
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    $shown = $this->actingAs($this->boss)->postJson("/absences/working-time/{$this->emir->id}/preview", $change)->assertOk();
    // From then on 4 hours are a whole day, 6 hours are the 4 the day has, and 2 hours before stay a quarter of a day: 17 3/4.
    expect($shown->json())->toEqual(['year' => 2026, 'before' => ['days' => 37, 'minutes' => 0, 'day_minutes' => 480], 'after' => ['days' => 35, 'minutes' => 60, 'day_minutes' => 240], 'recounted' => 2]);
    app(TenantContext::class)->set($this->tenant);
    expect(WorkingTime::query()->where('user_id', $this->emir->id)->count())->toBe(1)->and(hourLeft($this->emir))->toBe(['left' => 37, 'minutes' => 0]);
    Notification::assertNotSentTo($this->emir, AbsenceNotice::class, fn (AbsenceNotice $n): bool => $n->message() === 'absences:notice.recounted');
    expect(AuditEntry::query()->where('action', 'absences.working_time.set')->count())->toBe(0);

    $this->put("/absences/working-time/{$this->emir->id}", $change)->assertSessionHasNoErrors()->assertRedirect();
    app(TenantContext::class)->set($this->tenant);
    $this->travelTo('2026-12-02 09:00:00');
    expect(hourLeft($this->emir))->toBe(['left' => 35, 'minutes' => 60])
        ->and(AbsenceDay::query()->whereDate('day', '2026-12-09')->firstOrFail()->only(['minutes', 'day_minutes']))->toBe(['minutes' => 240, 'day_minutes' => 240]);
    Notification::assertSentTo($this->emir, AbsenceNotice::class, fn (AbsenceNotice $n): bool => $n->message() === 'absences:notice.recounted');
    $this->flushSession();
    $this->actingAs($this->emir)->postJson("/absences/working-time/{$this->lena->id}/preview", $change)->assertForbidden();
});

it('sends no mail for a preview, also without a queue', function () {
    config(['queue.default' => 'sync']);
    Mail::fake();
    hourAsk($this->emir, '2026-12-07', null, null, ['end_date' => '2026-12-11'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $count = fn (): int => AppNotification::query()->where('user_id', $this->emir->id)->count();
    $was = $count();
    $this->actingAs($this->boss)->postJson("/absences/working-time/{$this->emir->id}/preview", ['valid_from' => '2026-12-01', 'minutes' => [480, 480, 480, 0, 0, 0, 0]])->assertOk()->assertJsonPath('recounted', 1);
    app(TenantContext::class)->set($this->tenant);
    expect($count())->toBe($was)->and(AbsenceRequest::query()->firstOrFail()->halves)->toBe(10);
});

it('carries the hours into the next year, inside the limit', function (?int $cap, int $halves, int $minutes) {
    hourSettings(['carry_cap' => $cap]);
    Allowance::query()->create(['user_id' => $this->emir->id, 'year' => 2026, 'halves' => 10, 'carried_halves' => 0]);
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    $this->travelTo('2027-01-04 09:00:00');
    $row = collect(app(CarryOver::class)->preview(2027))->firstWhere('id', $this->emir->id);
    expect($row['carries'])->toBe($halves)->and($row['minutes']['carries'] ?? 0)->toBe($minutes);
    app(CarryOver::class)->run(2027, null, $this->boss);
    expect(app(Absences::class)->balance($this->emir->id, 2027))->toMatchArray(['entitled' => 40, 'carried' => $halves, 'left' => 40 + $halves])
        ->and(app(Absences::class)->balance($this->emir->id, 2027)['minutes']['left'] ?? 0)->toBe($minutes);
    // Once more changes nothing; the same number saved by hand keeps the hours, another one is the decision of a person.
    app(CarryOver::class)->run(2027, null, $this->boss);
    $save = fn (int $carried) => $this->actingAs($this->boss)->put("/absences/people/{$this->emir->id}", ['year' => 2027, 'halves' => 40, 'carried_halves' => $carried])->assertSessionHasNoErrors()->assertRedirect();
    $save($halves);
    expect(hourLeft($this->emir, 2027))->toBe(['left' => 40 + $halves, 'minutes' => $minutes]);
    $save($halves + 1);
    expect(hourLeft($this->emir, 2027))->toBe(['left' => 41 + $halves, 'minutes' => 0]);
})->with(['all' => [null, 9, 120], 'at most three days' => [3, 6, 0]]);

it('earns month by month with hours taken', function () {
    hourSettings(['accrual' => 'monthly', 'vacation_days' => 24]);
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    // Ten months of two days less a quarter of a day.
    $balance = app(Absences::class)->balance($this->emir->id, 2026);
    expect($balance['available'])->toBe(39)->and($balance['minutes']['available'])->toBe(120);
});

it('carries hours of a year earned by the month, and a lower limit later changes nothing that went over', function () {
    hourSettings(['accrual' => 'monthly', 'vacation_days' => 24, 'carry_cap' => 30]);
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    $this->travelTo('2027-01-04 09:00:00');
    app()->forgetScopedInstances();
    app(CarryOver::class)->run(2027, null, $this->boss);
    // 24 days less two of eight hours: 23 and a half days and two hours.
    $carried = fn (): array => [app(Absences::class)->balance($this->emir->id, 2027)['carried'], app(Absences::class)->balance($this->emir->id, 2027)['minutes']['carried'] ?? 0];
    expect($carried())->toBe([47, 120]);
    hourSettings(['carry_cap' => 5]);
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    app(CarryOver::class)->run(2027, null, $this->boss);
    expect($carried())->toBe([47, 120]);
});

it('shows more hours taken than there were as less than nothing', function () {
    Allowance::query()->create(['user_id' => $this->emir->id, 'year' => 2026, 'halves' => 0, 'carried_halves' => 0]);
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    expect(hourLeft($this->emir))->toBe(['left' => 0, 'minutes' => -120]);
    $page = $this->actingAs($this->boss)->get('/absences/approvals')->assertOk();
    expect($page->inertiaProps('requests.0'))->toMatchArray(['left' => 0, 'left_minutes' => -120, 'minutes' => 120, 'from_time' => '09:00', 'to_time' => '11:00', 'booked' => 0]);
});

it('says in the calendar when, and leaves the person there for the day', function () {
    $this->travelTo('2026-11-17 09:00:00');
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    $page = $this->actingAs($this->boss)->get('/absences/team?month=2026-11')->assertOk();
    $emir = collect($page->inertiaProps('people'))->firstWhere('id', $this->emir->id);
    expect($emir['absences']['2026-11-17'][0])->toMatchArray(['from_time' => '09:00', 'to_time' => '11:00', 'half' => false])
        ->and(collect($page->inertiaProps('days'))->firstWhere('date', '2026-11-17'))->toMatchArray(['planned' => 6, 'there' => 6]);
    $year = collect($this->get('/absences/team?month=2026-11&view=year')->assertOk()->inertiaProps('people'))->firstWhere('id', $this->emir->id)['months'][10];
    expect($year)->toMatchArray(['away' => [], 'waiting' => 0, 'minutes' => 120, 'waiting_minutes' => 0]);
    app(TenantContext::class)->set($this->tenant);
    $this->actingAs($this->boss);
    expect(app(OutOfOffice::class)->awayUntil([$this->emir->id]))->toBe([]);
    $off = app(DaysOff::class)->between($this->emir->id, '2026-11-17', '2026-11-17');
    expect($off['2026-11-17'])->toMatchArray(['away' => false, 'works' => true])->and($off['2026-11-17']['label'])->toContain('09:00');
});

it('takes the hours over the API and gives them to the person in their data', function () {
    $admin = hourPerson('admin', [480, 480, 480, 480, 480, 0, 0]);
    app()->forgetScopedInstances();
    Sanctum::actingAs($admin, ['absences:read', 'absences:write']);
    $this->postJson('/api/v1/absences', ['type' => 'vacation', 'start_date' => '2026-11-17', 'end_date' => '2026-11-17', 'from_time' => '09:00', 'to_time' => '11:00'])->assertOk()->assertJson(['halves' => 0, 'minutes' => 120]);
    $this->getJson('/api/v1/absences')->assertOk()->assertJsonPath('vacation.minutes.left', 120)->assertJsonPath('data.0.from_time', '09:00');
    $this->postJson("/api/v1/absences/working-time/{$this->emir->id}/preview", ['valid_from' => '2026-12-01', 'minutes' => [240, 240, 240, 240, 240, 0, 0]])->assertOk()->assertJsonPath('after.day_minutes', 240);
    app(TenantContext::class)->set($this->tenant);
    $data = collect(app()->tagged(PersonalRecords::TAG))->first(fn (PersonalRecords $r): bool => $r->area() === 'absences')->export($admin);
    expect($data['absences'][0])->toMatchArray(['from_time' => '09:00', 'to_time' => '11:00', 'minutes' => 120]);
});

it('splits parts of a day without a rest of rounding', function () {
    foreach ([480, 450, 462, 481, 390, 7] as $day) {
        for ($minutes = 0; $minutes <= $day; $minutes++) {
            $parts = DayParts::ofMinutes($minutes, $day) + DayParts::ofMinutes($day - $minutes, $day);
            expect(DayParts::split($parts, $day))->toBe([2, 0]);
            [$halves, $rest] = DayParts::split(DayParts::ofMinutes($minutes, $day), $day);
            expect(abs($halves * $day / 2 + $rest - $minutes))->toBeLessThan(1);
        }
    }
    expect(DayParts::split(-DayParts::ofMinutes(600, 480), 480))->toBe([-2, -120]);
});

it('tells the person when the same hours are another part of the day (finance review of 0.29, M1)', function (int $was, int $now, string $from, string $to, int $left) {
    Notification::fake();
    $person = hourPerson('employee', [$was, $was, $was, $was, $was, 0, 0]);
    hourAsk($person, '2026-12-08', $from, $to)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    app()->forgetScopedInstances();
    $set = app(WorkingTimes::class)->set($person, '2026-12-01', [$now, $now, $now, $now, $now, 0, 0], $this->boss);
    $request = AbsenceRequest::query()->sole();
    expect($set['recounted'])->toBe([$request->id => ['was_minutes' => 240, 'was_day_minutes' => $was, 'now_minutes' => 240, 'now_day_minutes' => $now]])
        ->and(hourLeft($person)['left'])->toBe($left)
        ->and(AuditEntry::query()->where('action', 'absences.working_time.set')->sole()->contextData()['recounted'])->toEqual($set['recounted']);
    Notification::assertSentToTimes($person, AbsenceNotice::class, 1);
    // The same once more changes nothing.
    app()->forgetScopedInstances();
    expect(app(WorkingTimes::class)->set($person, '2026-12-01', [$now, $now, $now, $now, $now, 0, 0], $this->boss)['recounted'])->toBe([]);
})->with(['a shorter day' => [480, 240, '09:00', '13:00', 38], 'a longer day' => [240, 480, '08:00', '12:00', 39]]);

it('tells the person also when the usual week of the company changes, and says it in the log (finance review of 0.29, M1)', function () {
    Notification::fake();
    app(UsualTimes::class)->setWeek('2026-11-02', [480, 480, 480, 480, 480, 0, 0], $this->boss);
    $person = hourPerson('employee', null);
    hourAsk($person, '2026-12-08', '09:00', '13:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    app()->forgetScopedInstances();
    app(UsualTimes::class)->setWeek('2026-12-07', [240, 240, 240, 240, 240, 0, 0], $this->boss);
    expect(hourLeft($person)['left'])->toBe(38)
        ->and(AuditEntry::query()->where('action', 'absences.usual_week.set')->orderByDesc('seq')->firstOrFail()->contextData()['recounted'])
        ->toEqual([AbsenceRequest::query()->sole()->id => ['was_minutes' => 240, 'was_day_minutes' => 480, 'now_minutes' => 240, 'now_day_minutes' => 240]]);
    Notification::assertSentToTimes($person, AbsenceNotice::class, 1);
});

it('shows the hours that count, and those asked for again when the day has them (L5)', function () {
    hourAsk($this->emir, '2026-12-08', '08:00', '14:00')->assertSessionHasNoErrors();
    foreach ([[240, 240, 38], [0, 0, 40], [480, 360, 38]] as [$day, $counted, $left]) {
        app(TenantContext::class)->set($this->tenant);
        app()->forgetScopedInstances();
        app(WorkingTimes::class)->set($this->emir, '2026-12-01', [480, $day, 480, 480, 480, 0, 0], $this->boss);
        expect(AbsenceRequest::query()->sole()->minutes)->toBe($counted)
            ->and($this->actingAs($this->emir)->get('/absences')->assertOk()->inertiaProps('absences.0'))->toMatchArray(['from_time' => '08:00', 'to_time' => '14:00', 'minutes' => $counted]);
        expect(hourLeft($this->emir)['left'])->toBe($left);
    }
});

it('proposes the usual bookings on a day with two absences by the hour (L2)', function () {
    foreach ([['09:00', '10:00'], ['14:00', '15:00']] as [$from, $to]) {
        hourAsk($this->emir, '2026-11-17', $from, $to)->assertSessionHasNoErrors();
    }
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    expect(app(DaysOff::class)->between($this->emir->id, '2026-11-17', '2026-11-17')['2026-11-17'])->toMatchArray(['away' => false, 'works' => true]);
});

it('names over the API who waits with hours only (L3)', function () {
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $this->travelTo('2027-01-04 09:00:00');
    $secret = app(ApiTokens::class)->create(hourPerson('admin', null), 'Leave', ['absences:read', 'absences:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson('/api/v1/absences/carry-over', ['year' => 2027])->assertOk()
        ->assertJsonPath('waiting', [['id' => $this->emir->id, 'name' => $this->emir->name, 'halves' => 0, 'minutes' => 120]]);
    app(TenantContext::class)->set($this->tenant);
    expect(AuditEntry::query()->where('action', 'absences.allowance.carried')->where('subject_id', $this->emir->id)->sole()->contextData()['waiting_part_of_a_day'])->toBe('0.2500');
});

it('carries half a day that hours add up to, and saving another approver keeps it (L4)', function () {
    $odd = hourPerson('employee', [462, 462, 462, 462, 462, 0, 0]);
    Allowance::query()->create(['user_id' => $odd->id, 'year' => 2026, 'halves' => 10, 'carried_halves' => 0]);
    foreach ([['2026-11-17', '09:01'], ['2026-11-18', '09:01'], ['2026-11-19', '09:49']] as [$day, $to]) {
        hourAsk($odd, $day, '08:00', $to)->assertSessionHasNoErrors();
    }
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    $this->travelTo('2027-01-04 09:00:00');
    app(CarryOver::class)->run(2027, null, $this->boss);
    $row = fn (): array => Allowance::query()->where('user_id', $odd->id)->where('year', 2027)->sole()->only(['carried_halves', 'carried_parts', 'carried_over']);
    expect($row())->toBe(['carried_halves' => 9, 'carried_parts' => 0, 'carried_over' => true]);
    $this->actingAs($this->boss)->put("/absences/people/{$odd->id}", ['year' => 2027, 'halves' => 40, 'carried_halves' => 9, 'approver_id' => $this->boss->id])->assertSessionHasNoErrors()->assertRedirect();
    expect($row()['carried_over'])->toBeTrue();
});

it('keeps what was carried when the number shown is sent again, also with days of different length (retest of 0.29)', function () {
    $odd = hourPerson('employee', [495, 495, 495, 495, 360, 0, 0]);
    Allowance::query()->create(['user_id' => $odd->id, 'year' => 2026, 'halves' => 10, 'carried_halves' => 0]);
    // A Monday and a Friday.
    hourAsk($odd, '2026-11-16', '08:00', '08:47')->assertSessionHasNoErrors();
    hourAsk($odd, '2026-11-20', '08:00', '10:26')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    AbsenceRequest::query()->toBase()->update(['status' => 'approved']);
    $this->travelTo('2027-01-04 09:00:00');
    app(CarryOver::class)->run(2027, null, $this->boss);
    $row = fn (): array => Allowance::query()->where('user_id', $odd->id)->where('year', 2027)->sole()->only(['carried_halves', 'carried_parts', 'carried_over']);
    $before = $row();
    expect($before)->toBe(['carried_halves' => 8, 'carried_parts' => 25_175, 'carried_over' => true]);
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    expect(app(Absences::class)->balance($odd->id, 2027)['carried'])->toBe(9);
    $save = fn (int $carried) => $this->actingAs($this->boss)->put("/absences/people/{$odd->id}", ['year' => 2027, 'halves' => 40, 'carried_halves' => $carried, 'approver_id' => $this->boss->id])->assertSessionHasNoErrors()->assertRedirect();
    $save(9);
    expect($row())->toBe($before);
    // Another number is one by hand, also the one that is stored beside the hours.
    $save(8);
    expect($row())->toBe(['carried_halves' => 8, 'carried_parts' => 0, 'carried_over' => false]);
});

it('shows a past year with the day the person had then (L6)', function () {
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    WorkingTime::query()->create(['user_id' => $this->emir->id, 'valid_from' => '2027-01-01', 'minutes' => [240, 240, 240, 240, 240, 0, 0]]);
    $this->travelTo('2027-02-01 09:00:00');
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    expect(app(Absences::class)->balance($this->emir->id, 2026))->toMatchArray(['day_minutes' => 480])->and(app(Absences::class)->balance($this->emir->id, 2026)['minutes']['requested'])->toBe(120);
});

it('counts hours on a long and on a short day of one week as the part of each', function () {
    $mixed = hourPerson('employee', [480, 480, 480, 480, 240, 0, 0]);
    // Monday: a quarter; Friday: half a day.
    hourAsk($mixed, '2026-11-16', '09:00', '11:00')->assertSessionHasNoErrors();
    hourAsk($mixed, '2026-11-20', '09:00', '11:00')->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    // 20 days less 3/4, and a quarter of a day of 7:12 is 1:48.
    expect(hourLeft($mixed))->toBe(['left' => 38, 'minutes' => 108]);
});

it('counts the minutes that pass when the clock changes', function (string $day, string $from, string $to, int $minutes) {
    $night = hourPerson('employee', [480, 480, 480, 480, 480, 480, 480]);
    app(Settings::class)->save('absences', ['region' => 'none'], $this->boss, only: true);
    hourAsk($night, $day, $from, $to)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(AbsenceRequest::query()->sole()->minutes)->toBe($minutes);
})->with(['an hour less' => ['2027-03-28', '01:00', '04:00', 120], 'an hour more' => ['2027-10-31', '01:00', '04:00', 240]]);

it('tells the times in the message, the mail and the conflicts of others (review of 0.29, L8)', function () {
    Notification::fake();
    hourAsk($this->emir, '2026-11-17', '09:00', '11:00')->assertSessionHasNoErrors();
    hourAsk($this->emir, '2026-11-18', null, null, ['end_date' => '2026-11-19'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $day = fn (string $date): string => app(Formats::class)->for($this->boss)->day($date);
    $says = fn (string $what, string $from, string $to): string => __("absences:notice.{$what}", ['name' => $this->emir->name, 'from' => $from, 'to' => $to], 'en');
    $mails = Notification::sent($this->boss, AbsenceNotice::class)->map(fn (AbsenceNotice $n): string => str_replace('\\', '', (string) $n->toMail($this->boss)->introLines[0]))->all();
    expect($mails)->toBe([$says('requested', "{$day('2026-11-17')} 09:00", "{$day('2026-11-17')} 11:00"), $says('requested', $day('2026-11-18'), $day('2026-11-19'))])
        ->and(Notification::sent($this->boss, AbsenceNotice::class)->first()->url())->toBe('/absences/approvals');

    // In the product, on the page and over the API.
    $request = AbsenceRequest::query()->whereNotNull('from_time')->sole();
    app(InAppChannel::class)->send($this->boss, new AbsenceNotice('requested', $this->emir->name, ...$request->span()));
    expect($this->actingAs($this->boss)->get('/notifications')->assertOk()->inertiaProps('notifications.0.message'))->toBe($mails[0]);
    $admin = hourPerson('admin', null);
    app(InAppChannel::class)->send($admin, new AbsenceNotice('requested', $this->emir->name, ...$request->span()));
    app()->forgetScopedInstances();
    Sanctum::actingAs($admin, ['core:read']);
    expect(json_encode($this->getJson('/api/v1/notifications')->assertOk()->json(), JSON_UNESCAPED_SLASHES))->toContain("{$day('2026-11-17')} 09:00");
});

it('names the hours of a colleague among the conflicts, and those of a new working time (review of 0.29, L8)', function () {
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['company_id' => $company->id, 'number' => 'P-00001', 'name' => 'Portal', 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
    foreach ([$this->emir, $this->lena] as $user) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    }
    hourAsk($this->emir, '2026-12-08', '09:00', '11:00')->assertSessionHasNoErrors();
    hourAsk($this->lena, '2026-12-08', null, null)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $rows = collect($this->actingAs($this->boss)->get('/absences/approvals')->assertOk()->inertiaProps('requests'))->keyBy('person');
    $met = ['kind' => 'person', 'project' => null, 'from' => '2026-12-08', 'to' => '2026-12-08', 'waiting' => true];
    expect($rows[$this->lena->name]['conflicts'])->toEqual([[...$met, 'name' => $this->emir->name, 'from_time' => '09:00', 'to_time' => '11:00']])
        ->and($rows[$this->emir->name]['conflicts'])->toEqual([[...$met, 'name' => $this->lena->name]]);
    $admin = hourPerson('admin', null);
    app()->forgetScopedInstances();
    Sanctum::actingAs($admin, ['absences:read']);
    expect(collect($this->getJson('/api/v1/absences/approvals')->assertOk()->json('data'))->firstWhere('person', $this->lena->name)['conflicts'][0])->toMatchArray(['from_time' => '09:00', 'to_time' => '11:00']);

    Notification::fake();
    app(TenantContext::class)->set($this->tenant);
    app()->forgetScopedInstances();
    app(WorkingTimes::class)->set($this->emir, '2026-12-01', [240, 240, 240, 240, 240, 0, 0], $this->boss);
    Notification::assertSentTo($this->emir, AbsenceNotice::class, fn (AbsenceNotice $n): bool => array_diff_key($n->arguments(), ['name' => 1]) === ['from' => '2026-12-08 09:00', 'to' => '2026-12-08 11:00']);
});

it('decides, cancels and counts anew what was asked for by the hour before it was switched off (S-1854)', function () {
    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $day) {
        hourAsk($this->emir, $day, '09:00', '11:00')->assertSessionHasNoErrors();
    }
    hourSettings(['hourly' => false]);
    hourAsk($this->emir, '2026-12-11', '09:00', '11:00')->assertSessionHasErrors('from_time');
    app(TenantContext::class)->set($this->tenant);
    $of = fn (string $day): AbsenceRequest => AbsenceRequest::query()->whereDate('start_date', $day)->sole();
    $page = $this->actingAs($this->emir)->get('/absences')->assertOk();
    expect($page->inertiaProps('hourly'))->toBe([])->and($page->inertiaProps('absences.0'))->toMatchArray(['from_time' => '09:00', 'minutes' => 120, 'can_cancel' => true]);
    $this->post("/absences/{$of('2026-12-08')->id}/cancel")->assertSessionHasNoErrors();
    $decide = fn (string $day, array $with) => $this->actingAs($this->boss)->post('/absences/approvals', ['ids' => [$of($day)->id], ...$with])->assertSessionHasNoErrors();
    $decide('2026-12-09', ['decision' => 'approve']);
    $decide('2026-12-10', ['decision' => 'reject', 'reason' => 'No']);
    app(TenantContext::class)->set($this->tenant);
    expect([$of('2026-12-08')->status, $of('2026-12-09')->status, $of('2026-12-10')->status])->toBe(['cancelled', 'approved', 'rejected'])
        ->and(hourLeft($this->emir))->toBe(['left' => 39, 'minutes' => 120]);
    // Two of four hours are half a day.
    app()->forgetScopedInstances();
    app(WorkingTimes::class)->set($this->emir, '2026-12-01', [240, 240, 240, 240, 240, 0, 0], $this->boss);
    expect(hourLeft($this->emir))->toBe(['left' => 39, 'minutes' => 0]);
});
