<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Figures\SmallGroups;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Privacy\PeopleData;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Domain\PersonalTime;
use Modules\Timesheets\Domain\PrivacyOfPeople;
use Modules\Timesheets\Domain\TeamUtilization;
use Modules\Timesheets\Domain\TimeEntry;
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
    app(Settings::class)->save('timesheets', ['people_figures' => 'teams'], $this->amra, only: true);
    $this->team = tuDepartment('Consulting', $this->site->emir, $this->amra, $this->site->selma);
    // Lejla looks and is in no department; whoever looks does not count.
    foreach (['admin', 'controller'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['timesheets.view_utilization']);
    }
    WebsiteExample::fresh();
});

function tuDepartment(string $name, User ...$people): Department
{
    return app(Departments::class)->save(test()->amra, null, ['name' => $name, 'lead_id' => null, 'people' => array_map(fn (User $person): string => $person->id, $people)]);
}

/** @return list<User> who are there in that week and booked an hour for customers */
function tuPeople(int $count, int $minutes = 60): array
{
    return array_map(function (int $i) use ($minutes): User {
        $person = WebsiteExample::person('employee', "Person {$i}");
        $person->forceFill(['first_day' => '2027-03-08', 'last_day' => '2027-03-12'])->save();
        if ($minutes > 0) {
            test()->site->time(test()->site->build, '2027-03-08', $minutes, person: $person);
        }

        return $person;
    }, range(1, $count));
}

/** The departments are as they are for years, not since today. */
function tuSince(): void
{
    DB::table('department_stays')->update(['valid_from' => '2020-01-01']);
}

/** The person has just confirmed the password. */
function tuConfirmed(): array
{
    return ['auth.password_confirmed_at' => now()->getTimestamp()];
}

/** @return array<string, mixed> a month of the row of a department, or of the company, once March is over */
function tuMarch(?string $name, ?User $as = null, string $month = '2027-03'): array
{
    if (now()->toDateString() < '2027-04-01') {
        test()->travelTo('2027-04-01 09:00:00');
    }
    WebsiteExample::fresh();
    $table = app(TeamUtilization::class)->of(($as ?? test()->site->lejla)->fresh());
    $row = collect($table['rows'])->first(fn (array $row): bool => ($row['department']['name'] ?? null) === $name);

    return $row === null ? [] : collect($row['months'])->firstWhere('month', $month);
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
    expect(tuMarch('Consulting'))->toBe(['month' => '2027-03', 'state' => 'known', 'utilization_percent' => 48, 'open_percent' => null])
        ->and(tuMarch(null))->toMatchArray(['utilization_percent' => 48]);
});

it('counts no hours and tells nothing to an account of a customer or of a program, also one that was a person before', function () {
    tuExample();
    [$program, $customer] = tuPeople(2, 2_000);
    $program->forceFill(['user_type' => UserType::Service])->save();
    $customer->forceFill(['user_type' => UserType::Portal])->save();
    expect(tuMarch(null))->toMatchArray(['utilization_percent' => 48]);
    $this->actingAs($this->amra->fresh())->withSession(tuConfirmed())->put('/timesheets/privacy', ['step' => 'people', 'least' => 4])->assertSessionHasNoErrors();
    $told = AppNotification::query()->where('type', 'timesheets.privacy_changed')->pluck('user_id')->all();
    expect($told)->toContain($this->site->emir->id)->not->toContain($program->id)->not->toContain($customer->id);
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
        TimeEntry::query()->where('user_id', $person->id)->toBase()->update(['duration_minutes' => 0, 'billable_minutes' => 0]);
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
    'a group in which nobody has anything tells it of each of them' => [['a' => 0, 'b' => 3, 'c' => 4], ['a', 'b'], false],
    'the same two people twice are two' => [['a' => ['x', 'y'], 'b' => ['x', 'y'], 'c' => ['x', 'y', 'z']], ['a', 'b', 'c'], false],
    'a higher number' => [['a' => 4, 'b' => 5, 'c' => 6], ['a', 'b'], false, 5],
    'never below three' => [['a' => 2, 'b' => 3], ['a', 'b'], false, 1],
]);

it('shows whole months only, the last one that is over', function () {
    tuExample();
    WebsiteExample::fresh();
    $table = fn (): array => app(TeamUtilization::class)->of($this->site->lejla->fresh());
    // On 31 March in Sarajevo March is not over.
    expect(array_column($table()['months'], 'month'))->toHaveCount(12)->toContain('2027-02')->not->toContain('2027-03');
    $this->travelTo('2027-03-31 22:30:00');
    expect($table()['months'][11])->toBe(['month' => '2027-03', 'locked' => false])->and($table()['rows'][0]['months'][11]['utilization_percent'])->toBe(48);
});

it('hides the hours of the one person who works for customers, whoever else is there', function () {
    $this->site->time($this->site->build, '2027-03-08', 480);
    expect(tuMarch('Consulting')['state'])->toBe('few')->and(tuMarch(null)['state'])->toBe('few');
    // The company may be said, but not so that Consulting is what is left of it.
    tuDepartment('Sales', ...tuPeople(4));
    tuDepartment('Support', ...array_map(function (int $i): User {
        $person = WebsiteExample::person('employee', "Support {$i}");
        $this->site->time($this->site->build, '2027-03-09', 60, person: $person);

        return $person;
    }, range(1, 5)));
    tuSince();
    expect([tuMarch('Consulting')['state'], tuMarch('Sales')['state'], tuMarch('Support')['state'], tuMarch(null)['state']])->toBe(['few', 'few', 'known', 'known']);
});

it('does not count who looks: three people with the head among them are two', function () {
    tuExample();
    $this->team->forceFill(['lead_id' => $this->site->selma->id])->save();
    expect(tuMarch('Consulting', $this->site->selma)['state'])->toBe('few')->and(tuMarch('Consulting')['state'])->toBe('known');
});

it('keeps the past of a team when people without a first day come later', function () {
    $this->travelTo('2027-06-02 09:00:00');
    foreach ([$this->site->emir, $this->amra, $this->site->selma] as $person) {
        $person->forceFill(['first_day' => '2026-01-01', 'last_day' => null])->save();
        // February has 160:00 hours, 120:00 of them for customers.
        foreach (range(1, 15) as $day) {
            $this->site->time($this->site->build, '2027-02-'.sprintf('%02d', $day), 480, person: $person);
        }
    }
    $new = array_map(function (int $i): User {
        $person = WebsiteExample::person('employee', "Person {$i}");
        $person->forceFill(['created_at' => '2027-06-01 08:00:00'])->save();

        return $person;
    }, [1, 2, 3]);
    app(Departments::class)->save($this->amra, $this->team->id, ['name' => 'Consulting', 'lead_id' => null, 'people' => array_map(fn (User $p): string => $p->id, [$this->site->emir, $this->amra, $this->site->selma, ...$new])]);
    tuSince();
    expect(tuMarch('Consulting', month: '2027-02')['utilization_percent'])->toBe(75)->and(tuMarch(null, month: '2027-02')['utilization_percent'])->toBe(75);
});

it('counts what is not approved yet, and names it apart only when enough people have some', function () {
    tuExample();
    $this->site->open($this->site->build, '2027-03-12', 480);
    // 62:00 of 112:00. Only Emir has hours that are not approved, so nothing is said of them.
    expect(tuMarch('Consulting'))->toBe(['month' => '2027-03', 'state' => 'known', 'utilization_percent' => 55, 'open_percent' => null]);
    foreach ([$this->amra, $this->site->selma] as $person) {
        $this->site->open($this->site->build, '2027-03-12', 120, $person);
    }
    // 66:00 and 12:00 of 112:00.
    expect(tuMarch('Consulting'))->toMatchArray(['utilization_percent' => 59, 'open_percent' => 11]);
});

it('is there for the right and for who leads a department, and for nobody else', function () {
    tuExample();
    $page = fn (User $user) => $this->actingAs($user->fresh())->get('/timesheets/utilization/teams');
    $this->travelTo('2027-04-01 09:00:00');
    expect($page($this->amra)->assertOk()->inertiaProps('rows'))->toHaveCount(2);
    $page($this->site->selma)->assertForbidden();
    $this->team->forceFill(['lead_id' => $this->site->selma->id])->save();
    tuDepartment('Sales', ...tuPeople(4));
    expect(array_column(array_column($page($this->site->selma)->assertOk()->inertiaProps('rows'), 'department'), 'name'))->toBe(['Consulting']);
    WebsiteExample::api($this->site->lejla, ['timesheets:read']);
    expect($this->getJson('/api/v1/timesheets/utilization/teams')->assertOk()->json('rows.1.months.11.utilization_percent'))->toBe(48);
    WebsiteExample::api($this->site->emir, ['timesheets:read']);
    $this->getJson('/api/v1/timesheets/utilization/teams')->assertForbidden();
    // No role has the right from the start.
    expect(DB::table('role_permissions')->where('permission_key', 'timesheets.view_utilization')->count())->toBe(2);
});

it('starts with the own figures only, also for who leads a department', function () {
    DB::table('settings')->where('key', 'timesheets.people_figures')->delete();
    tuExample();
    $this->team->forceFill(['lead_id' => $this->site->selma->id])->save();
    WebsiteExample::fresh();
    expect(app(PeoplePrivacy::class)->step())->toBe('own')->and(app(PeoplePrivacy::class)->least())->toBe(3)
        ->and(tuMarch('Consulting'))->toBe([])->and(tuMarch('Consulting', $this->site->selma))->toBe([]);
});

it('shows teams and no single person, whatever the rights, when teams are chosen', function () {
    tuExample();
    $this->actingAs($this->amra->fresh())->get("/timesheets/utilization?user_id={$this->site->emir->id}")->assertNotFound();
    $rows = $this->get('/timesheets/utilization/teams')->assertOk()->inertiaProps('rows');
    expect(array_merge(...array_column($rows, 'people')))->toBe([])->and(json_encode($rows))->not->toContain('Emir');
});

it('writes down once a day who looked at a single person, and tells that person', function () {
    tuExample();
    $this->actingAs($this->amra->fresh())->withSession(tuConfirmed())->put('/timesheets/privacy', ['step' => 'people', 'least' => 4])->assertSessionHasNoErrors();
    $look = fn () => $this->actingAs($this->amra->fresh())->get("/timesheets/utilization?user_id={$this->site->emir->id}");
    expect($look()->assertOk()->inertiaProps())->toMatchArray(['person' => ['id' => $this->site->emir->id, 'name' => 'Emir'], 'looks' => []])->and($look()->inertiaProps('share.customer_minutes'))->toBe(24 * 60);
    $look()->assertOk();
    $looks = fn (): int => AuditEntry::query()->where('action', 'timesheets.utilization.looked')->count();
    expect($looks())->toBe(1);
    expect($this->actingAs($this->site->emir->fresh())->get('/timesheets/utilization')->inertiaProps('looks'))->toBe([['name' => 'Amra', 'count' => 1, 'day' => now()->toDateString()]]);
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
    $this->actingAs($this->amra->fresh())->withSession(tuConfirmed())->put('/timesheets/privacy', ['step' => 'people', 'least' => 2])->assertSessionHasErrors('people_least');
    expect(app(PeoplePrivacy::class)->step())->toBe('teams')->and($told())->toBe(0);
    $this->put('/timesheets/privacy', ['step' => 'teams', 'least' => 5])->assertSessionHasNoErrors();
    expect($told())->toBe(0);
    WebsiteExample::api($this->amra, ['core:admin', 'timesheets:read']);
    $this->putJson('/api/v1/timesheets/privacy', ['step' => 'own', 'least' => 5])->assertOk()->assertExactJson(['step' => 'own', 'least' => 5]);
    expect($told())->toBe(User::query()->count());
    $this->putJson('/api/v1/timesheets/privacy', ['step' => 'own', 'least' => 6])->assertOk();
    expect($told())->toBe(User::query()->count());
    // Fewer people are enough from now on: that is told as well.
    $this->putJson('/api/v1/timesheets/privacy', ['step' => 'own', 'least' => 4])->assertOk();
    expect($told())->toBe(2 * User::query()->count())->and(AppNotification::query()->latest('id')->firstOrFail()->data['message'])->toBe('timesheets:notice.privacy_least');
    // Now there is nothing of teams for anybody.
    WebsiteExample::fresh();
    expect(app(TeamUtilization::class)->of($this->amra->fresh())['rows'])->toBe([]);
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(app(PeoplePrivacy::class)->step())->toBe('own'));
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

it('asks for the password before the privacy of people or a target changes, as for every setting', function () {
    foreach (['/timesheets/privacy' => ['step' => 'people', 'least' => 3], '/timesheets/utilization/targets' => ['department_id' => null, 'percent' => 60]] as $url => $values) {
        $this->actingAs($this->amra->fresh())->put($url, $values)->assertRedirect('/user/confirm-password');
    }
    expect(app(PeoplePrivacy::class)->step())->toBe('teams')->and(UtilizationTarget::query()->count())->toBe(0);
    $this->withSession(tuConfirmed())->put('/timesheets/utilization/targets', ['department_id' => null, 'percent' => 60])->assertSessionHasNoErrors();
    expect(UtilizationTarget::query()->sole()->percent)->toBe(60);
});

it('counts past months in the department people were in then, so a change tells nothing of the one who moved', function () {
    tuExample();
    $people = tuPeople(8);
    $sales = tuDepartment('Sales', ...array_slice($people, 0, 4));
    $first = tuDepartment('Consulting 2', ...array_slice($people, 4));
    $rows = fn (): array => array_map(fn (?string $name): array => tuMarch($name), ['Consulting', 'Sales', 'Consulting 2', null]);
    $before = $rows();
    expect(array_column($before, 'state'))->toBe(['known', 'known', 'known', 'known']);
    // In April one person moves, one leaves every department, and a department is taken apart.
    $this->travelTo('2027-04-10 09:00:00');
    $ids = fn (array $of): array => array_map(fn (User $person): string => $person->id, $of);
    app(Departments::class)->save($this->amra, $sales->id, ['name' => 'Sales', 'lead_id' => null, 'people' => $ids([...array_slice($people, 0, 3), $this->site->emir])]);
    expect($rows())->toBe($before);
    app(Departments::class)->delete($this->amra, $first->id);
    expect([tuMarch('Consulting'), tuMarch('Sales'), tuMarch(null)])->toBe([$before[0], $before[1], $before[3]]);
    // April itself counts where people were on its last day.
    foreach ([...array_slice($people, 0, 3), $this->site->emir] as $person) {
        $person->forceFill(['last_day' => null])->save();
        $this->site->time($this->site->build, '2027-04-05', 480, person: $person);
    }
    $this->travelTo('2027-05-01 09:00:00');
    expect(tuMarch('Sales', month: '2027-04')['state'])->toBe('known')->and(tuMarch('Consulting', month: '2027-04')['state'])->not->toBe('known');
});

it('still counts somebody whose name was removed, in the months that are over', function () {
    tuExample();
    // His account was open just as long as he was here.
    $this->site->emir->forceFill(['created_at' => '2027-03-08 07:00:00', 'deactivated_at' => '2027-03-12 17:00:00'])->save();
    $before = [tuMarch('Consulting'), tuMarch(null)];
    app(Settings::class)->save('core', ['person_name_years' => 0], $this->amra, only: true);
    $this->travelTo('2027-05-10 09:00:00');
    app(PeopleData::class)->anonymize($this->site->emir->fresh(), 'Emir', 'Asked for it', $this->amra);
    expect($this->site->emir->fresh()->department_id)->toBeNull()->and([tuMarch('Consulting'), tuMarch(null)])->toBe($before);
    app(Settings::class)->save('timesheets', ['people_figures' => 'people'], $this->amra, only: true);
    WebsiteExample::fresh();
    expect(json_encode(app(TeamUtilization::class)->of($this->site->lejla->fresh())['rows']))->toContain('Selma')->not->toContain('Emir')->not->toContain('Former');
});

it('tells a person every look of a year by name, with their count and the last day in the company, also over the API and in the export', function () {
    app(Settings::class)->save('timesheets', ['people_figures' => 'people'], $this->amra, only: true);
    $this->tenant->update(['timezone' => 'Pacific/Auckland']);
    $emir = $this->site->emir;
    $look = fn (User $viewer) => app(PrivacyOfPeople::class)->looked($viewer->fresh(), $emir);
    // Sixty days in a row, and Lejla once in the middle; the last one is already the next day where the company is.
    foreach (range(1, 60) as $day) {
        $this->travelTo(CarbonImmutable::parse('2027-04-01 20:00:00', 'UTC')->addDays($day));
        WebsiteExample::fresh();
        $look($this->amra);
        $look($this->amra);
        if ($day === 30) {
            $look($this->site->lejla);
        }
    }
    $looks = [['name' => 'Amra', 'count' => 60, 'day' => '2027-06-01'], ['name' => 'Lejla', 'count' => 1, 'day' => '2027-05-02']];
    expect(app(PrivacyOfPeople::class)->looksAt($emir))->toBe($looks)
        ->and(app(PersonalTime::class)->export($emir)['looks_at_utilization'])->toBe($looks);
    // One day of the company has parts of two days in UTC.
    $this->travelTo('2027-06-01 11:00:00');
    $look($this->amra);
    expect(app(PrivacyOfPeople::class)->looksAt($emir)[0]['count'])->toBe(60);
    WebsiteExample::api($emir, ['timesheets:read']);
    $this->getJson('/api/v1/timesheets/utilization/looks')->assertOk()->assertExactJson(['data' => $looks]);
    // Of another person there is nothing, whatever is asked.
    WebsiteExample::api($this->site->selma, ['timesheets:read']);
    $this->getJson("/api/v1/timesheets/utilization/looks?user_id={$emir->id}")->assertOk()->assertExactJson(['data' => []]);
});
