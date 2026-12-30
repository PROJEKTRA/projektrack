<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Automation\Domain\Definition;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectAutomation;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\WorkAutomation;

/*
 * S-1886: rules on projects, and on own fields of tasks.
 */

beforeEach(function () {
    foreach (['work', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    Notification::fake();
    $this->travelTo('2027-03-01 09:00:00');
    $this->demo = lifeCompany('C-00001', 'Demo d.o.o.');
    $this->other = lifeCompany('C-00002', 'Primjer d.o.o.');
    $this->selma = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => 'Selma']);
    app(RoleManager::class)->assign($this->selma, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    $this->actingAs($this->selma);
});

function lifeCompany(string $number, string $name): Company
{
    return Company::query()->create(['number' => $number, 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

/** @param array<string, mixed> $with */
function lifeInput(array $with = []): array
{
    return [...['name' => 'Website', 'company_id' => test()->demo->id, 'billing_model' => 'fixed_price', 'currency' => 'EUR'], ...$with];
}

/**
 * @param  array<string, mixed>  $more
 * @param  list<array<string, mixed>>|null  $steps
 */
function lifeRule(string $trigger, array $more = [], ?array $steps = null): Rule
{
    $rule = app(Rules::class)->save(null, 'Rule', $more['project_id'] ?? null, ['trigger' => $trigger, 'on' => $more['on'] ?? [], 'query' => '', 'conditions' => $more['conditions'] ?? [], 'steps' => $steps ?? [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'told']]]], null, test()->selma);
    app(Rules::class)->switch($rule, true, test()->selma);

    return $rule->refresh();
}

/** @return list<string> how the runs since the last look ended */
function lifeRuns(): array
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    $found = Run::query()->orderBy('id')->pluck('status')->all();
    Run::query()->toBase()->delete();

    return $found;
}

it('creates the task Kickoff once in a new project of the client, also from a template and from a quote', function () {
    lifeRule('projects.created', ['conditions' => [['field' => 'customer', 'op' => 'is', 'value' => [$this->demo->id]]]], [['do' => 'work.create', 'settings' => ['project' => 'event', 'title' => 'Kickoff']]]);

    $this->post('/projects', lifeInput())->assertSessionHasNoErrors();
    expect(lifeRuns())->toBe(['done']);
    $this->post('/projects/templates/website/projects', lifeInput(['name' => 'From a template']))->assertSessionHasNoErrors();
    expect(lifeRuns())->toBe(['done']);
    app(ProjectStarter::class)->start(['name' => 'From a quote', 'company_id' => $this->demo->id, 'currency' => 'EUR', 'billing_model' => 'fixed_price', 'start_date' => '2027-03-01', 'budget_minutes' => 600, 'budget_minor' => null, 'contract_number' => 'V-1'], [['name' => 'Build', 'billable' => true]], $this->selma);
    expect(lifeRuns())->toBe(['done']);
    $this->post('/projects', lifeInput(['company_id' => $this->other->id, 'name' => 'Of another']))->assertSessionHasNoErrors();
    expect(lifeRuns())->toBe(['skipped']);

    $found = Issue::query()->where('title', 'Kickoff')->get();
    expect($found)->toHaveCount(3)->and($found->pluck('project_id')->sort()->values()->all())->toEqual(Project::query()->where('company_id', $this->demo->id)->pluck('id')->sort()->values()->all());
});

it('tells once that a project is put on hold, taken up again and closed', function () {
    foreach (['held', 'resumed', 'closed'] as $what) {
        lifeRule("projects.{$what}");
    }
    $this->post('/projects', lifeInput())->assertSessionHasNoErrors();
    $project = Project::query()->firstOrFail();
    $say = function (string $status, array $with = []) use ($project): array {
        $this->put("/projects/{$project->id}", lifeInput(['status' => $status, ...$with]))->assertSessionHasNoErrors();

        return lifeRuns();
    };

    expect($say('active', ['name' => 'Renamed']))->toBe([])
        ->and($say('on_hold'))->toBe(['done'])
        ->and($say('active'))->toBe(['done'])
        ->and($say('closed'))->toBe(['done'])
        ->and($say('closed'))->toBe([])
        ->and($say('closed', ['name' => 'Saved again']))->toBe([]);
});

it('runs when an own field changes and not when the title does', function () {
    $this->post('/projects', lifeInput())->assertSessionHasNoErrors();
    $this->post('/projects', lifeInput(['name' => 'Second']))->assertSessionHasNoErrors();
    [$project, $second] = Project::query()->orderBy('number')->get()->all();
    $data = ['name' => 'Origin', 'kind' => 'text', 'required' => false, 'active' => true, 'options' => [], 'project_ids' => [$project->id], 'type_ids' => null];
    $field = app(Fields::class)->save(null, $data, $this->selma);
    $choices = fn (string $in): array => array_column(array_find(app(Definition::class)->triggers($this->selma, $in), fn (array $t): bool => $t['key'] === 'work.changed')['settings'][0]['options'], 'text', 'value');
    // A project hears nothing of the fields of another.
    expect($choices($project->id)["field:{$field->id}"] ?? null)->toBe('Origin')->and($choices($second->id))->not->toContain('Origin');

    $rule = lifeRule('work.changed', ['on' => ['field' => "field:{$field->id}"], 'project_id' => $project->id]);
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $task = app(Issues::class)->create($project->id, ['title' => 'Design', 'issue_type_id' => $type], [], $this->selma);
    app(Issues::class)->change($task->id, ['title' => 'Layout'], null, null, $this->selma);
    expect(lifeRuns())->toBe([]);
    app(Issues::class)->change($task->id, [], null, null, $this->selma, [$field->id => 'Fair']);
    expect(lifeRuns())->toBe(['done']);

    // Taken away: the rule stays, its choice is not offered any more, and it cannot be switched on again.
    app(Fields::class)->save($field->id, [...$data, 'active' => false], $this->selma);
    app()->forgetScopedInstances();
    app(Issues::class)->change($task->id, ['title' => 'Print'], null, null, $this->selma);
    expect(lifeRuns())->toBe([])->and($rule->refresh()->enabled)->toBeTrue()
        ->and(fn () => app(Rules::class)->switch($rule, true, $this->selma))->toThrow(ValidationException::class);
    $this->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('rule.on.field', "field:{$field->id}")
        ->where('choices.triggers', fn ($all): bool => ! str_contains((string) json_encode($all), $field->id)));
});

it('tells no budget with the events of a project', function () {
    foreach (app(Definition::class)->triggers($this->selma, null) as $trigger) {
        if (in_array($trigger['key'], ['projects.created', 'projects.held', 'projects.resumed', 'projects.closed'], true)) {
            $told = [...$trigger['values'], ...array_column(app(ProjectAutomation::class)->fields($trigger['key'], $this->selma, null), 'key')];
            expect($told)->toBe(['project.number', 'project.name', 'project.customer', 'customer', 'billing']);
        }
    }
});

it('offers the first tasks of a new project as a template', function () {
    $template = array_find(app(WorkAutomation::class)->templates(), fn (array $t): bool => $t['name'] === 'work:auto.template.start');
    $this->get('/automation/new')->assertInertia(fn (AssertableInertia $page) => $page->where('templates', fn ($all): bool => collect($all)->contains('name', 'work:auto.template.start')));
    $rule = app(Rules::class)->save(null, 'Start', null, $template['content'], null, $this->selma);
    app(Rules::class)->switch($rule, true, $this->selma);
    $this->post('/projects', lifeInput())->assertSessionHasNoErrors();

    expect(lifeRuns())->toBe(['done'])->and(Issue::query()->count())->toBe(3);
});
