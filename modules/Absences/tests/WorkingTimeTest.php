<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\Departments;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\AwayPeriod;
use Modules\Absences\Domain\TimeAdjustment;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Domain\Timesheets;

/*
 * PRD-TIME-12: working time models, target and booked hours, overtime.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('absences');
    app(TenantModules::class)->enable('timesheets');
    // A Friday; counted up to Thursday 12 November.
    $this->travelTo('2026-11-13 09:00:00');
    $this->employee = timePerson('employee');
    $this->controller = timePerson('controller');
    app(Settings::class)->save('absences', ['region' => 'ba_fbih', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], $this->controller);
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
});

function timePerson(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** An approved absence on one day. */
function timeAbsence(string $day, string $type, int $halves = 2): void
{
    $request = AbsenceRequest::query()->create(['user_id' => test()->employee->id, 'type' => $type, 'start_date' => $day, 'end_date' => $day, 'half_start' => $halves === 1, 'half_end' => false, 'halves' => $halves, 'status' => 'approved']);
    AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => test()->employee->id, 'day' => $day, 'halves' => $halves]);
}

it('compares booked hours with the working time and keeps the overtime', function () {
    // Monday to Thursday 8 hours, Friday 4; from Monday 2 November.
    $this->actingAs($this->controller)->put("/absences/working-time/{$this->employee->id}", ['valid_from' => '2026-11-02', 'minutes' => [480, 480, 480, 480, 240, 0, 0]])->assertSessionHasNoErrors();
    $book = fn (string $date, int $minutes) => app(Timesheets::class)->book($this->employee, $this->package->id, $date, $minutes, null);
    // Before the working time: not counted.
    $book('2026-10-30', 480);
    $book('2026-11-02', 540);
    $book('2026-11-03', 480);
    $book('2026-11-07', 120);
    // Today is not over.
    $book('2026-11-13', 60);
    timeAbsence('2026-11-04', 'vacation');
    timeAbsence('2026-11-05', 'sick', 1);
    timeAbsence('2026-11-09', 'overtime');
    // Target: 2nd to 5th 4 x 480, 6th 240, 9th to 12th 4 x 480.
    $year = app(WorkingTimes::class)->year($this->employee->id, 2026);
    expect($year['months'])->toBe([['month' => '2026-11', 'target' => 4080, 'worked' => 1140, 'absent' => 720, 'adjusted' => 0, 'balance' => -2220]])->and($year['before'])->toBe(0);

    $this->post("/absences/working-time/{$this->employee->id}/adjustments", ['day' => '2026-11-10', 'minutes' => 2400, 'reason' => 'Brought along'])->assertSessionHasNoErrors();
    expect(app(WorkingTimes::class)->year($this->employee->id, 2026)['balance'])->toBe(180)
        ->and(app(WorkingTimes::class)->year($this->employee->id, 2027)['before'])->toBe(180);
});

it('has no target on public holidays and changes it from a day on', function () {
    $this->travelTo('2026-12-01 09:00:00');
    $times = app(WorkingTimes::class);
    $times->set($this->employee, '2026-11-23', [480, 480, 480, 480, 480, 0, 0], $this->controller);
    $times->set($this->employee, '2026-11-26', [0, 0, 0, 300, 300, 0, 0], $this->controller);
    // 23rd and 24th 480 each, 25th Statehood Day, 26th and 27th 300 each, 30th a Monday without work.
    expect($times->year($this->employee->id, 2026)['months'][0]['target'])->toBe(1560);
});

it('counts vacation in the days the person works', function () {
    app(WorkingTimes::class)->set($this->employee, '2026-11-01', [480, 480, 480, 0, 0, 300, 0], $this->controller);
    $this->actingAs($this->employee)->post('/absences', ['type' => 'vacation', 'start_date' => '2026-11-16', 'end_date' => '2026-11-22'])->assertSessionHasNoErrors();
    // Monday to Wednesday and Saturday.
    expect(AbsenceRequest::query()->sole()->halves)->toBe(8);
});

it('shows the own hours only, and lets nobody set the own working time', function () {
    $this->actingAs($this->employee)->get('/absences/working-time')->assertOk()->assertInertia(fn ($page) => $page->where('person.id', $this->employee->id)->where('people', [])->where('canManage', false));
    $this->get("/absences/working-time?person={$this->controller->id}")->assertForbidden();
    $this->put("/absences/working-time/{$this->employee->id}", ['valid_from' => '2026-11-02', 'minutes' => [0, 0, 0, 0, 0, 0, 0]])->assertForbidden();
    timePerson('admin');
    $this->actingAs($this->controller)->put("/absences/working-time/{$this->controller->id}", ['valid_from' => '2026-11-02', 'minutes' => [1, 1, 1, 1, 1, 0, 0]])->assertSessionHasErrors('valid_from');
    $this->put("/absences/working-time/{$this->employee->id}", ['valid_from' => '2026-11-02', 'minutes' => [1441, 0, 0, 0, 0, 0, 0]])->assertSessionHasErrors('minutes.0');
    $this->post("/absences/working-time/{$this->employee->id}/adjustments", ['day' => '2026-11-10', 'minutes' => 0, 'reason' => 'x'])->assertSessionHasErrors('minutes');
    app(TenantModules::class)->disable('timesheets');
    $this->get('/absences/working-time')->assertNotFound();
});

it('counts absences anew when the working time is set later', function () {
    $ask = fn (array $data) => $this->actingAs($this->employee)->post('/absences', ['type' => 'vacation', ...$data])->assertSessionHasNoErrors();
    $ask(['start_date' => '2026-12-07', 'end_date' => '2026-12-11', 'half_end' => true]);
    $ask(['start_date' => '2026-11-16', 'end_date' => '2026-11-20']);
    [$december, $november] = AbsenceRequest::query()->orderBy('id')->get()->all();
    expect($december->halves)->toBe(9);
    // Monday to Thursday and Saturday from 18 November: earlier days stay, Friday goes, with its half day.
    app(WorkingTimes::class)->set($this->employee, '2026-11-18', [480, 480, 480, 480, 0, 300, 0], $this->controller);
    expect($december->refresh()->halves)->toBe(8)->and($november->refresh()->halves)->toBe(8)
        ->and(AbsenceDay::query()->where('request_id', $november->id)->orderBy('day')->get()->map(fn (AbsenceDay $d): string => $d->day->toDateString())->all())->toBe(['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19']);
});

it('counts an adjustment from its day on', function () {
    app(WorkingTimes::class)->set($this->employee, '2026-11-12', [480, 480, 480, 480, 480, 0, 0], $this->controller);
    $this->actingAs($this->controller)->post("/absences/working-time/{$this->employee->id}/adjustments", ['day' => '2026-12-31', 'minutes' => -2400, 'reason' => 'Paid out'])->assertSessionHasNoErrors();
    expect(app(WorkingTimes::class)->year($this->employee->id, 2026)['balance'])->toBe(-480);
    $this->travelTo('2027-01-01 09:00:00');
    expect(app(WorkingTimes::class)->year($this->employee->id, 2026)['months'][1]['adjusted'])->toBe(-2400);
});

it('ends the hours to work on the day a person left, and still counts what is paid out later (S-1782, BL-177)', function () {
    $this->travelTo('2026-11-20 09:00:00');
    app(WorkingTimes::class)->set($this->employee, '2026-11-02', [480, 480, 480, 480, 480, 0, 0], $this->controller);
    $balance = fn (): int => app(WorkingTimes::class)->year($this->employee->id, 2026)['balance'];
    // Half past midnight of the 4th in Sarajevo, still the 3rd in UTC.
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    app(TenantContext::class)->set($this->tenant->fresh());
    expect($balance())->toBe(-14 * 480);
    $this->employee->forceFill(['deactivated_at' => '2026-11-03 23:30:00'])->save();
    expect($balance())->toBe(-3 * 480);
    TimeAdjustment::query()->create(['user_id' => $this->employee->id, 'day' => '2026-11-10', 'minutes' => 1440, 'reason' => 'Settled', 'created_by' => $this->controller->id]);
    expect($balance())->toBe(0);
    $this->travelTo('2027-02-01 09:00:00');
    expect(app(WorkingTimes::class)->year($this->employee->id, 2027)['balance'])->toBe(0);
});

it('lets days off for overtime use it up after the account was closed (S-1782, review)', function () {
    $this->travelTo('2026-11-20 09:00:00');
    app(WorkingTimes::class)->set($this->employee, '2026-11-02', [480, 480, 480, 480, 480, 0, 0], $this->controller);
    $this->actingAs($this->employee)->post('/absences', ['type' => 'overtime', 'start_date' => '2026-11-05', 'end_date' => '2026-11-06', 'half_end' => true])->assertSessionHasNoErrors();
    AbsenceRequest::query()->sole()->update(['status' => 'approved']);
    $this->employee->forceFill(['deactivated_at' => '2026-11-04 12:00:00'])->save();
    // Three days nobody booked, and a day and a half taken off.
    expect(app(WorkingTimes::class)->year($this->employee->id, 2026)['balance'])->toBe(-3 * 480 - 720);
    // Who left can be chosen for the settlement, and the page says until when it counts.
    $this->actingAs($this->controller)->get("/absences/working-time?person={$this->employee->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('until', '2026-11-04')->where('people', fn ($people): bool => collect($people)->contains(fn (array $p): bool => $p['value'] === $this->employee->id && $p['text'] !== $this->employee->name)));
});

it('counts the time somebody was away the same after they come back (S-1782, review)', function () {
    $this->travelTo('2026-11-03 09:00:00');
    $times = app(WorkingTimes::class);
    $times->set($this->employee, '2026-11-02', [480, 480, 480, 480, 240, 0, 0], $this->controller);
    // Planned before the person left: more hours from December on.
    $times->set($this->employee, '2026-12-01', [600, 600, 600, 600, 600, 0, 0], $this->controller);
    foreach ([['vacation', '2026-11-10', '2026-11-11'], ['overtime', '2026-11-09', '2026-11-09']] as [$type, $from, $to]) {
        $this->actingAs($this->employee)->post('/absences', ['type' => $type, 'start_date' => $from, 'end_date' => $to])->assertSessionHasNoErrors();
    }
    AbsenceRequest::query()->update(['status' => 'approved']);
    $admin = timePerson('admin');
    $switch = function (string $what) use ($admin): void {
        auth()->logout();
        $this->flushSession()->actingAs($admin->fresh())->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post("/admin/users/{$this->employee->id}/{$what}")->assertRedirect();
    };
    $this->travelTo('2026-11-05 09:00:00');
    $switch('deactivate');
    expect($this->employee->fresh()->deactivated_at)->not->toBeNull();
    $this->travelTo('2027-02-01 09:00:00');
    $balance = fn (): int => app(WorkingTimes::class)->year($this->employee->id, 2027)['balance'];
    // 2 to 5 November, and the day off for overtime after that.
    expect($balance())->toBe(-5 * 480);
    $switch('reactivate');
    expect($this->employee->fresh()->deactivated_at)->toBeNull()->and($balance())->toBe(-5 * 480)
        // What was taken stays taken.
        ->and(AbsenceDay::query()->count())->toBe(3)->and(AbsenceRequest::query()->orderBy('start_date')->pluck('halves')->all())->toBe([2, 4]);
    // From the return on the hours count that were planned for this time.
    $this->travelTo('2027-02-03 09:00:00');
    expect($balance())->toBe(-5 * 480 - 2 * 600);
    // The same day back and forth leaves nothing behind.
    $switch('deactivate');
    $switch('reactivate');
    expect($balance())->toBe(-5 * 480 - 2 * 600)->and(AwayPeriod::query()->count())->toBe(1);
});

it('shows the hours of a department side by side, only to who manages absences', function () {
    $this->actingAs($this->controller)->put("/absences/working-time/{$this->employee->id}", ['valid_from' => '2026-11-02', 'minutes' => [480, 480, 480, 480, 240, 0, 0]])->assertSessionHasNoErrors();
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-02', 540, null);
    $left = timePerson('employee');
    $design = app(Departments::class)->save($this->controller, null, ['name' => 'Design', 'lead_id' => $this->employee->id, 'people' => [$this->employee->id, $left->id]])->id;
    $left->forceFill(['deactivated_at' => now()->subYear()])->save();
    app(TenantContext::class)->set($this->tenant);
    $alone = app(WorkingTimes::class)->year($this->employee->id, 2026);

    $shown = $this->get("/absences/working-time?department_id={$design}")->assertOk()->inertiaProps();
    $rows = collect($shown['department']['people'])->keyBy('id');
    expect($rows)->toHaveCount(2)->and($rows[$left->id]['active'])->toBeFalse()
        // The same as on the page of the person: one month, so its numbers are those of the year.
        ->and(array_diff_key($rows[$this->employee->id], ['id' => 1, 'name' => 1, 'active' => 1, 'until' => 1, 'since' => 1, 'before' => 1]))->toEqual(array_diff_key($alone['months'][0], ['month' => 1]))
        ->and($rows[$this->employee->id]['balance'])->toBe($alone['balance']);

    // The lead has no right by that.
    $own = $this->actingAs($this->employee)->get("/absences/working-time?department_id={$design}")->assertOk()->inertiaProps();
    expect($own['department'])->toBeNull()->and($own['people'])->toBe([])->and($own['person']['id'])->toBe($this->employee->id);
    expect($this->get('/absences/working-time')->assertOk()->inertiaProps('departments'))->toBe([]);

    $token = fn (User $user): string => app(ApiTokens::class)->create($user, 't', ['absences:read'], 30)['secret'];
    $all = $token(timePerson('admin'));
    app('auth')->forgetGuards();
    $this->withToken($all)->getJson("/api/v1/absences/working-time/department?department_id={$design}")->assertOk()->assertJsonCount(2, 'people')->assertJsonPath('pages', 1);
    $this->getJson('/api/v1/absences/working-time/department')->assertNotFound();
});

it('adds up in the hours of a department also when overtime comes from the years before (S-1855)', function () {
    app(WorkingTimes::class)->set($this->employee, '2025-12-01', [480, 480, 480, 480, 480, 0, 0], $this->controller);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2025-12-02', 600, null);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-02', 540, null);
    $without = timePerson('employee');
    $left = timePerson('employee');
    $design = app(Departments::class)->save($this->controller, null, ['name' => 'Design', 'lead_id' => null, 'people' => [$this->employee->id, $without->id, $left->id]])->id;
    $left->forceFill(['deactivated_at' => '2026-03-31 12:00:00'])->save();
    app(TenantContext::class)->set($this->tenant);

    $rows = collect($this->actingAs($this->controller)->get("/absences/working-time?department_id={$design}&year=2026")->assertOk()->inertiaProps('department.people'))->keyBy('id');
    $row = $rows[$this->employee->id];
    expect($row['before'])->not->toBe(0)->and($row['before'] + $row['worked'] + $row['absent'] + $row['adjusted'] - $row['target'])->toBe($row['balance'])
        ->and($row['since'])->toBe('2025-12-01')->and($row['until'])->toBeNull()
        // Nothing is counted for them, and the page can say so.
        ->and($rows[$without->id]['since'])->toBeNull()->and($rows[$left->id]['until'])->toBe('2026-03-31');
});

it('opens the working hours of everybody when the department is gone (review of 0.29, L7)', function () {
    $design = app(Departments::class)->save($this->controller, null, ['name' => 'Design', 'people' => [$this->employee->id]])->id;
    $this->actingAs($this->controller)->get("/absences/working-time?department_id={$design}&year=2026")->assertOk();
    app(Departments::class)->delete($this->controller, $design);
    expect($this->get("/absences/working-time?department_id={$design}&year=2025")->assertOk()->inertiaProps('department'))->toBeNull();
});
