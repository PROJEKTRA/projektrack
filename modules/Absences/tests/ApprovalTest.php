<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AppNotification;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Work\Domain\Sprint;

/*
 * PRD-ABS-03, PRD-ABS-06, PRD-ABS-07: chosen approvers with two steps and
 * deputies, warnings, and the hours of a team.
 */

beforeEach(function () {
    foreach (['absences', 'timesheets', 'work'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2026-11-02 09:00:00');
    $this->person = function (string $name, string $role = 'employee'): User {
        $user = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en']);
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
        app()->forgetScopedInstances();

        return $user;
    };
    $this->told = fn (User $u) => AppNotification::query()->where('user_id', $u->id);
    $this->hr = ($this->person)('Hana', 'controller');
    $this->boss = ($this->person)('Boris');
    $this->deputy = ($this->person)('Dina');
    $this->ana = ($this->person)('Ana');
    $this->settings = function (array $values): void {
        app(Settings::class)->save('absences', ['region' => 'none', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false, ...$values], $this->hr);
        app()->forgetScopedInstances();
    };
    $this->ask = function (User $user, string $from, string $to, array $more = []): AbsenceRequest {
        $this->actingAs($user)->post('/absences', ['type' => 'vacation', 'start_date' => $from, 'end_date' => $to, ...$more])->assertSessionHasNoErrors();

        return AbsenceRequest::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    };
    $this->choose = fn (User $user, ?User $approver) => $this->actingAs($this->hr)->put("/absences/people/{$user->id}", ['year' => 2026, 'halves' => 40, 'carried_halves' => 0, 'approver_id' => $approver?->id]);
    $this->decide = fn (User $by, AbsenceRequest $r, string $what = 'approve') => $this->actingAs($by)->post('/absences/approvals', ['ids' => [$r->id], 'decision' => $what, 'reason' => 'No']);
    ($this->settings)([]);
});

it('lets the chosen person decide, and nobody else without the right', function () {
    $this->actingAs($this->boss)->get('/absences/approvals')->assertForbidden();
    ($this->choose)($this->ana, $this->ana)->assertSessionHasErrors('approver_id');
    ($this->choose)($this->ana, $this->boss)->assertSessionHasNoErrors();
    $request = ($this->ask)($this->ana, '2026-11-16', '2026-11-18');
    expect(($this->told)($this->boss)->count())->toBe(1)->and(($this->told)($this->hr)->count())->toBe(0);

    $this->actingAs($this->boss)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 1)->where('requests.0.type', 'vacation')->where('requests.0.waits_for', null));
    ($this->decide)($this->deputy, $request)->assertForbidden();
    // Not for others, only for the person they were chosen for.
    $other = ($this->ask)($this->deputy, '2026-11-16', '2026-11-16');
    ($this->decide)($this->boss, $other);
    expect($other->refresh()->status)->toBe('requested');
    ($this->decide)($this->boss, $request)->assertSessionHasNoErrors();
    expect($request->refresh()->status)->toBe('approved')->and($request->decided_by)->toBe($this->boss->id);

    ($this->choose)($this->ana, null);
    $this->actingAs($this->boss)->get('/absences/approvals')->assertForbidden();
});

it('asks the company second when it wants to', function () {
    ($this->settings)(['second_step' => true]);
    ($this->choose)($this->ana, $this->boss);
    $request = ($this->ask)($this->ana, '2026-11-16', '2026-11-18');
    $this->actingAs($this->hr)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.waits_for', 'Boris')->where('requests.0.first_by', null));
    ($this->decide)($this->boss, $request);
    expect($request->refresh()->status)->toBe('requested')->and($request->first_by)->toBe($this->boss->id)->and(($this->told)($this->hr)->count())->toBe(1);
    // The first step is done once.
    $this->actingAs($this->boss)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 0));
    $this->actingAs($this->hr)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.first_by', 'Boris')->where('requests.0.waits_for', null));
    ($this->decide)($this->hr, $request);
    expect($request->refresh()->status)->toBe('approved')->and($request->decided_by)->toBe($this->hr->id);

    // A no of the first one is final.
    $second = ($this->ask)($this->ana, '2026-12-01', '2026-12-01');
    ($this->decide)($this->boss, $second, 'reject');
    expect($second->refresh()->status)->toBe('rejected');
    // The request of the only person with the right needs no second one.
    ($this->settings)(['second_step' => true]);
    $admin = ($this->person)('Adem', 'admin');
    $this->actingAs($admin)->put("/absences/people/{$this->hr->id}", ['year' => 2026, 'halves' => 40, 'carried_halves' => 0, 'approver_id' => $this->boss->id])->assertSessionHasNoErrors();
    $admin->forceFill(['deactivated_at' => now()])->save();
    $own = ($this->ask)($this->hr, '2026-12-02', '2026-12-02');
    ($this->decide)($this->boss, $own);
    expect($own->refresh()->status)->toBe('approved');
});

it('lets the deputy decide while the chosen person is away', function () {
    ($this->choose)($this->ana, $this->boss);
    $away = ($this->ask)($this->boss, '2026-11-09', '2026-11-13', ['deputy_id' => null]);
    $away->update(['deputy_id' => $this->deputy->id]);
    ($this->decide)($this->hr, $away);
    $this->actingAs($this->deputy)->get('/absences/approvals')->assertForbidden();

    $this->travelTo('2026-11-10 09:00:00');
    auth()->logout();
    $this->flushSession();
    $request = ($this->ask)($this->ana, '2026-11-20', '2026-11-20');
    expect(($this->told)($this->deputy)->where('type', 'absences.requested')->count())->toBe(1);
    ($this->decide)($this->deputy, $request)->assertSessionHasNoErrors();
    expect($request->refresh()->decided_by)->toBe($this->deputy->id);
    $this->travelTo('2026-11-16 09:00:00');
    auth()->logout();
    $this->flushSession();
    $this->actingAs($this->deputy)->get('/absences/approvals')->assertForbidden();
});

it('warns of others who are away, milestones and sprints, and counts the hours of the team', function () {
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = fn (string $no, string $name) => Project::query()->create(['company_id' => $company->id, 'number' => $no, 'name' => $name, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
    [$portal, $secret] = [$project('P-00001', 'Portal'), $project('P-00002', 'Secret')];
    $role = ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id;
    foreach ([$this->ana, $this->boss, $this->deputy] as $user) {
        ProjectMember::query()->create(['project_id' => $portal->id, 'user_id' => $user->id, 'project_role_id' => $role]);
    }
    foreach ([[$portal, 'Go live', '2026-11-17', 'open'], [$portal, 'Reached', '2026-11-17', 'reached'], [$portal, 'Later', '2026-12-17', 'open'], [$secret, 'Hidden', '2026-11-17', 'open']] as [$p, $name, $day, $status]) {
        Milestone::query()->create(['project_id' => $p->id, 'name' => $name, 'due_date' => $day, 'status' => $status, 'billing_relevant' => false]);
    }
    Sprint::query()->create(['project_id' => $portal->id, 'name' => 'Sprint 1', 'state' => 'planned', 'start_date' => '2026-11-16', 'end_date' => '2026-11-20']);
    app()->forgetScopedInstances();
    ($this->decide)($this->hr, ($this->ask)($this->boss, '2026-11-16', '2026-11-17', ['type' => 'sick']));
    ($this->ask)($this->deputy, '2026-11-18', '2026-11-18');

    $names = fn (array $c): array => array_column($c, 'name');
    $url = '/absences?from=2026-11-17&to=2026-11-18';
    $headers = ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Absences::Absences', 'X-Inertia-Partial-Data' => 'conflicts', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())];
    $seen = $this->actingAs($this->ana)->get($url, $headers)->assertOk()->json('props.conflicts');
    // The open request of a colleague and the kind of the absence stay private.
    expect($names($seen))->toBe(['Boris', 'Sprint 1', 'Go live'])->and(json_encode($seen))->not->toContain('sick');
    $request = ($this->ask)($this->ana, '2026-11-17', '2026-11-18');
    $row = collect($this->actingAs($this->hr)->get('/absences/approvals')->original->getData()['page']['props']['requests'])->firstWhere('id', $request->id);
    expect($names($row['conflicts']))->toBe(['Boris', 'Sprint 1', 'Go live', 'Dina']);

    // 3 people, 5 days of 8 hours, 2 days of Boris approved, nothing else.
    expect(app(TeamHours::class)->between([$this->ana->id, $this->boss->id, $this->deputy->id], '2026-11-16', '2026-11-22'))->toBe(['full' => 7200, 'free' => 6240]);
    $this->actingAs($this->ana)->get("/tasks/projects/{$portal->id}/backlog")->assertInertia(fn (AssertableInertia $p) => $p->where('backlog.sprints.0.hours', ['full' => 7200, 'free' => 6240]));

    auth()->logout();
    $this->flushSession();
    $admin = ($this->person)('Adem', 'admin');
    ProjectMember::query()->create(['project_id' => $portal->id, 'user_id' => $admin->id, 'project_role_id' => $role]);
    app()->forgetScopedInstances();
    Sanctum::actingAs($admin, ['absences:read']);
    expect($names($this->getJson('/api/v1/absences/conflicts?from=2026-11-17&to=2026-11-18')->assertOk()->json('data')))->toBe(['Boris', 'Sprint 1', 'Ana', 'Go live', 'Dina']);
    $this->getJson('/api/v1/absences/conflicts?from=x&to=2026-11-18')->assertUnprocessable();
});

it('asks who may decide once per person in the team calendar, not once per waiting day', function () {
    ($this->choose)($this->ana, $this->boss)->assertSessionHasNoErrors();
    $count = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->boss)->get('/absences/team?month=2026-11&view=quarter')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    ($this->ask)($this->ana, '2026-11-16', '2026-11-16');
    $count();
    $one = $count();
    ($this->ask)($this->ana, '2026-12-07', '2026-12-11');

    expect($count())->toBe($one);
});

it('stays on the three months after an absence is cancelled there', function () {
    ($this->choose)($this->ana, $this->boss)->assertSessionHasNoErrors();
    $request = ($this->ask)($this->ana, '2026-12-07', '2026-12-07');

    $this->actingAs($this->boss)->post("/absences/{$request->id}/cancel?month=2026-11&view=quarter", ['reason' => 'No'])
        ->assertRedirect('/absences/team?month=2026-11&view=quarter');
    // Also where the month is one that moves on (QA of 0.28, L1).
    $request = ($this->ask)($this->ana, '2026-12-08', '2026-12-08');
    $this->actingAs($this->boss)->post("/absences/{$request->id}/cancel?month=last&view=quarter", ['reason' => 'No'])
        ->assertRedirect('/absences/team?month=last&view=quarter');
});
