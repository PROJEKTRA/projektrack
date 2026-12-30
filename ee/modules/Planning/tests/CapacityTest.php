<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\CompanyDay;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Planning\Domain\Capacity;
use Modules\Projects\Domain\ProjectMember;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;

require_once __DIR__.'/world.php';

/*
 * S-1925: hours people have against hours planned for them. The week of 5.4.2027 is worked out by hand.
 */

beforeEach(function () {
    plWorld();
    $this->ask = function (User $user, string $query = 'from=2027-04-05', array $scopes = ['planning:read']): array {
        plApi($user, $scopes);

        return $this->getJson("/api/v1/planning/capacity?{$query}")->assertOk()->json();
    };
    $this->cell = fn (array $answer, User $person, int $period = 0): array => array_column($answer['people'], null, 'id')[$person->id]['periods'][$period];
    $this->team = function (User ...$people): string {
        $id = Department::query()->create(['name' => 'Team '.(Department::query()->count() + 1)])->id;
        DB::transaction(fn () => app(Departments::class)->move(array_map(fn (User $u): string => $u->id, $people), $id));

        return $id;
    };
});

it('works out a week with leave, the team, and leaves tentative hours out when asked', function () {
    plShow('people', $this->amra);
    foreach (['2027-04-05', '2027-04-06'] as $day) {
        plAway($this->emir, $day);
    }
    // 32:00 for Emir, 10:00 of them tentative; 20:00 for Amra.
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-09', 1320);
    plPlan($this->screens, $this->emir, '2027-04-05', '2027-04-09', 600, ['tentative' => true]);
    ProjectMember::query()->create(['project_id' => $this->website->id, 'user_id' => $this->amra->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    plPlan($this->design, $this->amra, '2027-04-05', '2027-04-09', 1200);
    $team = ($this->team)($this->emir, $this->amra);

    $answer = ($this->ask)($this->amra, "from=2027-04-07&department={$team}");
    // Three days there = 24:00; 32:00 of 24:00 = 133.3 percent, 8:00 too much.
    expect($answer['periods'])->toHaveCount(13)->and($answer['periods'][0])->toEqual(['from' => '2027-04-05', 'to' => '2027-04-11'])
        ->and(($this->cell)($answer, $this->emir))->toEqual(['planned_minutes' => 1920, 'tentative_minutes' => 600, 'available_minutes' => 1440, 'other_minutes' => 0, 'free_minutes' => 0, 'over_minutes' => 480, 'percent' => 133])
        // 24:00 + 40:00 = 64:00, 32:00 + 20:00 = 52:00, 81.25 percent, and one person has too much all the same.
        ->and($answer['total'][0])->toEqual(['available_minutes' => 3840, 'planned_minutes' => 3120, 'tentative_minutes' => 600, 'percent' => 81, 'people_over' => 1])
        ->and(json_encode($answer))->not->toContain('vacation')->not->toContain('absen');

    // 22:00 of 24:00 = 91.7 percent.
    $answer = ($this->ask)($this->amra, "from=2027-04-05&department={$team}&tentative=0");
    expect(($this->cell)($answer, $this->emir))->toMatchArray(['planned_minutes' => 1320, 'tentative_minutes' => 0, 'over_minutes' => 0, 'free_minutes' => 120, 'percent' => 92]);

    // By month: April has 22 days from Monday to Friday, two of them off = 160:00.
    $answer = ($this->ask)($this->amra, "scale=months&from=2027-04-20&department={$team}");
    expect($answer['periods'])->toHaveCount(12)->and($answer['periods'][0])->toEqual(['from' => '2027-04-01', 'to' => '2027-04-30'])->and(($this->cell)($answer, $this->emir))->toMatchArray(['available_minutes' => 9600, 'planned_minutes' => 1920, 'percent' => 20]);
});

it('lowers nothing for leave that is only asked for, and marks it for who decides', function () {
    plShow('people', $this->amra, $this->selma);
    app(RoleManager::class)->grant(Role::query()->where('key', 'pl_amra')->firstOrFail(), ['absences.approve']);
    plAway($this->emir, '2027-04-07', 'requested');
    $decides = ['planning:read', 'absences:read'];
    expect(($this->cell)(($this->ask)($this->amra, scopes: $decides), $this->emir))->toMatchArray(['available_minutes' => 2400, 'waiting' => true])->and(($this->cell)(($this->ask)($this->amra, scopes: $decides), $this->emir, 1))->not->toHaveKey('waiting')
        ->and(($this->cell)(($this->ask)($this->selma, scopes: $decides), $this->emir))->toMatchArray(['available_minutes' => 2400])->not->toHaveKey('waiting');
});

it('shows a lead the members of the own project, the hours in it, and others as one number without names', function () {
    plShow('people', $this->selma);
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-09', 1200);
    plPlan($this->screens, $this->emir, '2027-04-05', '2027-04-09', 600);
    $answer = ($this->ask)($this->selma);
    expect(array_column($answer['people'], 'name'))->toBe(['Emir', 'Selma'])
        ->and(($this->cell)($answer, $this->emir))->toMatchArray(['planned_minutes' => 1800, 'other_minutes' => 600, 'available_minutes' => 2400, 'percent' => 75])
        ->and(json_encode($answer))->not->toContain('Screens')->not->toContain($this->app_->id)->not->toContain('"App"');
    $this->getJson("/api/v1/planning/capacity?project={$this->app_->id}")->assertNotFound();
    // Without the right in any project there is no page at all.
    plApi($this->emir);
    $this->getJson('/api/v1/planning/capacity')->assertForbidden();
});

it('shows who may not see figures of single people only the hours planned in the own projects', function () {
    // The start of every company: everybody sees the own figures only (S-2037).
    plAway($this->emir, '2027-04-05');
    $this->emir->forceFill(['last_day' => '2027-04-14'])->save();
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-16', 1000);
    plPlan($this->screens, $this->emir, '2027-04-05', '2027-04-09', 600);
    $answer = ($this->ask)($this->selma);
    // 1,000 on ten days of the company = 500 in each week: the days he is away show in nothing.
    expect(array_column($answer['people'], 'shown', 'name'))->toBe(['Emir' => false, 'Selma' => true])
        ->and(($this->cell)($answer, $this->emir))->toEqual(['planned_minutes' => 500, 'tentative_minutes' => 0])->and(($this->cell)($answer, $this->emir, 1))->toEqual(['planned_minutes' => 500, 'tentative_minutes' => 0])
        ->and($answer['total'])->toBeNull()->and($answer['groups'])->toBe([]);
});

it('hides from who sees figures, but does not manage people, that somebody leaves', function () {
    plShow('people', $this->selma);
    $this->emir->forceFill(['last_day' => '2027-04-06'])->save();
    expect(($this->cell)(($this->ask)($this->selma), $this->emir)['available_minutes'])->toBe(2400);
    app(RoleManager::class)->grant(Role::query()->where('key', 'pl_selma')->firstOrFail(), ['core.users.manage']);
    expect(($this->cell)(($this->ask)($this->selma), $this->emir)['available_minutes'])->toBe(960);
});

it('shows teams in steps of ten percent, and none with too few people that somebody planned for', function () {
    plShow('teams', $this->tarik);
    $people = array_map(fn (int $n): User => plUser("Person{$n}", [], [[$this->website, 'project_member']]), range(1, 6));
    foreach ($people as $person) {
        plWeek($person, [480, 480, 480, 480, 480, 0, 0]);
    }
    [$first, $second] = [($this->team)(...array_slice($people, 0, 3)), ($this->team)(...array_slice($people, 3))];
    // Team 1: 3 x 30:00 of 120:00 = 75 percent. In the second only two have hours planned; the third hides nobody.
    foreach (array_slice($people, 0, 5) as $person) {
        plPlan($this->build, $person, '2027-04-05', '2027-04-09', 1800);
    }
    $groups = fn (): array => array_map(fn (array $g): array => [$g['department']['id'] ?? null, $g['periods'][0]], ($this->ask)($this->amra)['groups']);
    // Those without a department have nothing planned, which would tell of each of them: hidden, and so is one more group.
    expect($groups())->toBe([[null, ['state' => 'known', 'percent' => 40]], [$first, ['state' => 'few']], [$second, ['state' => 'few']]]);
    foreach ([[$this->build, $this->selma], [$this->build, $this->emir], [$this->screens, $this->tarik]] as [$package, $person]) {
        plPlan($package, $person, '2027-04-05', '2027-04-09', 1200);
    }
    // 5 x 30:00 + 3 x 20:00 = 210:00 of 400:00. The second, with two, stays hidden behind those without a department.
    expect($groups())->toBe([[null, ['state' => 'known', 'percent' => 50]], [$first, ['state' => 'known', 'percent' => 80]], [$second, ['state' => 'few']]]);
    plPlan($this->build, $people[5], '2027-04-05', '2027-04-09', 1800);
    // 240:00 of 400:00.
    expect($groups())->toBe([[null, ['state' => 'known', 'percent' => 60]], [$first, ['state' => 'known', 'percent' => 80]], [$second, ['state' => 'known', 'percent' => 80]]])
        // By month the weeks could be taken off, and for a lead of one project there are none.
        ->and(($this->ask)($this->amra, 'scale=months')['groups'])->toBe([])->and(($this->ask)($this->selma)['groups'])->toBe([]);
    // A week later 8 x 22:18 = 178:24 of 400:00 are 44.6 percent: about 40, not 45 and then 50.
    foreach ([...$people, $this->selma, $this->emir] as $person) {
        plPlan($this->build, $person, '2027-04-12', '2027-04-16', 1338);
    }
    expect(($this->ask)($this->amra)['groups'][0]['periods'][1])->toBe(['state' => 'known', 'percent' => 40]);
});

it('narrows down by job role, held in a project in sight', function () {
    plShow('people', $this->amra);
    $role = JobRole::query()->create(['name' => 'Developer']);
    ProjectJobRole::query()->create(['project_id' => $this->app_->id, 'user_id' => $this->tarik->id, 'job_role_id' => $role->id]);
    expect(array_column(($this->ask)($this->amra, "role={$role->id}")['people'], 'name'))->toBe(['Tarik'])
        // Selma does not see the project in which he has it.
        ->and(($this->ask)($this->selma, "role={$role->id}")['people'])->toBe([]);
});

it('counts the hours of who left as open, without load for anybody', function () {
    plShow('people', $this->amra);
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-16', 4800);
    $this->travelTo('2027-04-09 19:30:00');
    $this->emir->forceFill(['deactivated_at' => now()])->save();
    $answer = ($this->ask)($this->amra);
    expect(array_column($answer['people'], 'name'))->not->toContain('Emir')->and($answer['open'])->toHaveCount(1)->and($answer['open'][0]['person'])->toEqual(['id' => $this->emir->id, 'name' => 'Emir'])
        ->and(array_slice($answer['open'][0]['periods'], 0, 3))->toBe([0, 2400, 0]);
});

it('knows no available hours without the module of absences, and says it', function () {
    plShow('people', $this->amra);
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-09', 600);
    app(TenantModules::class)->disable('absences');
    $answer = ($this->ask)($this->amra);
    expect(($this->cell)($answer, $this->emir))->toMatchArray(['planned_minutes' => 600, 'available_minutes' => null, 'free_minutes' => null, 'over_minutes' => null, 'percent' => null])
        ->and($answer['total'][0])->toMatchArray(['available_minutes' => null, 'percent' => null, 'people_over' => null]);
});

it('has the same available hours as the page of overtime', function () {
    plWeek($this->emir, [300, 0, 450, 480, 125, 0, 0], '2027-02-10');
    plShow('people', $this->amra);
    plAway($this->emir, '2027-03-10', halves: 1);
    $this->travelTo('2027-04-01 20:00:00');
    $march = array_column(app(WorkingTimes::class)->year($this->emir->id, 2027)['months'], null, 'month')['2027-03'];
    // Mondays 5, Wednesdays 5, Thursdays 4, Fridays 4: 1,500 + 2,250 + 1,920 + 500 = 6,170, less half a Wednesday.
    expect($march['target'] - $march['absent'])->toBe(5945)->and(($this->cell)(($this->ask)($this->amra, 'scale=months&from=2027-03-01'), $this->emir)['available_minutes'])->toBe(5945);
});

it('opens the page before anything is planned, asks the database no more for many people than for few, and refuses wrong days', function () {
    plShow('people', $this->amra);
    $this->actingAs($this->amra)->get('/planning')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Planning::Capacity', false)->has('people', 4)->where('people.0.periods.0.available_minutes', 2400)->where('people.0.periods.0.planned_minutes', 0)->has('choices.projects', 2));
    $count = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Capacity::class)->of($this->amra);

        return count(DB::getQueryLog());
    };
    $count();
    $few = $count();
    for ($i = 0; $i < 10; $i++) {
        plPlan($this->build, plUser("More{$i}", [], [[$this->website, 'project_member']]), '2027-03-08', '2027-03-19', 600);
    }
    // The first look at each of the new ones is written down.
    $count();
    expect($count())->toBeLessThanOrEqual($few + 2);
    plApi($this->amra);
    $this->getJson('/api/v1/planning/capacity?from=2207-01-01')->assertUnprocessable();
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => expect(app(Capacity::class)->of(User::factory()->create())['people'])->toBe([]));
});

it('shows the same load of a department whether or not somebody in it has leave, and writes the look down (P1)', function (int $minutes, string $to, array $leave) {
    plShow('teams', $this->tarik);
    $people = array_map(fn (int $n): User => plUser("Person{$n}", [], [[$this->website, 'project_member']]), range(1, 3));
    $team = ($this->team)(...$people);
    foreach ([$this->selma, $this->emir] as $person) {
        plPlan($this->build, $person, '2027-04-05', $to, 1200);
    }
    plPlan($this->screens, $this->tarik, '2027-04-05', $to, 1200);
    foreach (array_slice($people, 1) as $person) {
        plPlan($this->build, $person, '2027-04-05', $to, 1);
    }
    $groups = function () use ($people, $to, $minutes): array {
        $plan = plPlan($this->build, $people[0], '2027-04-05', $to, $minutes);
        $groups = ($this->ask)($this->amra)['groups'];
        $plan->delete();

        return $groups;
    };
    $before = $groups();
    expect(array_column(array_column($before, 'department'), 'id'))->toBe([$team])->and($before[1]['periods'][0]['state'])->toBe('known');
    foreach ($leave as $day) {
        plAway($people[0], $day);
    }
    expect($groups())->toBe($before)
        ->and(AuditEntry::query()->where('action', 'timesheets.utilization.looked')->where('actor_id', $this->amra->id)->pluck('subject_id')->all())->toContain(...array_map(fn (User $u): string => $u->id, $people));
})->with([
    'one day' => [1800, '2027-04-09', ['2027-04-07']],
    'the whole week' => [1800, '2027-04-09', ['2027-04-05', '2027-04-06', '2027-04-07', '2027-04-08', '2027-04-09']],
    'the first of two weeks' => [2400, '2027-04-16', ['2027-04-05', '2027-04-06', '2027-04-07', '2027-04-08', '2027-04-09']],
    'one day, measured with very many hours' => [600000, '2027-04-09', ['2027-04-07']],
]);

it('asks the database no more for many plans by week than for one, where figures are not shown (P3)', function () {
    $plan = fn () => plPlan($this->build, $this->emir, '2027-03-08', '2028-03-06', null, ['minutes_per_week' => 60]);
    $count = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Capacity::class)->of($this->amra);

        return count(DB::getQueryLog());
    };
    $plan();
    $count();
    $few = $count();
    foreach (range(1, 10) as $i) {
        $plan();
    }
    expect($count())->toBeLessThanOrEqual($few)->and($few)->toBeLessThan(40);
});

it('has the same sum of a plan for everybody when the company closes later (P14)', function () {
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-23', null, ['minutes_per_week' => 1200]);
    foreach (['2027-04-12', '2027-04-13', '2027-04-14', '2027-04-15', '2027-04-16'] as $day) {
        CompanyDay::query()->create(['day' => $day, 'name' => 'Closed']);
    }
    $answer = ($this->ask)($this->selma);
    expect(array_map(fn (int $i): int => ($this->cell)($answer, $this->emir, $i)['planned_minutes'], [0, 1, 2]))->toBe([1800, 0, 1800]);
});

it('marks a month in which a week has too much (P15)', function () {
    plShow('people', $this->amra);
    plPlan($this->build, $this->emir, '2027-04-05', '2027-04-09', 4800);
    $answer = ($this->ask)($this->amra, 'scale=months&from=2027-04-01');
    // 80:00 of 176:00 in April; the week from the 5th has 80:00 of 40:00.
    expect(($this->cell)($answer, $this->emir))->toMatchArray(['over_minutes' => 0, 'weeks_over' => 1])->and(($this->cell)($answer, $this->emir, 1)['weeks_over'])->toBe(0)->and($answer['total'][0]['people_over'])->toBe(1);
});

it('says only to a token that may read absences that one is asked for (P16)', function () {
    plShow('people', $this->amra);
    app(RoleManager::class)->grant(Role::query()->where('key', 'pl_amra')->firstOrFail(), ['absences.approve']);
    plAway($this->emir, '2027-04-07', 'requested');
    expect(($this->cell)(($this->ask)($this->amra), $this->emir))->not->toHaveKey('waiting');
    $this->actingAs($this->amra)->get('/planning?from=2027-04-05')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('people', fn ($people): bool => collect($people)->firstWhere('id', $this->emir->id)['periods'][0]['waiting'] === true));
});
