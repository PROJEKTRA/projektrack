<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\LateBookings;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\SealCheck;
use Modules\Projects\Domain\StatusReport;
use Modules\Projects\Domain\StatusReports;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1848: time of a period that was changed after the period had ended.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    $this->tenant->update(['timezone' => 'Europe/Berlin']);
    app(TenantContext::class)->set($this->tenant);
    $this->travelTo('2026-06-28 10:00:00');
    [$this->boss, $this->emir] = array_map(function (string $role): User {
        $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'timezone' => 'Europe/Berlin']);
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

        return $user;
    }, ['admin', 'employee']);
    $this->company = Company::query()->create(['number' => 'C-1', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = lateProject('P-1');
    $this->package = latePackage('Build');
});

function lateProject(string $number): Project
{
    $project = Project::query()->create(['number' => $number, 'name' => $number, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => test()->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();

    return $project;
}

function latePackage(string $name, ?Project $project = null): WorkPackage
{
    return app(WorkBreakdown::class)->add($project ?? test()->project, ['name' => $name, 'billable' => true], null);
}

function lateBook(int $minutes, string $day = '2026-06-28', ?WorkPackage $package = null): ?TimeEntry
{
    return app(Timesheets::class)->book(test()->emir, ($package ?? test()->package)->id, $day, $minutes, 'Work');
}

/** @return array{late_entries: int, late_minutes: int, added_minutes: int, taken_minutes: int} of June, or up to another day */
function lateFigures(?Project $project = null, string $to = '2026-06-30'): array
{
    $up = app(LateBookings::class)->upTo(($project ?? test()->project)->id, $to, CarbonImmutable::parse($to, 'Europe/Berlin')->addDay()->startOfDay()->utc());

    return array_intersect_key($up, array_flip(['late_entries', 'late_minutes', 'added_minutes', 'taken_minutes']));
}

const LATE_NONE = ['late_entries' => 0, 'late_minutes' => 0, 'added_minutes' => 0, 'taken_minutes' => 0];

it('says how much was added to or taken from time of a period after it had ended', function () {
    lateBook(240);
    $this->travelTo('2026-07-03 09:00:00');
    lateBook(360);
    expect(lateFigures())->toEqual([...LATE_NONE, 'added_minutes' => 120]);
    // What counts is the difference to the end of the period, not the way there.
    lateBook(180);
    expect(lateFigures())->toEqual([...LATE_NONE, 'taken_minutes' => 60]);
    lateBook(240);
    expect(lateFigures())->toEqual(LATE_NONE);
    // Emptied: all of it is gone.
    lateBook(0);
    expect(lateFigures())->toEqual([...LATE_NONE, 'taken_minutes' => 240]);
});

it('keeps a change before the end of the period out, to the second and in the zone of the company', function (string $at, int $added) {
    lateBook(240);
    $this->travelTo($at);
    lateBook(300);
    expect(lateFigures()['added_minutes'])->toBe($added);
})->with(['last second' => ['2026-06-30 21:59:59', 0], 'first second after' => ['2026-06-30 22:00:00', 60]]);

it('counts for each period by its own end', function () {
    $this->travelTo('2026-06-10 18:00:00');
    lateBook(240, '2026-06-10');
    $this->travelTo('2026-06-20 09:00:00');
    lateBook(300, '2026-06-10');
    expect(lateFigures(to: '2026-06-15')['added_minutes'])->toBe(60)->and(lateFigures()['added_minutes'])->toBe(0)
        // A day after the period is none of its time.
        ->and(lateFigures(to: '2026-06-09'))->toEqual(LATE_NONE);
});

it('leaves an entry that was made late where it was: with the late entries, once', function () {
    $this->travelTo('2026-07-03 09:00:00');
    lateBook(60);
    lateBook(90);
    expect(lateFigures())->toEqual([...LATE_NONE, 'late_entries' => 1, 'late_minutes' => 90]);
    lateBook(0);
    expect(lateFigures())->toEqual(LATE_NONE);
});

it('shows time that moves as late out of the one and late into the other', function () {
    $other = lateProject('P-2');
    $there = latePackage('Test', $other);
    $here = latePackage('Test');
    $entry = lateBook(240);
    $this->travelTo('2026-07-03 09:00:00');
    $entry?->update(['work_package_id' => $here->id]);
    expect(lateFigures())->toEqual([...LATE_NONE, 'added_minutes' => 240, 'taken_minutes' => 240]);
    $entry?->update(['work_package_id' => $there->id, 'project_id' => $other->id]);
    expect(lateFigures())->toEqual([...LATE_NONE, 'taken_minutes' => 240])->and(lateFigures($other))->toEqual([...LATE_NONE, 'added_minutes' => 240]);
});

it('counts nothing when two entries of one cell become one, and what was late stays late', function () {
    lateBook(45);
    app(Timesheets::class)->submitWeek($this->emir, '2026-06-28');
    $handed = TimeEntry::query()->sole();
    // The second one still in June, a third in July.
    lateBook(30);
    $this->travelTo('2026-07-03 09:00:00');
    app(Timesheets::class)->reject($this->boss, [$handed->id], 'Please check');
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(75)->and(lateFigures())->toEqual(LATE_NONE);
    app(Timesheets::class)->submitWeek($this->emir, '2026-06-28');
    lateBook(20);
    app(Timesheets::class)->reject($this->boss, [TimeEntry::query()->where('duration_minutes', 75)->sole()->id], 'Again');
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(95)->and(lateFigures())->toEqual([...LATE_NONE, 'added_minutes' => 20]);
});

it('counts an approved correction as an entry made late, with its sign', function () {
    lateBook(240);
    app(Timesheets::class)->submitWeek($this->emir, '2026-06-28');
    $entry = TimeEntry::query()->sole();
    app(Timesheets::class)->approve($this->boss, [$entry->id]);
    $this->travelTo('2026-07-03 09:00:00');
    app(Timesheets::class)->correct($this->boss, $entry->refresh(), 180, 'Break');
    expect(lateFigures())->toEqual([...LATE_NONE, 'late_entries' => 1, 'late_minutes' => -60]);
});

it('keeps nobody and no text in what it notes', function () {
    lateBook(240);
    $this->travelTo('2026-07-03 09:00:00');
    lateBook(300);
    $row = (array) DB::table('time_entry_changes')->sole();
    expect(json_encode($row))->not->toContain($this->emir->id)->not->toContain('Work')->and($row['minutes'])->toBe(60);
});

it('shows it on the draft, from which day changes are known, and never on an approved report', function () {
    lateBook(240);
    // As after the update: changes are noted from 2 July on.
    DB::table('time_entry_changes')->insert(['id' => (string) Str::ulid(), 'tenant_id' => $this->tenant->id, 'project_id' => null, 'cell' => '', 'work_date' => '2026-07-02', 'minutes' => 0, 'entered_at' => '2026-07-02 08:00:00', 'changed_at' => '2026-07-02 08:00:00']);
    $this->travelTo('2026-07-03 09:00:00');
    lateBook(360);
    $url = "/projects/{$this->project->id}/status-reports";
    $this->actingAs($this->boss)->post($url, ['period_from' => '2026-06-01', 'period_to' => '2026-06-30', 'health' => 'green', 'highlights' => 'x'])->assertSessionHasNoErrors()->assertRedirect();
    $figures = fn (): array => $this->get($url)->assertOk()->inertiaProps('reports.0.figures');
    expect($figures())->toMatchArray(['late_entries' => 0, 'late_added_minutes' => 120, 'late_taken_minutes' => 0, 'late_known_from' => '2026-07-02']);
    app(TenantContext::class)->set($this->tenant);
    $report = StatusReport::query()->sole();
    $this->post("{$url}/{$report->id}/approve")->assertSessionHasNoErrors();
    expect(array_filter(array_keys($figures()), fn (string $k): bool => str_starts_with($k, 'late_')))->toBe([]);
    app(TenantContext::class)->set($this->tenant);
    // A period that ended after changes are noted says nothing about it.
    $this->travelTo('2026-08-03 09:00:00');
    $this->flushSession();
    $this->actingAs($this->boss)->post($url, ['period_from' => '2026-07-01', 'period_to' => '2026-07-31', 'health' => 'green', 'highlights' => 'x'])->assertSessionHasNoErrors();
    expect($figures())->toMatchArray(['late_known_from' => null, 'late_added_minutes' => 0]);
});

it('keeps the first of two entries that are sent back together, so only the later one is late (review of S-1848)', function () {
    lateBook(45);
    app(Timesheets::class)->submitWeek($this->emir, '2026-06-28');
    $this->travelTo('2026-07-03 09:00:00');
    lateBook(20);
    app(Timesheets::class)->submitWeek($this->emir, '2026-06-28');
    app(Timesheets::class)->reject($this->boss, TimeEntry::query()->pluck('id')->all(), 'Please check');
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(65)->and(lateFigures())->toEqual([...LATE_NONE, 'added_minutes' => 20]);
});

it('counts nothing when time without a job joins the time of the main job', function () {
    lateBook(30);
    app(Timesheets::class)->submitWeek($this->emir, '2026-06-28');
    $handed = TimeEntry::query()->sole();
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    $job = JobRole::query()->create(['name' => 'Consultant']);
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->emir->id, 'job_role_id' => $job->id]);
    $second = TimeEntry::query()->create([...$handed->only(['user_id', 'project_id', 'work_package_id', 'contract_id', 'billable', 'billable_minutes', 'rounding_minutes', 'minimum_minutes']), 'work_date' => '2026-06-28', 'duration_minutes' => 60, 'status' => 'submitted', 'job_role_id' => $job->id]);
    $this->travelTo('2026-07-03 09:00:00');
    app(Timesheets::class)->reject($this->boss, [$handed->id], 'Please check');
    app(Timesheets::class)->reject($this->boss, [$second->id], 'Please check');
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(90)->and(lateFigures())->toEqual(LATE_NONE);
});

/*
 * S-2041: only what changed in the end is named. The period ends on 31.3.2027; 3:00 hours of 10.3. were entered in it.
 */
function lateMarch(): array
{
    return lateFigures(to: '2027-03-31');
}

/** The first job role in the project; from here on time without a job counts for it. */
function lateFirstJob(): JobRole
{
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    $job = JobRole::query()->create(['name' => 'Consultant']);
    ProjectJobRole::query()->create(['project_id' => test()->project->id, 'user_id' => test()->emir->id, 'job_role_id' => $job->id]);

    return $job;
}

it('S-2041 names nothing when an entry was emptied and entered again, and only the difference when it is another number', function (int $again, array $rest) {
    $this->travelTo('2027-03-10 17:00:00');
    lateBook(180, '2027-03-10');
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(0, '2027-03-10');
    expect(lateMarch())->toEqual([...LATE_NONE, 'taken_minutes' => 180]);
    lateBook($again, '2027-03-10');
    expect(lateMarch())->toEqual([...LATE_NONE, ...$rest]);
})->with(['3:00 again' => [180, []], '4:00 instead' => [240, ['added_minutes' => 60]], '2:30 instead' => [150, ['taken_minutes' => 30]]]);

it('S-2041 leaves the job role out: a change and its reversal cancel out over the first job role', function () {
    $this->travelTo('2027-03-10 17:00:00');
    lateBook(180, '2027-03-10');
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(240, '2027-03-10');
    expect(lateMarch())->toEqual([...LATE_NONE, 'added_minutes' => 60]);
    $this->travelTo('2027-04-06 09:00:00');
    lateFirstJob();
    $this->travelTo('2027-04-07 09:00:00');
    TimeEntry::query()->sole()->update(['duration_minutes' => 180]);
    expect(lateMarch())->toEqual(LATE_NONE);
});

it('S-2041 names both packages when time is entered in another one, and never sums up over days or people', function () {
    $build = latePackage('Test');
    $this->travelTo('2027-03-11 17:00:00');
    lateBook(180, '2027-03-10');
    lateBook(120, '2027-03-11');
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(0, '2027-03-10');
    lateBook(180, '2027-03-10', $build);
    // 3:00 away from the one, a new entry of 3:00 in the other: the project has 5:00 as before.
    expect(lateMarch())->toEqual([...LATE_NONE, 'late_entries' => 1, 'late_minutes' => 180, 'taken_minutes' => 180])
        ->and(app(LateBookings::class)->upTo($this->project->id, '2027-03-31', CarbonImmutable::parse('2027-04-01', 'Europe/Berlin')->utc())['booked_minutes'])->toBe(300);
    // An hour more on one day is not an hour less on the other.
    lateBook(0, '2027-03-10', $build);
    lateBook(180, '2027-03-10');
    lateBook(60, '2027-03-11');
    expect(lateMarch())->toEqual([...LATE_NONE, 'taken_minutes' => 60]);
    lateBook(240, '2027-03-10');
    expect(lateMarch())->toEqual([...LATE_NONE, 'added_minutes' => 60, 'taken_minutes' => 60]);
});

it('S-2041 adds up late entries themselves: one that a correction took back whole is none', function () {
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(60, '2027-03-10');
    expect(lateMarch())->toEqual([...LATE_NONE, 'late_entries' => 1, 'late_minutes' => 60]);
    app(Timesheets::class)->submitWeek($this->emir, '2027-03-10');
    $entry = TimeEntry::query()->sole();
    app(Timesheets::class)->approve($this->boss, [$entry->id]);
    app(Timesheets::class)->correct($this->boss, $entry->refresh(), 0, 'Mistake');
    expect(TimeEntry::query()->count())->toBe(2)->and(lateMarch())->toEqual(LATE_NONE);
});

it('S-2041 still cancels out what was noted before the update, whose notes know the job role only in the hash', function () {
    $this->travelTo('2027-03-10 17:00:00');
    lateBook(180, '2027-03-10');
    lateBook(120, '2027-03-09');
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(240, '2027-03-10');
    lateBook(0, '2027-03-09');
    // As the version before wrote them.
    DB::table('time_entry_changes')->update(['place' => null]);
    expect(lateMarch())->toEqual([...LATE_NONE, 'added_minutes' => 60, 'taken_minutes' => 120]);
    lateBook(180, '2027-03-10');
    lateBook(120, '2027-03-09');
    expect(lateMarch())->toEqual(LATE_NONE);
});

it('S-2041 leaves a sealed report as it was, and its seal holds', function () {
    $this->travelTo('2027-03-10 17:00:00');
    lateBook(180, '2027-03-10');
    $this->travelTo('2027-04-02 09:00:00');
    $url = "/projects/{$this->project->id}/status-reports";
    $this->actingAs($this->boss)->post($url, ['period_from' => '2027-03-01', 'period_to' => '2027-03-31', 'health' => 'green', 'highlights' => 'x'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = StatusReport::query()->sole();
    $this->post("{$url}/{$report->id}/approve")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $sealed = $report->refresh()->getRawOriginal();
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(0, '2027-03-10');
    lateBook(240, '2027-03-10');
    expect($report->refresh()->getRawOriginal())->toEqual($sealed);
    expect(app(StatusReports::class)->check($report->refresh()))->toBe(SealCheck::Intact);
});

it('S-2041 reads nothing of another company', function () {
    $this->travelTo('2027-03-10 17:00:00');
    lateBook(180, '2027-03-10');
    $this->travelTo('2027-04-05 09:00:00');
    lateBook(300, '2027-03-10');
    lateBook(60, '2027-03-11');
    expect(lateMarch())->toEqual(['late_entries' => 1, 'late_minutes' => 60, 'added_minutes' => 120, 'taken_minutes' => 0]);
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(lateMarch())->toEqual(LATE_NONE));
});
