<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\KickoffList;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\PlanDependency;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectCheck;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\ProjectTemplate;
use Modules\Projects\Domain\WorkPackage;
use Modules\Work\Domain\Issue;

/*
 * How a project begins: copied from another one (S-1804), with a list of what must be settled (S-1805)
 * and with people for the places a template asks for (S-1806).
 */

beforeEach(function () {
    foreach (['work', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2026-12-01 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->values = ['name' => 'First', 'company_id' => $company->id, 'billing_model' => 'fixed_price', 'currency' => 'EUR', 'start_date' => '2026-12-04'];
    $this->admin = psUser('admin');
});

function psUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function psRole(string $key): ProjectRole
{
    return ProjectRole::query()->where('key', $key)->firstOrFail();
}

function psJoin(Project $project, User $user, string $role): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => psRole($role)->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($user);
}

/** A project with plan and tasks. */
function psProject(string $template = 'website'): Project
{
    test()->actingAs(test()->admin)->post("/projects/templates/{$template}/projects", test()->values)->assertSessionHasNoErrors()->assertRedirect();

    return Project::query()->where('name', test()->values['name'])->sole();
}

it('copies plan and tasks with moved dates, and leaves no template behind', function () {
    $source = psProject();
    psJoin($source, psUser('employee'), 'project_member');
    Issue::query()->where('project_id', $source->id)->first()->update(['assignee_id' => $this->admin->id]);
    $this->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again', 'start_date' => '2027-01-04'])->assertSessionHasNoErrors()->assertRedirect();

    $copy = Project::query()->where('name', 'Again')->sole();
    $packages = fn (Project $p): array => WorkPackage::query()->where('project_id', $p->id)->orderBy('path')->get()->map(fn (WorkPackage $w): array => $w->only(['name', 'wbs_code', 'planned_minutes', 'billable']))->all();
    $count = fn (string $class, Project $p): int => $class::query()->where('project_id', $p->id)->count();
    expect($packages($copy))->toEqual($packages($source))
        ->and(WorkPackage::query()->where('project_id', $copy->id)->min('start_date'))->toStartWith('2027-01-04');
    foreach ([Milestone::class, PlanDependency::class, Issue::class, ProjectCheck::class] as $class) {
        expect($count($class, $copy))->toBe($count($class, $source))->toBeGreaterThan(0);
    }
    // Nobody but who made it, and nobody on its tasks.
    expect(ProjectMember::query()->where('project_id', $copy->id)->pluck('user_id')->all())->toBe([$this->admin->id])
        ->and(Issue::query()->where('project_id', $copy->id)->whereNotNull('assignee_id')->count())->toBe(0)
        ->and(ProjectTemplate::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'projects.project.copied')->sole()->contextData())->toEqual(['number' => $copy->number, 'from' => $source->number]);
});

it('asks for a required own field and makes nothing without it', function () {
    $source = psProject();
    $field = ProjectField::query()->create(['name' => 'Cost centre', 'type' => 'text', 'options' => [], 'required' => true, 'restricted' => false, 'in_list' => false, 'sort_order' => 1]);
    $this->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again'])->assertSessionHasErrors("fields.{$field->id}");
    expect(Project::query()->count())->toBe(1);
    $this->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again', 'fields' => [$field->id => '4711']])->assertSessionHasNoErrors()->assertRedirect();
    expect(Project::query()->count())->toBe(2);
});

it('offers a lead every customer for a copy, and takes what the window sends (review of 0.26)', function (bool $money) {
    $source = psProject();
    $other = Company::query()->create(['number' => 'C-00002', 'name' => 'Other', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $secret = ProjectField::query()->create(['name' => 'Margin', 'type' => 'text', 'options' => [], 'required' => false, 'restricted' => true, 'in_list' => false, 'sort_order' => 1]);
    if ($money) {
        // The right over budgets only as the lead of a project, not in the company.
        DB::table('project_role_permissions')->insert(['tenant_id' => $this->admin->tenant_id, 'project_role_id' => psRole('project_lead')->id, 'permission_key' => 'projects.budget.view']);
    }
    $lead = psUser('project_lead');
    psJoin($source, $lead, 'project_lead');
    app()->forgetScopedInstances();
    $form = [];
    $this->actingAs($lead->fresh())->get("/projects/{$source->id}")->assertInertia(function (AssertableInertia $p) use (&$form, $money): void {
        $p->where('form.can.copy', true)->where('form.can.money', $money);
        $form = $p->toArray()['props']['copyForm'];
    });
    expect(array_column($form['companies'], 'text'))->toEqualCanonicalizing(['Demo', 'Other'])->and($form['can']['money'])->toBeFalse()->and(array_column($form['fields'], 'id'))->not->toContain($secret->id);
    $this->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again', 'company_id' => $other->id, 'budget_minutes' => null, ...($form['can']['money'] ? ['budget_minor' => null] : []), 'fields' => array_fill_keys(array_column($form['fields'], 'id'), '')])->assertSessionHasNoErrors()->assertRedirect();
    expect(Project::query()->where('name', 'Again')->sole()->company_id)->toBe($other->id);
})->with([false, true]);

it('says what a copy or a template had no place for (review of 0.26)', function () {
    $source = psProject();
    $first = Issue::query()->where('project_id', $source->id)->whereNull('parent_id')->orderBy('rank')->firstOrFail();
    $rows = [];
    $have = Issue::query()->where('project_id', $source->id)->count();
    $number = Issue::query()->max('no');
    foreach (range(1, 303 - $have) as $n) {
        $rows[] = [...$first->getAttributes(), 'id' => strtolower((string) Str::ulid()), 'no' => $number + $n, 'title' => "More {$n}", 'rank' => 'zz'.str_pad((string) $n, 4, '0', STR_PAD_LEFT)];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table($first->getTable())->insert($chunk);
    }
    $this->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again'])->assertSessionHasNoErrors()->assertRedirect();
    expect(session('inertia.flash_data')['toast'])->toMatchArray(['type' => 'warning'])->and(session('inertia.flash_data')['toast']['message'])->toContain('tasks 3, rules 0')
        ->and(Issue::query()->where('project_id', Project::query()->where('name', 'Again')->sole()->id)->count())->toBe(300);
    $this->post("/projects/{$source->id}/template", ['name' => 'Ours'])->assertSessionHasNoErrors();
    expect(session('inertia.flash_data')['toast']['message'])->toContain('tasks 3, rules 0');
});

it('leaves an emptied list empty in a copy and in a template (review of 0.26)', function () {
    $source = psProject();
    $this->put("/projects/{$source->id}/kickoff", ['points' => []])->assertSessionHasNoErrors();
    $this->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again'])->assertSessionHasNoErrors()->assertRedirect();
    $this->post("/projects/{$source->id}/template", ['name' => 'Ours'])->assertSessionHasNoErrors();
    $this->post('/projects/templates/'.ProjectTemplate::query()->sole()->id.'/projects', [...$this->values, 'name' => 'Third'])->assertSessionHasNoErrors()->assertRedirect();
    expect(ProjectCheck::query()->count())->toBe(0);
});

it('lets only those copy who may start projects and manage this one', function () {
    $source = psProject();
    $employee = psUser('employee');
    $this->actingAs($employee)->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again'])->assertForbidden();
    // Who leads it but may start none.
    psJoin($source, $employee, 'project_lead');
    $this->actingAs($employee->fresh())->post("/projects/{$source->id}/copy", [...$this->values, 'name' => 'Again'])->assertForbidden();
    $this->get("/projects/{$source->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('form.can.copy', false)->where('form.can.edit', true));
    expect(Project::query()->count())->toBe(1);
});

it('begins with five points; whoever manages the project ticks, changes and closes them', function () {
    $this->actingAs($this->admin)->post('/projects', $this->values)->assertSessionHasNoErrors()->assertRedirect();
    $project = Project::query()->sole();
    // In this company the members open the page of their project.
    DB::table('project_role_permissions')->insert(['tenant_id' => $project->tenant_id, 'project_role_id' => psRole('project_member')->id, 'permission_key' => 'projects.view']);
    $member = psUser('employee');
    psJoin($project, $member, 'project_member');
    $url = "/projects/{$project->id}";
    $points = app(KickoffList::class)->read($project)['points'];
    expect($points)->toHaveCount(5)->and($points[0]['text'])->toBe('Održati početni sastanak');

    $this->put("{$url}/kickoff/points/{$points[1]['id']}", ['done' => true])->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($member->fresh())->get($url)->assertInertia(fn (AssertableInertia $p) => $p->has('kickoff.points', 5)->where('kickoff.points.1.done_by', $this->admin->name)->where('kickoff.closed', false)->where('form.can.edit', false));
    foreach ([['put', '/kickoff', ['points' => []]], ['put', "/kickoff/points/{$points[0]['id']}", ['done' => true]], ['put', '/kickoff/closed', ['closed' => true]], ['post', '/kickoff', []]] as [$method, $path, $data]) {
        $this->{$method}($url.$path, $data)->assertForbidden();
    }

    // Renamed, one removed, one added, another order: the tick stays where it was.
    $this->actingAs($this->admin)->put("{$url}/kickoff", ['points' => [['id' => $points[1]['id'], 'text' => 'All people'], ['id' => null, 'text' => 'Parking'], ['id' => $points[0]['id'], 'text' => $points[0]['text']]]])->assertSessionHasNoErrors()->assertRedirect();
    $now = app(KickoffList::class)->read($project->refresh());
    expect(array_column($now['points'], 'text'))->toBe(['All people', 'Parking', $points[0]['text']])->and($now['points'][0]['done_at'])->not->toBeNull()->and($now['points'][1]['done_at'])->toBeNull();
    $this->put("{$url}/kickoff", ['points' => [['text' => '']]])->assertSessionHasErrors('points.0.text');
    $this->put("{$url}/kickoff", ['points' => array_fill(0, 31, ['text' => 'x'])])->assertSessionHasErrors('points');

    // A tick taken away names nobody any more.
    $this->put("{$url}/kickoff/points/{$points[1]['id']}", ['done' => false])->assertSessionHasNoErrors();
    expect(app(KickoffList::class)->read($project)['points'][0])->toMatchArray(['done_at' => null, 'done_by' => null]);
    $this->put("{$url}/kickoff/closed", ['closed' => true])->assertSessionHasNoErrors();
    expect(app(KickoffList::class)->read($project->refresh())['closed'])->toBeTrue();
    $this->put("{$url}/kickoff/closed", ['closed' => false])->assertSessionHasNoErrors();
    expect(app(KickoffList::class)->read($project->refresh())['closed'])->toBeFalse();
});

it('takes no point of another project', function () {
    $mine = psProject();
    $other = app(Projects::class)->create([...$this->values, 'name' => 'Other'], $this->admin, psRole('project_lead')->id);
    $theirs = ProjectCheck::query()->where('project_id', $other->id)->firstOrFail();
    $this->put("/projects/{$mine->id}/kickoff/points/{$theirs->id}", ['done' => true])->assertNotFound();
    $this->put("/projects/{$mine->id}/kickoff", ['points' => [['id' => $theirs->id, 'text' => 'Taken']]])->assertNotFound();
    expect($theirs->refresh()->only(['project_id', 'done_at']))->toBe(['project_id' => $other->id, 'done_at' => null])->and(ProjectCheck::query()->where('project_id', $mine->id)->count())->toBe(5);
});

it('has no list on projects from before, until one is added, and a template keeps its own', function () {
    $project = psProject();
    ProjectCheck::query()->delete();
    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('kickoff.points', 0));
    $this->post("/projects/{$project->id}/kickoff")->assertRedirect();
    $this->post("/projects/{$project->id}/kickoff")->assertRedirect();
    expect(ProjectCheck::query()->count())->toBe(5);

    $this->put("/projects/{$project->id}/kickoff", ['points' => [['text' => 'Only this']]])->assertSessionHasNoErrors();
    $this->post("/projects/{$project->id}/template", ['name' => 'Ours', 'description' => ''])->assertSessionHasNoErrors();
    $template = ProjectTemplate::query()->sole();
    $this->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'Second'])->assertSessionHasNoErrors()->assertRedirect();
    expect(app(KickoffList::class)->texts(Project::query()->where('name', 'Second')->sole()))->toBe(['Only this']);
});

it('keeps how many people of each role a project needs, never who, and offers the places at the start', function () {
    $project = psProject();
    [$one, $two, $leaver] = [psUser('employee'), psUser('employee'), psUser('employee')];
    psJoin($project, $one, 'project_member');
    psJoin($project, $two, 'project_member');
    psJoin($project, $leaver, 'project_member');
    ProjectMember::query()->where('user_id', $leaver->id)->update(['left_on' => '2026-11-30']);
    $this->actingAs($this->admin)->post("/projects/{$project->id}/template", ['name' => 'Ours', 'description' => ''])->assertSessionHasNoErrors();
    $template = ProjectTemplate::query()->sole();
    $text = json_encode($template->payload);
    expect(collect($template->payload['team'])->mapWithKeys(fn (array $t): array => [$t['role'] => $t['count']])->all())->toEqual(['project_lead' => 1, 'project_member' => 2]);
    foreach ([$this->admin, $one, $two, $leaver] as $person) {
        expect($text)->not->toContain($person->id)->not->toContain($person->name);
    }

    // Whoever starts it takes the place of the lead.
    $member = psRole('project_member')->id;
    $this->get('/projects/templates')->assertInertia(fn (AssertableInertia $p) => $p->where('templates.0.team', [['role' => $member, 'name' => psRole('project_member')->label(), 'count' => 2]])->where('templates.1.team', [])->has('people', User::query()->count()));

    // One place filled, one left open.
    $this->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'Second', 'team' => [['user_id' => $one->id, 'project_role_id' => $member]]])->assertSessionHasNoErrors()->assertRedirect();
    $second = Project::query()->where('name', 'Second')->sole();
    expect(ProjectMember::query()->where('project_id', $second->id)->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->admin->id, $one->id])->sort()->values()->all());

    // A leaver or the same person twice: no project at all.
    $two->forceFill(['deactivated_at' => now()])->save();
    foreach ([[$two->id], [$one->id, $one->id]] as $people) {
        $this->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'Third', 'team' => array_map(fn (string $id): array => ['user_id' => $id, 'project_role_id' => $member], $people)])->assertSessionHasErrors('team.'.(count($people) - 1).'.user_id');
    }
    expect(Project::query()->where('name', 'Third')->exists())->toBeFalse();
});

it('takes the places from a file by the roles of this company, and nonsense breaks nothing', function () {
    $own = ProjectRole::query()->create(['key' => 'Architect', 'name_string' => null, 'is_system' => false])->refresh();
    $rows = [['role' => 'xyz', 'name' => 'Architect', 'count' => 2], ['role' => 'project_member', 'name' => 'Whatever', 'count' => 900], ['role' => 'gone', 'name' => 'Pilot', 'count' => 1], ['role' => 'project_viewer', 'count' => -3], ['role' => [], 'name' => [], 'count' => 'x'], 'x'];
    $file = UploadedFile::fake()->createWithContent('t.json', json_encode(['format' => 1, 'name' => 'File', 'team' => $rows, 'kickoff' => [['text' => ['bs' => 'Prvo', 'en' => 'First']], ['text' => 7], 'x']]));
    $this->actingAs($this->admin)->post('/projects/templates', ['file' => $file])->assertSessionHasNoErrors()->assertRedirect();
    $this->get('/projects/templates')->assertInertia(fn (AssertableInertia $p) => $p->where('templates.0.team', fn ($team) => collect($team)->pluck('count', 'role')->all() === [$own->id => 2, psRole('project_member')->id => 48]));
    $template = ProjectTemplate::query()->sole();
    $this->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'From file'])->assertSessionHasNoErrors()->assertRedirect();
    expect(app(KickoffList::class)->texts(Project::query()->where('name', 'From file')->sole()))->toBe(['First']);
});

it('gives nobody more than the starter holds in the new project', function () {
    $file = UploadedFile::fake()->createWithContent('t.json', json_encode(['format' => 1, 'name' => 'File', 'team' => [['role' => 'project_member', 'name' => 'x', 'count' => 1]]]));
    $this->actingAs($this->admin)->post('/projects/templates', ['file' => $file])->assertRedirect();
    $template = ProjectTemplate::query()->sole();
    $strong = ProjectRole::query()->create(['key' => 'Strong', 'name_string' => null, 'is_system' => false])->refresh();
    DB::table('project_role_permissions')->insert(['tenant_id' => $strong->tenant_id, 'project_role_id' => $strong->id, 'permission_key' => 'projects.budget.view']);
    $starter = psUser('employee');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['projects.create'], $this->admin);
    app()->forgetScopedInstances();
    $this->actingAs($starter->fresh())->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'Mine', 'team' => [['user_id' => $this->admin->id, 'project_role_id' => $strong->id]]])->assertSessionHasErrors(['team.0.user_id' => 'You may not give the role "Strong", as it holds more rights than you have in this project. Leave the place open.']);
    expect(Project::query()->where('name', 'Mine')->exists())->toBeFalse();
});

it('does all of it for an app', function () {
    $source = psProject();
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage'], $this->admin);
    $secret = app(ApiTokens::class)->create($this->admin->fresh(), 'App', ['projects:read', 'projects:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $api = "/api/v1/projects/{$source->id}";
    $id = $this->withToken($secret)->postJson("{$api}/copy", [...$this->values, 'name' => 'By app'])->assertCreated()->assertJsonPath('left_out', null)->json('id');
    expect(Project::query()->findOrFail($id)->name)->toBe('By app');
    $points = $this->getJson("{$api}/kickoff")->assertOk()->json('points');
    $this->putJson("{$api}/kickoff/points/{$points[0]['id']}", ['done' => true])->assertOk()->assertJsonPath('points.0.done_by', $this->admin->name);
    $this->putJson("{$api}/kickoff/closed", ['closed' => true])->assertOk()->assertJsonPath('closed', true);
    $this->putJson("{$api}/kickoff", ['points' => [['text' => 'One']]])->assertOk()->assertJsonCount(1, 'points');
});
