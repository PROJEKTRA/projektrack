<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Run;
use Modules\AutomationPro\Domain\Approval;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Contracts\Tasks;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\WorkflowDefinition;

require_once __DIR__.'/../../ServiceDesk/tests/desk.php';

/*
 * S-1915: a way of a workflow that needs an approval, and ready rules.
 */

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    foreach (['automation', 'automation_pro'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->emir = deskUser('employee', 'Emir Employee');
    $this->selma = deskUser('employee', 'Selma Second');
    $this->tarik = deskUser('employee', 'Tarik Third');
    [$this->project] = deskProject(deskCustomer('Demo d.o.o.'), 'Network', $this->emir, $this->selma, $this->tarik);
    $this->workflow = app(Definitions::class)->create('Change', 'change', $this->amra);
    app(IssueTypes::class)->all();
    $this->type = IssueType::query()->where('standard', 'task')->sole();
    $this->type->update(['workflow_id' => $this->workflow->id]);
    app()->forgetScopedInstances();
});

/** @param array<string, mixed> $data */
function waySends(User $as, string $method, string $path, array $data = []): TestResponse
{
    auth()->forgetGuards();
    app()->forgetScopedInstances();

    return test()->flushSession()->actingAs($as)->call($method, $path, $data);
}

/**
 * @param  list<User>  $who
 * @param  list<array<string, mixed>>  $more
 * @param  list<array<string, mixed>>  $then
 */
function wayRule(array $who, array $more = [], array $then = [], ?User $by = null): TestResponse
{
    $step = fn (array $people): array => ['step' => '', 'asks' => '', 'who' => array_map(fn (User $u): string => $u->id, $people), 'mode' => 'one', 'days' => '3'];
    $name = 'Rule '.(Rule::query()->count() + 1);
    $response = waySends($by ?? test()->amra, 'POST', '/automation', ['name' => $name, 'project_id' => null, 'trigger' => 'automation_pro.way', 'on' => [], 'query' => '', 'steps' => [
        ['do' => 'automation_pro.approve', 'settings' => [...$step($who), 'more' => array_map($step, $more), 'subject' => '{{way.name}}: {{task.title}}', 'then' => $then, 'else' => []]],
    ]]);
    $rule = Rule::query()->where('name', $name)->first();
    $rule === null || waySends(test()->amra, 'PUT', "/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();

    return $response;
}

/** A change that stands in "Assessed", made and assessed by Emir. */
function wayChange(string $title = 'New switch'): Issue
{
    $issue = app(Issues::class)->create(test()->project->id, ['title' => $title, 'issue_type_id' => test()->type->id], [], test()->emir);
    app(Issues::class)->move($issue->id, 'assess', false, null, test()->emir);

    return $issue->refresh();
}

function wayYes(User $who, bool $yes = true): TestResponse
{
    $approval = Approval::query()->where('status', 'open')->sole();

    return waySends($who, 'POST', "/approvals/{$approval->id}", ['approved' => $yes, 'comment' => 'Because', 'seen' => $approval->seen()]);
}

it('refuses the way by hand, by the board, by several at once, by the API and by another module, and moves with the approval', function () {
    wayRule([$this->selma], [[$this->tarik]])->assertSessionHasNoErrors();
    $issue = wayChange();
    $says = 'This step needs an approval';
    foreach ([
        waySends($this->emir, 'POST', "/tasks/{$issue->id}/move", ['transition' => 'approve']),
        waySends($this->amra, 'POST', "/tasks/{$issue->id}/move", ['status' => 'approved']),
        waySends($this->amra, 'POST', "/tasks/{$issue->id}/drop", ['status' => 'approved']),
    ] as $response) {
        expect(implode(' ', $response->assertSessionHasErrors('transition')->getSession()->get('errors')->all()))->toContain($says);
    }
    waySends($this->amra, 'POST', '/tasks/bulk', ['ids' => [$issue->id], 'status' => 'approved']);
    $token = $this->amra->createToken('t', ['work:read', 'work:write'], now()->addDay())->plainTextToken;
    auth()->forgetGuards();
    $this->flushSession()->withToken($token)->postJson("/api/v1/tasks/{$issue->id}/move", ['transition' => 'approve'])->assertUnprocessable();
    $this->withoutToken();
    expect(app(Tasks::class)->move($issue->id, 'approved', $this->amra))->toBeFalse()->and($issue->refresh()->status)->toBe('assessed');

    waySends($this->emir, 'GET', "/tasks/{$issue->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.transitions', fn ($ways): bool => collect($ways)->firstWhere('key', 'approve')['approval'] === 'ask')->etc());
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    expect(Approval::query()->sole()->subject)->toBe('Approve: New switch');
    // Not twice, also long after the first click, and the first of two steps does not move it.
    $this->travel(2)->minutes();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasErrors('transition');
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('assessed');
    wayYes($this->tarik)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('approved')
        ->and(IssueEvent::query()->where('issue_id', $issue->id)->where('field', 'status')->latest('id')->firstOrFail()->actor_id)->toBe($this->tarik->id);
    // The yes counts once: back again, it has to be asked for anew.
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/move", ['transition' => 'back', 'comment' => 'Another plan'])->assertSessionHasNoErrors();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/move", ['transition' => 'approve'])->assertSessionHasErrors('transition');
});

it('does not move with a no, nor when the task moved on meanwhile, nor for another approval about it', function () {
    wayRule([$this->selma]);
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->selma, false)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('assessed');
    $this->travel(5)->minutes();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/move", ['transition' => 'decline', 'comment' => 'No need'])->assertSessionHasNoErrors();
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('declined')->and(Run::query()->latest('id')->firstOrFail()->status)->toBe('failed');
    // An approval a rule asks for something else on a task of this workflow opens nothing.
    waySends($this->amra, 'POST', '/automation', ['name' => 'Other', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [
        ['do' => 'automation_pro.approve', 'settings' => ['step' => '', 'asks' => '', 'who' => [$this->selma->id], 'mode' => 'one', 'days' => '3', 'more' => [], 'subject' => 'Other', 'then' => [], 'else' => []]],
    ]])->assertSessionHasNoErrors();
    waySends($this->amra, 'PUT', '/automation/'.Rule::query()->where('name', 'Other')->sole()->id.'/switch', ['enabled' => true]);
    $second = wayChange('Second');
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($second->refresh()->status)->toBe('assessed');
});

it('lets nobody approve the way they asked for, and only who designs workflows say who approves', function () {
    // The rule names its owner only: as a confirmation it would ask Amra about her own request.
    waySends($this->amra, 'POST', '/automation', ['name' => 'Own', 'project_id' => null, 'trigger' => 'automation_pro.way', 'on' => [], 'query' => '', 'steps' => [
        ['do' => 'automation_pro.approve', 'settings' => ['step' => '', 'asks' => '', 'who' => ['owner'], 'mode' => 'one', 'days' => '3', 'more' => [], 'subject' => 'x', 'then' => [], 'else' => []]],
    ]])->assertSessionHasNoErrors();
    waySends($this->amra, 'PUT', '/automation/'.Rule::query()->sole()->id.'/switch', ['enabled' => true]);
    $issue = wayChange();
    waySends($this->amra, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->amra)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('assessed');

    // A project lead may write rules of the project, but not choose who approves for the company.
    $lead = deskUser('employee', 'Lena Lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->sole()->id]);
    app(RoleManager::class)->refreshUserType($lead->refresh());
    waySends($lead, 'GET', "/automation/choices?project_id={$this->project->id}")->assertOk()->assertJsonMissing(['key' => 'automation_pro.way']);
    waySends($lead, 'POST', '/automation', ['name' => 'Mine', 'project_id' => $this->project->id, 'trigger' => 'automation_pro.way', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation_pro.note', 'settings' => ['text' => 'x']]]])->assertSessionHasErrors('trigger');
});

it('says so when nobody was named to approve, or two rules would ask', function () {
    $issue = wayChange();
    $why = fn (): string => implode(' ', waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasErrors('transition')->getSession()->get('errors')->all());
    expect($why())->toContain('No rule');
    wayRule([$this->selma]);
    wayRule([$this->tarik]);
    expect($why())->toContain('several rules')->and(Approval::query()->count())->toBe(0);
    // A way without the requirement is simply taken.
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'decline'])->assertSessionHasErrors('transition');
});

it('does not let a task get behind the approval by a change of its type or a new workflow (S-1762)', function () {
    $free = app(Definitions::class)->create('Free', 'content', $this->amra);
    $other = IssueType::query()->where('standard', '!=', 'task')->where('level', 0)->firstOrFail();
    $other->update(['workflow_id' => $free->id]);
    app()->forgetScopedInstances();
    $issue = app(Issues::class)->create($this->project->id, ['title' => 'Sly', 'issue_type_id' => $other->id], [], $this->emir);
    // The other workflow has a status of the same name.
    Issue::query()->whereKey($issue->id)->update(['status' => 'approved', 'status_category' => 'in_progress']);
    app()->forgetScopedInstances();
    app(Issues::class)->change($issue->id, ['issue_type_id' => $this->type->id], null, null, $this->emir);
    expect($issue->refresh()->status)->toBe('requested');
});

it('keeps the way closed without the edition for business, says so, and does not offer the requirement', function () {
    $issue = wayChange();
    app(TenantModules::class)->disable('automation_pro');
    app()->forgetScopedInstances();
    foreach (['move', 'approval'] as $path) {
        expect(implode(' ', waySends($this->amra, 'POST', "/tasks/{$issue->id}/{$path}", ['transition' => 'approve'])->assertSessionHasErrors('transition')->getSession()->get('errors')->all()))->toContain('not switched on');
    }
    expect($issue->refresh()->status)->toBe('assessed');
    $simple = WorkflowDefinition::query()->where('standard', 'simple')->sole();
    waySends($this->amra, 'GET', "/workflows/{$simple->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('options.needs', fn ($needs): bool => ! collect($needs)->contains('value', 'approval'))->etc());
    // The one that has it can still be changed.
    $props = waySends($this->amra, 'GET', "/workflows/{$this->workflow->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('options.needs', fn ($needs): bool => str_contains((string) (collect($needs)->firstWhere('value', 'approval')['text'] ?? ''), 'not switched on'))->etc())->viewData('page')['props']['workflow'];
    waySends($this->amra, 'PUT', "/workflows/{$this->workflow->id}", ['name' => 'Change', 'version' => $props['version'], 'statuses' => $props['statuses'], 'transitions' => $props['transitions'], 'replace' => []])->assertSessionHasNoErrors();
    // A new workflow for changes has the look of a second person in its place.
    $plain = app(Definitions::class)->create('Plain', 'change', $this->amra);
    $way = app(Definitions::class)->find($plain->id)->transition('approve');
    expect($way['require'])->toBe([])->and($way['other'])->toBeTrue();
});

it('keeps the companies apart, and asks only who may move the task', function () {
    wayRule([$this->selma]);
    $issue = wayChange();
    // Lena sees the task and may not move it; whoever does not see it does not hear that it is there.
    $lena = deskOnly('Lena Looks', 'work.view');
    waySends($lena, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertForbidden();
    waySends(deskUser('employee', 'Outside'), 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertNotFound();
    app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($issue): void {
        expect(fn () => app(Tasks::class)->approved($issue->id, $issue->workflow_id, 'approve', 'assessed', 'approved', $this->amra))->toThrow(ModelNotFoundException::class);
        expect(fn () => app(Issues::class)->askApproval($issue->id, 'approve', null, $this->amra))->toThrow(ModelNotFoundException::class);
    });
    expect(Approval::query()->count())->toBe(0)->and($issue->refresh()->status)->toBe('assessed');
});

it('waits for the last approval the rule asks for, wherever it stands', function (bool $inside) {
    $asks = fn (User $who, array $then = []): array => ['do' => 'automation_pro.approve', 'settings' => ['step' => '', 'asks' => '', 'who' => [$who->id], 'mode' => 'one', 'days' => '3', 'more' => [], 'subject' => 'x', 'then' => $then, 'else' => []]];
    waySends($this->amra, 'POST', '/automation', ['name' => 'Two', 'project_id' => null, 'trigger' => 'automation_pro.way', 'on' => [], 'query' => '',
        'steps' => $inside ? [$asks($this->selma, [$asks($this->tarik)])] : [$asks($this->selma), $asks($this->tarik)]])->assertSessionHasNoErrors();
    waySends($this->amra, 'PUT', '/automation/'.Rule::query()->sole()->id.'/switch', ['enabled' => true])->assertSessionHasNoErrors();
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('assessed');
    wayYes($this->tarik)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('approved');
})->with(['inside of the yes' => true, 'as the next step' => false]);

it('asks the people of the rule for this way, where each workflow has its own', function () {
    $second = app(Definitions::class)->create('Second', 'change', $this->amra);
    foreach ([[$second, $this->tarik], [$this->workflow, $this->selma]] as [$workflow, $who]) {
        waySends($this->amra, 'POST', '/automation', ['name' => $workflow->id, 'project_id' => null, 'trigger' => 'automation_pro.way', 'on' => ['way' => "{$workflow->id}:approve"], 'query' => '', 'steps' => [
            ['do' => 'automation_pro.approve', 'settings' => ['step' => '', 'asks' => '', 'who' => [$who->id], 'mode' => 'one', 'days' => '3', 'more' => [], 'subject' => 'x', 'then' => [], 'else' => []]],
        ]])->assertSessionHasNoErrors();
        waySends($this->amra, 'PUT', '/automation/'.Rule::query()->where('name', $workflow->id)->sole()->id.'/switch', ['enabled' => true])->assertSessionHasNoErrors();
    }
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    expect(Approval::query()->sole()->votes->pluck('user_id')->all())->toBe([$this->selma->id]);
});

/** @param list<array<string, mixed>> $steps */
function wayAsks(string $name, string $way, array $steps): void
{
    waySends(test()->amra, 'POST', '/automation', ['name' => $name, 'project_id' => null, 'trigger' => 'automation_pro.way', 'on' => ['way' => $way], 'query' => '', 'steps' => $steps])->assertSessionHasNoErrors();
    waySends(test()->amra, 'PUT', '/automation/'.Rule::query()->where('name', $name)->sole()->id.'/switch', ['enabled' => true])->assertSessionHasNoErrors();
}

/**
 * @param  list<array<string, mixed>>  $else
 * @return array<string, mixed>
 */
function wayStep(User $who, array $else = [], string $days = '3'): array
{
    return ['do' => 'automation_pro.approve', 'settings' => ['step' => '', 'asks' => '', 'who' => [$who->id], 'mode' => 'one', 'days' => $days, 'more' => [], 'subject' => 'x', 'then' => [], 'else' => $else]];
}

/** Another type in the same project, with a workflow of its own from the template. */
function wayType(string $template): IssueType
{
    $workflow = app(Definitions::class)->create("Of {$template}", $template, test()->amra);
    $type = IssueType::query()->where('standard', '!=', 'task')->where('level', 0)->firstOrFail();
    $type->update(['workflow_id' => $workflow->id]);
    app()->forgetScopedInstances();

    return $type;
}

function wayExpires(): void
{
    $tenant = app(TenantContext::class)->current();
    test()->travel(10)->days();
    Artisan::call('projektrack:automation:due');
    app(TenantContext::class)->set($tenant);
    app()->forgetScopedInstances();
}

it('opens the way only in the workflow it was asked for (A1)', function () {
    $other = wayType('change');
    wayAsks('A', "{$this->workflow->id}:approve", [wayStep($this->selma)]);
    wayAsks('B', "{$other->workflow_id}:approve", [wayStep($this->tarik)]);
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    app(Issues::class)->change($issue->id, ['issue_type_id' => $other->id], null, null, $this->emir);
    // The status of the same name is before the approval in both, so it stays.
    expect($issue->refresh()->status)->toBe('assessed')->and($issue->workflow_id)->toBe($other->workflow_id);
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('assessed')->and(Run::query()->sole()->status)->toBe('failed');
});

it('starts a task anew in a workflow whose approvers never saw it (A3)', function () {
    $other = wayType('change');
    wayRule([$this->selma]);
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('approved');
    app(Issues::class)->change($issue->id, ['issue_type_id' => $other->id], null, null, $this->emir);
    expect($issue->refresh()->status)->toBe('requested');
});

it('starts a task anew that only a second person has looked at (A3)', function () {
    // A workflow made without the edition for business asks for a second person in the place of the approval.
    app(TenantModules::class)->disable('automation_pro');
    app()->forgetScopedInstances();
    $other = wayType('change');
    app(TenantModules::class)->enable('automation_pro');
    app()->forgetScopedInstances();
    $issue = app(Issues::class)->create($this->project->id, ['title' => 'Looked at', 'issue_type_id' => $other->id], [], $this->emir);
    app(Issues::class)->move($issue->id, 'assess', false, null, $this->emir);
    app(Issues::class)->move($issue->id, 'approve', false, null, $this->selma);
    expect($issue->refresh()->status)->toBe('approved');
    app(Issues::class)->change($issue->id, ['issue_type_id' => $this->type->id], null, null, $this->emir);
    expect($issue->refresh()->status)->toBe('requested');
});

it('keeps a no for the whole run, also when somebody else is asked after it (A2)', function (bool $else) {
    wayAsks('No', "{$this->workflow->id}:approve", $else ? [wayStep($this->selma, [wayStep($this->tarik)])] : [wayStep($this->selma), wayStep($this->tarik)]);
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->selma, false)->assertSessionHasNoErrors();
    wayYes($this->tarik)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('assessed')->and(Run::query()->sole()->status)->toBe('failed');
})->with(['inside of the no' => true, 'as the next step' => false]);

it('lets an approval that comes in the place of one nobody answered open the way, and no later one (A2)', function (bool $else) {
    wayAsks('Late', "{$this->workflow->id}:approve", $else ? [wayStep($this->selma, [wayStep($this->tarik, [], '30')])] : [wayStep($this->selma), wayStep($this->tarik, [], '30')]);
    $issue = wayChange();
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayExpires();
    wayYes($this->tarik)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe($else ? 'approved' : 'assessed');
})->with(['in its place' => true, 'after it' => false]);

it('gives the task to nobody who only approved it from outside of the project', function () {
    $outside = deskUser('employee', 'Outside');
    $props = waySends($this->amra, 'GET', "/workflows/{$this->workflow->id}")->viewData('page')['props']['workflow'];
    $ways = array_map(fn (array $w): array => $w['key'] === 'approve' ? [...$w, 'assign' => 'actor'] : $w, $props['transitions']);
    waySends($this->amra, 'PUT', "/workflows/{$this->workflow->id}", ['name' => 'Change', 'version' => $props['version'], 'statuses' => $props['statuses'], 'transitions' => $ways, 'replace' => []])->assertSessionHasNoErrors();
    wayRule([$outside, $this->selma]);
    foreach ([[$outside, null], [$this->selma, $this->selma->id]] as [$who, $assignee]) {
        $issue = wayChange("For {$who->name}");
        waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
        wayYes($who)->assertSessionHasNoErrors();
        expect($issue->refresh()->status)->toBe('approved')->and($issue->assignee_id)->toBe($assignee);
    }
});

it('counts nobody twice over two approvals of one rule, also not as a deputy (A4)', function () {
    app(TenantModules::class)->enable('absences');
    app()->forgetScopedInstances();
    app(Settings::class)->save('absences', ['deputies_decide' => true], $this->amra, only: true);
    app()->forgetScopedInstances();
    AbsenceRequest::query()->create(['user_id' => $this->selma->id, 'type' => 'vacation', 'start_date' => '2027-03-01', 'end_date' => '2027-03-19', 'half_start' => false, 'half_end' => false, 'halves' => 20, 'status' => 'approved', 'deputy_id' => $this->tarik->id]);
    $issue = wayChange();
    // Tarik answers for himself, then he would answer for Selma.
    wayAsks('Two', "{$this->workflow->id}:approve", [wayStep($this->tarik), wayStep($this->selma)]);
    waySends($this->emir, 'POST', "/tasks/{$issue->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->tarik)->assertSessionHasNoErrors();
    wayYes($this->tarik)->assertNotFound();
    expect($issue->refresh()->status)->toBe('assessed');
    wayYes($this->selma)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('approved');
    // Named in both, the second step has nobody else and says so at once.
    Rule::query()->delete();
    wayAsks('Same', "{$this->workflow->id}:approve", [wayStep($this->tarik), wayStep($this->tarik)]);
    $again = wayChange('Again');
    waySends($this->emir, 'POST', "/tasks/{$again->id}/approval", ['transition' => 'approve'])->assertSessionHasNoErrors();
    wayYes($this->tarik)->assertSessionHasNoErrors();
    expect(Approval::query()->where('status', 'open')->count())->toBe(0)->and($again->refresh()->status)->toBe('assessed')->and(Run::query()->latest('id')->firstOrFail()->status)->toBe('failed');
});
