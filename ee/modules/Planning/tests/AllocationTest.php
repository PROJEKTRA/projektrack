<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceLicense;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use App\Users\People;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Modules\Planning\Domain\Allocation;
use Modules\Planning\Domain\AllocationDay;
use Modules\Planning\Domain\Allocations;
use Modules\Planning\Domain\OpenWork;
use Modules\Planning\Domain\OpenWorkNotice;
use Modules\Planning\Domain\PersonalPlans;
use Modules\Planning\Domain\PlannedNotice;
use Modules\Planning\Domain\PlanView;
use Modules\Planning\Domain\Spread;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Domain\WorkPackageAssignee;
use Modules\Timesheets\Domain\TimeEntry;

require_once __DIR__.'/world.php';

/*
 * S-1926: hours of people on work packages.
 */

beforeEach(fn () => plWorld());

it('plans somebody, puts them on the package and tells them once', function () {
    Notification::fake();
    $this->actingAs($this->selma)->from("/planning/projects/{$this->website->id}")->post('/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800))
        ->assertRedirect("/planning/projects/{$this->website->id}")->assertSessionHasNoErrors();

    $allocation = Allocation::query()->sole();
    expect($allocation->minutes)->toBe(4800)->and(plDays($allocation))->toHaveCount(10)->and(array_unique(array_values(plDays($allocation))))->toBe([480])
        ->and(WorkPackageAssignee::query()->where('work_package_id', $this->build->id)->pluck('user_id')->all())->toBe([$this->emir->id]);
    Notification::assertSentToTimes($this->emir, PlannedNotice::class, 1);
    Notification::assertSentTo($this->emir, PlannedNotice::class, fn (PlannedNotice $n): bool => $n->arguments() === ['package' => 'Build', 'hours' => '80:00', 'from' => '2027-03-15', 'to' => '2027-03-26', 'name' => 'Selma'] && $n->url() === "/projects/{$this->website->id}");
    // Changed later, he is not told again.
    $this->put("/planning/allocations/{$allocation->id}", plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 2400))->assertSessionHasNoErrors()->assertRedirect();
    expect(array_sum(plDays($allocation)))->toBe(2400)->and($allocation->refresh()->minutes)->toBe(2400);
    Notification::assertSentToTimes($this->emir, PlannedNotice::class, 1);
});

it('says of tentative hours only when they are confirmed, and nothing to oneself', function () {
    Notification::fake();
    $this->actingAs($this->selma)->post('/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600, ['tentative' => true]))->assertSessionHasNoErrors();
    Notification::assertNothingSent();
    $id = Allocation::query()->sole()->id;
    $this->put("/planning/allocations/{$id}", plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600, ['tentative' => false]))->assertSessionHasNoErrors();
    Notification::assertSentToTimes($this->emir, PlannedNotice::class, 1);
    $this->post('/planning/allocations', plInput($this->build, $this->selma, '2027-03-15', '2027-03-19', 600))->assertSessionHasNoErrors();
    Notification::assertNotSentTo($this->selma, PlannedNotice::class);
});

it('keeps those who are on the package, also one who left', function () {
    $lena = plUser('Lena', [], [[$this->website, 'project_member']]);
    foreach ([$lena, $this->selma] as $person) {
        WorkPackageAssignee::query()->create(['work_package_id' => $this->build->id, 'user_id' => $person->id]);
    }
    $lena->forceFill(['deactivated_at' => now()])->save();
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    plPlan($this->build, $this->emir, '2027-03-22', '2027-03-26', 600);
    expect(WorkPackageAssignee::query()->where('work_package_id', $this->build->id)->pluck('user_id')->sort()->values()->all())->toBe(collect([$lena->id, $this->selma->id, $this->emir->id])->sort()->values()->all());
});

it('says before saving what is planned already and what is too much', function () {
    plShow('people', $this->selma);
    // 8:00 a day on another project in the first week.
    plPlan($this->screens, $this->emir, '2027-03-15', '2027-03-19', 2400);
    plApi($this->selma);
    $url = fn (array $input): string => '/api/v1/planning/allocations/preview?'.http_build_query($input);
    $answer = $this->getJson($url(plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800)))->assertOk()->json();

    expect($answer['minutes'])->toBe(4800)->and($answer['package'])->toBeNull()
        ->and($answer['person']['weeks'])->toEqual([
            ['from' => '2027-03-15', 'to' => '2027-03-21', 'available_minutes' => 2400, 'planned_minutes' => 2400, 'here_minutes' => 2400, 'over_minutes' => 2400],
            ['from' => '2027-03-22', 'to' => '2027-03-28', 'available_minutes' => 2400, 'planned_minutes' => 0, 'here_minutes' => 2400, 'over_minutes' => 0],
        ])->and(array_column($answer['person']['days'], 'over'))->toBe([true, true, true, true, true, false, false, false, false, false])
        // Nothing was kept.
        ->and(Allocation::query()->count())->toBe(1);

    // She may save it all the same, and the plan marks the week.
    $this->actingAs($this->selma)->post('/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800))->assertSessionHasNoErrors();
    $this->get("/planning/projects/{$this->website->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Planning::Project', false)
        ->has('allocations', 1)->where('allocations.0.weeks_over', [['from' => '2027-03-15', 'to' => '2027-03-21', 'over_minutes' => 2400]])->where('can.plan', true));
    // Changing it, its own hours are not counted twice.
    $own = Allocation::query()->where('project_id', $this->website->id)->sole();
    plApi($this->selma);
    expect($this->getJson($url([...plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800), 'allocation' => $own->id]))->assertOk()->json('person.weeks.0.over_minutes'))->toBe(2400);
});

it('says when more is planned than the package has, and leaves its plan alone', function () {
    plPlan($this->design, $this->selma, '2027-03-15', '2027-03-19', 1200);
    plApi($this->selma);
    // 20:00 are there, 28:00 more: 48:00 of 40:00.
    $answer = $this->getJson('/api/v1/planning/allocations/preview?'.http_build_query(plInput($this->design, $this->emir, '2027-03-15', '2027-03-19', 1680)))->assertOk()->json();
    expect($answer['package'])->toEqual(['planned_minutes' => 2400, 'allocated_minutes' => 2880, 'over_minutes' => 480]);
    $this->postJson('/api/v1/planning/allocations', plInput($this->design, $this->emir, '2027-03-15', '2027-03-19', 1680))->assertCreated();
    expect($this->design->refresh()->planned_minutes)->toBe(2400);
});

it('puts the hours on the days Emir is there and marks them as too much', function () {
    plShow('people', $this->selma);
    plAway($this->emir, '2027-03-17');
    plAway($this->emir, '2027-03-18');
    plApi($this->selma);
    $answer = $this->getJson('/api/v1/planning/allocations/preview?'.http_build_query(plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800)))->assertOk()->json();
    // 80:00 on 8 days are 10:00 each. First week: 3 days there = 24:00, 30:00 planned; second 40:00 and 50:00.
    expect($answer['person']['days'])->toHaveCount(8)->and(array_unique(array_column($answer['person']['days'], 'minutes')))->toBe([600])->and(array_unique(array_column($answer['person']['days'], 'over')))->toBe([true])
        ->and(array_column($answer['person']['weeks'], 'available_minutes'))->toBe([1440, 2400])->and(array_column($answer['person']['weeks'], 'over_minutes'))->toBe([360, 600])
        ->and(json_encode($answer))->not->toContain('vacation')->not->toContain('absen');
    // Leave approved later moves nothing.
    $allocation = plPlan($this->build, $this->emir, '2027-03-29', '2027-04-02', 2400);
    plAway($this->emir, '2027-03-30');
    expect(plDays($allocation)['2027-03-30'])->toBe(480);
});

it('tells who may not see figures of a person nothing about the person', function (string $step) {
    plShow($step, $this->tarik);
    plPlan($this->screens, $this->emir, '2027-03-15', '2027-03-19', 2400);
    plAway($this->emir, '2027-03-17');
    $this->emir->forceFill(['last_day' => '2027-03-24'])->save();
    plApi($this->selma);
    $answer = $this->getJson('/api/v1/planning/allocations/preview?'.http_build_query(plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800)))->assertOk()->json();
    expect($answer)->toEqual(['minutes' => 4800, 'package' => null]);
    // Not even that nobody is there: planned on the one day he is away it is as on any other.
    $this->postJson('/api/v1/planning/allocations', plInput($this->build, $this->emir, '2027-03-17', '2027-03-17', 480))->assertCreated();
    $row = $this->getJson("/api/v1/planning/allocations?project_id={$this->website->id}")->assertOk()->json('data.0');
    expect($row)->not->toHaveKeys(['days', 'weeks_over'])->and($row['minutes'])->toBe(480)
        ->and(AuditEntry::query()->where('action', 'timesheets.utilization.looked')->count())->toBe(0);
})->with(['own', 'teams']);

it('writes down once a day who looked at the figures of a person', function () {
    plShow('people', $this->selma);
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 2400);
    plApi($this->selma);
    $this->getJson('/api/v1/planning/allocations')->assertOk()->assertJsonPath('data.0.days', ['2027-03-15' => 480, '2027-03-16' => 480, '2027-03-17' => 480, '2027-03-18' => 480, '2027-03-19' => 480]);
    $this->getJson('/api/v1/planning/capacity')->assertOk();
    $this->getJson('/api/v1/planning/allocations/preview?'.http_build_query(plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800)))->assertOk();
    expect(AuditEntry::query()->where('action', 'timesheets.utilization.looked')->where('actor_id', $this->selma->id)->pluck('subject_id')->all())->toBe([$this->emir->id]);
});

it('lets plan only in the own project, and only its members', function () {
    $this->actingAs($this->selma);
    $this->postJson('/planning/allocations', plInput($this->screens, $this->emir, '2027-03-15', '2027-03-19', 600))->assertNotFound();
    $this->get("/planning/projects/{$this->app_->id}")->assertNotFound();
    $foreign = plPlan($this->screens, $this->emir, '2027-03-15', '2027-03-19', 600);
    $this->putJson("/planning/allocations/{$foreign->id}", plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600))->assertNotFound();
    $this->deleteJson("/planning/allocations/{$foreign->id}")->assertNotFound();
    // The own one cannot be moved into a project where she may not plan.
    $own = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    $this->putJson("/planning/allocations/{$own->id}", plInput($this->screens, $this->emir, '2027-03-15', '2027-03-19', 600))->assertNotFound();

    $words = 'This person is not a member of the project. Add them under Members on the page of the project, then plan their hours.';
    $other = Tenant::factory()->create();
    $stranger = app(TenantContext::class)->run($other, fn (): User => User::factory()->create());
    $gone = plUser('Lena', [], [[$this->website, 'project_member']]);
    $gone->forceFill(['deactivated_at' => now()])->save();
    foreach ([$this->tarik->id, $stranger->id, $gone->id, '01arz3ndektsv4rrffq69g5fav'] as $id) {
        $this->postJson('/planning/allocations', ['user_id' => $id] + plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600))->assertUnprocessable()->assertJsonPath('errors.user_id', [$words]);
    }
    expect(Allocation::query()->count())->toBe(2);
    // Who only works in a project has no plan to open, and none to change.
    $this->actingAs($this->emir)->get('/planning')->assertForbidden();
    $this->postJson('/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600))->assertForbidden();
});

it('lets who only sees the plan change nothing', function () {
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_member')->firstOrFail(), ['projects.view', 'planning.view']);
    app()->forgetScopedInstances();
    $own = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    $this->actingAs($this->emir)->get("/planning/projects/{$this->website->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('can.plan', false)->where('members', [])
        // His own days he sees.
        ->has('allocations.0.days', 5));
    $this->deleteJson("/planning/allocations/{$own->id}")->assertForbidden();
});

it('is closed to another company, to a token without the scope and without the module', function () {
    $own = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, function (): void {
        expect(Allocation::query()->count())->toBe(0)->and(AllocationDay::query()->count())->toBe(0);
    });
    plApi($this->selma, ['planning:read']);
    $this->postJson('/api/v1/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600))->assertForbidden();
    $this->deleteJson("/api/v1/planning/allocations/{$own->id}")->assertForbidden();
    plApi($this->selma, ['projects:read']);
    $this->getJson('/api/v1/planning/allocations')->assertForbidden();
    app(TenantModules::class)->disable('planning');
    plApi($this->selma);
    $this->getJson('/api/v1/planning/allocations')->assertNotFound();
});

it('can be read without a license, and changes nothing then', function () {
    $own = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    DB::table('instance_licenses')->delete();
    app()->forgetInstance(InstanceLicense::class);
    plApi($this->selma);
    $this->getJson('/api/v1/planning/allocations')->assertOk()->assertJsonCount(1, 'data');
    $this->deleteJson("/api/v1/planning/allocations/{$own->id}")->assertForbidden();
    $this->postJson('/api/v1/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600))->assertForbidden();
});

it('refuses what cannot be planned, at the field', function (array $change, string $field) {
    $this->actingAs($this->selma)->postJson('/planning/allocations', [...plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 600), ...$change])->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Allocation::query()->count())->toBe(0);
})->with([
    'no hours' => [['minutes' => null], 'minutes'],
    'none' => [['minutes' => 0], 'minutes'],
    'both' => [['minutes_per_week' => 600], 'minutes_per_week'],
    'more than a week has' => [['minutes' => null, 'minutes_per_week' => 10081], 'minutes_per_week'],
    'the end before the start' => [['end_date' => '2027-03-14'], 'end_date'],
    'more than a year' => [['end_date' => '2028-03-15'], 'end_date'],
    'more hours than the days have (P12)' => [['minutes' => 5 * 1440 + 1], 'minutes'],
    'a wrong year' => [['start_date' => '2207-03-15', 'end_date' => '2207-03-19'], 'start_date'],
    'long ago' => [['start_date' => '1027-03-15'], 'start_date'],
    'a weekend for each week' => [['minutes' => null, 'minutes_per_week' => 600, 'start_date' => '2027-03-20', 'end_date' => '2027-03-21'], 'end_date'],
]);

it('refuses a closed package and a closed project, but takes hours away there', function () {
    $own = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    $this->build->update(['status' => 'closed']);
    $this->actingAs($this->selma)->putJson("/planning/allocations/{$own->id}", plInput($this->build, $this->emir, '2027-03-15', '2027-03-19', 300))->assertUnprocessable()->assertJsonValidationErrors('work_package_id');
    $this->website->update(['status' => 'closed']);
    $this->postJson('/planning/allocations', plInput($this->design, $this->emir, '2027-03-15', '2027-03-19', 300))->assertUnprocessable()->assertJsonValidationErrors('work_package_id');
    $this->delete("/planning/allocations/{$own->id}")->assertRedirect();
    expect(Allocation::query()->count())->toBe(0)->and(AllocationDay::query()->count())->toBe(0);
});

it('books no time and costs nothing', function () {
    $figures = fn (): array => app(Figures::class)->of($this->website->refresh(), WorkPackage::query()->where('project_id', $this->website->id)->get(), [], $this->amra);
    $before = $figures();
    plPlan($this->build, $this->emir, '2027-03-01', '2027-03-26', 9600);
    app()->forgetScopedInstances();
    expect(TimeEntry::query()->count())->toBe(0)->and($figures())->toEqual($before);
});

it('leaves the days after somebody left open, with the name, and tells who planned them', function () {
    Notification::fake();
    app(RoleManager::class)->grant(Role::query()->where('key', 'pl_amra')->firstOrFail(), ['core.users.manage']);
    $this->actingAs($this->selma)->post('/planning/allocations', plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800))->assertSessionHasNoErrors();
    $this->post('/planning/allocations', plInput($this->design, $this->emir, '2027-03-08', '2027-03-12', 600))->assertSessionHasNoErrors();
    // Friday evening where the company is; in UTC as well.
    $this->travelTo('2027-03-19 19:30:00');
    app()->forgetScopedInstances();
    $this->actingAs($this->amra);
    app(People::class)->deactivate($this->amra, $this->emir->id);

    Notification::assertSentToTimes($this->selma, OpenWorkNotice::class, 1);
    Notification::assertSentTo($this->selma, OpenWorkNotice::class, fn (OpenWorkNotice $n): bool => $n->arguments() === ['name' => 'Emir', 'project' => 'Website', 'hours' => '40:00'] && $n->url() === "/planning/projects/{$this->website->id}");
    app()->forgetScopedInstances();
    plApi($this->selma);
    $row = $this->getJson('/api/v1/planning/allocations?from=2027-03-19')->assertOk()->json('data');
    expect($row)->toHaveCount(1)->and($row[0])->toMatchArray(['minutes' => 4800, 'open_minutes' => 2400, 'open_from' => '2027-03-20'])->and($row[0]['person'])->toEqual(['id' => $this->emir->id, 'name' => 'Emir', 'left' => true, 'member' => true]);

    // Somebody else takes over the rest: what Emir had until Friday stays his.
    $lena = plUser('Lena', [], [[$this->website, 'project_member']]);
    $old = Allocation::query()->where('work_package_id', $this->build->id)->sole();
    plApi($this->selma);
    $id = $this->putJson("/api/v1/planning/allocations/{$old->id}", plInput($this->build, $lena, '2027-03-22', '2027-03-26', 2400))->assertOk()->json('id');
    expect($id)->not->toBe($old->id)->and($old->refresh()->minutes)->toBe(2400)->and($old->end_date->toDateString())->toBe('2027-03-19')->and($old->user_id)->toBe($this->emir->id)
        ->and(array_keys(plDays($old)))->toBe(['2027-03-15', '2027-03-16', '2027-03-17', '2027-03-18', '2027-03-19'])
        ->and(Allocation::query()->findOrFail($id)->user_id)->toBe($lena->id)->and(array_sum(plDays(Allocation::query()->findOrFail($id))))->toBe(2400);
    Notification::assertSentToTimes($lena, PlannedNotice::class, 1);
});

it('tells the people who may plan when the one who planned cannot any more', function () {
    Notification::fake();
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    $this->amra->forceFill(['deactivated_at' => now()])->save();
    $boss = plUser('Boss', ['core.users.manage']);
    app(People::class)->deactivate($boss, $this->emir->id);
    Notification::assertSentToTimes($this->selma, OpenWorkNotice::class, 1);
    Notification::assertNotSentTo([$this->tarik, $boss], OpenWorkNotice::class);
});

it('marks who is no longer in the project', function () {
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    ProjectMember::query()->where('project_id', $this->website->id)->where('user_id', $this->emir->id)->delete();
    app()->forgetScopedInstances();
    expect($this->actingAs($this->selma)->get("/planning/projects/{$this->website->id}")->assertOk()->inertiaProps('allocations.0.person'))->toMatchArray(['left' => false, 'member' => false]);
});

it('does not hold up deleting an account, exports what was planned and gives nothing of others', function () {
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    plPlan($this->build, $this->selma, '2027-03-15', '2027-03-26', 60);
    expect(app(PersonalPlans::class)->export($this->emir))->toEqual(['planned_hours' => [['work_package' => 'Build', 'from' => '2027-03-15', 'to' => '2027-03-26', 'minutes' => 4800, 'tentative' => false]]]);
    $boss = plUser('Boss', ['core.users.manage']);
    ProjectMember::query()->where('user_id', $this->emir->id)->delete();
    WorkPackageAssignee::query()->where('user_id', $this->emir->id)->delete();
    DB::table('absence_working_times')->where('user_id', $this->emir->id)->delete();
    app(People::class)->delete($boss, $this->emir->id);
    app()->forgetScopedInstances();
    $rows = $this->actingAs($this->selma)->get("/planning/projects/{$this->website->id}")->assertOk()->inertiaProps('allocations');
    expect(collect($rows)->firstWhere('minutes', 4800))->toMatchArray(['person' => null, 'open_minutes' => 4800]);
});

it('writes the notice in the language and the days of the person', function () {
    $this->emir->forceFill(['locale' => 'bs'])->save();
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    $notice = AppNotification::query()->where('user_id', $this->emir->id)->where('type', 'planning.planned')->sole();
    expect(json_encode($notice->toArray()))->toContain('80:00');
});

it('spreads the same whoever saves, so that no day tells of a last one still to come (P2)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'pl_amra')->firstOrFail(), ['core.users.manage']);
    $this->emir->forceFill(['last_day' => '2027-03-23'])->save();
    app()->forgetScopedInstances();
    $days = fn (User $who): array => plDays(app(Allocations::class)->save(null, $this->build, ['minutes_per_week' => null, 'tentative' => false, ...plInput($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800)], $who));
    expect($days($this->amra))->toHaveCount(10)->toEqual($days($this->selma))->toEqual($days($this->emir));
});

it('reads a list of many plans over a year without keeping every day of people whose figures are not shown (P4)', function () {
    $days = array_filter(Spread::dates('2027-03-08', '2028-03-07'), fn (string $day): bool => CarbonImmutable::parse($day)->isWeekday());
    foreach (range(1, 500) as $i) {
        $plan = Allocation::query()->create(['project_id' => $this->website->id, 'work_package_id' => $this->build->id, 'user_id' => $this->emir->id, 'start_date' => '2027-03-08', 'end_date' => '2028-03-07', 'minutes' => count($days), 'tentative' => false, 'told' => true]);
        foreach (array_chunk($days, 200) as $part) {
            AllocationDay::query()->insert(array_map(fn (string $day): array => ['id' => strtolower((string) Str::ulid()), 'tenant_id' => $plan->tenant_id, 'allocation_id' => $plan->id, 'day' => $day, 'minutes' => 1], $part));
        }
    }
    $read = function (): int {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        expect(app(PlanView::class)->of([$this->website->id], $this->selma)['data'])->toHaveCount(500);

        return intdiv(memory_get_peak_usage() - $before, 1024 * 1024);
    };
    expect($read())->toBeLessThan(20);
    plShow('people', $this->selma);
    expect($read())->toBeLessThan(100);
});

it('gives open work away once, and changes nothing that somebody else changed meanwhile (P5, P11, P13)', function () {
    [$lena, $mia] = [plUser('Lena', [], [[$this->website, 'project_member']]), plUser('Mia', [], [[$this->website, 'project_member']])];
    $plan = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    $this->travelTo('2027-03-19 19:30:00');
    $this->emir->forceFill(['deactivated_at' => now()])->save();
    plApi($this->selma);
    $url = "/api/v1/planning/allocations/{$plan->id}";
    $id = $this->putJson($url, plInput($this->build, $lena, '2027-03-22', '2027-03-26', 2400))->assertOk()->json('id');
    $this->putJson($url, plInput($this->build, $mia, '2027-03-22', '2027-03-26', 2400))->assertUnprocessable()->assertJsonValidationErrors('version');
    expect((int) Allocation::query()->sum('minutes'))->toBe(4800)
        // What Emir keeps is in the log as well.
        ->and(AuditEntry::query()->where('action', 'planning.allocation.updated')->where('subject_id', $plan->id)->sole()->context)->toContain('2027-03-19')->toContain('2400');

    $version = collect($this->getJson('/api/v1/planning/allocations')->assertOk()->json('data'))->firstWhere('id', $id)['version'];
    $change = fn (User $to, int $seen) => $this->putJson("/api/v1/planning/allocations/{$id}", plInput($this->build, $to, '2027-03-22', '2027-03-26', 1200, ['version' => $seen]));
    $change($mia, $version)->assertOk();
    $change($lena, $version)->assertUnprocessable()->assertJsonValidationErrors('version');
    expect(Allocation::query()->findOrFail($id)->user_id)->toBe($mia->id);
});

it('lets hours of a closed project be deleted on its page, and nothing else (P6)', function () {
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-19', 600);
    $this->website->update(['status' => 'closed']);
    expect($this->actingAs($this->selma)->get("/planning/projects/{$this->website->id}")->assertOk()->inertiaProps('can'))->toMatchArray(['plan' => false, 'delete' => true]);
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_member')->firstOrFail(), ['projects.view', 'planning.view']);
    app()->forgetScopedInstances();
    expect($this->actingAs($this->emir)->get("/planning/projects/{$this->website->id}")->assertOk()->inertiaProps('can'))->toMatchArray(['plan' => false, 'delete' => false]);
});

it('counts open hours evenly from the earlier of last day and closed account, so they tell of no leave (P7, P8)', function () {
    Notification::fake();
    // Two days of leave in the first week: the ten days have eight times 10:00, and 50:00 stand after Friday.
    plAway($this->emir, '2027-03-15');
    plAway($this->emir, '2027-03-16');
    $plan = plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    $this->emir->forceFill(['last_day' => '2027-03-19'])->save();
    $this->travelTo('2027-03-22 10:00:00');
    app(People::class)->deactivate(plUser('Boss', ['core.users.manage']), $this->emir->id);
    app()->forgetScopedInstances();
    Notification::assertSentTo($this->amra, OpenWorkNotice::class, fn (OpenWorkNotice $n): bool => $n->arguments()['hours'] === '40:00');
    plApi($this->selma);
    expect($this->getJson('/api/v1/planning/allocations')->assertOk()->json('data.0'))->toMatchArray(['open_minutes' => 2400, 'open_from' => '2027-03-20'])
        ->and(array_sum($this->getJson('/api/v1/planning/capacity?from=2027-03-15')->assertOk()->json('open.0.periods')))->toBe(2400);
    // What he keeps says nothing of the leave either.
    $this->putJson("/api/v1/planning/allocations/{$plan->id}", plInput($this->build, $this->selma, '2027-03-22', '2027-03-26', 2400))->assertOk();
    expect($plan->refresh()->minutes)->toBe(2400)->and(plDays($plan))->toBe(array_fill_keys(['2027-03-15', '2027-03-16', '2027-03-17', '2027-03-18', '2027-03-19'], 480));
});

it('leaves the days before an account was deleted done, not open (P9)', function () {
    plPlan($this->build, $this->emir, '2027-03-15', '2027-03-26', 4800);
    $this->travelTo('2027-03-19 19:30:00');
    app(OpenWork::class)->deleted($this->emir);
    app()->forgetScopedInstances();
    plApi($this->selma);
    expect($this->getJson('/api/v1/planning/allocations')->assertOk()->json('data.0'))->toMatchArray(['person' => null, 'open_minutes' => 2400, 'open_from' => '2027-03-20']);
});

it('says in the preview what the package has with the hours that stay with who left (P10)', function () {
    $plan = plPlan($this->design, $this->emir, '2027-03-15', '2027-03-26', 4800);
    $lena = plUser('Lena', [], [[$this->website, 'project_member']]);
    $this->travelTo('2027-03-19 19:30:00');
    $this->emir->forceFill(['deactivated_at' => now()])->save();
    plApi($this->selma);
    $input = plInput($this->design, $lena, '2027-03-22', '2027-03-26', 2400);
    expect($this->getJson('/api/v1/planning/allocations/preview?'.http_build_query([...$input, 'allocation' => $plan->id]))->assertOk()->json('package'))->toEqual(['planned_minutes' => 2400, 'allocated_minutes' => 4800, 'over_minutes' => 2400]);
    $this->putJson("/api/v1/planning/allocations/{$plan->id}", $input)->assertOk();
    expect((int) Allocation::query()->sum('minutes'))->toBe(4800);
});
