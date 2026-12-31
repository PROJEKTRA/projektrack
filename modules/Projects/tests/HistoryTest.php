<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Audit\AuditLog;
use App\Authorization\RoleManager;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\History;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;

/*
 * BL-056: the history of a project, its contracts and its work packages, from the audit log.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
});

/** The page as the data of the page, so that it needs no built assets. */
function historyGet(string $project): TestResponse
{
    return test()->getJson("/projects/{$project}/history", ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
}

function historyUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @return array<string, mixed> */
function historyInput(array $changes = []): array
{
    return ['name' => 'GG Operations', 'company_id' => test()->company->id, 'billing_model' => 'time_and_material', 'currency' => 'EUR', 'budget_minutes' => 18000, ...$changes];
}

/** A project with a contract and a work package, made by an admin, who is acting. */
function historyProject(): array
{
    $admin = historyUser('admin');
    test()->actingAs($admin)->post('/projects', historyInput())->assertSessionHasNoErrors();
    $project = Project::query()->latest('id')->firstOrFail();
    test()->post("/projects/{$project->id}/contracts", ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);

    return [$admin, $project, $package, Contract::query()->sole()];
}

function historyLead(Project $project): User
{
    $lead = historyUser('project_lead');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();

    return $lead;
}

function historyToken(User $user, string $scope = 'projects:read'): string
{
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();

    return app(ApiTokens::class)->create($user, 't', [$scope], 30)['secret'];
}

it('lists who changed the project, its contracts and its work packages, newest first', function () {
    [$admin, $project, $package, $contract] = historyProject();
    $this->put("/projects/{$project->id}", historyInput(['name' => 'Renamed']))->assertSessionHasNoErrors();
    $this->put("/projects/{$project->id}/contracts/{$contract->id}", ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'closed', 'rounding_minutes' => 1, 'minimum_minutes' => 0])->assertSessionHasNoErrors();
    $this->put("/projects/{$project->id}/work-packages/{$package->id}", ['name' => 'Advice', 'billable' => true])->assertSessionHasNoErrors();

    $page = historyGet($project->id)->assertOk();
    expect($page->json('component'))->toBe('Projects::History')
        ->and($page->json('props.project.number'))->toBe($project->number)
        ->and($page->json('props.history.data'))->toHaveCount(5);
    $rows = $page->json('props.history.data');
    expect($rows[0]['object'])->toBe(['type' => 'work_package', 'id' => $package->id, 'label' => '1 Advice'])
        ->and($rows[0]['action'])->toBe('updated')->and($rows[0]['fields'])->toBe(['name'])
        ->and($rows[0]['actor']['name'])->toBe($admin->name)
        ->and($rows[1]['object']['type'])->toBe('contract')->and($rows[1]['fields'])->toBe(['status'])
        ->and($rows[2]['object']['label'])->toBe($project->number)->and($rows[2]['fields'])->toBe(['name'])
        ->and($rows[3]['object']['label'])->toBe('SOW-1')->and($rows[3]['action'])->toBe('created')
        ->and($rows[4]['object']['type'])->toBe('project')->and($rows[4]['action'])->toBe('created');
});

it('lists changes of own fields by their name, a restricted one only for who may see it', function () {
    [$admin, $project] = historyProject();
    $open = ProjectField::query()->create(['name' => 'Region', 'type' => 'text', 'options' => null, 'required' => false, 'restricted' => false, 'in_list' => false, 'sort_order' => 0]);
    $secret = ProjectField::query()->create(['name' => 'Margin note', 'type' => 'text', 'options' => null, 'required' => false, 'restricted' => true, 'in_list' => false, 'sort_order' => 1]);
    $this->actingAs($admin)->put("/projects/{$project->id}", historyInput(['fields' => [$open->id => 'North', $secret->id => 'x']]))->assertSessionHasNoErrors();

    $rows = fn (): array => array_values(array_filter(historyGet($project->id)->json('props.history.data'), fn (array $row): bool => $row['action'] === 'fields_changed'));
    expect($rows())->toHaveCount(1)->and($rows()[0]['fields'])->toBe(['Region', 'Margin note'])->and($rows()[0]['object']['type'])->toBe('project');

    // A project lead reads the history and does not hold projects.budget.view.
    $this->actingAs(historyLead($project));
    expect($rows()[0]['fields'])->toBe(['Region']);
});

it('tells a reader without the right nothing of a restricted own field, under its old name or its new one (S-1797)', function () {
    [$admin, $project] = historyProject();
    $secret = ProjectField::query()->create(['name' => 'Margin agreed', 'type' => 'text', 'options' => null, 'required' => false, 'restricted' => true, 'in_list' => false, 'sort_order' => 0]);
    // The same name, open to everybody.
    $open = ProjectField::query()->create(['name' => 'Margin agreed', 'type' => 'text', 'options' => null, 'required' => false, 'restricted' => false, 'in_list' => false, 'sort_order' => 1]);
    app()->forgetScopedInstances();
    $this->actingAs($admin)->put("/projects/{$project->id}", historyInput(['fields' => [$secret->id => 'x']]))->assertSessionHasNoErrors();
    // As releases before 0.25 wrote it, and a field that was renamed since.
    app(AuditLog::class)->record('projects.project.fields_changed', $project, ['fields' => ['Margin once']], $admin);
    $all = historyGet($project->id)->json('props.history');
    expect($all['data'][1]['fields'])->toBe(['Margin agreed'])->and($all['data'][0]['fields'])->toBe([null]);
    $secret->update(['name' => 'Margin new']);
    app()->forgetScopedInstances();
    expect(historyGet($project->id)->json('props.history.data.1.fields'))->toBe(['Margin new']);

    $this->actingAs(historyLead($project));
    $page = historyGet($project->id)->assertOk();
    expect($page->getContent())->not->toContain('fields_changed')->not->toContain('Margin')
        ->and($page->json('props.history.data'))->toHaveCount(count($all['data']) - 2);
});

it('serves the same history over the API', function () {
    [$admin, $project] = historyProject();

    $this->withToken(historyToken($admin))->getJson("/api/v1/projects/{$project->id}/history")->assertOk()
        ->assertJsonPath('page', 1)->assertJsonPath('pages', 1)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.object.type', 'contract')
        ->assertJsonPath('data.1.object.label', $project->number)
        ->assertJsonPath('data.1.actor.id', $admin->id);
});

it('replaces a field the reader may not read by null and never sends its name', function () {
    [$admin, $project, $package] = historyProject();
    app(TenantModules::class)->enable('rates');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['rates.view_cost']);
    app()->forgetScopedInstances();
    $this->put("/projects/{$project->id}", historyInput(['budget_minor' => 3000000]))->assertSessionHasNoErrors();
    app(AuditLog::class)->record('projects.work_package.updated', $package, ['fields' => ['planned_cost_minor', 'name']], $admin);

    // The admin may read both.
    $rows = historyGet($project->id)->assertOk()->json('props.history.data');
    expect($rows[0]['fields'])->toBe(['planned_cost_minor', 'name'])->and($rows[1]['fields'])->toBe(['budget_minor']);

    $lead = historyLead($project);
    $this->actingAs($lead);
    $page = historyGet($project->id)->assertOk();
    expect($page->json('props.history.data.0.fields'))->toBe([null, 'name'])
        ->and($page->json('props.history.data.1.fields'))->toBe([null])
        ->and($page->getContent())->not->toContain('budget_minor')->not->toContain('planned_cost_minor');

    $json = $this->withToken(historyToken($lead))->getJson("/api/v1/projects/{$project->id}/history")->assertOk()->assertJsonPath('data.1.fields', [null]);
    expect($json->getContent())->not->toContain('budget_minor')->not->toContain('planned_cost_minor');
});

it('passes on only known fields and nothing else of an entry', function () {
    [$admin, $project] = historyProject();
    app(AuditLog::class)->record('projects.project.updated', $project, ['fields' => ['name', 'secret_field', ['x']], 'password' => 'leaked-password', 'note' => 'leaked-note'], $admin);
    // An action of another module on the same subject is not part of it.
    app(AuditLog::class)->record('invoices.something', $project, ['fields' => ['name']], $admin);

    $page = historyGet($project->id)->assertOk();
    expect($page->json('props.history.data'))->toHaveCount(3)
        ->and($page->json('props.history.data.0.fields'))->toBe(['name', null, null])
        ->and($page->getContent())->not->toContain('leaked-password')->not->toContain('secret_field')->not->toContain('leaked-note')->not->toContain('invoices.something');
});

it('is for whoever may view the project, nobody else', function () {
    [, $project] = historyProject();

    foreach (['project_lead', 'employee'] as $role) {
        $this->actingAs(historyUser($role));
        historyGet($project->id)->assertForbidden();
    }
    $this->actingAs(historyLead($project));
    historyGet($project->id)->assertOk();
});

it('needs the read scope and the permission over the API', function () {
    [$admin, $project] = historyProject();
    $outsider = historyUser('project_lead');

    $this->withToken(historyToken($admin, 'projects:write'))->getJson("/api/v1/projects/{$project->id}/history")->assertForbidden();
    $this->withToken(historyToken($outsider))->getJson("/api/v1/projects/{$project->id}/history")->assertForbidden();
});

it('never shows another project or another tenant', function () {
    [$admin, $project] = historyProject();
    $this->post('/projects', historyInput(['name' => 'Second', 'billing_model' => 'internal']))->assertSessionHasNoErrors();
    $second = Project::query()->where('name', 'Second')->sole();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, function () use ($project, $other) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Foreign GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $foreign = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
        // Entries of the other tenant, one of them with the id of this project.
        app(AuditLog::class)->record('projects.project.updated', ['projects', $project->id], ['fields' => ['name']], null, (string) $other->id);
        app(AuditLog::class)->record('projects.project.updated', $foreign, ['fields' => ['name']], null, (string) $other->id);

        return $foreign;
    });

    expect(historyGet($project->id)->assertOk()->json('props.history.data'))->toHaveCount(2);
    $rows = historyGet($second->id)->assertOk()->json('props.history.data');
    expect($rows)->toHaveCount(1)->and($rows[0]['object']['label'])->toBe($second->number);
    historyGet($foreign->id)->assertNotFound();
    $secret = historyToken($admin);
    $this->withToken($secret)->getJson("/api/v1/projects/{$foreign->id}/history")->assertNotFound();
    $this->withToken($secret)->getJson("/api/v1/projects/{$project->id}/history")->assertJsonCount(2, 'data');
});

it('shows the last ten changes of the own projects on the dashboard, with project, person and a link (S-1810)', function () {
    [$admin, $first, $package] = historyProject();
    $projects = [$first];
    foreach (['Second', 'Third', 'Of others'] as $name) {
        $this->post('/projects', historyInput(['name' => $name]))->assertSessionHasNoErrors();
        $projects[] = Project::query()->where('name', $name)->sole();
    }
    $lead = historyLead($projects[0]);
    foreach ([1, 2] as $i) {
        ProjectMember::query()->create(['project_id' => $projects[$i]->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    }
    $log = app(AuditLog::class);
    foreach (range(1, 7) as $i) {
        $log->record('projects.project.updated', $projects[$i % 4], ['fields' => ['name']], $admin);
    }
    $log->record('projects.work_package.updated', $package, ['fields' => ['name']], $admin);
    // Of no project, and an action the history does not show.
    $log->record('invoices.something', $first, [], $admin);

    $this->actingAs($lead)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->has('events', 10)
        ->where('events.0.place', "{$first->number} {$first->name}")->where('events.0.actor', $admin->name)->where('events.0.object', '1 Consulting')
        ->where('events.0.text', 'projects:history.updated')->where('events.0.href', "/projects/{$first->id}/history")
        ->where('events.1.place', "{$projects[2]->number} Third")
        ->where('events', fn ($events) => collect($events)->pluck('at')->all() === collect($events)->pluck('at')->sortDesc()->values()->all()
            && ! str_contains((string) json_encode($events), 'Of others')));

    // Somebody who sees every project, but works in none.
    $this->actingAs(historyUser('admin'))->get('/dashboard')->assertInertia(fn ($page) => $page->has('events', 0)->etc());
    $json = $this->withToken(historyToken($lead))->getJson('/api/v1/projects/latest-changes')->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('data.0.project.id', $first->id)->assertJsonPath('data.0.entry.fields', ['name']);
    expect($json->getContent())->not->toContain('Of others');
});

it('leaves out of the dashboard what the history of a project hides, and everything after leaving it (S-1810)', function () {
    [$admin, $project] = historyProject();
    $secret = ProjectField::query()->create(['name' => 'Margin note', 'type' => 'text', 'options' => null, 'required' => false, 'restricted' => true, 'in_list' => false, 'sort_order' => 0]);
    app()->forgetScopedInstances();
    // More of them than are read at once.
    foreach (range(1, 35) as $i) {
        app(AuditLog::class)->record('projects.project.fields_changed', $project, ['fields' => ['Margin note'], 'field_ids' => [$secret->id]], $admin);
    }
    app(AuditLog::class)->record('projects.project.updated', $project, ['fields' => ['budget_minor']], $admin);
    $lead = historyLead($project);
    $token = historyToken($lead);
    $json = $this->withToken($token)->getJson('/api/v1/projects/latest-changes')->assertOk()
        ->assertJsonCount(3, 'data')->assertJsonPath('data.0.entry.fields', [null]);
    expect($json->getContent())->not->toContain('Margin')->not->toContain('fields_changed')->not->toContain('budget_minor');

    ProjectMember::query()->where('user_id', $lead->id)->update(['left_on' => now()->subDay()->toDateString()]);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/projects/latest-changes')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($lead)->get('/dashboard')->assertInertia(fn ($page) => $page->has('events', 0)->etc());
});

it('reads names with one of the queries for all projects, not once for each', function () {
    [$admin, $first] = historyProject();
    $projects = [$first];
    foreach (['Second', 'Third', 'Fourth', 'Fifth'] as $name) {
        $this->post('/projects', historyInput(['name' => $name]))->assertSessionHasNoErrors();
        $projects[] = Project::query()->where('name', $name)->sole();
    }
    $lead = historyLead($first);
    foreach (array_slice($projects, 1) as $project) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    }
    foreach ($projects as $project) {
        app(AuditLog::class)->record('projects.project.updated', $project, ['fields' => ['name']], $admin);
    }
    $names = 0;
    DB::listen(function ($query) use (&$names): void {
        $names += preg_match('/^select .id., .name. from .users./', $query->sql);
    });
    expect(array_unique(array_map(fn (array $row): string => $row['project']['id'], app(History::class)->latest($lead->fresh()))))->toHaveCount(5)
        ->and($names)->toBe(1);
});
