<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\ProjectMemberships;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\AccountRecords;
use App\Settings\Settings;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\AwayPeriod;
use Modules\Absences\Domain\TeamCalendar;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Utilization;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Sprint;

/*
 * S-2034: one way to count the hours to work.
 */

beforeEach(function () {
    foreach (['absences', 'timesheets', 'work'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2027-03-31 09:00:00');
    foreach (['emir' => 'employee', 'selma' => 'employee', 'amra' => 'admin'] as $name => $role) {
        $this->{$name} = User::factory()->withTwoFactor()->create(['name' => ucfirst($name), 'locale' => 'en', 'created_at' => '2026-01-01 08:00:00']);
        app(RoleManager::class)->assign($this->{$name}, Role::query()->where('key', $role)->firstOrFail());
    }
    app(Settings::class)->save('absences', ['region' => 'none', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], $this->amra);
    $this->week = fn (string $from, string $to, ?User $of = null): ?array => app(TeamHours::class)->between([($of ?? $this->emir)->id], $from, $to);
    $this->off = function (string $day, int $halves = 2, ?int $minutes = null, string $type = 'vacation'): void {
        $request = AbsenceRequest::query()->create(['user_id' => $this->emir->id, 'type' => $type, 'start_date' => $day, 'end_date' => $day, 'half_start' => $halves === 1, 'half_end' => false, 'halves' => $halves, 'minutes' => $minutes, 'status' => 'approved']);
        AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $this->emir->id, 'day' => $day, 'halves' => $halves, 'minutes' => $minutes, 'day_minutes' => $minutes === null ? null : 480]);
    };
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->website = Project::query()->create(['number' => 'P-00001', 'name' => 'Website', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
    $this->join = fn (User $user, ?string $joined = null, ?string $left = null, string $role = 'project_member') => ProjectMember::query()->create(['project_id' => $this->website->id, 'user_id' => $user->id, 'joined_on' => $joined, 'left_on' => $left, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
});

it('says the same in the team calendar and in a sprint', function () {
    app(WorkingTimes::class)->set($this->emir, '2027-01-01', [480, 480, 480, 480, 480, 0, 0], $this->amra);
    ($this->off)('2027-03-09');
    ($this->join)($this->emir);
    Sprint::query()->create(['project_id' => $this->website->id, 'name' => 'Sprint 1', 'state' => 'planned', 'start_date' => '2027-03-08', 'end_date' => '2027-03-14']);

    expect(($this->week)('2027-03-08', '2027-03-14'))->toBe(['full' => 2400, 'free' => 1920])
        ->and(app(IssueReader::class)->backlog($this->website->id, $this->amra)['sprints'][0]['hours'])->toBe(['full' => 2400, 'free' => 1920]);
    // March has 23 days from Monday to Friday, one of them off.
    $calendar = app(TeamCalendar::class)->month($this->amra, '2027-03');
    expect(array_column($calendar['people'], 'hours', 'name')['Emir'])->toBe(['full' => 23 * 480, 'free' => 22 * 480, 'assumed' => false]);
    // Selma hears that he is absent, never how many hours are left: with work from home they would all stay.
    $seen = app(TeamCalendar::class)->month($this->emir, '2027-03');
    expect(array_column($seen['people'], 'hours', 'name'))->toHaveKeys(['Emir'])->not->toHaveKeys(['Selma', 'Amra']);
});

it('has hours from the first day on', function () {
    $this->emir->forceFill(['first_day' => '2027-03-10'])->save();
    expect(($this->week)('2027-03-08', '2027-03-14'))->toBe(['full' => 1440, 'free' => 1440])
        ->and(($this->week)('2027-02-22', '2027-03-07'))->toBe(['full' => 0, 'free' => 0]);
});

it('has none after the last day, although the account is open', function () {
    $this->emir->forceFill(['last_day' => '2027-06-30'])->save();
    expect(($this->week)('2027-06-28', '2027-07-04'))->toBe(['full' => 1440, 'free' => 1440])
        ->and(($this->week)('2027-07-01', '2027-07-31'))->toBe(['full' => 0, 'free' => 0]);
});

it('has none after the account was closed and while somebody was away', function () {
    $this->emir->forceFill(['deactivated_at' => '2027-03-24 10:00:00', 'last_day' => '2027-12-31'])->save();
    expect(($this->week)('2027-03-22', '2027-03-28'))->toBe(['full' => 1440, 'free' => 1440]);
    AwayPeriod::query()->create(['user_id' => $this->selma->id, 'first_day' => '2027-03-09', 'last_day' => '2027-03-10']);
    expect(($this->week)('2027-03-08', '2027-03-14', $this->selma))->toBe(['full' => 1440, 'free' => 1440]);
});

it('takes eight hours where nothing is set and says so, and leaves the overtime at 0', function () {
    $days = app(TeamHours::class)->days([$this->selma->id], '2027-03-05', '2027-03-08');
    expect($days)->toBe([$this->selma->id => ['2027-03-05' => ['full' => 480, 'free' => 480, 'assumed' => true], '2027-03-08' => ['full' => 480, 'free' => 480, 'assumed' => true]]])
        ->and(app(WorkingTimes::class)->year($this->selma->id, 2027))->toBe(['since' => null, 'before' => 0, 'balance' => 0, 'months' => []]);
});

it('counts the days in a project, also of who left it', function () {
    ($this->join)($this->emir, null, '2027-03-31');
    // Two places in one project count once.
    ($this->join)($this->emir, '2027-03-29', '2027-03-30', 'project_lead');
    ($this->join)($this->selma, '2027-04-05');
    $team = fn (string $from, string $to): array => app(ProjectMemberships::class)->membersBetween([$this->website->id], $from, $to);
    expect(array_keys($team('2027-03-01', '2027-03-31')))->toBe([$this->emir->id])
        ->and(array_keys($team('2027-04-01', '2027-04-30')))->toBe([$this->selma->id])
        // From 29.3. to 11.4.: three days of Emir, five of Selma.
        ->and(app(TeamHours::class)->between([$this->emir->id, $this->selma->id], '2027-03-29', '2027-04-11', $team('2027-03-29', '2027-04-11')))->toBe(['full' => 8 * 480, 'free' => 8 * 480]);
    $this->travelTo('2027-05-03 09:00:00');
    $people = fn (string $month): array => array_column(app(TeamCalendar::class)->month($this->amra, $month, 1, $this->website->id)['people'], 'name');
    expect($people('2027-03'))->toBe(['Emir'])->and($people('2027-04'))->toBe(['Selma']);
    $april = app(TeamCalendar::class)->month($this->amra, '2027-04', 1, $this->website->id)['days'];
    expect(array_column($april, 'planned', 'date'))->toMatchArray(['2027-04-02' => 0, '2027-04-05' => 2]);
});

it('counts half a day off after a change to 20 hours a week', function () {
    app(WorkingTimes::class)->set($this->emir, '2027-01-01', [480, 480, 480, 480, 480, 0, 0], $this->amra);
    app(WorkingTimes::class)->set($this->emir, '2027-03-15', [240, 240, 240, 240, 240, 0, 0], $this->amra);
    ($this->off)('2027-03-16', 1);
    expect(($this->week)('2027-03-08', '2027-03-14'))->toBe(['full' => 2400, 'free' => 2400])
        ->and(($this->week)('2027-03-15', '2027-03-21'))->toBe(['full' => 1200, 'free' => 1080]);
});

it('counts public holidays, days of the company, work from home and the changes of the clocks', function () {
    app(Settings::class)->save('absences', ['region' => 'ba_fbih', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => true], $this->amra);
    // Both nights with a change of the clock are before a Sunday; an absence of two hours lies on one.
    app(WorkingTimes::class)->set($this->emir, '2027-01-01', [0, 0, 0, 0, 480, 0, 360], $this->amra);
    ($this->off)('2027-03-28', 0, 120);
    ($this->off)('2027-10-29', 2, null, 'mobile');
    expect(($this->week)('2027-03-26', '2027-03-28'))->toBe(['full' => 840, 'free' => 720])
        ->and(($this->week)('2027-10-29', '2027-10-31'))->toBe(['full' => 840, 'free' => 840])
        // 1 January 2027 is a Friday and a holiday; so are the 1st of March and the 29th of February a day like any other.
        ->and(($this->week)('2027-01-01', '2027-01-03'))->toBe(['full' => 360, 'free' => 360])
        ->and(($this->week)('2028-02-28', '2028-03-01', $this->selma))->toBe(['full' => 960, 'free' => 960]);
});

it('knows nothing while absences are switched off, and nobody of another company', function () {
    expect(app(TeamHours::class)->days(['01arz3ndektsv4rrffq69g5fav'], '2027-03-01', '2027-03-31'))->toBe([]);
    app(TenantModules::class)->disable('absences');
    expect(($this->week)('2027-03-08', '2027-03-14'))->toBeNull()->and(app(TeamHours::class)->days([$this->emir->id], '2027-03-08', '2027-03-14'))->toBeNull();
});

it('lets who manages people enter both days, with an entry in the audit log', function () {
    $url = "/admin/users/{$this->emir->id}/days";
    $this->actingAs($this->selma)->put($url, ['first_day' => '2027-03-10'])->assertForbidden();
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->put($url, ['first_day' => '2027-03-10', 'last_day' => '2027-03-09'])->assertSessionHasErrors(['last_day' => 'The last day is before the first one.']);
    $this->put($url, ['first_day' => '2027-03-10', 'last_day' => '2027-06-30'])->assertSessionHasNoErrors();
    expect($this->emir->refresh()->only(['first_day', 'last_day']))->toEqual(['first_day' => now()->parse('2027-03-10'), 'last_day' => now()->parse('2027-06-30')])
        ->and(AuditEntry::query()->where('action', 'users.updated')->sole()->contextData())->toEqual(['fields' => ['first_day', 'last_day']]);
    // One of them alone is held against the other.
    $this->put($url, ['last_day' => '2027-03-01'])->assertSessionHasErrors('last_day');
    $this->put($url, ['last_day' => ''])->assertSessionHasNoErrors();
    expect($this->emir->refresh()->last_day)->toBeNull();
    $this->put('/admin/users/01arz3ndektsv4rrffq69g5fav/days', ['first_day' => '2027-03-10'])->assertNotFound();
    // In the export of the person, and nowhere for people without the right.
    expect(app(AccountRecords::class)->export($this->emir)['account'][0])->toMatchArray(['first_day' => '2027-03-10', 'last_day' => null]);
    $this->actingAs($this->emir)->get('/profile')->assertDontSee('2027-03-10');
    $this->actingAs($this->selma)->get('/absences/team?month=2027-03')->assertOk()->assertDontSee('first_day');
});

it('does the same over the API', function () {
    $this->withToken(app(ApiTokens::class)->create($this->amra, 'people', ['core:people'], 30)['secret']);
    $this->patchJson("/api/v1/users/{$this->emir->id}", ['first_day' => '2027-03-10'])->assertOk()->assertJsonPath('first_day', '2027-03-10')->assertJsonPath('last_day', null);
    $this->patchJson("/api/v1/users/{$this->emir->id}", ['last_day' => '2027-03-01'])->assertUnprocessable()->assertJsonValidationErrors('last_day');
    $this->getJson("/api/v1/users/{$this->emir->id}")->assertJsonPath('first_day', '2027-03-10');
});

it('begins without a first day at the account, a working time or the first time booked, whichever is earliest', function () {
    $january = fn (User $of): ?array => ($this->week)('2027-01-04', '2027-01-10', $of);
    $new = User::factory()->withTwoFactor()->create(['name' => 'Tarik']);
    $new->forceFill(['created_at' => '2027-06-01 08:00:00'])->save();
    expect($january($new))->toBe(['full' => 0, 'free' => 0])->and(($this->week)('2027-05-31', '2027-06-06', $new))->toBe(['full' => 4 * 480, 'free' => 4 * 480]);
    // Time brought in from before the account.
    $package = WorkPackage::query()->create(['project_id' => $this->website->id, 'name' => 'Design', 'wbs_code' => '1', 'path' => '1', 'sort_order' => 1, 'status' => 'open', 'billable' => true]);
    TimeEntry::query()->create(['user_id' => $new->id, 'project_id' => $this->website->id, 'work_package_id' => $package->id, 'work_date' => '2027-01-06', 'duration_minutes' => 60, 'billable_minutes' => 60, 'status' => 'draft']);
    expect($january($new))->toBe(['full' => 3 * 480, 'free' => 3 * 480]);
    // A working time that began before that.
    app(WorkingTimes::class)->set($new, '2027-01-05', [240, 240, 240, 240, 240, 0, 0], $this->amra);
    expect($january($new))->toBe(['full' => 4 * 240, 'free' => 4 * 240]);
    // A first day that is known counts alone.
    $new->forceFill(['first_day' => '2027-01-07'])->save();
    expect($january($new))->toBe(['full' => 2 * 240, 'free' => 2 * 240]);
});

it('does not tell colleagues that somebody leaves, not even by a number', function () {
    foreach ([$this->emir, $this->selma] as $person) {
        ($this->join)($person);
    }
    Sprint::query()->create(['project_id' => $this->website->id, 'name' => 'Sprint 1', 'state' => 'planned', 'start_date' => '2027-06-28', 'end_date' => '2027-07-04']);
    $sees = function (User $viewer): array {
        $days = collect(app(TeamCalendar::class)->month($viewer->fresh(), '2027-07', projectId: $this->website->id)['days'])->pluck('planned', 'date');

        return [$days['2027-07-01'], app(IssueReader::class)->backlog($this->website->id, $viewer->fresh())['sprints'][0]['hours']['full']];
    };
    $before = $sees($this->selma);
    $this->emir->forceFill(['last_day' => '2027-06-30'])->save();
    expect($before)->toBe([4, 2 * 5 * 480])->and($sees($this->selma))->toBe($before)
        // Emir himself and who manages people count without him from then on.
        ->and($sees($this->emir))->toBe([2, 8 * 480])->and($sees($this->amra))->toBe([2, 8 * 480]);
    // Once it is over everybody may know it.
    $this->travelTo('2027-07-01 09:00:00');
    expect($sees($this->selma))->toBe([2, 8 * 480]);
});

it('ends with the last day a date can hold instead of counting on for ever', function () {
    expect(WorkCalendar::dates('9999-12-30', '9999-12-31'))->toBe(['9999-12-30', '9999-12-31'])
        ->and(app(Utilization::class)->of([$this->emir->id], '9999-12-30', '9999-12-31'))->toHaveKey($this->emir->id);
});
