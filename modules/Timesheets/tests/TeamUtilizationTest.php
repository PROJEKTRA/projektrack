<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Figures\SmallGroups;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Support\Facades\DB;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Domain\TeamUtilization;
use Modules\Timesheets\Domain\UtilizationTarget;
use Tests\Support\WebsiteExample;

/*
 * S-2036: utilization of teams over time. S-2037: who sees figures of single people.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->amra = WebsiteExample::person('admin', 'Amra');
    // Only these three work, and only in the week of 8.3.2027.
    foreach (User::query()->get() as $person) {
        $person->forceFill(['first_day' => '2027-03-08', 'last_day' => '2027-03-12'])->save();
    }
    $this->site->lejla->forceFill(['first_day' => '2020-01-01', 'last_day' => '2020-01-02'])->save();
    $this->team = tuDepartment('Consulting', $this->site->emir, $this->amra, $this->site->selma);
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['timesheets.view_utilization']);
    WebsiteExample::fresh();
});

function tuDepartment(string $name, User ...$people): Department
{
    return app(Departments::class)->save(test()->amra, null, ['name' => $name, 'lead_id' => null, 'people' => array_map(fn (User $person): string => $person->id, $people)]);
}

/** @return list<User> who are there in that week and booked nothing */
function tuPeople(int $count): array
{
    return array_map(function (int $i): User {
        $person = WebsiteExample::person('employee', "Person {$i}");
        $person->forceFill(['first_day' => '2027-03-08', 'last_day' => '2027-03-12'])->save();

        return $person;
    }, range(1, $count));
}

/** @return array<string, mixed> March of the row of a department, or of the company */
function tuMarch(?string $name, ?User $as = null): array
{
    WebsiteExample::fresh();
    $table = app(TeamUtilization::class)->of(($as ?? test()->amra)->fresh());
    $row = collect($table['rows'])->first(fn (array $row): bool => ($row['department']['name'] ?? null) === $name);

    return $row === null ? [] : collect($row['months'])->firstWhere('month', '2027-03');
}

function tuExample(): void
{
    $site = test()->site;
    $request = AbsenceRequest::query()->create(['user_id' => $site->emir->id, 'type' => 'vacation', 'start_date' => '2027-03-12', 'end_date' => '2027-03-12', 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'approved']);
    AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $site->emir->id, 'day' => '2027-03-12', 'halves' => 2]);
    foreach ([[$site->emir, [480, 480, 480]], [test()->amra, [480, 120]], [$site->selma, [480, 480, 240]]] as [$person, $days]) {
        foreach ($days as $i => $minutes) {
            $site->time($site->build, '2027-03-'.sprintf('%02d', 8 + $i), $minutes, person: $person);
        }
    }
}

it('divides the sums and never takes the average of the shares', function () {
    tuExample();
    expect(tuMarch('Consulting'))->toMatchArray(['state' => 'known', 'people' => 3, 'available_minutes' => 112 * 60, 'customer_minutes' => 54 * 60, 'utilization_percent' => 48])
        ->and(tuMarch(null))->toMatchArray(['utilization_percent' => 48])
        ->and(tuMarch('Consulting'))->not->toHaveKey('points');
});

it('says how far the target is, of the department or else of the company', function () {
    tuExample();
    app(TeamUtilization::class)->aim($this->amra, null, 40);
    expect(tuMarch('Consulting')['points'])->toBe(8);
    app(TeamUtilization::class)->aim($this->amra, $this->team->id, 60);
    expect(tuMarch('Consulting')['points'])->toBe(-12)->and(tuMarch(null)['points'])->toBe(8);
    app(TeamUtilization::class)->aim($this->amra, $this->team->id, null);
    expect(tuMarch('Consulting')['points'])->toBe(8)->and(UtilizationTarget::query()->count())->toBe(1);
});

it('hides too few people, and one more so that they cannot be worked out', function () {
    tuExample();
    $people = tuPeople(9);
    tuDepartment('Support', $people[0], $people[1]);
    tuDepartment('Sales', $people[2], $people[3], $people[4], $people[5]);
    expect(tuMarch('Support'))->toBe(['month' => '2027-03', 'state' => 'few'])
        // Three without a department and Consulting are the next smallest; one of them is enough.
        ->and(array_filter([tuMarch('Consulting')['state'], tuMarch('Sales')['state']], fn (string $state): bool => $state === 'known'))->not->toBe([])
        ->and(tuMarch(null)['state'])->toBe('known');
    // The rest of the company has nobody left to hide behind: then a department goes.
    foreach (array_slice($people, 6) as $person) {
        $person->forceFill(['first_day' => '2020-01-01', 'last_day' => '2020-01-02'])->save();
    }
    expect([tuMarch('Support')['state'], tuMarch('Consulting')['state'], tuMarch('Sales')['state'], tuMarch(null)['state']])->toBe(['few', 'few', 'known', 'known']);
});

it('knows which groups to hide', function (array $people, array $hidden, bool $all, int $least = 3) {
    $result = SmallGroups::hidden(array_map(fn (int|array $who): array => is_array($who) ? $who : array_map(fn (int $i): string => uniqid("{$i}-", true), $who === 0 ? [] : range(1, $who)), $people), $least);
    sort($result['groups']);
    expect($result)->toBe(['groups' => $hidden, 'all' => $all]);
})->with([
    'none is small' => [['a' => 3, 'b' => 4], [], false],
    'the next smallest goes too' => [['a' => 2, 'b' => 5, 'c' => 3], ['a', 'c'], false],
    'two small ones protect each other when they are enough together' => [['a' => 2, 'b' => 2, 'c' => 9], ['a', 'b'], false],
    'two single people are still too few' => [['a' => 1, 'b' => 1, 'c' => 9, 'd' => 8], ['a', 'b', 'd'], false],
    'nobody left to hide behind' => [['a' => 2], ['a'], true],
    'a group without anybody hides nothing' => [['a' => 0, 'b' => 3], [], false],
    'the same two people twice are two' => [['a' => ['x', 'y'], 'b' => ['x', 'y'], 'c' => ['x', 'y', 'z']], ['a', 'b', 'c'], false],
    'a higher number' => [['a' => 4, 'b' => 5, 'c' => 6], ['a', 'b'], false, 5],
    'never below three' => [['a' => 2, 'b' => 3], ['a', 'b'], false, 1],
]);

it('counts the open month up to today and says that it is open', function () {
    $this->travelTo('2027-04-14 09:00:00');
    foreach (tuPeople(4) as $person) {
        $person->forceFill(['first_day' => '2027-04-01', 'last_day' => null])->save();
    }
    app(WorkingTimes::class);
    WebsiteExample::fresh();
    $table = app(TeamUtilization::class)->of($this->amra->fresh());
    expect($table['months'])->toHaveCount(12)->and($table['months'][11])->toBe(['month' => '2027-04', 'open' => true, 'locked' => false])->and($table['months'][10]['open'])->toBeFalse()
        // Ten working days from 1.4. to 14.4., eight hours each, four people.
        ->and($table['rows'][0]['months'][11])->toMatchArray(['state' => 'known', 'available_minutes' => 4 * 10 * 480]);
});

it('counts what is not approved yet and names it apart; a locked month has none', function () {
    tuExample();
    $this->site->open($this->site->build, '2027-03-12', 480);
    expect(tuMarch('Consulting'))->toMatchArray(['customer_minutes' => 62 * 60, 'customer_open_minutes' => 480, 'open_minutes' => 480]);
});

it('is there for the right and for who leads a department, and for nobody else', function () {
    tuExample();
    $page = fn (User $user) => $this->actingAs($user->fresh())->get('/timesheets/utilization/teams');
    expect($page($this->amra)->assertOk()->inertiaProps('rows'))->toHaveCount(2);
    $page($this->site->selma)->assertForbidden();
    $this->team->forceFill(['lead_id' => $this->site->selma->id])->save();
    tuDepartment('Sales', ...tuPeople(4));
    expect(array_column(array_column($page($this->site->selma)->assertOk()->inertiaProps('rows'), 'department'), 'name'))->toBe(['Consulting']);
    WebsiteExample::api($this->amra, ['timesheets:read']);
    expect($this->getJson('/api/v1/timesheets/utilization/teams')->assertOk()->json('rows.1.months.11.utilization_percent'))->toBe(48);
    WebsiteExample::api($this->site->emir, ['timesheets:read']);
    $this->getJson('/api/v1/timesheets/utilization/teams')->assertForbidden();
    // No role has the right from the start.
    expect(DB::table('role_permissions')->where('permission_key', 'timesheets.view_utilization')->count())->toBe(1);
});

it('starts with teams: nobody sees the utilization of another person, whatever the rights', function () {
    tuExample();
    expect(app(PeoplePrivacy::class)->step())->toBe('teams')->and(app(PeoplePrivacy::class)->least())->toBe(3);
    $this->actingAs($this->amra->fresh())->get("/timesheets/utilization?user_id={$this->site->emir->id}")->assertNotFound();
    $rows = $this->get('/timesheets/utilization/teams')->assertOk()->inertiaProps('rows');
    expect(array_merge(...array_column($rows, 'people')))->toBe([])->and(json_encode($rows))->not->toContain('Emir');
});

it('writes down once a day who looked at a single person, and tells that person', function () {
    tuExample();
    $this->actingAs($this->amra->fresh())->put('/timesheets/privacy', ['step' => 'people', 'least' => 4])->assertSessionHasNoErrors();
    $look = fn () => $this->actingAs($this->amra->fresh())->get("/timesheets/utilization?user_id={$this->site->emir->id}");
    expect($look()->assertOk()->inertiaProps())->toMatchArray(['person' => ['id' => $this->site->emir->id, 'name' => 'Emir'], 'looks' => []])->and($look()->inertiaProps('share.customer_minutes'))->toBe(24 * 60);
    $look()->assertOk();
    $looks = fn (): int => AuditEntry::query()->where('action', 'timesheets.utilization.looked')->count();
    expect($looks())->toBe(1);
    expect($this->actingAs($this->site->emir->fresh())->get('/timesheets/utilization')->inertiaProps('looks'))->toBe([['name' => 'Amra', 'day' => now()->toDateString()]]);
    // The own page is no look, and without the right there is still nothing.
    $this->get("/timesheets/utilization?user_id={$this->amra->id}")->assertNotFound();
    // The next day, signed in again.
    $this->travel(1)->days();
    $this->flushSession();
    $look()->assertOk();
    expect($looks())->toBe(2);
    // With the least number of four, three people are too few.
    expect(tuMarch('Consulting')['state'])->toBe('few');
});

it('lets only who manages the settings change it, tells everybody once, and holds for this company alone', function () {
    $told = fn (): int => AppNotification::query()->where('type', 'timesheets.privacy_changed')->count();
    $this->actingAs($this->site->emir->fresh())->put('/timesheets/privacy', ['step' => 'people', 'least' => 3])->assertForbidden();
    expect($this->get('/timesheets/privacy')->assertOk()->inertiaProps())->toMatchArray(['step' => 'teams', 'least' => 3, 'canChange' => false]);
    $this->actingAs($this->amra->fresh())->put('/timesheets/privacy', ['step' => 'people', 'least' => 2])->assertSessionHasErrors('people_least');
    expect(app(PeoplePrivacy::class)->step())->toBe('teams')->and($told())->toBe(0);
    $this->put('/timesheets/privacy', ['step' => 'teams', 'least' => 5])->assertSessionHasNoErrors();
    expect($told())->toBe(0);
    WebsiteExample::api($this->amra, ['core:admin', 'timesheets:read']);
    $this->putJson('/api/v1/timesheets/privacy', ['step' => 'own', 'least' => 5])->assertOk()->assertExactJson(['step' => 'own', 'least' => 5]);
    expect($told())->toBe(User::query()->count());
    $this->putJson('/api/v1/timesheets/privacy', ['step' => 'own', 'least' => 6])->assertOk();
    expect($told())->toBe(User::query()->count());
    // Now there is nothing of teams for anybody.
    WebsiteExample::fresh();
    expect(app(TeamUtilization::class)->of($this->amra->fresh())['rows'])->toBe([]);
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(app(PeoplePrivacy::class)->step())->toBe('teams'));
});

it('takes a target only for a department of the company', function () {
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), fn (): string => Department::query()->create(['name' => 'Theirs'])->id);
    WebsiteExample::api($this->amra, ['core:admin']);
    $url = '/api/v1/timesheets/utilization/targets';
    $this->putJson($url, ['department_id' => $foreign, 'percent' => 60])->assertNotFound();
    $this->putJson($url, ['department_id' => $this->team->id, 'percent' => 101])->assertUnprocessable();
    $this->putJson($url, ['department_id' => $this->team->id, 'percent' => 60])->assertNoContent();
    expect(UtilizationTarget::query()->sole()->only(['scope', 'percent']))->toBe(['scope' => $this->team->id, 'percent' => 60]);
});
