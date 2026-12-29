<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackageRole;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/*
 * The overview of the work roles, and deleting one that has no history (S-1746).
 */

beforeEach(function () {
    // The page of the overview is new: tests do not need the built assets.
    $this->withoutVite();
    app(TenantModules::class)->enable('rates');
    app(TenantModules::class)->enable('quotes');
    $this->travelTo('2026-11-05 09:00:00');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true], null);
    $this->employee = roleUser('employee');
    $this->controller = roleUser('controller');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $this->architect = JobRole::query()->create(['name' => 'Architect']);
});

function roleUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** The role on the person, in the project and on the package. */
function assignEverywhere(JobRole $role): void
{
    UserJobRole::query()->create(['user_id' => test()->employee->id, 'job_role_id' => $role->id, 'valid_from' => '2026-01-01']);
    ProjectJobRole::query()->create(['project_id' => test()->project->id, 'user_id' => test()->employee->id, 'job_role_id' => $role->id]);
    app(WorkBreakdown::class)->people(test()->package->refresh(), null, [], [$role->id]);
}

function deleteRole(JobRole $role)
{
    return test()->actingAs(test()->controller)->from('/rates/job-roles')->delete("/rates/job-roles/{$role->id}");
}

/** @return list<array<string, mixed>> */
function roleRows(): array
{
    return test()->actingAs(test()->controller)->get('/rates/job-roles')->assertOk()->inertiaProps('roles');
}

/** @return array<string, int> what names the role and keeps it */
function refusedFor(JobRole $role): array
{
    $use = array_column(roleRows(), 'use', 'id')[$role->id];
    deleteRole($role)->assertRedirect('/rates/job-roles')->assertSessionHasErrors('role');
    expect(JobRole::query()->whereKey($role->id)->exists())->toBeTrue()
        ->and(array_column(roleRows(), 'deletable', 'id')[$role->id])->toBeFalse();

    return $use;
}

it('shows each role with its people, projects and work packages, retired ones marked (S-1746)', function () {
    assignEverywhere($this->architect);
    $old = JobRole::query()->create(['name' => 'Trainee']);
    $old->forceFill(['retired_at' => now()])->save();

    $this->actingAs($this->controller)->get('/rates/job-roles')->assertInertia(fn (AssertableInertia $p) => $p
        ->component('Rates::WorkRoles', false)
        ->where('roles.0.name', 'Architect')->where('roles.0.retired', false)->where('roles.0.deletable', true)
        ->where('roles.0.people.0.user', $this->employee->name)->where('roles.0.people.0.valid_from', '2026-01-01')->where('roles.0.people.0.valid_to', null)
        ->where('roles.0.projects.0.project', 'Portal')->where('roles.0.projects.0.user', $this->employee->name)
        ->where('roles.0.work_packages', 1)->where('roles.0.use', [])
        ->where('roles.1.name', 'Trainee')->where('roles.1.retired', true)->where('roles.1.people', []));
});

it('deletes a role without history with its assignments, and audits ids and counts (S-1746)', function () {
    $other = JobRole::query()->create(['name' => 'Developer']);
    assignEverywhere($this->architect);
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $other->id]);
    // Taken away earlier: still a record that names the role, so it goes too.
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->controller->id, 'job_role_id' => $this->architect->id, 'removed_at' => now()]);
    $assignment = UserJobRole::query()->sole()->id;

    deleteRole($this->architect)->assertSessionHasNoErrors()->assertRedirect('/rates/job-roles');

    expect(JobRole::query()->pluck('id')->all())->toBe([$other->id])
        ->and(UserJobRole::query()->count())->toBe(0)
        ->and(ProjectJobRole::query()->pluck('job_role_id')->all())->toBe([$other->id])
        ->and(WorkPackageRole::query()->count())->toBe(0);
    $audit = AuditEntry::query()->where('action', 'rates.job_role.deleted')->sole();
    expect($audit->subject_id)->toBe($this->architect->id)
        ->and($audit->contextData()['counts'])->toEqual(['people' => 1, 'projects' => 2, 'work_packages' => 1])
        ->and($audit->contextData()['removed']['people'])->toEqual([$assignment])
        ->and($audit->contextData()['removed']['work_packages'])->toEqual([$this->package->id]);
});

it('keeps a role a rate names, of any kind and also an ended one (S-1746)', function (string $kind, string $scope) {
    assignEverywhere($this->architect);
    $onProject = $scope === 'project';
    app(Rates::class)->add($scope, $onProject ? $this->project->id : $this->architect->id, '90', 'EUR', '2026-01-01', $this->controller, $kind, $onProject ? $this->architect->id : null);
    RateRule::query()->toBase()->update(['valid_to' => '2026-02-01']);

    expect(refusedFor($this->architect))->toEqual(['rates' => 1])
        ->and(UserJobRole::query()->count())->toBe(1)->and(WorkPackageRole::query()->count())->toBe(1);
})->with([['sales', 'job_role'], ['cost', 'job_role'], ['sales', 'project']]);

it('keeps a role that time or a running timer names (S-1746)', function () {
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->architect->id]);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    expect(refusedFor($this->architect))->toEqual(['time_entries' => 1]);

    TimeEntry::query()->toBase()->delete();
    app(Timers::class)->start($this->employee, $this->package->id, $this->architect->id);
    expect(refusedFor($this->architect))->toEqual(['timers' => 1]);
});

it('keeps a role that a recurring booking names (S-1750)', function () {
    RecurringBooking::query()->create(['user_id' => $this->employee->id, 'work_package_id' => $this->package->id, 'weekdays' => 1, 'minutes' => 30, 'valid_from' => '2026-11-02', 'job_role_id' => $this->architect->id]);

    expect(refusedFor($this->architect))->toEqual(['recurring_bookings' => 1]);
});

it('keeps a role that explains approved time without a job of its own (S-1746)', function () {
    $approve = function (string $date): void {
        $entry = app(Timesheets::class)->book($this->employee, $this->package->id, $date, 60, null);
        app(Timesheets::class)->submitWeek($this->employee, $date);
        app(Timesheets::class)->approve($this->controller, [$entry->id]);
    };
    $approve('2026-11-03');
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $this->architect->id, 'valid_from' => '2026-11-04']);
    // Time before the person held the role says nothing about it.
    expect(array_column(roleRows(), 'deletable'))->toBe([true]);

    $approve('2026-11-04');
    expect(refusedFor($this->architect))->toEqual(['time_entries' => 1]);
});

it('keeps a role a quote line names, also while the quotes module is off (S-1746)', function () {
    $quote = app(Quotes::class)->create($this->company->id, 'Offer', $this->controller);
    app(Quotes::class)->save($quote, ['title' => 'Offer', 'valid_until' => '2026-12-31', 'discount_ppm' => 0, 'intro' => null, 'closing' => null, 'lines' => [['id' => null, 'kind' => 'hours', 'job_role_id' => $this->architect->id, 'description' => 'Design', 'quantity' => '2', 'unit' => 'hour', 'unit_price' => '100', 'unit_cost' => null, 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included']]], $this->controller, true);
    app(TenantModules::class)->disable('quotes');

    expect(refusedFor($this->architect))->toEqual(['quote_lines' => 1]);
});

it('says in the refusal where the role is used (S-1746)', function () {
    app(Rates::class)->add('job_role', $this->architect->id, '90', 'EUR', '2026-01-01', $this->controller);
    $this->controller->forceFill(['locale' => 'en'])->save();

    $said = $this->actingAs($this->controller)->deleteJson("/rates/job-roles/{$this->architect->id}")->assertUnprocessable()->json('errors.role.0');

    expect($said)->toContain('1 rate')->toContain('Retire');
});

it('gives no rate, package or quote line to a role that was deleted meanwhile (S-1746)', function () {
    $gone = $this->architect->id;
    deleteRole($this->architect)->assertSessionHasNoErrors();

    expect(fn () => app(Rates::class)->add('job_role', $gone, '90', 'EUR', '2026-01-01', $this->controller))->toThrow(ValidationException::class)
        ->and(fn () => app(Rates::class)->add('project', $this->project->id, '90', 'EUR', '2026-01-01', $this->controller, 'sales', $gone))->toThrow(ValidationException::class)
        ->and(fn () => app(WorkBreakdown::class)->people($this->package, null, [], [$gone]))->toThrow(ValidationException::class)
        ->and(RateRule::query()->count())->toBe(0)->and(WorkPackageRole::query()->count())->toBe(0);
    expect(app(ProjectDirectory::class)->packageRoles($this->package->id))->toBe([]);
});

it('knows every table that names a work role (S-1746)', function () {
    // Of this database only: a MariaDB server also lists those of the test processes beside it.
    $with = array_values(array_filter(Schema::getTableListing(Schema::getCurrentSchemaName(), false), fn (string $table): bool => Schema::hasColumn($table, 'job_role_id')));

    // A new table here needs an answer in a JobRoleUse (or in WorkRoles for rates itself), else a delete leaves it behind.
    expect($with)->toEqualCanonicalizing(['rate_rules', 'user_job_roles', 'project_job_roles', 'work_package_roles', 'contract_role_quotas', 'time_entries', 'timers', 'recurring_bookings', 'quote_lines']);
});

it('refuses the overview and the deletion without the rights (S-1746)', function () {
    $this->actingAs($this->employee)->get('/rates/job-roles')->assertForbidden();
    $this->actingAs($this->employee)->delete("/rates/job-roles/{$this->architect->id}")->assertForbidden();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_sales']);
    app()->forgetScopedInstances();
    $this->actingAs($this->controller)->get('/rates/job-roles')->assertForbidden();
    $this->actingAs($this->controller)->delete("/rates/job-roles/{$this->architect->id}")->assertForbidden();

    expect(JobRole::query()->count())->toBe(1);
});

it('neither lists nor deletes a role of another company (S-1746)', function () {
    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): JobRole => JobRole::query()->create(['name' => 'Foreign']));

    expect(array_column(roleRows(), 'name'))->toBe(['Architect']);
    $this->actingAs($this->controller)->delete("/rates/job-roles/{$foreign->id}")->assertNotFound();
    $this->actingAs($this->controller)->delete('/rates/job-roles/'.strtolower((string) Str::ulid()))->assertNotFound();
    expect(app(TenantContext::class)->run($other, fn (): int => JobRole::query()->count()))->toBe(1);
});

it('lists and deletes work roles by the API only with scope and permission (S-1746)', function () {
    foreach (['controller', 'employee'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
    app()->forgetScopedInstances();
    assignEverywhere($this->architect);
    $used = JobRole::query()->create(['name' => 'Developer']);
    app(Rates::class)->add('job_role', $used->id, '80', 'EUR', '2026-01-01', $this->controller);
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $read = $token($this->controller, ['rates:read']);
    $write = $token($this->controller, ['rates:write']);
    $none = $token($this->employee, ['rates:read', 'rates:write']);
    $url = '/api/v1/rates/job-roles';
    $as = function (string $secret) {
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $as($none)->getJson($url)->assertForbidden();
    $as($none)->deleteJson("{$url}/{$this->architect->id}")->assertForbidden();
    $as($write)->getJson($url)->assertForbidden();
    $as($read)->deleteJson("{$url}/{$this->architect->id}")->assertForbidden();
    $as($read)->getJson($url)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $this->architect->id)->assertJsonPath('data.0.deletable', true)->assertJsonPath('data.0.work_packages', 1)
        ->assertJsonPath('data.0.people.0.user_id', $this->employee->id)->assertJsonPath('data.0.projects.0.project_id', $this->project->id)
        ->assertJsonPath('data.1.deletable', false)->assertJsonPath('data.1.use.rates', 1);
    $as($write)->deleteJson("{$url}/{$used->id}")->assertUnprocessable()->assertJsonValidationErrors('role');
    $as($write)->deleteJson("{$url}/{$this->architect->id}")->assertOk()->assertJsonPath('id', $this->architect->id)->assertJsonPath('removed.work_packages', 1);
    expect(JobRole::query()->pluck('id')->all())->toBe([$used->id]);
});

it('goes back to the page a role was changed on (S-1746)', function () {
    $page = $this->actingAs($this->controller)->from('/rates/job-roles');
    $page->post('/rates/job-roles', ['name' => 'Tester'])->assertRedirect('/rates/job-roles');
    $page->put("/rates/job-roles/{$this->architect->id}", ['name' => 'Architect', 'retired' => true])->assertRedirect('/rates/job-roles');
    $tester = JobRole::query()->where('name', 'Tester')->sole()->id;
    $page->post('/rates/job-roles/assign', ['user_id' => $this->employee->id, 'job_role_id' => $tester, 'valid_from' => '2026-11-05'])->assertRedirect('/rates/job-roles');
    $page->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $tester])->assertRedirect('/rates/job-roles');
});

// The first role somebody was given in a project names their approved time without a job (S-1746 review).
it('keeps a role that was once given in a project where approved time has no job of its own', function () {
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->architect->id, 'removed_at' => now()]);
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 60, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-04');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);

    expect(refusedFor($this->architect))->toEqual(['time_entries' => 1]);
});

it('counts no cost rates to who may not see costs, and still keeps the role', function () {
    RateRule::query()->create(['kind' => 'cost', 'scope' => 'job_role', 'scope_id' => $this->architect->id, 'rate' => '50', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_cost']);
    app()->forgetScopedInstances();

    expect(array_column(roleRows(), 'use', 'id')[$this->architect->id])->toBe([])
        ->and(array_column(roleRows(), 'deletable', 'id')[$this->architect->id])->toBeFalse();
});

it('does not tell the number of cost rates in the refusal to who may not see costs', function () {
    RateRule::query()->create(['kind' => 'cost', 'scope' => 'job_role', 'scope_id' => $this->architect->id, 'rate' => '50', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_cost']);
    app()->forgetScopedInstances();

    deleteRole($this->architect)->assertSessionHasErrors(['role' => __('rates:errors.role_in_use_hidden')]);
    expect(JobRole::query()->whereKey($this->architect->id)->exists())->toBeTrue();
});

it('offers neither accounts of customers nor the technical account for rates and work roles', function () {
    $lena = User::factory()->create(['user_type' => 'portal', 'name' => 'Lena Synthetic']);
    $robot = User::factory()->create(['user_type' => 'service', 'name' => 'Service desk']);
    $this->actingAs($this->controller);
    foreach (['/rates', '/rates/job-roles'] as $page) {
        $people = array_column($this->get($page)->assertOk()->viewData('page')['props']['choices']['user'], 'value');
        expect($people)->toContain($this->controller->id)->not->toContain($lena->id)->not->toContain($robot->id);
    }
});
