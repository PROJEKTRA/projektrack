<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Http\Middleware\HandleInertiaRequests;
use App\I18n\StringCatalog;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Domain\WorkPackageAssignee;

/*
 * S-0940 projects and team, S-0941 contracts (rounding), S-0942 work packages.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->company = projectCompany();
});

function projectCompany(): Company
{
    return Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function projectUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, mixed> $changes */
function projectInput(array $changes = []): array
{
    return array_replace(['name' => 'GG Operations', 'company_id' => test()->company->id, 'billing_model' => 'time_and_material', 'start_date' => '2026-10-01', 'end_date' => '2027-03-31', 'budget_minutes' => 18000, 'currency' => 'EUR'], $changes);
}

function newProject(User $lead): Project
{
    test()->actingAs($lead)->post('/projects', projectInput())->assertSessionHasNoErrors();

    return Project::query()->latest('id')->firstOrFail();
}

function join_(Project $project, User $user, string $role): ProjectMember
{
    return ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
}

it('creates a project that is active and green, led by its creator', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);

    expect($project->number)->toBe('P-00001')->and($project->status)->toBe('active')->and(app(HealthRules::class)->health($project, 0))->toBe('green')
        ->and(AuditEntry::query()->where('action', 'projects.project.created')->count())->toBe(1);
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->component('Projects::Projects', false)->where('projects.data.0.name', 'GG Operations')->missing('projects.data.0.health'));
    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('project.members.0.name', $lead->name)->where('form.can.wbs', true));
});

it('turns amber at the threshold and red above the budget', function (int $minutes, string $health) {
    $project = newProject(projectUser('project_lead'));
    $project->update(['budget_minutes' => 18000, 'amber_percent' => 90]);
    expect(app(HealthRules::class)->health($project, $minutes))->toBe($health);
})->with([[16199, 'green'], [16200, 'amber'], [16560, 'amber'], [18000, 'amber'], [18001, 'red']]);

it('shows the health from booked time', function () {
    $project = newProject(projectUser('project_lead'));
    app()->bind(BookedTime::class, fn () => new class($project->id) implements BookedTime
    {
        public function __construct(private string $id) {}

        public function minutesByProject(array $projectIds): array
        {
            return [$this->id => 16560];
        }

        public function minutesByWorkPackage(string $projectId): array
        {
            return [];
        }

        public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
        {
            return 0;
        }
    });
    $this->actingAs(projectUser('controller'))->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->where('projects.data.0.health', 'amber'));
});

it('hides the money budget without permission', function () {
    $controller = projectUser('controller');
    $project = newProject($controller);
    $this->put("/projects/{$project->id}", projectInput(['budget_minor' => 3000000]))->assertSessionHasNoErrors();
    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('project.budget_minor', 3000000));

    $lead = projectUser('project_lead');
    join_($project, $lead, 'project_lead');
    $this->actingAs($lead)->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p->missing('project.budget_minor')->missing('project.budget_minutes')->missing('project.health'));
    $this->put("/projects/{$project->id}", projectInput(['budget_minor' => 1]))->assertForbidden();
    $this->put("/projects/{$project->id}", projectInput(['currency' => 'USD']))->assertForbidden();
    $this->put("/projects/{$project->id}", Arr::except(projectInput(['name' => 'Renamed']), ['budget_minutes']))->assertSessionHasNoErrors();
    expect($project->refresh()->budget_minor)->toBe(3000000)->and($project->name)->toBe('Renamed');
});

it('shows a project lead only own projects', function () {
    $project = newProject(projectUser('controller'));
    $lead = projectUser('project_lead');

    $this->actingAs($lead)->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->has('projects.data', 0));
    $this->get("/projects/{$project->id}")->assertForbidden();
    join_($project, $lead, 'project_lead');
    app()->forgetScopedInstances();
    $this->get("/projects/{$project->id}")->assertOk();
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->has('projects.data', 1));

    ProjectMember::query()->where('user_id', $lead->id)->update(['left_on' => now()->subDays(2)->toDateString()]);
    app()->forgetScopedInstances();
    $this->get("/projects/{$project->id}")->assertForbidden();
    $this->actingAs(projectUser('employee'))->post('/projects', projectInput())->assertForbidden();
});

it('refuses wrong projects', function (array $changes, string $field) {
    $this->actingAs(projectUser('controller'))->post('/projects', projectInput($changes))->assertSessionHasErrors($field);
})->with([
    'end before start' => [['end_date' => '2026-09-30'], 'end_date'],
    'unknown customer' => [['company_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'company_id'],
    'negative budget' => [['budget_minutes' => -1], 'budget_minutes'],
    'status of a new project' => [['status' => 'closed'], 'status'],
]);

it('refuses a currency that does not exist', function () {
    $this->actingAs(projectUser('controller'))->post('/projects', projectInput(['currency' => 'XXQ']))->assertSessionHasErrors('currency');
    expect(Project::query()->count())->toBe(0);
});

it('offers BAM, EUR, USD and the base currency for a new project', function (string $currency, bool $valid) {
    $this->tenant->update(['base_currency' => 'CHF']);
    $response = $this->actingAs(projectUser('controller'))->post('/projects', projectInput(['currency' => $currency]));
    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('currency');
    expect(Project::query()->count())->toBe($valid ? 1 : 0);
})->with([['BAM', true], ['EUR', true], ['USD', true], ['CHF', true], ['GBP', false], ['JPY', false]]);

it('keeps the stored currency of a project valid when it is edited', function () {
    $project = newProject(projectUser('controller'));
    $project->update(['currency' => 'GBP']);

    $this->put("/projects/{$project->id}", projectInput(['currency' => 'GBP', 'name' => 'Renamed']))->assertSessionHasNoErrors();
    $this->put("/projects/{$project->id}", projectInput(['currency' => 'JPY']))->assertSessionHasErrors('currency');
    expect($project->refresh()->currency)->toBe('GBP')->and($project->name)->toBe('Renamed');
});

it('takes the limits of budget and threshold', function (array $changes, bool $valid) {
    $response = $this->actingAs(projectUser('controller'))->post('/projects', projectInput($changes));
    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors(array_key_first($changes));
    expect(Project::query()->count())->toBe($valid ? 1 : 0);
})->with([
    [['budget_minutes' => 60000000], true], [['budget_minutes' => 60000001], false], [['budget_minutes' => '1.5'], false],
    [['budget_minor' => 1000000000000], true], [['budget_minor' => 1000000000001], false],
    [['amber_percent' => 100], true], [['amber_percent' => 101], false], [['amber_percent' => 0], false],
    [['end_date' => '2028-02-29'], true], [['end_date' => '2027-02-29'], false], [['end_date' => '2026-10-01'], true],
    [['name' => str_repeat('x', 192)], false],
]);

it('manages the team and never grants more than one holds', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $employee = projectUser('employee');
    $member = ProjectRole::query()->where('key', 'project_member')->firstOrFail();

    $add = fn (): TestResponse => $this->post("/projects/{$project->id}/members", ['user_id' => $employee->id, 'project_role_id' => $member->id]);
    $add()->assertSessionHasNoErrors();
    $add()->assertSessionHasErrors('user_id');
    $row = ProjectMember::query()->where('user_id', $employee->id)->sole();
    $this->delete("/projects/{$project->id}/members/{$row->id}")->assertSessionHasNoErrors();
    expect(ProjectMember::query()->where('user_id', $employee->id)->exists())->toBeFalse();

    app(RoleManager::class)->grantInProject($member, ['projects.budget.view']);
    app()->forgetScopedInstances();
    $add()->assertForbidden();
});

// BL-033: the user type changes together with the team, never after it.
it('changes the user type inside the transaction of the team change', function () {
    $admin = projectUser('admin');
    $project = newProject($admin);
    $employee = projectUser('employee');
    $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    expect($employee->user_type)->toBe(UserType::Light);
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'user_type')) {
            $levels[] = DB::transactionLevel();
        }
    });
    $outside = DB::transactionLevel();

    $this->post("/projects/{$project->id}/members", ['user_id' => $employee->id, 'project_role_id' => $lead->id])->assertSessionHasNoErrors();
    expect($employee->refresh()->user_type)->toBe(UserType::Full);
    $row = ProjectMember::query()->where('user_id', $employee->id)->sole();
    $this->delete("/projects/{$project->id}/members/{$row->id}")->assertSessionHasNoErrors();

    expect($employee->refresh()->user_type)->toBe(UserType::Light)
        ->and($levels)->toHaveCount(2)
        ->and(min($levels))->toBeGreaterThan($outside);
});

it('numbers nested work packages and renumbers on move', function () {
    $project = newProject(projectUser('project_lead'));
    $post = fn (string $name, ?string $parent = null): TestResponse => $this->post("/projects/{$project->id}/work-packages", ['name' => $name, 'parent_id' => $parent, 'billable' => true])->assertSessionHasNoErrors();
    $id = fn (string $name): string => WorkPackage::query()->where('name', $name)->sole()->id;
    $codes = fn (): array => WorkPackage::query()->orderBy('path')->pluck('wbs_code', 'name')->all();

    $post('Project management');
    $post('Consulting');
    $post('Development');
    $post('Backend', $id('Development'));
    expect($codes())->toBe(['Project management' => '1', 'Consulting' => '2', 'Development' => '3', 'Backend' => '3.1']);

    $before = $id('Backend');
    $this->post("/projects/{$project->id}/work-packages/{$before}/move", ['parent_id' => $id('Consulting'), 'place' => 0])->assertSessionHasNoErrors();
    expect($codes())->toBe(['Project management' => '1', 'Consulting' => '2', 'Backend' => '2.1', 'Development' => '3'])->and($id('Backend'))->toBe($before);

    $this->post("/projects/{$project->id}/work-packages/{$id('Development')}/move", ['parent_id' => null, 'place' => 0]);
    expect($codes())->toBe(['Development' => '1', 'Project management' => '2', 'Consulting' => '3', 'Backend' => '3.1']);

    $this->post("/projects/{$project->id}/work-packages/{$id('Consulting')}/move", ['parent_id' => $id('Backend'), 'place' => 0])->assertSessionHasErrors('parent_id');
    expect($codes()['Consulting'])->toBe('3');
});

it('keeps more than nine siblings in order and refuses a seventh level', function () {
    $project = newProject(projectUser('project_lead'));
    $wbs = app(WorkBreakdown::class);
    foreach (range(1, 11) as $i) {
        $wbs->add($project, ['name' => "P{$i}", 'billable' => true], null);
    }
    expect(WorkPackage::query()->orderBy('path')->pluck('wbs_code')->all())->toBe(array_map(strval(...), range(1, 11)));

    $parent = WorkPackage::query()->orderBy('path')->firstOrFail()->id;
    foreach (range(2, 6) as $level) {
        $parent = $wbs->add($project, ['name' => "L{$level}", 'billable' => true], $parent)->id;
    }
    expect(fn () => $wbs->add($project, ['name' => 'L7', 'billable' => true], $parent))->toThrow(ValidationException::class)
        ->and(WorkPackage::query()->where('name', 'L7')->exists())->toBeFalse();
});

it('lets only members book, on open packages, in the project period', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    $employee = projectUser('employee');
    $directory = app(ProjectDirectory::class);

    expect($directory->mayBook($employee->id, $package->id, '2026-11-24'))->toBeFalse();
    join_($project, $employee, 'project_member');
    expect($directory->mayBook($employee->id, $package->id, '2026-11-24'))->toBeTrue()
        ->and($directory->mayBook($employee->id, $package->id, '2026-09-30'))->toBeFalse()
        ->and($directory->mayBook($employee->id, $package->id, '2027-03-31'))->toBeTrue()
        ->and($directory->bookable($employee->id, '2026-11-24')[0]['project'])->toBe('GG Operations');
    $package->update(['status' => 'closed']);
    expect($directory->mayBook($employee->id, $package->id, '2026-11-24'))->toBeFalse()
        ->and($directory->workPackages([$package->id])[$package->id]['name'])->toBe('Consulting');
    $package->update(['status' => 'open']);
    $project->update(['status' => 'on_hold']);
    expect($directory->bookable($employee->id, '2026-11-24'))->toBe([]);
});

it('takes the rounding from the contract of the package', function () {
    $controller = projectUser('controller');
    $project = newProject($controller);
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 15, 'minimum_minutes' => 15])->assertSessionHasNoErrors();
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-2026-03', 'contract_type' => 'retainer', 'status' => 'active', 'rounding_minutes' => 15, 'minimum_minutes' => 15])->assertSessionHasErrors('number');
    $contract = Contract::query()->sole();
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'A', 'billable' => true, 'contract_id' => $contract->id], null);
    $free = app(WorkBreakdown::class)->add($project, ['name' => 'B', 'billable' => true], null);

    // The rule of time booked on the contract of the package, or on none (FIN-12 of 0.11).
    expect(app(ProjectDirectory::class)->roundings([['project' => $package->project_id, 'contract' => $package->contract_id]])[0])->toBe(['rounding' => 15, 'minimum' => 15])
        ->and(app(ProjectDirectory::class)->roundings([['project' => $free->project_id, 'contract' => $free->contract_id]])[0])->toBe(['rounding' => 1, 'minimum' => 0]);
});

it('never mixes projects or tenants', function () {
    $controller = projectUser('controller');
    $project = newProject($controller);
    $second = newProject($controller);
    $package = app(WorkBreakdown::class)->add($second, ['name' => 'Other', 'billable' => true], null);
    $contract = Contract::query()->create(['project_id' => $second->id, 'number' => 'X', 'contract_type' => 'retainer', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);

    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'x', 'billable' => true])->assertNotFound();
    $this->post("/projects/{$project->id}/work-packages", ['name' => 'x', 'billable' => true, 'parent_id' => $package->id])->assertNotFound();
    $this->post("/projects/{$project->id}/work-packages", ['name' => 'x', 'billable' => true, 'contract_id' => $contract->id])->assertSessionHasErrors('contract_id');

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, function () {
        $company = projectCompany();

        return Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
    });
    $foreignUser = User::factory()->for($other)->make()->forceFill(['tenant_id' => $other->id]);
    app(TenantContext::class)->run($other, fn () => $foreignUser->save());

    $this->get("/projects/{$foreign->id}")->assertNotFound();
    $this->put("/projects/{$foreign->id}", projectInput())->assertNotFound();
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->has('projects.data', 2));
    $this->post('/projects', projectInput(['company_id' => $foreign->company_id]))->assertSessionHasErrors('company_id');
    $this->post("/projects/{$project->id}/members", ['user_id' => $foreignUser->id, 'project_role_id' => ProjectRole::query()->firstOrFail()->id])->assertNotFound();
});

it('moves the amber threshold with the setting of the project', function () {
    $this->actingAs(projectUser('controller'))->post('/projects', projectInput(['amber_percent' => 95]))->assertSessionHasNoErrors();
    $project = Project::query()->sole();
    app()->bind(BookedTime::class, fn () => new class($project->id) implements BookedTime
    {
        public function __construct(private string $id) {}

        public function minutesByProject(array $projectIds): array
        {
            // 92 % of 300 h.
            return [$this->id => 16560];
        }

        public function minutesByWorkPackage(string $projectId): array
        {
            return [];
        }

        public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
        {
            return 0;
        }
    });

    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->where('projects.data.0.health', 'green'));
    $this->put("/projects/{$project->id}", projectInput(['amber_percent' => 90]))->assertSessionHasNoErrors();
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->where('projects.data.0.health', 'amber'));
});

it('hides the money budget in the API without permission', function () {
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR', 'budget_minutes' => 18000, 'budget_minor' => 3000000]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    $lead = projectUser('project_lead');
    join_($project, $lead, 'project_lead');
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($lead, 't', ['projects:read'], 30)['secret'];

    $this->withToken($secret)->getJson("/api/v1/projects/{$project->id}")->assertOk()
        ->assertJsonMissingPath('budget_minutes')
        ->assertJsonMissingPath('budget_minor');
});

it('notifies the project lead and the controller once when a contract reaches 70 percent', function () {
    $controller = projectUser('controller');
    $project = newProject($controller);
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minutes' => 6000, 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $contract = Contract::query()->sole();
    $lead = projectUser('project_lead');
    join_($project, $lead, 'project_lead');
    $employee = projectUser('employee');
    join_($project, $employee, 'project_member');

    $reach = fn (int $minutes) => DB::transaction(fn () => app(BudgetWatch::class)->approved($contract->id, fn (): int => $minutes));
    $count = fn (User $user): int => AppNotification::query()->where('user_id', $user->id)->where('type', 'projects.budget')->count();

    $reach(4199);
    expect($count($lead))->toBe(0)->and($count($controller))->toBe(0);
    $reach(4200);
    expect($count($lead))->toBe(1)->and($count($controller))->toBe(1)->and($count($employee))->toBe(0);
    $reach(4300);
    expect($count($lead))->toBe(1)->and($count($controller))->toBe(1);
});

it('offers every contract type of a statement of work', function () {
    $project = newProject(projectUser('controller'));
    $types = ['framework', 'call_off', 'time_and_material', 'fixed_price', 'hour_package', 'retainer', 'maintenance'];
    foreach ($types as $i => $type) {
        $this->post("/projects/{$project->id}/contracts", ['number' => "SOW-{$i}", 'contract_type' => $type, 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    }
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-X', 'contract_type' => 'barter', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasErrors('contract_type');

    expect(Contract::query()->orderBy('number')->pluck('contract_type')->all())->toBe($types);
    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('project.contracts', 7));
});

it('lets a project hold several contracts and links a package to one of them at a time', function () {
    $project = newProject(projectUser('controller'));
    $contract = fn (string $number, int $rounding) => $this->post("/projects/{$project->id}/contracts", ['number' => $number, 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => $rounding, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $contract('SOW-2026-03', 15);
    $contract('SOW-2026-04', 30);
    [$first, $second] = Contract::query()->orderBy('number')->get()->all();

    $this->post("/projects/{$project->id}/work-packages", ['name' => 'Consulting', 'billable' => true, 'contract_id' => $first->id])->assertSessionHasNoErrors();
    $package = WorkPackage::query()->sole();
    expect($package->contract_id)->toBe($first->id)->and(app(ProjectDirectory::class)->roundings([['project' => $package->project_id, 'contract' => $package->contract_id]])[0]['rounding'])->toBe(15);

    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Consulting', 'billable' => true, 'contract_id' => [$first->id, $second->id]])->assertSessionHasErrors('contract_id');
    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Consulting', 'billable' => true, 'contract_id' => $second->id])->assertSessionHasNoErrors();
    expect($package->refresh()->contract_id)->toBe($second->id)
        ->and(app(ProjectDirectory::class)->roundings([['project' => $package->project_id, 'contract' => $package->contract_id]])[0]['rounding'])->toBe(30)
        ->and(Contract::query()->where('project_id', $project->id)->count())->toBe(2);
});

it('keeps the attributes of a work package', function () {
    $project = newProject(projectUser('controller'));
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $contract = Contract::query()->sole();
    $attributes = ['name' => 'Backend', 'planned_minutes' => 2400, 'start_date' => '2026-11-02', 'end_date' => '2026-11-30', 'percent_complete' => 40, 'billable' => false, 'contract_id' => $contract->id, 'service_category' => 'development'];

    $this->post("/projects/{$project->id}/work-packages", $attributes)->assertSessionHasNoErrors();
    $package = WorkPackage::query()->sole();
    $this->put("/projects/{$project->id}/work-packages/{$package->id}", [...$attributes, 'status' => 'closed'])->assertSessionHasNoErrors();

    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('project.work_packages.0.planned_minutes', 2400)
        ->where('project.work_packages.0.start_date', '2026-11-02')
        ->where('project.work_packages.0.end_date', '2026-11-30')
        ->where('project.work_packages.0.percent_complete', 40)
        ->where('project.work_packages.0.status', 'closed')
        ->where('project.work_packages.0.billable', false)
        ->where('project.work_packages.0.contract_id', $contract->id)
        ->where('project.work_packages.0.service_category', 'development'));
    // Other modules read the category through the contract (S-0953).
    expect(app(ProjectDirectory::class)->workPackages([$package->id])[$package->id]['category'])->toBe('development');
});

it('refuses wrong attributes of a work package', function (array $changes, string $field) {
    $project = newProject(projectUser('controller'));
    $this->post("/projects/{$project->id}/work-packages", [...['name' => 'Backend', 'billable' => true], ...$changes])->assertSessionHasErrors($field);
    expect(WorkPackage::query()->count())->toBe(0);
})->with([
    'unknown service category' => [['service_category' => 'sales'], 'service_category'],
    'more than complete' => [['percent_complete' => 101], 'percent_complete'],
    'end before start' => [['start_date' => '2026-11-30', 'end_date' => '2026-11-02'], 'end_date'],
    'negative plan' => [['planned_minutes' => -1], 'planned_minutes'],
    'hours as a fraction' => [['planned_minutes' => '1.5'], 'planned_minutes'],
]);

it('names every service category in Bosnian and English', function () {
    $catalog = app(StringCatalog::class);
    foreach (WorkPackage::CATEGORIES as $category) {
        $bs = $catalog->message('bs', "projects:category.{$category}");
        $en = $catalog->message('en', "projects:category.{$category}");
        expect($bs)->toBeString()->not->toBe('')
            ->and($en)->toBeString()->not->toBe('')
            ->and($bs)->not->toBe($en);
    }
});

/*
 * S-0942 (BL-044): one owner and several assignees per work package, all
 * members of the project. Assignees do not limit booking yet.
 */

it('sets owner and assignees of a work package from the members of the project', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $ana = projectUser('employee');
    $ben = projectUser('employee');
    join_($project, $ana, 'project_member');
    join_($project, $ben, 'project_member');

    $this->post("/projects/{$project->id}/work-packages", ['name' => 'Backend', 'billable' => true, 'owner_id' => $ana->id, 'assignee_ids' => [$ana->id, $ben->id]])->assertSessionHasNoErrors();
    $package = WorkPackage::query()->sole();
    expect($package->owner_id)->toBe($ana->id)
        ->and(app(WorkBreakdown::class)->assigneeIds($package->id))->toEqualCanonicalizing([$ana->id, $ben->id]);

    // A form without the fields keeps them.
    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Backend API', 'billable' => true])->assertSessionHasNoErrors();
    expect($package->refresh()->owner_id)->toBe($ana->id)->and(WorkPackageAssignee::query()->count())->toBe(2);

    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Backend API', 'billable' => true, 'owner_id' => $ben->id, 'assignee_ids' => [$ben->id]])->assertSessionHasNoErrors();
    expect($package->refresh()->owner_id)->toBe($ben->id)
        ->and(app(WorkBreakdown::class)->assigneeIds($package->id))->toBe([$ben->id])
        ->and(AuditEntry::query()->where('action', 'projects.work_package.updated')->latest('seq')->firstOrFail()->contextData()['fields'])->toBe(['owner_id', 'assignee_ids']);

    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('project.work_packages.0.owner_id', $ben->id)
        ->where('project.work_packages.0.assignee_ids', [$ben->id])
        ->where('project.members', fn ($members): bool => collect($members)->pluck('user_id')->sort()->values()->all() === collect([$lead->id, $ana->id, $ben->id])->sort()->values()->all()));

    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Backend API', 'billable' => true, 'owner_id' => null, 'assignee_ids' => []])->assertSessionHasNoErrors();
    expect($package->refresh()->owner_id)->toBeNull()->and(WorkPackageAssignee::query()->count())->toBe(0);
});

it('refuses owners and assignees who are not members of the project', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $outsider = projectUser('employee');
    $gone = projectUser('employee');
    join_($project, $gone, 'project_member')->update(['left_on' => now()->subDay()->toDateString()]);
    $this->post("/projects/{$project->id}/work-packages", ['name' => 'Backend', 'billable' => true])->assertSessionHasNoErrors();
    $package = WorkPackage::query()->sole();
    $put = fn (array $people): TestResponse => $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Renamed', 'billable' => true, ...$people]);

    $put(['owner_id' => $outsider->id])->assertSessionHasErrors('owner_id');
    $put(['assignee_ids' => [$lead->id, $outsider->id]])->assertSessionHasErrors('assignee_ids');
    $put(['owner_id' => $gone->id])->assertSessionHasErrors('owner_id');
    $put(['assignee_ids' => [$lead->id, $lead->id]])->assertSessionHasErrors('assignee_ids.0');
    $put(['owner_id' => 'nobody'])->assertSessionHasErrors('owner_id');
    $this->post("/projects/{$project->id}/work-packages", ['name' => 'Other', 'billable' => true, 'owner_id' => $outsider->id])->assertSessionHasErrors('owner_id');

    // Nothing of a refused change is kept.
    expect($package->refresh()->name)->toBe('Backend')->and($package->owner_id)->toBeNull()
        ->and(WorkPackage::query()->count())->toBe(1)->and(WorkPackageAssignee::query()->count())->toBe(0);
    $put(['owner_id' => $lead->id, 'assignee_ids' => [$lead->id]])->assertSessionHasNoErrors();
});

it('lets only those who change the work breakdown set owner and assignees', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $employee = projectUser('employee');
    join_($project, $employee, 'project_member');
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);

    $this->actingAs($employee)->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Backend', 'billable' => true, 'owner_id' => $employee->id, 'assignee_ids' => [$employee->id]])->assertForbidden();
    expect($package->refresh()->owner_id)->toBeNull()->and(WorkPackageAssignee::query()->count())->toBe(0);
});

it('releases owner and assignees when the person leaves the team', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $ana = projectUser('employee');
    $member = join_($project, $ana, 'project_member');
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);
    app(WorkBreakdown::class)->people($package, $ana->id, [$ana->id, $lead->id]);

    $this->actingAs($lead)->delete("/projects/{$project->id}/members/{$member->id}")->assertSessionHasNoErrors();
    expect($package->refresh()->owner_id)->toBeNull()
        ->and(app(WorkBreakdown::class)->assigneeIds($package->id))->toBe([$lead->id]);
});

it('keeps booking open to every member, assigned or not', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $ana = projectUser('employee');
    $ben = projectUser('employee');
    join_($project, $ana, 'project_member');
    join_($project, $ben, 'project_member');
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);
    app(WorkBreakdown::class)->people($package, $ana->id, [$ana->id]);

    expect(app(ProjectDirectory::class)->mayBook($ben->id, $package->id, '2026-11-24'))->toBeTrue()
        ->and(app(ProjectDirectory::class)->mayBook($ana->id, $package->id, '2026-11-24'))->toBeTrue();
});

it('shows and sets owner and assignees over the API', function () {
    $admin = projectUser('admin');
    $project = newProject($admin);
    $ana = projectUser('employee');
    join_($project, $ana, 'project_member');
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);
    $secret = app(ApiTokens::class)->create($admin, 't', ['projects:read', 'projects:write'], 30)['secret'];
    $url = "/api/v1/projects/{$project->id}/work-packages/{$package->id}/people";

    $this->withToken($secret)->putJson($url, ['owner_id' => $ana->id, 'assignee_ids' => [$ana->id, $admin->id]])->assertOk()
        ->assertJsonPath('owner_id', $ana->id)
        ->assertJsonCount(2, 'assignee_ids');
    $this->putJson($url, ['assignee_ids' => [$admin->id]])->assertOk()->assertJsonPath('owner_id', $ana->id)->assertJsonPath('assignee_ids', [$admin->id]);
    $this->putJson($url, ['owner_id' => projectUser('employee')->id])->assertUnprocessable()->assertJsonValidationErrors('owner_id');
    $this->getJson("/api/v1/projects/{$project->id}")->assertOk()
        ->assertJsonPath('work_packages.0.owner_id', $ana->id)
        ->assertJsonPath('work_packages.0.assignee_ids', [$admin->id]);
    expect(AuditEntry::query()->where('action', 'projects.work_package.updated')->count())->toBe(2);

    $reader = app(ApiTokens::class)->create($admin, 'r', ['projects:read'], 30)['secret'];
    $this->app['auth']->forgetGuards();
    $this->withToken($reader)->putJson($url, ['owner_id' => null])->assertForbidden();
    expect($package->refresh()->owner_id)->toBe($ana->id);
});

it('checks the members for owner and assignees under the lock of the package, in the same transaction (S-0942)', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);
    $outside = DB::transactionLevel();
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        if (str_contains($query->sql, 'project_members')) {
            $levels[] = DB::transactionLevel();
        }
    });

    // A member who leaves at the same moment waits for the lock and is released afterwards, never kept.
    app(WorkBreakdown::class)->people($package, $lead->id, [$lead->id]);
    expect($levels)->not->toBe([])->and(min($levels))->toBeGreaterThan($outside);

    // The same people twice is no change and no error.
    expect(app(WorkBreakdown::class)->people($package, $lead->id, [$lead->id, $lead->id]))->toBe([])
        ->and(WorkPackageAssignee::query()->count())->toBe(1);
});

it('refuses a deactivated member as owner and as assignee (S-0942)', function () {
    $admin = projectUser('admin');
    $project = newProject($admin);
    $ana = projectUser('employee');
    join_($project, $ana, 'project_member');
    $ana->forceFill(['deactivated_at' => now()])->save();
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);
    $secret = app(ApiTokens::class)->create($admin, 't', ['projects:write'], 30)['secret'];
    $url = "/api/v1/projects/{$project->id}/work-packages/{$package->id}/people";

    $this->withToken($secret)->putJson($url, ['owner_id' => $ana->id])->assertUnprocessable()->assertJsonValidationErrors('owner_id');
    $this->putJson($url, ['assignee_ids' => [$admin->id, $ana->id]])->assertUnprocessable()->assertJsonValidationErrors('assignee_ids');
    expect($package->refresh()->owner_id)->toBeNull()->and(WorkPackageAssignee::query()->count())->toBe(0);
});

it('still adds and removes a project lead after a module was switched off, but nobody gives more than the own rights', function () {
    app(TenantModules::class)->enable('expenses');
    app(TenantModules::class)->disable('expenses');
    $lead = ProjectRole::query()->where('key', 'project_lead')->sole();
    expect($lead->permissionKeys())->toContain('expenses.approve');
    $person = User::factory()->create();
    $admin = projectUser('admin');
    $project = Project::query()->create(['number' => 'P-OFF', 'name' => 'Off', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

    $this->actingAs($admin)->post("/projects/{$project->id}/members", ['user_id' => $person->id, 'project_role_id' => $lead->id])->assertRedirect();
    $member = ProjectMember::query()->where('project_id', $project->id)->sole();
    $this->delete("/projects/{$project->id}/members/{$member->id}")->assertRedirect();
    expect(ProjectMember::query()->where('project_id', $project->id)->exists())->toBeFalse();

    // The right of the module that is off counts: who lacks it in every own role does not give it.
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->sole(), ['expenses.approve']);
    $this->post("/projects/{$project->id}/members", ['user_id' => $person->id, 'project_role_id' => $lead->id])->assertForbidden();
});

it('neither offers nor adds a deactivated person as member (BL-071)', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $leaver = projectUser('employee');
    $leaver->forceFill(['deactivated_at' => now()])->save();
    $member = ProjectRole::query()->where('key', 'project_member')->firstOrFail();

    $offered = collect($this->actingAs($lead)->get("/projects/{$project->id}")->assertOk()->inertiaProps('users'))->pluck('value');
    expect($offered)->toContain($lead->id)->not->toContain($leaver->id);
    $this->post("/projects/{$project->id}/members", ['user_id' => $leaver->id, 'project_role_id' => $member->id])->assertSessionHasErrors('user_id');
    expect(ProjectMember::query()->where('user_id', $leaver->id)->exists())->toBeFalse();
});

it('takes the identifier of a member in capitals as the same member (S-0942)', function () {
    $admin = projectUser('admin');
    $project = newProject($admin);
    $ana = projectUser('employee');
    join_($project, $ana, 'project_member');
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Backend', 'billable' => true], null);

    $this->actingAs($admin)->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Backend', 'billable' => true, 'owner_id' => strtoupper($ana->id), 'assignee_ids' => [strtoupper($ana->id)]])->assertSessionHasNoErrors();
    expect($package->refresh()->owner_id)->toBe($ana->id)->and(app(WorkBreakdown::class)->assigneeIds($package->id))->toBe([$ana->id]);

    $secret = app(ApiTokens::class)->create($admin, 't', ['projects:write'], 30)['secret'];
    $this->withToken($secret)->putJson("/api/v1/projects/{$project->id}/work-packages/{$package->id}/people", ['owner_id' => strtoupper($admin->id), 'assignee_ids' => [strtoupper($admin->id), $ana->id]])->assertOk()
        ->assertJsonPath('owner_id', $admin->id);
    expect(app(WorkBreakdown::class)->assigneeIds($package->id))->toEqualCanonicalizing([$admin->id, $ana->id]);
});

it('serves the API', function () {
    $user = projectUser('admin');
    $project = newProject($user);
    $secret = app(ApiTokens::class)->create($user, 't', ['projects:read'], 30)['secret'];
    $this->withToken($secret)->getJson('/api/v1/projects')->assertOk()->assertJsonPath('data.0.number', 'P-00001');
    $this->getJson("/api/v1/projects/{$project->id}")->assertOk()->assertJsonPath('company', 'Beispiel GmbH');
});

// BL-091: the board of work packages sends a name, whether it is billed and the status.
it('closes a work package from the board and leaves everything else as it was', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true, 'planned_minutes' => 600, 'percent_complete' => 40, 'end_date' => '2026-12-31', 'service_category' => 'consulting'], null);
    $before = $package->refresh()->only(['name', 'billable', 'planned_minutes', 'percent_complete', 'end_date', 'service_category', 'wbs_code']);

    $this->actingAs($lead)->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Consulting', 'billable' => true, 'status' => 'closed'])->assertSessionHasNoErrors();
    expect($package->refresh()->status)->toBe('closed')
        ->and($package->only(array_keys($before)))->toEqual($before);
});

it('keeps what others changed since the board was loaded when it closes a package', function () {
    $lead = projectUser('project_lead');
    $project = newProject($lead);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    $package->update(['name' => 'Advice', 'billable' => false]);

    $this->actingAs($lead)->put("/projects/{$project->id}/work-packages/{$package->id}", ['status' => 'closed'])->assertSessionHasNoErrors();
    expect($package->refresh()->only(['name', 'billable', 'status']))->toBe(['name' => 'Advice', 'billable' => false, 'status' => 'closed']);
    // A name or the billing that is sent still has to be one.
    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => '', 'billable' => null])->assertSessionHasErrors(['name', 'billable']);
});

it('shows the hour budget of a contract only to those who may see the budget (BL-124)', function () {
    $admin = projectUser('admin');
    $this->actingAs($admin);
    $project = newProject($admin);
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minutes' => 6000, 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $role = ProjectRole::query()->create(['key' => 'contract_keeper', 'is_system' => false]);
    app(RoleManager::class)->grantInProject($role, ['projects.view', 'projects.contracts.manage']);
    $keeper = projectUser('project_lead');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $keeper->id, 'project_role_id' => $role->id]);
    app()->forgetScopedInstances();
    $contract = Contract::query()->sole();
    $url = "/projects/{$project->id}/contracts/{$contract->id}";
    $input = ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0];

    $this->actingAs($keeper)->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->missing('project.contracts.0.budget_minutes')->missing('project.contracts.0.totals.budget_minutes')
        ->missing('project.contracts.0.totals.remaining_minutes')->has('project.contracts.0.totals.approved_minutes'));
    // Saving the contract keeps the budget; sending one is refused.
    $this->put($url, [...$input, 'status' => 'closed'])->assertSessionHasNoErrors();
    $this->put($url, [...$input, 'budget_minutes' => null])->assertForbidden();
    expect($contract->refresh()->budget_minutes)->toBe(6000)->and($contract->status)->toBe('closed');

    $this->actingAs($admin)->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('project.contracts.0.budget_minutes', 6000)->where('project.contracts.0.totals.remaining_minutes', 6000));
    $this->put($url, [...$input, 'budget_minutes' => 7000])->assertSessionHasNoErrors();

    // The history names the changed budget only to those who may see it.
    app()->forgetScopedInstances();
    $named = fn (User $who): array => test()->actingAs($who)->getJson("/projects/{$project->id}/history", ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertOk()->json('props.history.data.0.fields');
    expect($named($keeper))->toContain(null)->not->toContain('budget_minutes')
        ->and($named($admin))->toContain('budget_minutes');
});

it('sends the budget notice to a contract manager only with the permission to see the budget (BL-124)', function () {
    $controller = projectUser('controller');
    $project = newProject($controller);
    $this->post("/projects/{$project->id}/contracts", ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minutes' => 6000, 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $role = Role::query()->create(['key' => 'contract_clerk', 'name_string' => 'Contract clerk'])->refresh();
    app(RoleManager::class)->grant($role, ['projects.view', 'projects.contracts.manage']);
    $clerk = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($clerk, $role);
    app()->forgetScopedInstances();

    DB::transaction(fn () => app(BudgetWatch::class)->approved(Contract::query()->sole()->id, fn (): int => 4200));

    $count = fn (User $user): int => AppNotification::query()->where('user_id', $user->id)->where('type', 'projects.budget')->count();
    expect($count($controller))->toBe(1)->and($count($clerk))->toBe(0);
});

it('shows the projects of the person somebody looks as, and never their own things (S-1786)', function () {
    [$admin, $person] = [projectUser('admin'), projectUser('employee')];
    [$theirs, $mine] = [newProject($admin), newProject($admin)];
    ProjectMember::query()->where('project_id', $theirs->id)->delete();
    join_($theirs, $person, 'project_lead');
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($person);
    $seen = fn (): array => app(Projects::class)->visibleTo($admin)->orderBy('id')->pluck('id')->all();
    $permissions = app(Permissions::class);

    $permissions->lookAs($admin, $person);
    expect($seen())->toBe([$theirs->id])
        // What is asked for by membership alone, such as absences of the team, stays with who looks.
        ->and(app(ProjectMemberships::class)->projectIds($admin))->toBe([$mine->id]);

    // A role alone is in no project.
    $permissions->lookAs($admin, Role::query()->where('key', 'employee')->sole());
    expect($seen())->toBe([]);

    $permissions->lookAs($admin, null);
    expect($seen())->toBe([$theirs->id, $mine->id]);
});
