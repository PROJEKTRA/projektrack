<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Integrations\WebhookCall;
use App\Integrations\Webhooks;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\DayParts;
use Modules\Absences\Domain\WorkingTime;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\RulesInTemplate;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceAutomation;
use Modules\Projects\Contracts\TemplateTools;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1760: rules on invoices, absences and time run only when their conditions hold.
 */

beforeEach(function () {
    foreach (['timesheets', 'absences', 'invoices', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->travelTo('2026-11-05 09:00:00');
    Notification::fake();
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->website = conditionProject('P-00001');
    $this->shop = conditionProject('P-00002');
    $this->admin = conditionUser('admin');
    $this->worker = conditionUser('employee');
});

function conditionProject(string $number): Project
{
    return Project::query()->create(['number' => $number, 'name' => $number, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
}

function conditionUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function conditionJoin(Project $project, User $user, string $role = 'project_member'): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

/** @param list<array<string, mixed>> $conditions */
function conditionRule(string $trigger, array $conditions, ?Project $project = null, string $text = 'told'): Rule
{
    $rule = app(Rules::class)->save(null, 'Rule '.(Rule::query()->count() + 1), $project?->id, conditionContent($trigger, $conditions, $text), null, test()->admin);
    app(Rules::class)->switch($rule, true, test()->admin);

    return $rule->refresh();
}

/**
 * @param  list<array<string, mixed>>  $conditions
 * @return array<string, mixed>
 */
function conditionContent(string $trigger, array $conditions, string $text = 'told'): array
{
    return ['trigger' => $trigger, 'on' => [], 'query' => '', 'conditions' => $conditions, 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => $text]]]];
}

/** @return list<string> how each run ended, and all are forgotten */
function conditionRuns(): array
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    $found = Run::query()->orderBy('automation_rule_id')->orderBy('id')->pluck('status')->all();
    Run::query()->toBase()->delete();

    return $found;
}

/** @param array<string, mixed> $values */
function conditionInvoice(array $values = []): void
{
    app(InvoiceAutomation::class)->raise('finalized', (new Invoice)->forceFill(['kind' => 'invoice', 'status' => 'finalized', 'number' => 'R-1', 'company_id' => test()->company->id, 'project_id' => null, 'gross_minor' => 500000, 'paid_minor' => 0, 'credited_minor' => 0, 'currency' => 'BAM', 'due_date' => '2026-11-20', ...$values]));
}

it('runs a rule on an invoice only from an amount on, and never compares two currencies', function () {
    conditionRule('invoices.finalized', [['field' => 'amount', 'op' => 'min', 'value' => '5000,00', 'currency' => 'BAM']]);
    conditionInvoice(['gross_minor' => 499999]);
    expect(conditionRuns())->toBe(['skipped']);
    conditionInvoice();
    expect(conditionRuns())->toBe(['done']);
    conditionInvoice(['gross_minor' => 900000, 'currency' => 'EUR']);
    expect(conditionRuns())->toBe(['skipped']);
    Notification::assertSentToTimes($this->admin, RuleNotice::class, 1);
});

it('asks all conditions: open amount, client and project', function () {
    $rule = conditionRule('invoices.finalized', [
        ['field' => 'open', 'op' => 'below', 'value' => '100', 'currency' => 'BAM'],
        ['field' => 'customer', 'op' => 'is', 'value' => [$this->company->id]],
        ['field' => 'project', 'op' => 'not', 'value' => [$this->shop->id]],
    ]);
    conditionInvoice(['paid_minor' => 490001]);
    conditionInvoice(['paid_minor' => 490000]);
    conditionInvoice(['paid_minor' => 490001, 'project_id' => $this->website->id]);
    conditionInvoice(['paid_minor' => 490001, 'project_id' => $this->shop->id]);
    expect(conditionRuns())->toBe(['done', 'skipped', 'done', 'skipped']);
    // An event that does not say it, for example one raised before the update, holds nothing.
    event(new Happened('invoices.finalized', null, null, null));
    expect(conditionRuns())->toBe(['skipped']);
    expect($rule->refresh()->paused)->toBeNull();
});

it('runs the rules of a project for weeks with time on it, with its hours alone', function () {
    $packages = [];
    foreach ([$this->website, $this->shop] as $project) {
        conditionJoin($project, $this->worker);
        $packages[] = app(WorkBreakdown::class)->add($project, ['name' => 'Work', 'billable' => true], null);
    }
    conditionRule('timesheets.submitted', [['field' => 'hours', 'op' => 'min', 'value' => '1,5']], $this->website, 'Hours {{week.hours}}');
    conditionRule('timesheets.submitted', [['field' => 'project', 'op' => 'is', 'value' => [$this->shop->id]], ['field' => 'hours', 'op' => 'min', 'value' => '4']], null, 'All {{week.hours}}');
    $book = fn (int $package, string $day, int $minutes) => app(Timesheets::class)->book($this->worker, $packages[$package]->id, $day, $minutes, null);

    $book(1, '2026-10-20', 240);
    app(Timesheets::class)->submitWeek($this->worker, '2026-10-20');
    expect(conditionRuns())->toBe(['done']);
    $book(0, '2026-10-27', 89);
    app(Timesheets::class)->submitWeek($this->worker, '2026-10-27');
    expect(conditionRuns())->toBe(['skipped', 'skipped']);
    $book(0, '2026-11-03', 90);
    $book(1, '2026-11-03', 150);
    app(Timesheets::class)->submitWeek($this->worker, '2026-11-03');
    expect(conditionRuns())->toBe(['done', 'done']);
    $texts = Notification::sent($this->admin, RuleNotice::class)->map(fn (RuleNotice $n): string => $n->arguments()['text'])->all();
    expect($texts)->toBe(['All 4:00', 'Hours 1:30', 'All 4:00']);
});

it('judges the hours of the whole week, also when it is handed in in parts (S-1760, review)', function () {
    conditionJoin($this->website, $this->worker);
    $package = app(WorkBreakdown::class)->add($this->website, ['name' => 'Work', 'billable' => true], null);
    conditionRule('timesheets.submitted', [['field' => 'hours', 'op' => 'min', 'value' => '10']], null, 'All {{week.hours}}');
    conditionRule('timesheets.submitted', [['field' => 'hours', 'op' => 'below', 'value' => '8']], $this->website, 'Few {{week.hours}}');
    $hand = function (string $day, int $minutes) use ($package): void {
        app(Timesheets::class)->book($this->worker, $package->id, $day, $minutes, null);
        app(Timesheets::class)->submitWeek($this->worker, '2026-10-20');
    };
    $hand('2026-10-20', 480);
    expect(conditionRuns())->toBe(['skipped', 'skipped']);
    // The rest of the week: ten hours in all, although only two were handed in now.
    $hand('2026-10-21', 120);
    expect(conditionRuns())->toBe(['done', 'skipped']);
    expect(Notification::sent($this->admin, RuleNotice::class)->map(fn (RuleNotice $n): string => $n->arguments()['text'])->all())->toBe(['All 10:00']);
});

it('takes hours in hundredths as the whole minutes they stand for (S-1760, review)', function () {
    conditionRule('timesheets.submitted', [['field' => 'hours', 'op' => 'min', 'value' => '7.67']]);
    conditionRule('absences.requested', [['field' => 'days', 'op' => 'min', 'value' => '2.2']]);
    foreach ([460, 459] as $minutes) {
        event(new Happened('timesheets.submitted', null, null, $this->worker->id, [], [], ['hours' => $minutes]));
    }
    expect(conditionRuns())->toBe(['done', 'skipped']);
    // Two days are not 2.2 days.
    event(new Happened('absences.requested', null, null, $this->worker->id, [], [], ['days' => 4 * DayParts::HALF]));
    expect(conditionRuns())->toBe(['skipped']);
});

it('asks for an amount in the decimals of its currency (S-1760, review)', function () {
    app(TenantContext::class)->current()->update(['base_currency' => 'JPY']);
    app()->forgetScopedInstances();
    $save = fn (string $value) => fn () => conditionRule('invoices.finalized', [['field' => 'amount', 'op' => 'min', 'value' => $value, 'currency' => 'JPY']]);
    expect($save('1250.5'))->toThrow(ValidationException::class);
    expect(app(Rules::class)->version($save('1250')())->content['conditions'][0]['value'])->toBe('1250');
    app(TenantContext::class)->current()->update(['base_currency' => 'KWD']);
    app()->forgetScopedInstances();
    expect(fn () => conditionRule('invoices.finalized', [['field' => 'amount', 'op' => 'min', 'value' => '5000.000', 'currency' => 'KWD']]))->not->toThrow(ValidationException::class);
});

it('runs rules on absences by their days and for the projects of the person', function () {
    conditionJoin($this->website, $this->worker);
    conditionRule('absences.requested', [['field' => 'days', 'op' => 'min', 'value' => '2.5']]);
    conditionRule('absences.requested', [], $this->website);
    conditionRule('absences.requested', [], $this->shop);
    $ask = fn (string $from, string $to, array $more = []) => $this->actingAs($this->worker)->post('/absences', ['type' => 'vacation', 'start_date' => $from, 'end_date' => $to, ...$more])->assertSessionHasNoErrors();
    $ask('2026-11-09', '2026-11-10');
    expect(conditionRuns())->toBe(['skipped', 'done']);
    $ask('2026-11-16', '2026-11-18', ['half_end' => true]);
    expect(conditionRuns())->toBe(['done', 'done']);
});

it('offers the kind of an absence only to who may see reasons, also when the right is gone later', function () {
    $fields = fn (): array => array_column(collect($this->actingAs($this->admin)->getJson('/automation/choices')->assertOk()->json('triggers'))->firstWhere('key', 'absences.requested')['fields'], 'key');
    expect($fields())->toBe(['days', 'type', 'project']);
    conditionRule('absences.requested', [['field' => 'type', 'op' => 'is', 'value' => ['sick']]]);
    $ask = fn (string $day) => $this->actingAs($this->worker)->post('/absences', ['type' => 'sick', 'start_date' => $day, 'end_date' => $day])->assertSessionHasNoErrors();
    $ask('2026-11-09');
    expect(conditionRuns())->toBe(['done']);

    foreach (Role::query()->get() as $role) {
        app(RoleManager::class)->revokePermissions($role, ['absences.view_reasons']);
    }
    app()->forgetScopedInstances();
    expect($fields())->toBe(['days', 'project']);
    $ask('2026-11-10');
    expect(conditionRuns())->toBe(['skipped']);
    expect(fn () => conditionRule('absences.requested', [['field' => 'type', 'op' => 'is', 'value' => ['sick']]]))->toThrow(ValidationException::class);
});

it('refuses conditions that make no sense, and keeps the rest as asked', function () {
    $this->actingAs($this->admin);
    $try = fn (array $condition) => $this->post('/automation', ['name' => 'X', 'project_id' => null, ...conditionContent('invoices.finalized', [$condition])]);
    foreach ([
        ['conditions.0.field', ['field' => 'nothing', 'op' => 'min', 'value' => '1']],
        ['conditions.0.op', ['field' => 'amount', 'op' => 'is', 'value' => '1', 'currency' => 'BAM']],
        ['conditions.0.value', ['field' => 'amount', 'op' => 'min', 'value' => 'much', 'currency' => 'BAM']],
        ['conditions.0.value', ['field' => 'amount', 'op' => 'min', 'value' => '', 'currency' => 'BAM']],
        ['conditions.0.currency', ['field' => 'amount', 'op' => 'min', 'value' => '1', 'currency' => 'XXX']],
        ['conditions.0.value', ['field' => 'customer', 'op' => 'is', 'value' => []]],
        ['conditions.0.value', ['field' => 'customer', 'op' => 'is', 'value' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV']]],
    ] as [$field, $condition]) {
        $try($condition)->assertSessionHasErrors($field);
    }
    $this->post('/automation', ['name' => 'X', 'project_id' => null, ...conditionContent('invoices.finalized', array_fill(0, 11, ['field' => 'amount', 'op' => 'min', 'value' => '1', 'currency' => 'BAM']))])->assertSessionHasErrors('conditions');
    expect(Rule::query()->count())->toBe(0);

    $try(['field' => 'amount', 'op' => 'min', 'value' => '1250,5', 'currency' => 'BAM', 'evil' => 1])->assertSessionHasNoErrors();
    $rule = Rule::query()->sole();
    $this->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('rule.conditions', [['field' => 'amount', 'op' => 'min', 'value' => '1250.50', 'currency' => 'BAM']]));
    // A rule kept before there were conditions opens and runs.
    $content = json_decode((string) DB::table('automation_rule_versions')->value('content'), true);
    unset($content['conditions']);
    DB::table('automation_rule_versions')->update(['content' => json_encode($content)]);
    $this->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('rule.conditions', []));
    $this->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    conditionInvoice(['gross_minor' => 1]);
    expect(conditionRuns())->toBe(['done']);
});

it('tells no other system and no template more than before', function () {
    app(Webhooks::class)->create('Hook', 'https://hook.example.com/in', ['invoices.finalized'], $this->admin);
    conditionInvoice(['project_id' => $this->website->id]);
    $body = WebhookCall::query()->sole()->body;
    expect($body)->toContain('"details":{}')->toContain($this->website->id)->not->toContain('500000')->not->toContain($this->company->id);

    app(Rules::class)->save(null, 'Amount', $this->website->id, conditionContent('invoices.finalized', [['field' => 'amount', 'op' => 'min', 'value' => '1', 'currency' => 'BAM']]), null, $this->admin);
    // Offered to rules of the company only; one that was moved into a project keeps it.
    app(Rules::class)->save(null, 'Client', null, conditionContent('invoices.finalized', [['field' => 'customer', 'op' => 'is', 'value' => [$this->company->id]]]), null, $this->admin)->update(['project_id' => $this->website->id]);
    app(Rules::class)->save(null, 'Hours', $this->website->id, conditionContent('timesheets.submitted', [['field' => 'hours', 'op' => 'min', 'value' => '1']]), null, $this->admin);
    $refs = [];
    expect(array_column(app(RulesInTemplate::class)->take($this->website->id, $refs, new TemplateTools('2026-12-01', ['en']), $this->admin)['rules'], 'name'))->toBe(['Hours']);
});

it('reads what was queued before the update', function () {
    $old = 'O:23:"App\\Automation\\Happened":6:{s:7:"trigger";s:18:"invoices.finalized";s:6:"itemId";N;s:9:"projectId";N;s:7:"actorId";N;s:5:"facts";a:0:{}s:6:"values";a:0:{}}';
    $happened = unserialize($old, ['allowed_classes' => [Happened::class]]);
    expect($happened->data)->toBe([])->and($happened->parts)->toBe([])->and(unserialize(serialize(new Happened('x', data: ['days' => 3])))->data)->toBe(['days' => 3]);
    // Also what came with 0.33, all the way through a rule.
    $rule = conditionRule('invoices.finalized', []);
    expect($happened->about)->toBeNull()->and(app(Engine::class)->run($rule->id, $happened, [])?->status)->toBe('done');
});

it('tells neither conditions nor runs to who may not know what they ask (S-1760, review)', function () {
    $lead = conditionUser('project_lead');
    conditionJoin($this->website, $lead, 'project_lead');
    conditionJoin($this->website, $this->worker);
    $rule = conditionRule('absences.requested', [['field' => 'type', 'op' => 'is', 'value' => ['sick']]], $this->website);
    $open = conditionRule('timesheets.submitted', [['field' => 'hours', 'op' => 'min', 'value' => '1']], $this->website);
    $this->actingAs($this->worker)->post('/absences', ['type' => 'sick', 'start_date' => '2026-11-09', 'end_date' => '2026-11-09'])->assertSessionHasNoErrors();
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe('done');

    $this->actingAs($this->admin)->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('runs', 1)->has('rule.conditions', 1)->where('rule.hidden', false));
    $page = $this->actingAs($lead)->get("/automation/{$rule->id}")->assertOk();
    $page->assertInertia(fn (AssertableInertia $p) => $p->where('runs', null)->where('rule.conditions', [])->where('rule.hidden', true));
    expect($page->getContent())->not->toContain('sick');
    $row = collect($this->get('/automation')->inertiaProps('rules'))->firstWhere('id', $rule->id);
    expect($row['last_run'])->toBeNull()->and($row['last_status'])->toBeNull();
    // Saving without them would make a rule for every absence of it.
    $this->put("/automation/{$rule->id}", ['name' => 'Mine', 'project_id' => $this->website->id, 'version' => 1, ...conditionContent('timesheets.submitted', [])])->assertSessionHasErrors('conditions');
    // A rule whose conditions the person may know is shown as before.
    $this->get("/automation/{$open->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('runs', [])->has('rule.conditions', 1)->where('rule.hidden', false));
});

it('tells a rule nothing when it was moved to a project the event does not touch (S-1760, review)', function () {
    $rule = conditionRule('timesheets.submitted', [], $this->website, 'Hours {{week.hours}}');
    $said = new Happened('timesheets.submitted', null, null, $this->worker->id, [], ['week.hours' => '40:00'], ['hours' => 2400, 'project' => [$this->website->id]], [$this->website->id => ['data' => ['hours' => 60], 'values' => ['week.hours' => '1:00']]]);
    expect(app(Engine::class)->run($rule->id, $said, [])?->status)->toBe('done');
    $rule->update(['project_id' => $this->shop->id]);
    expect(app(Engine::class)->run($rule->id, $said, []))->toBeNull();
});

it('offers clients only to who may see them, and not to a rule of one project (S-1760, review)', function () {
    $keys = fn (?string $project): array => array_column(app(InvoiceAutomation::class)->fields('invoices.finalized', $this->admin, $project), 'key');
    expect($keys(null))->toBe(['amount', 'open', 'customer', 'project'])->and($keys($this->website->id))->toBe(['amount', 'open']);
    foreach (Role::query()->get() as $role) {
        app(RoleManager::class)->revokePermissions($role, ['crm.view']);
    }
    app()->forgetScopedInstances();
    expect($keys(null))->toBe(['amount', 'open', 'project']);
});

it('keeps the conditions of a rule when a program does not send them (S-1760, review)', function () {
    $rule = conditionRule('invoices.finalized', [['field' => 'amount', 'op' => 'min', 'value' => '5000', 'currency' => 'BAM']]);
    $asked = fn (): array => app(Rules::class)->version($rule->refresh())->content['conditions'];
    $sent = conditionContent('invoices.finalized', []);
    $put = fn (int $version, array $body) => $this->actingAs($this->admin)->put("/automation/{$rule->id}", ['name' => 'X', 'project_id' => null, 'version' => $version, ...$body])->assertSessionHasNoErrors();
    $put(1, array_diff_key($sent, ['conditions' => 1]));
    expect($asked())->toHaveCount(1);
    $put(2, $sent);
    expect($asked())->toBe([]);
});

it('counts leave by the hour as the part of the day it is (review of 0.29, L9)', function () {
    app(Settings::class)->save('absences', ['hourly' => true], $this->admin, only: true);
    WorkingTime::query()->create(['user_id' => $this->worker->id, 'valid_from' => '2026-01-01', 'minutes' => [480, 480, 480, 480, 480, 0, 0]]);
    app()->forgetScopedInstances();
    foreach (['1' => 'min', '0.25' => 'min', '0.5' => 'below'] as $days => $op) {
        conditionRule('absences.requested', [['field' => 'days', 'op' => $op, 'value' => (string) $days]]);
    }
    $ask = fn (string $day, ?string $from, ?string $to, array $more = []) => $this->actingAs($this->worker)->post('/absences', ['type' => 'vacation', 'start_date' => $day, 'end_date' => $day, 'from_time' => $from, 'to_time' => $to, ...$more])->assertSessionHasNoErrors();
    // Eight of eight hours are a day, two are a quarter of it.
    $ask('2026-11-09', '08:00', '16:00');
    expect(conditionRuns())->toBe(['done', 'done', 'skipped']);
    $ask('2026-11-10', '09:00', '11:00');
    expect(conditionRuns())->toBe(['skipped', 'done', 'done']);
    $ask('2026-11-11', '09:00', '10:59');
    expect(conditionRuns())->toBe(['skipped', 'skipped', 'done']);
    // Days and half days as before.
    $ask('2026-11-12', null, null, ['half_start' => true]);
    expect(conditionRuns())->toBe(['skipped', 'done', 'skipped']);
    $ask('2026-11-13', null, null);
    expect(conditionRuns())->toBe(['done', 'done', 'skipped']);
});
