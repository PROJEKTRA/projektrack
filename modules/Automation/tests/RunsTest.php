<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-2013: one page for what all rules did.
 */

beforeEach(function () {
    foreach (['work', 'invoices', 'service_reports', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    config(['queue.default' => 'database']);
    $this->travelTo('2027-03-16 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = fn (string $number, string $name): Project => Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->project = $project('P-00001', 'Portal');
    $this->other = $project('P-00002', 'Secret');
    $this->amra = runsPerson('admin', 'Amra');
    $this->lena = runsPerson('project_lead', 'Lena', 'project_lead');
    $this->tarik = runsPerson('employee', 'Tarik', 'project_member');
});

function runsPerson(string $role, string $name, ?string $in = null): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    if ($in !== null) {
        ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $in)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user;
}

/** @param list<array{do: string, settings: array<string, mixed>}> $steps */
function runsRule(string $name, array $steps, array $more = []): Rule
{
    test()->actingAs(test()->amra)->post('/automation', ['name' => $name, 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps, ...$more])->assertSessionHasNoErrors();
    $rule = Rule::query()->where('name', $name)->sole();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

function runsIssue(string $title, ?Project $project = null, array $values = []): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $issue = app(Issues::class)->create(($project ?? test()->project)->id, ['title' => $title, 'issue_type_id' => $type, ...$values], [], test()->amra);
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);

    return $issue;
}

/** @return list<array<string, mixed>> */
function runsSeen(User $user, string $query = ''): array
{
    $runs = [];
    app()->forgetScopedInstances();
    test()->flushSession()->actingAs($user)->get("/automation/log{$query}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$runs): void {
        $runs = $page->component('Automation::Runs', false)->toArray()['props']['runs']['data'];
    });

    return $runs;
}

function runsMade(Rule $rule, array $log, array $more = []): Run
{
    return Run::query()->create(['automation_rule_id' => $rule->id, 'version_no' => 1, 'status' => 'done', 'log' => $log, 'finished_at' => now(), ...$more]);
}

$comment = [['do' => 'work.comment', 'settings' => ['text' => 'Thank you']]];

it('leads from the history of a task to the run that changed it', function () {
    $rule = runsRule('Triage', [['do' => 'work.assign', 'settings' => ['who' => test()->tarik->id]]]);
    $issue = runsIssue('Printer');
    $run = Run::query()->sole();
    expect($run->item_id)->toBe($issue->id);
    $line = fn (User $user): ?array => array_find($this->actingAs($user)->get("/tasks/{$issue->id}")->assertOk()->inertiaProps('issue.history'), fn (array $h): bool => $h['field'] === 'assignee');
    expect($line($this->amra))->toMatchArray(['rule' => 'Triage', 'run' => "/automation/log?run={$run->id}"]);
    app()->forgetScopedInstances();
    // The member of the project sees the change and the rule, and no way to a log that is not for them.
    expect($line($this->tarik))->toMatchArray(['rule' => 'Triage', 'run' => null]);
    $seen = runsSeen($this->amra, "?run={$run->id}");
    expect($seen)->toHaveCount(1)->and($seen[0])->toMatchArray(['rule' => ['id' => $rule->id, 'name' => 'Triage'], 'trigger' => 'work:auto.on.created', 'link' => "/tasks/{$issue->id}", 'person' => 'Amra'])->and($seen[0]['item'])->toContain('Printer')->and($seen[0]['log'][0]['what'])->toContain('Tarik');
});

it('says why a run was skipped', function () use ($comment) {
    runsRule('Urgent', $comment, ['query' => 'priority = high']);
    runsIssue('Printer', values: ['priority' => 'low']);
    $seen = runsSeen($this->amra, '?status=skipped');
    expect($seen)->toHaveCount(1)->and($seen[0]['log'][0]['what'])->toContain('priority = high')->and(runsSeen($this->amra, '?status=done'))->toBe([]);
});

it('finds runs by result, days, rule and record', function () use ($comment) {
    $thanks = runsRule('Thanks', $comment);
    $far = runsRule('Far', $comment, ['project_id' => $this->other->id]);
    $issue = runsIssue('Printer');
    $secret = runsIssue('Vault', $this->other);
    runsMade($thanks, [['do' => 'work.comment', 'what' => 'Not allowed', 'ok' => false]], ['status' => 'failed']);
    $this->travelTo('2027-03-30 09:00:00');
    expect(runsSeen($this->amra))->toHaveCount(4)->and(runsSeen($this->amra, "?rule={$far->id}"))->toHaveCount(1)->and(runsSeen($this->amra, "?item={$issue->id}"))->toHaveCount(1)
        ->and(runsSeen($this->amra, "?item={$secret->id}"))->toHaveCount(2)
        ->and(runsSeen($this->amra, '?status=failed&from=2027-03-16&to=2027-03-16'))->toHaveCount(1)->and(runsSeen($this->amra, '?from=2027-03-17'))->toBe([])->and(runsSeen($this->amra, '?item=NONE-1'))->toBe([]);
    $this->actingAs($this->amra)->get('/automation/log?from=yesterday')->assertSessionHasErrors('from');
});

it('leaves out the runs of other projects without a hint, and has no page without the right', function () use ($comment) {
    runsRule('Everywhere', $comment);
    $here = runsRule('Here', $comment, ['project_id' => $this->project->id]);
    runsRule('There', $comment, ['project_id' => $this->other->id]);
    runsIssue('Printer');
    runsIssue('Vault', $this->other);
    expect(array_column(array_column(runsSeen($this->lena), 'rule'), 'id'))->toBe([$here->id]);
    $this->get('/automation/log')->assertInertia(fn (AssertableInertia $page) => $page->where('rules', [['id' => $here->id, 'name' => 'Here']]));
    $there = Run::query()->where('automation_rule_id', '!=', $here->id)->firstOrFail();
    expect(runsSeen($this->lena, "?run={$there->id}"))->toBe([]);
    app()->forgetScopedInstances();
    $this->actingAs($this->tarik)->get('/automation/log')->assertForbidden();
});

it('says only that a step ran when it was about what the reader may not see', function () use ($comment) {
    $rule = runsRule('Money', $comment, ['project_id' => $this->project->id]);
    runsMade($rule, [['do' => 'service_reports.make', 'what' => '3 service reports for 12.500,00', 'ok' => true], ['do' => 'automation.notify', 'what' => 'Told: Amra', 'ok' => true]], ['item_id' => null]);
    $role = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    DB::table('project_role_permissions')->where('project_role_id', $role->id)->where('permission_key', 'like', 'service_reports.%')->delete();
    expect(runsSeen($this->amra)[0]['log'][0]['what'])->toContain('12.500');
    $log = runsSeen($this->lena)[0]['log'];
    expect($log[0]['what'])->not->toContain('12.500')->not->toContain('3')->and($log[1]['what'])->toBe('Told: Amra');
    // The page of the rule says no more than this one, and neither does the API.
    $this->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('runs.0.log.0.what', $log[0]['what']));
});

it('shows nothing of an item that is gone or hidden', function () use ($comment) {
    runsRule('Thanks', $comment, ['project_id' => $this->project->id]);
    runsIssue('Printer in room 7')->delete();
    $seen = runsSeen($this->lena);
    expect($seen[0]['item'])->toBeNull()->and($seen[0]['link'])->toBeNull()->and(json_encode($seen))->not->toContain('room 7')->not->toContain('Thank you');
});

it('keeps runs for 90 days and those that were skipped for a week', function () use ($comment) {
    $rule = runsRule('Thanks', $comment);
    runsMade($rule, []);
    runsMade($rule, [], ['status' => 'skipped']);
    $this->travel(8)->days();
    app(Engine::class)->prune();
    expect(Run::query()->pluck('status')->all())->toBe(['done']);
    $this->travel(90)->days();
    app(Engine::class)->prune();
    expect(Run::query()->count())->toBe(0);
});

it('gives the same over the API', function () use ($comment) {
    runsRule('Thanks', $comment);
    $issue = runsIssue('Printer');
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->amra, ['automation:read']);
    $this->getJson("/api/v1/automation/runs?item={$issue->id}")->assertOk()->assertJsonPath('data.0.rule.name', 'Thanks')->assertJsonPath('next_page', null);
    $this->getJson('/api/v1/automation/runs?status=nothing')->assertUnprocessable();
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->tarik, ['automation:read']);
    $this->getJson('/api/v1/automation/runs')->assertForbidden();
});
