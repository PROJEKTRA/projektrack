<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Integrations\Chat;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * PRD-AUTO-01, PRD-AUTO-03, PRD-AUTO-06, PRD-AUTO-07: rules, their runs and their safety.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('work');
    app(TenantModules::class)->enable('automation');
    app()->forgetScopedInstances();
    config(['queue.default' => 'database']);
    $this->travelTo('2026-12-01 09:00:00');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = autoProject('P-00001', 'Portal');
    $this->other = autoProject('P-00002', 'Secret');
    $this->admin = autoUser('admin', 'Admina');
    $this->lead = autoUser('project_lead', 'Lea', 'project_lead');
    $this->member = autoUser('employee', 'Mo', 'project_member');
    $this->stranger = autoUser('employee', 'Strang Er');
});

function autoProject(string $number, string $name): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

function autoUser(string $role, string $name, ?string $in = null): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    if ($in !== null) {
        ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $in)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user;
}

function autoWork(): void
{
    $tenant = app(TenantContext::class)->current();
    // A worker over its memory limit stops after one job, and the process of a whole test run is over it.
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
}

/** @param array<string, mixed> $values */
function autoIssue(string $title, array $values = [], ?Project $project = null): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;

    return app(Issues::class)->create(($project ?? test()->project)->id, ['title' => $title, 'issue_type_id' => $type, ...$values], [], test()->admin);
}

/**
 * @param  array<string, mixed>  $more
 * @param  list<array{do: string, settings: array<string, mixed>}>  $steps
 */
function autoRule(User $by, string $trigger, array $steps, array $more = []): Rule
{
    $name = 'Rule '.(Rule::query()->count() + 1);
    test()->actingAs($by)->post('/automation', ['name' => $name, 'project_id' => null, 'trigger' => $trigger, 'on' => [], 'query' => '', 'steps' => $steps, ...$more])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->where('name', $name)->firstOrFail();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

it('takes the steps of a rule when something happens and its condition holds', function () {
    Notification::fake();
    $rule = autoRule($this->lead, 'work.created', [
        ['do' => 'work.assign', 'settings' => ['who' => $this->member->id]],
        ['do' => 'work.edit', 'settings' => ['priority' => '', 'due_in' => '3', 'add_labels' => 'Urgent, web', 'remove_labels' => '']],
        ['do' => 'work.comment', 'settings' => ['text' => '{{task.key}} goes to {{ task.assignee }}, thanks {{person}}']],
        ['do' => 'work.subtask', 'settings' => ['title' => 'Check {{task.title}}']],
        ['do' => 'automation.notify', 'settings' => ['to' => ['work.assignee', 'owner'], 'text' => 'Look at {{task.key}}']],
    ], ['project_id' => $this->project->id, 'query' => 'priority = high']);

    $calm = autoIssue('Calm');
    $hot = autoIssue('Hot', ['priority' => 'high']);
    $far = autoIssue('Far', ['priority' => 'high'], $this->other);
    autoWork();

    expect($hot->refresh()->assignee_id)->toBe($this->member->id)->and($hot->due_date->toDateString())->toBe('2026-12-04')->and($hot->labels()->pluck('name')->all())->toBe(['urgent', 'web'])
        ->and(IssueComment::query()->sole()->only(['body', 'author_id']))->toBe(['body' => 'PORT-2 goes to Mo, thanks Admina', 'author_id' => $this->lead->id])
        ->and(Issue::query()->where('parent_id', $hot->id)->sole()->title)->toBe('Check Hot')
        ->and($calm->refresh()->assignee_id)->toBeNull()->and($far->refresh()->assignee_id)->toBeNull();
    Notification::assertSentTo([$this->member, $this->lead], RuleNotice::class, fn (RuleNotice $n): bool => $n->arguments() === ['text' => 'Look at PORT-2'] && $n->url() === "/tasks/{$hot->id}");
    // The sub-task the rule made did not set it off again.
    expect(Run::query()->orderBy('id')->pluck('status')->all())->toBe(['skipped', 'done']);
    $this->actingAs($this->lead)->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Automation::Rule', false)->has('runs', 2)->where('runs.0.item', 'PORT-2 Hot')->has('runs.0.log', 5)->where('rule.owner', 'Lea'));
});

it('posts to the chat tool only while an address is set, with the text made harmless', function () {
    Http::fake(['hook.example.com/*' => Http::response('ok')]);
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return $host === 'hook.example.com' ? ['93.184.215.14'] : [];
        }
    });
    $steps = [['do' => 'automation.chat', 'settings' => ['text' => '{{task.key}}: {{task.title}}']]];

    // Without an address the step does not exist for a rule.
    $this->actingAs($this->lead)->post('/automation', ['name' => 'Chat', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps])->assertSessionHasErrors('steps.0.do');
    expect(Rule::query()->count())->toBe(0);

    app(Chat::class)->set('https://hook.example.com/services/secret-key', $this->admin);
    // The room belongs to the company: a project lead cannot post to it, who manages settings can.
    $this->actingAs($this->lead)->post('/automation', ['name' => 'Chat', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps])->assertSessionHasErrors('steps.0.do');
    autoRule($this->admin, 'work.created', $steps, ['project_id' => $this->project->id]);
    autoIssue('<!channel> *x* @here');
    autoWork();

    $sent = Http::recorded();
    expect($sent)->toHaveCount(1)->and($sent[0][0]->url())->toBe('https://hook.example.com/services/secret-key')
        ->and($sent[0][0]->data()['text'])->toBe("PORT-1: &lt;!channel&gt; \\*x\\* @\u{200B}here")
        ->and(Run::query()->sole()->status)->toBe('done');
});

it('says in the log when the chat step posted nothing, as the limit of messages is reached', function () {
    Http::fake();
    app(Chat::class)->set('https://hook.example.com/services/secret-key', $this->admin);
    for ($i = 0; $i < 30; $i++) {
        RateLimiter::hit('chat-post:'.app(TenantContext::class)->id(), 600);
    }
    autoRule($this->admin, 'work.created', [['do' => 'automation.chat', 'settings' => ['text' => 'Hello']]], ['project_id' => $this->project->id]);
    autoIssue('One');
    autoWork();

    expect(Run::query()->sole()->log[0]['what'])->toBe(__('automation:did.chat_dropped'))->and(__('automation:did.chat_dropped'))->not->toBe('automation:did.chat_dropped');
});

it('does only what the owner of the rule may do', function () {
    Notification::fake();
    // The owner is in the project when the rule is made and out of it later.
    $rule = autoRule($this->lead, 'work.created', [['do' => 'work.comment', 'settings' => ['text' => 'Hello']]], ['project_id' => $this->project->id]);
    $mine = autoIssue('One');
    ProjectMember::query()->where('user_id', $this->lead->id)->delete();
    autoWork();
    expect(IssueComment::query()->count())->toBe(0)->and(Run::query()->sole()->only(['status', 'item']))->toBe(['status' => 'skipped', 'item' => null]);

    // Nobody writes steps for another: whoever saves a rule owns it.
    $this->actingAs($this->admin)->put("/automation/{$rule->id}", ['name' => 'Taken', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'Hi']]], 'version' => 1])->assertSessionHasNoErrors();
    expect($rule->refresh()->owner_id)->toBe($this->admin->id);
    $this->put("/automation/{$rule->id}", ['name' => 'Late', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'Hi']]], 'version' => 1])->assertSessionHasErrors('version');

    // An owner without an account: the rule rests.
    $this->admin->forceFill(['deactivated_at' => now()])->save();
    app(Issues::class)->comment($mine, 'x', $this->member);
    event(new Happened('work.created', $mine->id, $this->project->id, $this->member->id));
    autoWork();
    expect($rule->refresh()->paused)->toBe('owner')->and(IssueComment::query()->count())->toBe(1);
});

it('keeps rules from setting each other off without end', function () {
    Notification::fake();
    autoRule($this->admin, 'work.commented', [['do' => 'work.edit', 'settings' => ['add_labels' => 'a', 'priority' => '', 'due_in' => '', 'remove_labels' => '']], ['do' => 'work.comment', 'settings' => ['text' => 'again']]]);
    autoRule($this->admin, 'work.changed', [['do' => 'work.comment', 'settings' => ['text' => 'changed']]], ['on' => ['field' => 'labels']]);
    $issue = autoIssue('One');
    app(Issues::class)->comment($issue, 'Start', $this->member);
    autoWork();
    expect(IssueComment::query()->orderBy('id')->pluck('body')->all())->toBe(['Start', 'again', 'changed']);

    // Too many runs in an hour pause a rule.
    $rule = Rule::query()->where('trigger', 'work.changed')->sole();
    $row = Run::query()->where('automation_rule_id', $rule->id)->firstOrFail()->getAttributes();
    Run::query()->toBase()->insert(array_map(fn (int $i): array => [...$row, 'id' => (string) Str::ulid()], range(1, 500)));
    app(Issues::class)->change($issue->id, [], ['b'], null, $this->member);
    autoWork();
    expect($rule->refresh()->paused)->toBe('limit');
    Notification::assertSentTo($this->admin, RuleNotice::class, fn (RuleNotice $n): bool => $n->type() === 'automation.trouble');
});

it('refuses a rule that does not fit together', function () {
    $send = fn (array $more) => $this->actingAs($this->lead)->post('/automation', ['name' => 'X', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'x']]], ...$more]);
    $send(['trigger' => 'nothing.here'])->assertSessionHasErrors('trigger');
    $send(['query' => 'status = Nowhere'])->assertSessionHasErrors('query');
    $send(['steps' => [['do' => 'work.comment', 'settings' => ['text' => 'Hi {{secret.word}}']]]])->assertSessionHasErrors('steps.0.settings.text');
    $send(['steps' => [['do' => 'work.assign', 'settings' => ['who' => $this->stranger->id]]]])->assertSessionHasErrors('steps.0.settings.who');
    $send(['steps' => [['do' => 'work.create', 'settings' => ['project' => $this->other->id, 'title' => 'x']]]])->assertSessionHasErrors('steps.0.settings.project');
    $send(['steps' => [['do' => 'work.comment', 'settings' => []]]])->assertSessionHasErrors('steps.0.settings.text');
    $send(['steps' => array_fill(0, 21, ['do' => 'work.comment', 'settings' => ['text' => 'x']])])->assertSessionHasErrors('steps');
    // Invoices are not for a project lead; the whole company is for who manages rules there.
    $send(['trigger' => 'invoices.paid', 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]]])->assertSessionHasErrors('trigger');
    $send(['project_id' => null])->assertForbidden();
    $send(['project_id' => $this->other->id])->assertForbidden();
    expect(Rule::query()->count())->toBe(0);

    $rule = autoRule($this->admin, 'work.created', [['do' => 'work.comment', 'settings' => ['text' => 'x']]]);
    $this->actingAs($this->lead)->get("/automation/{$rule->id}")->assertNotFound();
    $this->get('/automation')->assertInertia(fn (AssertableInertia $p) => $p->has('rules', 0));
    $this->actingAs($this->stranger)->get('/automation')->assertForbidden();
    $this->post('/automation', ['name' => 'X', 'trigger' => 'work.created', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'x']]]])->assertForbidden();
});

it('tries a rule without doing anything and starts one by hand', function () {
    $issue = autoIssue('One');
    $steps = [['do' => 'work.move', 'settings' => ['status' => 'done']], ['do' => 'work.comment', 'settings' => ['text' => 'By {{person}}']]];
    $this->actingAs($this->lead)->postJson('/automation/try', ['name' => 'X', 'project_id' => $this->project->id, 'trigger' => 'work.manual', 'steps' => $steps, 'item' => 'port-1'])->assertOk()
        ->assertJson(['item' => 'PORT-1 One', 'holds' => true, 'log' => [['ok' => true, 'what' => 'Status: Done'], ['ok' => true, 'what' => 'Comment: By Lea']]]);
    expect($issue->refresh()->status_category)->toBe('todo')->and(IssueComment::query()->count())->toBe(0)->and(Run::query()->count())->toBe(0);

    $rule = autoRule($this->lead, 'work.manual', $steps, ['project_id' => $this->project->id]);
    // Starting rules is not in the light licence, so a light member has no button.
    $this->actingAs($this->member)->get("/tasks/{$issue->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('rules', 0));
    $this->post("/automation/{$rule->id}/start", ['item' => $issue->id])->assertForbidden();
    $full = autoUser('project_lead', 'Mia', 'project_member');
    $this->actingAs($full)->get("/tasks/{$issue->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.id', $rule->id));
    $this->post("/automation/{$rule->id}/start", ['item' => $issue->id])->assertRedirect();
    expect($issue->refresh()->status_category)->toBe('done')->and(IssueComment::query()->sole()->body)->toBe('By Mia');
    $this->actingAs($this->stranger)->post("/automation/{$rule->id}/start", ['item' => $issue->id])->assertNotFound();

    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->admin, ['automation:read', 'automation:write']);
    $this->getJson('/api/v1/automation')->assertOk()->assertJsonPath('data.0.name', 'Rule 1');
    $this->getJson("/api/v1/automation/{$rule->id}/runs")->assertOk()->assertJsonPath('data.0.status', 'done')->assertJsonPath('data.0.person', 'Mia');
    $this->deleteJson("/api/v1/automation/{$rule->id}")->assertOk();
    expect(Run::query()->count())->toBe(0);
});

it('hears of what other modules do, without items', function () {
    Notification::fake();
    autoRule($this->admin, 'projects.budget', [['do' => 'automation.notify', 'settings' => ['to' => [$this->member->id], 'text' => '{{budget.contract}}: {{budget.percent}}']]], ['on' => ['reached' => '90']]);
    event(new Happened('projects.budget', null, $this->project->id, null, ['reached' => ['70']], ['budget.contract' => 'K-1', 'budget.percent' => '70']));
    event(new Happened('projects.budget', null, $this->project->id, null, ['reached' => ['90', '100']], ['budget.contract' => 'K-1', 'budget.percent' => '100']));
    autoWork();
    Notification::assertSentToTimes($this->member, RuleNotice::class, 1);
    Notification::assertSentTo($this->member, RuleNotice::class, fn (RuleNotice $n): bool => $n->arguments() === ['text' => 'K-1: 100']);
});

it('counts the most rules for each project and for the company by itself (S-1758, review)', function () {
    autoWork();
    $content = ['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]]];
    $first = app(Rules::class)->save(null, 'First', $this->project->id, $content, null, $this->admin);
    Rule::query()->insert(array_map(fn (int $n): array => ['id' => strtolower((string) Str::ulid()), 'name' => "R{$n}"] + collect($first->getAttributes())->except(['id', 'name'])->all(), range(2, 200)));
    expect(fn () => app(Rules::class)->save(null, 'Too many', $this->project->id, $content, null, $this->admin))->toThrow(ValidationException::class);
    app(Rules::class)->save(null, 'Everywhere', null, $content, null, $this->admin);
    app(Rules::class)->save(null, 'Elsewhere', $this->other->id, $content, null, $this->admin);
    expect(Rule::query()->count())->toBe(202);
});
