<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\RulesInTemplate;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\TemplateTools;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\PlanDependency;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectTemplate;
use Modules\Projects\Domain\Templates;
use Modules\Projects\Domain\WorkPackage;
use Modules\Work\Domain\Boards;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\TasksInTemplate;
use Modules\Workflow\Contracts\Workflows;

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
        // Its rules came along, checked like written ones, in the language of the person, and none runs.
        $rules = Rule::query()->where('project_id', $project->id)->get();
        expect($rules)->toHaveCount($card['rules'])->and($card['rules'])->toBeGreaterThan(0)->and($rules->where('enabled', true)->all())->toBe([]);
    }
    expect(Rule::query()->where('name', 'Wer eine Aufgabe beginnt, übernimmt sie')->exists())->toBeTrue();
    $scrum = Project::query()->where('name', 'scrum')->sole();
    $story = Issue::query()->where('project_id', $scrum->id)->whereNotNull('parent_id')->first();
    expect(app(Boards::class)->kind($scrum->id))->toBe('scrum')->and(Issue::query()->findOrFail($story->parent_id)->title)->toBe('Erste Version');
});

it('brings the workflow and the board columns, and leaves what the company chose itself (S-1758)', function () {
    $this->actingAs($this->admin);
    // The company put stories on a workflow of its own.
    $types = app(IssueTypes::class);
    $story = array_find($types->all(), fn (IssueType $t): bool => $t->standard === 'story');
    $ours = app(Workflows::class)->standard('software')->id;
    $types->save($story->id, ['name' => $types->name($story), 'level' => 0, 'workflow_id' => $ours, 'active' => true], $this->admin);

    $this->post('/projects/templates/kanban/projects', [...$this->values, 'name' => 'Flow'])->assertSessionHasNoErrors();
    $flow = Project::query()->where('name', 'Flow')->sole();
    $on = function (Project $p) use ($types): array {
        $found = [];
        foreach ($types->all() as $t) {
            $found[$t->standard] = $types->workflowOf($t, $p->id)->id;
        }

        return $found;
    };
    $kanban = app(Workflows::class)->standard('kanban')->id;
    expect($on($flow))->toMatchArray(['task' => $kanban, 'bug' => $kanban, 'subtask' => $kanban, 'story' => $ours])
        ->and(Issue::query()->where('project_id', $flow->id)->pluck('workflow_id')->unique()->all())->toBe([$kanban]);
    $columns = collect(app(Boards::class)->columns($flow->id));
    expect($columns->firstWhere('limit', '!=', null)['statuses'])->toContain("{$kanban}.doing")->and($columns->pluck('statuses')->flatten()->duplicates()->all())->toBe([]);

    // From this project another one: the same workflow, columns and rules.
    app(Boards::class)->save($flow->id, 'kanban', [['name' => 'Alles offene', 'statuses' => ["{$kanban}.backlog", "{$kanban}.ready"], 'limit' => 9]], $this->admin);
    $this->post("/projects/{$flow->id}/template", ['name' => 'Ours', 'description' => ''])->assertSessionHasNoErrors();
    $template = ProjectTemplate::query()->sole();
    $this->post("/projects/templates/{$template->id}/projects", [...$this->values, 'name' => 'Again'])->assertSessionHasNoErrors();
    $again = Project::query()->where('name', 'Again')->sole();
    expect($on($again))->toBe($on($flow))->and(app(Boards::class)->columns($again->id))->toEqual(app(Boards::class)->columns($flow->id))
        ->and(Rule::query()->where('project_id', $again->id)->count())->toBe(Rule::query()->where('project_id', $flow->id)->count());

    // What is not here is left out, and nonsense breaks nothing.
    $wild = ['format' => 1, 'name' => 'Wild', 'parts' => ['work' => ['board' => 'kanban', 'workflows' => ['task' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'bug' => 'nonsense', '*' => ['x'], 'story' => 7], 'columns' => [['name' => 'Gone', 'statuses' => ['nowhere']], ['name' => 'Twice', 'statuses' => ['todo', 'todo', []], 'limit' => -4], ['name' => 'Second', 'statuses' => ['todo', 'doing']], ['statuses' => ['done']], 'x']]]];
    $this->post('/projects/templates', ['file' => UploadedFile::fake()->createWithContent('t.json', json_encode($wild))])->assertSessionHasNoErrors();
    $file = ProjectTemplate::query()->latest('id')->first();
    $this->post("/projects/templates/{$file->id}/projects", [...$this->values, 'name' => 'Third'])->assertSessionHasNoErrors();
    $third = Project::query()->where('name', 'Third')->sole();
    expect($on($third)['task'])->toBe(app(Workflows::class)->standard('simple')->id)
        ->and(array_slice(array_map(fn (array $c): array => [$c['name'], $c['limit']], app(Boards::class)->columns($third->id)), 0, 2))->toBe([['Twice', null], ['Second', null]]);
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
    $rule = Rule::query()->where('project_id', $second->id)->where('name', 'Tell')->sole();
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

it('takes nothing of the board and the rules that the person may not see or that names people (S-1758, review)', function () {
    $this->actingAs($this->admin)->post('/projects/templates/kanban/projects', $this->values)->assertSessionHasNoErrors();
    $project = Project::query()->sole();
    $tell = fn (array $to, string $text): array => [['do' => 'automation.notify', 'settings' => ['to' => $to, 'text' => $text]]];
    foreach (['Person' => $tell([$this->admin->id], 'x'), 'Address' => $tell(['owner'], 'Write to ana@example.com'), 'Fine' => $tell(['owner'], 'Done')] as $name => $steps) {
        app(Rules::class)->save(null, $name, $project->id, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps], null, $this->admin);
    }
    // As a commercial module keeps it: a customer and a price.
    $bill = app(Rules::class)->save(null, 'Bill', $project->id, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $tell(['owner'], 'x')], null, $this->admin);
    DB::table('automation_rule_versions')->where('automation_rule_id', $bill->id)->update(['content' => json_encode(['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'x.wait', 'settings' => ['then' => [['do' => 'x.invoice', 'settings' => ['customer' => $this->values['company_id'], 'price' => '90']]]]]]])]);
    $this->post("/projects/{$project->id}/template", ['name' => 'Ours', 'description' => ''])->assertSessionHasNoErrors();
    expect(array_column(ProjectTemplate::query()->sole()->payload['parts']['automation']['rules'], 'name'))->toBe(['Fine', 'Wer eine Aufgabe beginnt, übernimmt sie']);

    // Without the right to see the tasks nothing of the board is told either.
    $refs = [];
    $stranger = ($this->make)('employee', 'en');
    expect(app(TasksInTemplate::class)->take($project->id, $refs, new TemplateTools('2026-12-01', ['en']), $stranger))->toBe([])
        ->and(app(TasksInTemplate::class)->take($project->id, $refs, new TemplateTools('2026-12-01', ['en']), $this->admin)['columns'])->toHaveCount(4);
});

it('brings workflow, columns and rules only to those who may set them, and no workflow of another company (S-1758, review)', function () {
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, fn (): string => app(Workflows::class)->standard('scrum')->id);
    $plain = Project::query()->create(['number' => 'P-00077', 'name' => 'Plain', 'company_id' => $this->values['company_id'], 'billing_model' => 'fixed_price', 'currency' => 'EUR', 'status' => 'active']);
    $refs = [];
    $tools = new TemplateTools('2026-12-01', ['en']);
    $data = ['board' => 'scrum', 'workflows' => ['*' => 'kanban'], 'columns' => [['name' => 'Mine', 'statuses' => ['doing', 'todo']]]];
    $rules = ['rules' => [['name' => 'R', 'content' => ['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]]]]]];
    $stranger = ($this->make)('employee', 'en');
    app(TasksInTemplate::class)->apply($data, $plain->id, $refs, $tools, $stranger);
    app(RulesInTemplate::class)->apply($rules, $plain->id, $refs, $tools, $stranger);
    expect(app(IssueTypes::class)->ownOf($plain->id))->toBe([])->and(app(Boards::class)->kind($plain->id))->toBe('kanban')->and(Rule::query()->count())->toBe(0);

    app(TasksInTemplate::class)->apply(['workflows' => ['*' => $foreign, 'task' => $foreign]], $plain->id, $refs, $tools, $this->admin);
    expect(app(IssueTypes::class)->ownOf($plain->id))->toBe([]);
    // The same as a person who may.
    app(TasksInTemplate::class)->apply($data, $plain->id, $refs, $tools, $this->admin);
    app(RulesInTemplate::class)->apply($rules, $plain->id, $refs, $tools, $this->admin);
    expect(app(IssueTypes::class)->ownOf($plain->id))->not->toBe([])->and(app(Boards::class)->kind($plain->id))->toBe('scrum')->and(Rule::query()->count())->toBe(1);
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

it('shows the gallery from an outline, without reading whole templates (S-1782, BL-173)', function () {
    $payload = ['format' => 'projektrack.template', 'name' => 'Big', 'description' => 'Much', 'category' => 'own', 'billing_model' => 'fixed_price', 'packages' => [['name' => 'One', 'end' => 4, 'goal' => 'Long text']], 'milestones' => [['name' => 'M', 'day' => 9]], 'links' => [],
        'parts' => ['work' => ['tasks' => [['title' => 'A'], ['title' => 'B'], 'odd']], 'automation' => ['rules' => [['name' => 'R']]]]];
    $outline = ProjectTemplate::outlineOf($payload);
    expect(json_encode($outline))->not->toContain('Long text')->not->toContain('title');
    $template = ProjectTemplate::query()->create(['payload' => $payload, 'outline' => $outline]);
    DB::enableQueryLog();
    $card = app(Templates::class)->cards($this->admin)[0];
    expect($card)->toMatchArray(['key' => $template->id, 'own' => true, 'name' => 'Big', 'billing_model' => 'fixed_price', 'packages' => ['One'], 'milestones' => 1, 'tasks' => 2, 'days' => 10])
        ->and(implode(' ', array_column(DB::getQueryLog(), 'query')))->toContain('outline')->not->toContain('payload')->not->toContain('select * from "project_templates"');
    // Templates from before get their outline when it is updated.
    $file = base_path('modules/Projects/Database/Migrations/2026_12_31_110000_add_outline_to_project_templates.php');
    (require $file)->down();
    (require $file)->up();
    expect(ProjectTemplate::query()->findOrFail($template->id)->outline)->toEqual($outline);
});
