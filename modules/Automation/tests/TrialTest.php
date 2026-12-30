<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactData;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Heard;
use Modules\Automation\Domain\PersonalRules;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-2015: a rule is tried on what happened before it is on.
 */

beforeEach(function () {
    foreach (['work', 'invoices', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    config(['queue.default' => 'database']);
    Notification::fake();
    Http::fake();
    $this->travelTo('2027-03-16 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = fn (string $number, string $name): Project => Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->project = $project('P-00001', 'Portal');
    $this->other = $project('P-00002', 'Secret');
    $this->selma = trialPerson('admin', 'Selma');
    $this->lena = trialPerson('project_lead', 'Lena', 'project_lead');
    $this->tarik = trialPerson('employee', 'Tarik', 'project_member');
});

function trialPerson(string $role, string $name, ?string $in = null): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    if ($in !== null) {
        ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $in)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user;
}

function trialIssue(string $title, ?Project $project = null): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;

    return app(Issues::class)->create(($project ?? test()->project)->id, ['title' => $title, 'issue_type_id' => $type], [], test()->selma);
}

/** @return array<string, mixed> */
function trialRule(array $more = []): array
{
    return ['name' => 'Moved', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'Thanks for {{task.title}}']]], ...$more];
}

/** @return list<array<string, mixed>> */
function trialEvents(User $user, string $trigger, string $project = ''): array
{
    app()->forgetScopedInstances();

    return test()->actingAs($user)->getJson("/automation/events?trigger={$trigger}&project_id={$project}")->assertOk()->json('data');
}

function trialInvoice(int $minor, ?string $by = null): void
{
    event(new Happened('invoices.finalized', null, null, $by, values: ['invoice.number' => '2027-0001'], data: ['amount' => ['minor' => $minor, 'currency' => 'EUR']]));
}

it('says for every condition of something that happened whether it holds, and does nothing', function () {
    $issue = trialIssue('Printer');
    app(Issues::class)->move($issue->id, 'doing', true, null, test()->selma);
    $this->travel(1)->days();
    $event = trialEvents($this->selma, 'work.moved')[0];
    expect($event)->toMatchArray(['person' => 'Selma'])->and($event['item'])->toContain('Printer')->and(implode(' ', $event['told']))->toContain('In progress');
    $before = [IssueComment::query()->count(), Heard::query()->count(), DB::table('jobs')->count()];

    $yes = $this->postJson('/automation/try', trialRule(['trigger' => 'work.moved', 'on' => ['to' => 'doing'], 'event' => $event['id']]))->assertOk()->json();
    expect($yes['holds'])->toBeTrue()->and($yes['conditions'][0])->toMatchArray(['value' => 'In progress', 'holds' => true])->and($yes['conditions'][0]['asked'])->toContain('In progress')->and($yes['today'])->toBeTrue()->and($yes['log'][0]['what'])->toContain('Thanks for Printer');

    // The steps are still told, for the page to show them in grey.
    $no = $this->postJson('/automation/try', trialRule(['trigger' => 'work.moved', 'on' => ['to' => 'done'], 'query' => 'title ~ Printer', 'event' => $event['id']]))->assertOk()->json();
    expect($no['holds'])->toBeFalse()->and(array_column($no['conditions'], 'holds'))->toBe([false, true])->and($no['log'])->toHaveCount(1);
    expect([IssueComment::query()->count(), Heard::query()->count(), DB::table('jobs')->count()])->toBe($before)->and(Run::query()->count())->toBe(0);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

it('tries the conditions on the values of the event, not on those of today', function () {
    trialInvoice(499_900);
    $event = trialEvents($this->selma, 'invoices.finalized')[0]['id'];
    $rule = trialRule(['trigger' => 'invoices.finalized', 'conditions' => [['field' => 'amount', 'op' => 'min', 'value' => '5000', 'currency' => 'EUR']], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Large']]]]);
    $said = $this->postJson('/automation/try', [...$rule, 'event' => $event])->assertOk()->json();
    expect($said['holds'])->toBeFalse()->and($said['conditions'][0]['value'])->toContain('4.999,00')->and($said['today'])->toBeFalse();
    // Typed, when nothing of this kind has happened yet.
    $typed = fn (string $value): array => ['given' => ['data' => [['field' => 'amount', 'value' => $value, 'currency' => 'EUR']], 'values' => ['invoice.number' => 'X-1']]];
    $this->postJson('/automation/try', [...$rule, ...$typed('5000,00')])->assertOk()->assertJsonPath('holds', true);
    $this->postJson('/automation/try', [...$rule, ...$typed('4999.99')])->assertOk()->assertJsonPath('holds', false);
    $this->postJson('/automation/try', [...$rule, ...$typed('much')])->assertUnprocessable();
    expect(Heard::query()->count())->toBe(1);
});

it('offers and counts only what the person may see', function () {
    trialIssue('Printer');
    trialIssue('Vault', $this->other);
    trialInvoice(1_000);
    expect(trialEvents($this->selma, 'work.created'))->toHaveCount(2)->and(trialEvents($this->selma, 'invoices.finalized'))->toHaveCount(1);
    $seen = trialEvents($this->lena, 'work.created', $this->project->id);
    expect($seen)->toHaveCount(1)->and(json_encode($seen))->not->toContain('Vault')->and(trialEvents($this->lena, 'invoices.finalized', $this->project->id))->toBe([]);
    // Neither by its id.
    $far = array_find(trialEvents($this->selma, 'work.created'), fn (array $e): bool => str_contains($e['item'], 'Vault'))['id'];
    app()->forgetScopedInstances();
    $rule = trialRule(['project_id' => $this->project->id]);
    $this->actingAs($this->lena)->postJson('/automation/try', [...$rule, 'event' => $far])->assertUnprocessable()->assertJsonValidationErrors('event');
    $this->postJson('/automation/try/count', $rule)->assertOk()->assertJson(['ran' => 1, 'looked_at' => 1]);
    app()->forgetScopedInstances();
    $this->getJson('/automation/events?trigger=work.created&project_id=')->assertForbidden();
    $this->actingAs($this->tarik)->getJson("/automation/events?trigger=work.created&project_id={$this->project->id}")->assertForbidden();
    // A deleted task is not offered any more.
    Issue::query()->where('title', 'Printer')->sole()->delete();
    expect(trialEvents($this->lena, 'work.created', $this->project->id))->toBe([]);
});

it('says how often a rule would have run in 30 days, and when the limit would have stopped it', function () {
    $rule = trialRule(['trigger' => 'invoices.finalized', 'conditions' => [['field' => 'amount', 'op' => 'min', 'value' => '100', 'currency' => 'EUR']], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Large']]]]);
    trialInvoice(20_000);
    $this->travel(31)->days();
    foreach ([10_000, 9_999, 30_000] as $minor) {
        trialInvoice($minor);
    }
    $this->actingAs($this->selma)->postJson('/automation/try/count', $rule)->assertOk()->assertJson(['ran' => 2, 'mails' => 0, 'contacts' => 0, 'looked_at' => 3, 'too_often' => false]);
    $row = Heard::query()->latest('id')->firstOrFail();
    for ($i = 0; $i < Engine::RULE_PER_HOUR; $i++) {
        $copy = $row->replicate();
        $copy->save();
    }
    $this->postJson('/automation/try/count', $rule)->assertOk()->assertJson(['too_often' => true]);
    expect(Run::query()->count())->toBe(0);
});

it('keeps what happened encrypted, for 30 days and for this company only', function () {
    trialInvoice(123_456);
    expect(DB::table('automation_heard')->value('happened'))->not->toContain('2027-0001');
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => expect(Heard::query()->count())->toBe(0));
    $this->travel(29)->days();
    app(Engine::class)->prune();
    expect(Heard::query()->count())->toBe(1);
    $this->travel(2)->days();
    app(Engine::class)->prune();
    expect(Heard::query()->count())->toBe(0);
});

it('hears nothing while the module is off', function () {
    app(TenantModules::class)->disable('automation');
    app()->forgetScopedInstances();
    trialInvoice(1_000);
    expect(Heard::query()->count())->toBe(0);
});

it('forgets what happened with a person who is taken out of the books', function () {
    trialInvoice(1_000);
    event(new Happened('invoices.finalized', null, null, null, values: ['invoice.number' => 'Letter to Tarik']));
    app(PersonalRules::class)->forget($this->tarik, 'Former person');
    expect(Heard::query()->count())->toBe(1);
});

it('gives the same over the API', function () {
    trialInvoice(1_000);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->selma, ['automation:read', 'automation:write']);
    $id = $this->getJson('/api/v1/automation/events?trigger=invoices.finalized')->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
    $rule = trialRule(['trigger' => 'invoices.finalized', 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Hello']]]]);
    $this->postJson('/api/v1/automation/try', [...$rule, 'event' => $id])->assertOk()->assertJsonPath('holds', true);
    $this->postJson('/api/v1/automation/try/count', $rule)->assertOk()->assertJsonPath('ran', 1);
});

it('keeps no more than the newest thousand events of a trigger (S-2015, review)', function () {
    trialInvoice(1_000);
    $row = (array) DB::table('automation_heard')->first();
    $ids = array_map(fn (int $n): string => sprintf('01KV%022d', $n), range(1, Heard::KEPT + 3));
    foreach (array_chunk($ids, 100) as $some) {
        DB::table('automation_heard')->insert(array_map(fn (string $id): array => [...$row, 'id' => $id, 'trigger' => 'automation_pro.hook'], $some));
    }
    app(Engine::class)->prune();
    $kept = Heard::query()->where('trigger', 'automation_pro.hook')->orderBy('id')->pluck('id')->all();
    expect(array_map(strtolower(...), $kept))->toBe(array_map(strtolower(...), array_slice($ids, 3)))->and(Heard::query()->where('trigger', 'invoices.finalized')->count())->toBe(1);
});

it('says whether the role is one of those asked for, and never which one a colleague has (S-2015, review)', function () {
    $task = trialIssue('Printer');
    $role = fn (string $key): Role => Role::query()->where('key', $key)->firstOrFail();
    $event = trialEvents($this->lena, 'work.created', $this->project->id)[0]['id'];
    $says = function (string $op, string $key) use ($event, $role): array {
        $said = $this->postJson('/automation/try', trialRule(['project_id' => $this->project->id, 'event' => $event, 'conditions' => [['field' => 'role', 'op' => $op, 'value' => [$role($key)->id]]]]))->assertOk();
        expect($said->getContent())->not->toContain($this->selma->id);

        return [$said->json('holds'), $said->json('conditions.0.value')];
    };
    expect($says('is', 'employee'))->toBe([false, 'none of these'])->and($says('not', 'employee'))->toBe([true, 'none of these'])
        ->and($says('is', 'admin'))->toBe([true, 'one of these'])->and($says('not', 'admin'))->toBe([false, 'one of these']);

    // Nor does the log of a rule that did not run.
    $rule = app(Rules::class)->save(null, 'Rule', $this->project->id, [...array_diff_key(trialRule(), ['name' => 1, 'project_id' => 1]), 'conditions' => [['field' => 'role', 'op' => 'is', 'value' => [$role('employee')->id]]]], null, $this->selma);
    app(Rules::class)->switch($rule, true, $this->selma);
    trialIssue('Second');
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    $run = Run::query()->sole();
    expect($run->status)->toBe('skipped')->and($run->log[0]['what'])->toContain('none of these');
});

it('forgets a contact of a client in what happened and in what rules did (S-1783, review)', function () {
    Contact::query()->create(['company_id' => Company::query()->firstOrFail()->id, 'first_name' => 'Nora', 'last_name' => 'Neu', 'email_normalized' => 'nora@customer.test', 'invoice_recipient' => false]);
    $tell = fn (string $by) => event(new Happened('invoices.finalized', null, null, null, values: ['invoice.number' => $by]));
    foreach (['Nora Neu', 'mail of nora@customer.test', 'Nora Neumann'] as $by) {
        $tell($by);
    }
    $rule = app(Rules::class)->save(null, 'Rule', null, array_diff_key(trialRule(), ['name' => 1, 'project_id' => 1]) + ['conditions' => []], null, $this->selma);
    $made = fn (string $what, array $more = []): Run => Run::query()->create(['automation_rule_id' => $rule->id, 'version_no' => 1, 'status' => 'done', 'log' => [['do' => 'x', 'what' => $what, 'ok' => true]], 'finished_at' => now(), ...$more]);
    $done = $made('Told: Nora Neu said yes', ['item' => 'Quote of Nora Neu']);
    $waits = $made('Waits', ['status' => 'waiting', 'finished_at' => null, 'state' => ['values' => ['quote.decided_by' => 'Nora Neu']]]);
    $other = $made('Told: Nora Neumann');
    $long = $made('x', ['item' => str_repeat('a', 291).' Nora Neu']);

    app()->setLocale('en');
    $data = app(ContactData::class);
    expect(array_column($data->found('nora@customer.test'), 'count', 'label'))->toHaveKey('Automation', 5);
    $data->forget('nora@customer.test', $this->selma);
    expect(Heard::query()->count())->toBe(1)
        ->and($done->refresh()->log[0]['what'])->toStartWith('Told: ')->toEndWith(' said yes')->not->toContain('Neu')->and($done->item)->not->toContain('Neu')
        // Not longer than its column, which only some databases refuse.
        ->and(mb_strlen((string) $long->refresh()->item))->toBeLessThanOrEqual(300)->and($long->item)->not->toContain('Neu')
        ->and($waits->refresh()->status)->toBe('stopped')->and($waits->state)->toBeNull()
        ->and($other->refresh()->log[0]['what'])->toBe('Told: Nora Neumann');
});

it('does not take a contact with one name for a word of others (S-1783, review)', function () {
    Contact::query()->create(['company_id' => Company::query()->firstOrFail()->id, 'first_name' => '', 'last_name' => 'Office', 'email_normalized' => 'office@customer.test', 'invoice_recipient' => false]);
    event(new Happened('invoices.finalized', null, null, null, values: ['invoice.number' => 'Office 2027']));
    app(ContactData::class)->forget('office@customer.test', $this->selma);
    expect(Heard::query()->count())->toBe(1);
});
