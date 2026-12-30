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
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Automation\Domain\Runs;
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

/** @param array<string, mixed> $content */
function runsChange(Rule $rule, ?string $project, array $content): void
{
    app(Rules::class)->save($rule->id, $rule->name, $project, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'conditions' => [], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]], ...$content], app(Rules::class)->version($rule)->version_no, test()->amra);
    app()->forgetScopedInstances();
}

it('judges a run by the rule as it was then (S-2013, review)', function (?string $from, ?string $to, array $was, array $is, bool $listed) {
    app(TenantModules::class)->enable('absences');
    // The lead decides on absences, without seeing the kind of them.
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['absences.approve', 'core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $in = fn (?string $name): ?string => $name === null ? null : ($name === 'here' ? $this->project->id : $this->other->id);
    $rule = app(Rules::class)->save(null, 'Money', $in($from), ['trigger' => 'work.created', 'on' => [], 'query' => '', 'conditions' => [], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]], ...$was], null, $this->amra);
    $old = runsMade($rule, [['do' => 'automation.notify', 'what' => 'Told: 12.500,00', 'ok' => true]]);
    runsChange($rule, $in($to), $is);
    $new = runsMade($rule, [['do' => 'automation.notify', 'what' => 'Told: today', 'ok' => true]], ['version_no' => 2]);

    $seen = runsSeen($this->lena);
    expect(array_column($seen, 'id'))->toBe($listed ? [$new->id, $old->id] : [$new->id])->and(json_encode($seen))->toContain('Told: today')->not->toContain('12.500')
        ->and(runsSeen($this->lena, "?run={$old->id}"))->toHaveCount($listed ? 1 : 0);
    app()->forgetScopedInstances();
    expect($this->get("/automation/{$rule->id}")->assertOk()->getContent())->toContain('Told: today')->not->toContain('12.500');
    // Who may see both reads the old one with the trigger and the project of then.
    $all = runsSeen($this->amra, "?run={$old->id}");
    expect($all)->toHaveCount(1)->and($all[0]['log'][0]['what'])->toBe('Told: 12.500,00')->and($all[0]['project'])->toBe(match ($from) {
        null => null, 'here' => 'Portal', default => 'Secret',
    });

    // The list of rules says nothing of a last run from elsewhere, and neither does the API.
    $new->delete();
    app()->forgetScopedInstances();
    auth()->forgetGuards();
    Sanctum::actingAs($this->lena->fresh(), ['automation:read']);
    expect($this->getJson("/api/v1/automation/{$rule->id}/runs")->assertOk()->getContent())->not->toContain('12.500')
        ->and($this->getJson('/api/v1/automation/runs')->assertOk()->getContent())->not->toContain('12.500');
    app()->forgetScopedInstances();
    $row = collect($this->flushSession()->actingAs($this->lena)->get('/automation')->inertiaProps('rules'))->firstWhere('id', $rule->id);
    expect($row['last_run'] === null)->toBe(! $listed);
})->with([
    'was for the whole company' => [null, 'here', ['trigger' => 'invoices.finalized'], [], false],
    'was in another project' => ['there', 'here', [], [], false],
    'had another trigger' => ['here', 'here', ['trigger' => 'invoices.finalized'], [], true],
    'had a condition' => ['here', 'here', ['trigger' => 'absences.requested', 'conditions' => [['field' => 'type', 'op' => 'is', 'value' => ['sick']]]], ['trigger' => 'absences.requested'], false],
]);

it('leads from a task to no run of a version the reader may not see (S-2013, review)', function () {
    $rule = app(Rules::class)->save(null, 'Money', $this->other->id, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'conditions' => [], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]]], null, $this->amra);
    $old = runsMade($rule, []);
    runsChange($rule, $this->project->id, []);
    $new = runsMade($rule, [], ['version_no' => 2]);
    $links = fn (User $user): array => array_keys(app(Runs::class)->links([$old->id, $new->id], $user));
    expect($links($this->lena))->toBe([$new->id])->and($links($this->amra))->toEqualCanonicalizing([$old->id, $new->id]);
});

it('does not know after an update where the older versions of a rule belonged (S-2013, review)', function () {
    $rule = app(Rules::class)->save(null, 'Money', $this->project->id, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'conditions' => [], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]]], null, $this->amra);
    runsChange($rule, $this->project->id, []);
    runsRule('Everywhere', [['do' => 'work.comment', 'settings' => ['text' => 'x']]]);
    $migration = require base_path('modules/Automation/Database/Migrations/2027_02_01_200100_add_about_and_project_to_automation_runs.php');
    $migration->down();
    expect(Schema::hasColumn('automation_rule_versions', 'scope'))->toBeFalse();
    $migration->up();
    expect(DB::table('automation_rule_versions')->orderBy('id')->pluck('scope')->all())->toBe([null, $this->project->id, 'company']);
});
