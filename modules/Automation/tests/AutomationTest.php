<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Automation\Happened;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Integrations\Chat;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
use Modules\Automation\Domain\RulesInTemplate;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\TemplateTools;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Sprint;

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
    expect(IssueComment::query()->count())->toBe(0)->and(Run::query()->sole()->only(['status', 'item']))->toBe(['status' => 'stopped', 'item' => null])->and($rule->refresh()->paused)->toBe('manage');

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
    // Every member of the project may start it, a Light user too (BL-085).
    $mia = autoUser('employee', 'Mia', 'project_member');
    $this->actingAs($mia)->get("/tasks/{$issue->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.id', $rule->id));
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

/** @param array<string, mixed> $more */
function autoField(string $name, string $kind, array $more = []): CustomField
{
    return app(Fields::class)->save(null, ['name' => $name, 'kind' => $kind, 'required' => false, 'active' => true, 'options' => array_map(fn (string $o): array => ['id' => null, 'name' => $o, 'active' => true], $more['options'] ?? []), 'project_ids' => $more['project_ids'] ?? null, 'type_ids' => null], test()->admin);
}

it('sets the other fields of a task and its own fields at once, and the history names the rule (S-1761)', function () {
    $this->travelTo('2026-12-25 09:00:00');
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true], null);
    $sprint = Sprint::query()->create(['project_id' => $this->project->id, 'name' => 'Sprint 1', 'state' => 'active']);
    $origin = autoField('Origin', 'select', ['options' => ['Customer', 'Team']]);
    [$cost, $areas, $check, $tester, $order] = [autoField('Cost', 'number'), autoField('Areas', 'multi_select', ['options' => ['Shop', 'App']]), autoField('Check on', 'date'), autoField('Tester', 'user'), autoField('Order', 'text')];
    $rule = autoRule($this->lead, 'work.created', [['do' => 'work.edit', 'settings' => [
        'estimate' => '1,5', 'points' => '3', 'start_in' => '1', 'due_in' => '3', 'work_package' => $package->id, 'sprint' => 'active', 'reporter' => $this->member->id,
        "field:{$origin->id}" => $origin->options[0]['id'], "field:{$cost->id}" => '12,50', "field:{$areas->id}" => [$areas->options[1]['id']], "field:{$check->id}" => '7', "field:{$tester->id}" => $this->member->id, "field:{$order->id}" => 'For {{task.key}}',
    ]]], ['project_id' => $this->project->id]);
    $issue = autoIssue('Broken');
    autoWork();
    app()->forgetScopedInstances();

    $issue->refresh();
    expect($issue->estimate_minutes)->toBe(90)->and((string) $issue->points)->toStartWith('3')->and($issue->start_date?->toDateString())->toBe('2026-12-26')->and($issue->due_date?->toDateString())->toBe('2026-12-28')
        ->and($issue->work_package_id)->toBe($package->id)->and($issue->sprint_id)->toBe($sprint->id)->and($issue->reporter_id)->toBe($this->member->id)
        ->and(array_column(app(Fields::class)->shown($issue), 'text', 'name'))->toBe(['Origin' => 'Customer', 'Cost' => '12.5', 'Areas' => 'App', 'Check on' => '2027-01-01', 'Tester' => 'Mo', 'Order' => 'For '.app(IssueReader::class)->key($issue)])
        ->and(Run::query()->sole()->log[0]['what'])->toContain('Origin: Customer')->toContain('Sprint 1');
    $this->actingAs($this->lead)->get("/tasks/{$issue->id}")->assertInertia(function (AssertableInertia $p) use ($rule): void {
        $history = collect($p->toArray()['props']['issue']['history'])->keyBy(fn (array $h): string => $h['name'] ?? $h['field']);
        expect($history['Origin']['rule'])->toBe($rule->name)->and($history['sprint']['rule'])->toBe($rule->name)->and($history['created']['rule'])->toBeNull();
    });
});

it('empties fields, and sets one that is also asked to be emptied (S-1761)', function () {
    $this->travelTo('2026-12-25 09:00:00');
    $note = autoField('Note', 'text');
    $sprint = Sprint::query()->create(['project_id' => $this->project->id, 'name' => 'Sprint 1', 'state' => 'active']);
    $issue = app(Issues::class)->create($this->project->id, ['title' => 'Later', 'issue_type_id' => array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id, 'start_date' => '2026-12-20', 'due_date' => '2026-12-24', 'estimate_minutes' => 60, 'points' => '2', 'sprint_id' => $sprint->id], [], $this->admin, [$note->id => 'old']);
    autoRule($this->lead, 'work.commented', [['do' => 'work.edit', 'settings' => ['clear' => ['start_date', 'due_date', 'estimate', 'points', 'sprint', "field:{$note->id}"], 'due_in' => '2']]], ['project_id' => $this->project->id]);
    app(Issues::class)->comment($issue, 'Later', $this->admin);
    autoWork();
    app()->forgetScopedInstances();
    $issue->refresh();
    expect([$issue->start_date, $issue->estimate_minutes, $issue->points, $issue->sprint_id])->toBe([null, null, null, null])->and($issue->due_date?->toDateString())->toBe('2026-12-27')
        ->and(array_column(app(Fields::class)->shown($issue), 'text', 'name')['Note'])->toBe('');
});

it('leaves out what the project does not use, says so, and changes nothing when something does not fit (S-1761)', function () {
    $elsewhere = autoProject('P-00077', 'Elsewhere');
    $field = autoField('Origin', 'text', ['project_ids' => [$elsewhere->id]]);
    autoRule($this->admin, 'work.created', [['do' => 'work.edit', 'settings' => ['priority' => 'high', "field:{$field->id}" => 'Customer', 'sprint' => 'active']]]);
    autoRule($this->admin, 'work.created', [['do' => 'work.edit', 'settings' => ['priority' => 'low', 'start_in' => '5']]]);
    autoRule($this->admin, 'work.created', [['do' => 'work.edit', 'settings' => ["field:{$field->id}" => 'Customer']]]);
    $issue = autoIssue('Here', ['due_date' => now()->addDays(2)->toDateString()]);
    autoWork();
    $runs = Run::query()->orderBy('automation_rule_id')->get();
    expect($issue->refresh()->priority)->toBe('high')->and($runs->pluck('status')->all())->toBe(['done', 'failed', 'failed'])
        ->and($runs[0]->log[0]['what'])->toContain('Origin')->toContain('Sprint');
    // Only what the project asks for is offered to a rule of the project.
    app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true], null);
    $keys = fn (?string $project): array => array_column(collect($this->actingAs($this->admin)->getJson('/automation/choices'.($project === null ? '' : "?project_id={$project}"))->assertOk()->json('actions'))->firstWhere('key', 'work.edit')['settings'], 'key');
    expect($keys($this->project->id))->toContain('work_package')->not->toContain("field:{$field->id}")->and($keys(null))->toContain("field:{$field->id}")->not->toContain('work_package');
});

it('takes the work package of a rule along in a template (S-1761)', function () {
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Support', 'billable' => true], null);
    app(Rules::class)->save(null, 'Pack', $this->project->id, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.edit', 'settings' => ['work_package' => $package->id]]]], null, $this->lead);
    $tools = new TemplateTools('2026-12-01', ['en']);
    $refs = ["package:{$package->id}" => 'p1'];
    $data = app(RulesInTemplate::class)->take($this->project->id, $refs, $tools, $this->lead);
    expect(json_encode($data))->not->toContain($package->id);
    $next = autoProject('P-00078', 'Next');
    $there = app(WorkBreakdown::class)->add($next, ['name' => 'Support', 'billable' => true], null);
    app(RulesInTemplate::class)->apply($data, $next->id, ['p1' => "package:{$there->id}"], $tools, $this->admin);
    $rule = Rule::query()->where('project_id', $next->id)->sole();
    expect(app(Rules::class)->version($rule)->content['steps'][0]['settings']['work_package'])->toBe($there->id);
});

it('refuses an estimate and points out of range when a rule is saved (S-1761, review)', function () {
    foreach ([['estimate' => '-1'], ['estimate' => '0'], ['estimate' => '100001'], ['points' => '1,25'], ['points' => '-1'], ['points' => '10000']] as $wrong) {
        $this->actingAs($this->lead)->post('/automation', ['name' => 'X', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'steps' => [['do' => 'work.edit', 'settings' => $wrong]]])->assertSessionHasErrors('steps.0.settings.'.array_key_first($wrong));
    }
});

it('does nothing for an owner who still sees the task but may not change it any more (S-1761)', function () {
    Notification::fake();
    autoRule($this->lead, 'work.created', [['do' => 'work.edit', 'settings' => ['priority' => 'low']]], ['project_id' => $this->project->id]);
    foreach ([...Role::query()->get(), ...ProjectRole::query()->get()] as $role) {
        $role instanceof Role ? app(RoleManager::class)->revokePermissions($role, ['work.edit']) : app(RoleManager::class)->revokeInProject($role, ['work.edit']);
    }
    app()->forgetScopedInstances();
    $issue = autoIssue('Seen');
    autoWork();
    expect($issue->refresh()->priority)->not->toBe('low')->and(Run::query()->sole()->status)->toBe('failed');
});

it('writes neither the calendar of its owner nor a language nobody has read (S-1773, review)', function () {
    app(TenantLanguages::class)->setActive('fa', true, $this->admin);
    autoRule($this->lead, 'work.created', [['do' => 'work.comment', 'settings' => ['text' => '{{today}} {{task.due}} {{task.priority}}']]], ['project_id' => $this->project->id]);
    $this->lead->update(['locale' => 'fa', 'format_locale' => 'fa-IR-u-ca-persian']);
    app()->forgetScopedInstances();
    $issue = autoIssue('Hot', ['priority' => 'high', 'due_date' => '2026-12-04']);
    autoWork();

    $format = app(Formats::class)->for(null);
    $language = app(TenantLanguages::class)->official();
    expect($language)->not->toBe('fa')->and(IssueComment::query()->sole()->body)
        ->toBe($format->day(now($this->tenant->timezone)->toDateString()).' '.$format->day('2026-12-04').' '.__('work:priority.high', [], $language));

    // The trial shows what the run writes.
    $this->actingAs($this->lead)->postJson('/automation/try', ['name' => 'X', 'project_id' => $this->project->id, 'trigger' => 'work.manual', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => '{{task.priority}}']]], 'item' => $issue->id])
        ->assertOk()->assertJsonPath('log.0.what', fn (string $what): bool => str_ends_with($what, __('work:priority.high', [], $language)));
});

it('stops only the run at the limit of the company, leaves the rules on and tells the administrators once (BL-174, AUT-4)', function () {
    Notification::fake();
    $rule = autoRule($this->admin, 'work.created', [['do' => 'work.comment', 'settings' => ['text' => 'Hi']]]);
    $busy = autoRule($this->lead, 'work.created', [['do' => 'work.comment', 'settings' => ['text' => 'Busy']]], ['project_id' => $this->project->id]);
    $busy->update(['enabled' => false]);
    $row = ['tenant_id' => $rule->tenant_id, 'automation_rule_id' => $busy->id, 'version_no' => 1, 'status' => 'done', 'log' => '[]', 'created_at' => now()->subHours(3), 'updated_at' => now(), 'finished_at' => now()];
    foreach (range(1, 20) as $i) {
        DB::table('automation_runs')->insert(array_map(fn (): array => ['id' => strtolower((string) Str::ulid()), ...$row], range(1, 500)));
    }
    autoIssue('One');
    autoIssue('Two');
    autoWork();
    expect($rule->refresh()->paused)->toBeNull()->and($rule->enabled)->toBeTrue()->and(IssueComment::query()->count())->toBe(0)
        ->and(Run::query()->where('automation_rule_id', $rule->id)->pluck('status')->all())->toBe(['stopped', 'stopped']);
    Notification::assertSentToTimes($this->admin, RuleNotice::class, 1);
    Notification::assertNotSentTo($this->member, RuleNotice::class);
    // Runs that did not start do not count for the rule either, or a bulk change would pause them all.
    DB::table('automation_runs')->insert(array_map(fn (): array => ['id' => strtolower((string) Str::ulid()), ...$row, 'automation_rule_id' => $rule->id, 'status' => 'stopped', 'created_at' => now()], range(1, 500)));
    autoIssue('Bulk');
    autoWork();
    expect($rule->refresh()->paused)->toBeNull();
    // The next day it goes on by itself.
    $this->travel(22)->hours();
    autoIssue('Three');
    autoWork();
    expect(IssueComment::query()->count())->toBe(1);
});

it('pauses a rule whose owner may not manage rules any more (S-1779, AUT-13)', function () {
    $rule = autoRule($this->lead, 'work.created', [['do' => 'automation.notify', 'settings' => ['to' => [$this->admin->id], 'text' => '{{task.title}}']]], ['project_id' => $this->project->id]);
    ProjectMember::query()->where('user_id', $this->lead->id)->update(['project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    Notification::fake();
    autoIssue('Secret plans');
    autoWork();
    expect($rule->refresh()->paused)->toBe('manage')->and(Run::query()->sole())->status->toBe('stopped');
    Notification::assertNotSentTo($this->admin, RuleNotice::class);
    Notification::assertSentTo($this->lead, RuleNotice::class);
});

it('closes a run whose worker died and tells the owner (S-1779, AUT-10)', function () {
    $rule = autoRule($this->admin, 'work.created', [['do' => 'work.comment', 'settings' => ['text' => 'x']]]);
    $dead = Run::query()->create(['automation_rule_id' => $rule->id, 'version_no' => 1, 'status' => 'running', 'log' => []]);
    $this->travel(59)->minutes();
    Artisan::call('projektrack:automation:due');
    expect($dead->refresh()->status)->toBe('running');
    Notification::fake();
    $this->travel(2)->minutes();
    Artisan::call('projektrack:automation:due');
    expect($dead->refresh())->status->toBe('failed')->finished_at->not->toBeNull()->and($dead->log[0]['what'])->toContain('not known');
    Notification::assertSentTo($this->admin, RuleNotice::class);
    // A run is there from its first step on, or nobody would miss it.
    $seen = null;
    Event::listen('eloquent.created: '.IssueComment::class, function () use (&$seen): void {
        $seen = Run::query()->latest('id')->value('status');
    });
    autoIssue('Alive');
    autoWork();
    expect($seen)->toBe('running')->and(Run::query()->latest('id')->value('status'))->toBe('done');
});

it('tells the people of a task only while they may see it (S-1779, AUT-9)', function () {
    $issue = autoIssue('Watched', ['assignee_id' => $this->member->id]);
    autoRule($this->admin, 'work.commented', [['do' => 'automation.notify', 'settings' => ['to' => ['work.watchers'], 'text' => '{{task.title}}']]]);
    ProjectMember::query()->where('user_id', $this->member->id)->delete();
    app()->forgetScopedInstances();
    Notification::fake();
    app(Issues::class)->comment($issue, 'New', $this->admin);
    autoWork();
    Notification::assertSentTo($this->admin, RuleNotice::class);
    Notification::assertNotSentTo($this->member, RuleNotice::class);
});

it('refuses a step that sets the end before the start, when it is saved (S-1782, BL-175)', function () {
    $save = fn (string $start, string $due) => $this->actingAs($this->admin)->post('/automation', ['name' => "Dates {$start} {$due}", 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.edit', 'settings' => ['start_in' => $start, 'due_in' => $due]]]]);
    $save('5', '2')->assertSessionHasErrors(['steps.0.settings.due_in' => 'The end is before the start.']);
    $save('-1', '-2')->assertSessionHasErrors('steps.0.settings.due_in');
    $save('2', '2')->assertSessionHasNoErrors();
    $save('', '2')->assertSessionHasNoErrors();
    $save('0', '')->assertSessionHasNoErrors();
});

it('tells what a rule did only who may read its runs, also who starts it', function () {
    $steps = [['do' => 'work.comment', 'settings' => ['text' => 'Hello']]];
    $rule = autoRule($this->lead, 'work.manual', $steps, ['project_id' => $this->project->id]);
    $issue = autoIssue('One');
    foreach (['employee', 'project_lead'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
    $start = function (User $who) use ($rule, $issue): mixed {
        app()->forgetScopedInstances();
        Sanctum::actingAs($who->fresh(), ['automation:write']);

        return $this->postJson("/api/v1/automation/{$rule->id}/start", ['item' => $issue->id])->assertOk()->json();
    };
    expect($start($this->member))->toMatchArray(['status' => 'done', 'log' => []])
        ->and($start($this->lead)['log'])->not->toBe([]);

    // On the page too, where a run that failed says why.
    $field = autoField('Origin', 'text', ['project_ids' => [autoProject('P-00077', 'Elsewhere')->id]]);
    $rule = autoRule($this->lead, 'work.manual', [['do' => 'work.edit', 'settings' => ["field:{$field->id}" => 'Customer']]], ['project_id' => $this->project->id]);
    $says = function (User $who) use ($rule, $issue): string {
        app()->forgetScopedInstances();
        $this->actingAs($who->fresh())->post("/automation/{$rule->id}/start", ['item' => $issue->id])->assertRedirect();

        return session('inertia.flash_data')['toast']['message'];
    };
    expect($says($this->member))->toBe(__('automation:toast.stopped'))
        ->and($says($this->lead))->not->toBe(__('automation:toast.stopped'))->not->toBe(__('automation:run.error'));
});

it('keeps an employee of a project a Light user, also one counted as Full before', function () {
    $ana = User::factory()->create();
    app(RoleManager::class)->assign($ana, Role::query()->where('key', 'employee')->firstOrFail());
    $member = ProjectRole::query()->where('key', 'project_member')->firstOrFail();
    expect($member->permissionKeys())->toContain('automation.run_manual');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $ana->id, 'project_role_id' => $member->id]);
    app()->forgetScopedInstances();

    // As every company from before the update has it.
    $ana->forceFill(['user_type' => UserType::Full])->saveQuietly();
    $context = app(TenantContext::class);
    $second = Tenant::factory()->create();
    $eva = $context->run($second, function (): User {
        $eva = User::factory()->create();
        $role = Role::factory()->create(['key' => 'own-work']);
        app(RoleManager::class)->grant($role, ['automation.run_manual']);
        app(RoleManager::class)->assign($eva, $role);
        $eva->forceFill(['user_type' => UserType::Full])->saveQuietly();

        return $eva;
    });
    $update = fn () => (require database_path('migrations/2027_01_22_090000_refresh_light_users.php'))->up();
    $update();
    expect($context->run($second, fn () => $eva->refresh()->user_type))->toBe(UserType::Light);
    $noted = AuditEntry::query()->where('action', 'upgrade.applied')->get()->filter(fn (AuditEntry $e): bool => ($e->contextData()['step'] ?? null) === 'users.light_rules_by_hand');
    // Once for each company: what somebody changes later stays.
    $update();
    expect($noted)->toHaveCount(1)->and($noted->first()->contextData()['now_light'])->toBeGreaterThan(0);
    expect($ana->refresh()->user_type)->toBe(UserType::Light)
        ->and(User::query()->whereKeyNot($ana->id)->where('user_type', UserType::Full)->exists())->toBeTrue();
});
