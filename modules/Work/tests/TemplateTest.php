<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Rule;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\TemplateTools;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\PlanDependency;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectTemplate;
use Modules\Projects\Domain\WorkPackage;
use Modules\Work\Domain\Boards;
use Modules\Work\Domain\Issue;

/*
 * PRD-TPL-01, PRD-PROJ-08: projects from templates, with tasks and rules.
 */

beforeEach(function () {
    foreach (['work', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->travelTo('2026-12-01 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->values = ['name' => 'New', 'company_id' => $company->id, 'billing_model' => 'fixed_price', 'currency' => 'EUR', 'start_date' => '2026-12-04'];
    $this->make = function (string $role, string $locale): User {
        $user = User::factory()->withTwoFactor()->create(['locale' => $locale]);
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
        app()->forgetScopedInstances();

        return $user;
    };
    $this->admin = ($this->make)('admin', 'de');
});

it('counts working days', function () {
    $tools = new TemplateTools('2026-12-05', ['de', 'bs']);
    expect($tools->day(0))->toBe('2026-12-07')->and($tools->day(4))->toBe('2026-12-11')->and($tools->day(5))->toBe('2026-12-14')->and($tools->day(-1))->toBeNull()->and($tools->day('5'))->toBeNull()
        ->and($tools->number('2026-12-14'))->toBe(5)->and($tools->number('2026-12-01'))->toBe(0)
        ->and($tools->text(['en' => 'A', 'bs' => 'B'], 9))->toBe('B')->and($tools->text(['fr' => 'C'], 9))->toBe('C')->and($tools->text(['x'], 9))->toBe('x')->and($tools->text([], 9))->toBeNull();
});

it('starts a project from every shipped template', function () {
    $this->actingAs($this->admin);
    $cards = null;
    $this->get('/projects/templates')->assertInertia(function (AssertableInertia $p) use (&$cards) {
        $cards = $p->component('Projects::Templates', false)->has('templates', 13)->toArray()['props']['templates'];
    });
    foreach ($cards as $card) {
        $this->post("/projects/templates/{$card['key']}/projects", [...$this->values, 'name' => $card['key'], 'billing_model' => $card['billing_model']])->assertSessionHasNoErrors();
        $project = Project::query()->where('name', $card['key'])->sole();
        expect(WorkPackage::query()->where('project_id', $project->id)->orderBy('id')->pluck('name')->all())->toBe($card['packages'])
            ->and(Milestone::query()->where('project_id', $project->id)->count())->toBe($card['milestones'])
            ->and(Issue::query()->where('project_id', $project->id)->count())->toBe($card['tasks'])
            ->and(PlanDependency::query()->where('project_id', $project->id)->count())->toBe(count(json_decode((string) file_get_contents(base_path("modules/Projects/resources/templates/{$card['key']}.json")), true)['links']));
        // Nothing in a shipped plan contradicts itself.
        $this->get("/projects/{$project->id}/plan")->assertInertia(fn (AssertableInertia $p) => expect(array_filter(array_column($p->toArray()['props']['links'], 'late')))->toBe([]));
    }
    $scrum = Project::query()->where('name', 'scrum')->sole();
    $story = Issue::query()->where('project_id', $scrum->id)->whereNotNull('parent_id')->first();
    expect(app(Boards::class)->kind($scrum->id))->toBe('scrum')->and(Issue::query()->findOrFail($story->parent_id)->title)->toBe('Erste Version');
});

it('makes a template of a project and takes one from a file', function () {
    $this->actingAs($this->admin)->post('/projects/templates/website/projects', $this->values);
    $project = Project::query()->sole();
    $this->post('/automation', ['name' => 'Tell', 'project_id' => $project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.create', 'settings' => ['project' => $project->id, 'title' => 'Next', 'description' => '', 'link' => '']]]])->assertSessionHasNoErrors();
    $this->post("/projects/{$project->id}/template", ['name' => 'Ours', 'description' => 'As always'])->assertSessionHasNoErrors();
    $template = ProjectTemplate::query()->sole();
    expect(json_encode($template->payload))->not->toContain($project->id)->not->toContain($this->values['company_id']);

    $this->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'Second', 'start_date' => '2027-01-04'])->assertSessionHasNoErrors();
    $second = Project::query()->where('name', 'Second')->sole();
    $dates = fn (Project $p): array => WorkPackage::query()->where('project_id', $p->id)->orderBy('path')->get()->map(fn (WorkPackage $w): array => [$w->name, $w->start_date->toDateString()])->all();
    expect($dates($second)[0][1])->toBe('2027-01-04')->and(array_column($dates($second), 0))->toBe(array_column($dates($project), 0))
        ->and(Issue::query()->where('project_id', $second->id)->count())->toBe(4)->and(PlanDependency::query()->where('project_id', $second->id)->count())->toBe(5);
    $rule = Rule::query()->where('project_id', $second->id)->sole();
    expect($rule->enabled)->toBeFalse();

    $file = fn (string $json): UploadedFile => UploadedFile::fake()->createWithContent('t.json', $json);
    foreach (['nonsense', '[]', '{"format":2,"name":"x"}', '{"format":1,"name":""}'] as $bad) {
        $this->post('/projects/templates', ['file' => $file($bad)])->assertSessionHasErrors('file');
    }
    // A file with everything wrong still makes a project of what is right.
    $wild = ['format' => 1, 'name' => 'Wild', 'packages' => [['ref' => 'a', 'name' => "Good\0", 'start' => 9, 'end' => 2, 'category' => 'x', 'minutes' => -5], ['ref' => 'b', 'name' => 'Below', 'parent' => 'a'], ['name' => []], 'x'], 'milestones' => [['name' => 'No day']], 'links' => [['from' => 'a', 'to' => 'b'], ['from' => 'a', 'to' => 'zz'], ['from' => 'b', 'to' => 'b', 'kind' => 'QQ']], 'parts' => ['work' => ['board' => 'x', 'tasks' => [['title' => 'T', 'type' => 'subtask'], ['title' => 'Ok', 'package' => 'b', 'labels' => [[], 'a']]]], 'automation' => ['rules' => [['name' => 'R', 'content' => ['trigger' => 'x']]]]], 'evil' => 1];
    $this->post('/projects/templates', ['file' => $file(json_encode($wild))])->assertSessionHasNoErrors();
    $own = ProjectTemplate::query()->latest('id')->first();
    expect($own->payload)->not->toHaveKey('evil');
    $this->post("/projects/templates/{$own->id}/projects", [...$this->values, 'name' => 'Third'])->assertSessionHasNoErrors();
    $third = Project::query()->where('name', 'Third')->sole();
    expect(WorkPackage::query()->where('project_id', $third->id)->orderBy('path')->pluck('name')->all())->toBe(['Good', 'Below'])->and(Issue::query()->where('project_id', $third->id)->pluck('title')->all())->toBe(['Ok']);
    $this->delete("/projects/templates/{$own->id}")->assertSessionHasNoErrors();
    expect(ProjectTemplate::query()->count())->toBe(1);
});

it('is for those who may create projects, and answers the API', function () {
    $this->actingAs(($this->make)('employee', 'en'))->get('/projects/templates')->assertForbidden();
    $this->post('/projects/templates/scrum/projects', $this->values)->assertForbidden();
    auth()->logout();
    $this->flushSession();
    Sanctum::actingAs($this->admin, ['projects:read', 'projects:write']);
    $payload = $this->getJson('/api/v1/projects/templates/event')->assertOk()->json();
    $this->getJson('/api/v1/projects/templates/..%2Fevent')->assertNotFound();
    $id = $this->postJson('/api/v1/projects/templates', $payload)->assertCreated()->json('id');
    $project = $this->postJson("/api/v1/projects/templates/{$id}/projects", $this->values)->assertCreated()->json('id');
    $this->postJson("/api/v1/projects/{$project}/template", ['name' => 'Again'])->assertCreated();
    expect($this->getJson('/api/v1/projects/templates')->assertOk()->json('data'))->toHaveCount(15);
    $this->deleteJson("/api/v1/projects/templates/{$id}")->assertNoContent();
});
