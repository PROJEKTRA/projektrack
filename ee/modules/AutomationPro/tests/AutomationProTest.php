<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Ai\Answer;
use App\Ai\Gateway;
use App\Authorization\RoleManager;
use App\I18n\TenantLanguages;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\RuleVersion;
use Modules\Automation\Domain\Run;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\ApprovalNotice;
use Modules\AutomationPro\Domain\Clock;
use Modules\AutomationPro\Domain\Connection;
use Modules\AutomationPro\Domain\StepMail;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueLabel;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * PRD-AUTO-01 to PRD-AUTO-05: schedules, branches, waits, approvals, mails and webhooks.
 */

beforeEach(function () {
    // A Tuesday, 10:00 in Sarajevo.
    $this->travelTo('2026-12-01 09:00:00');
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    // The one made before does not know this key.
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetInstance(InstanceLicense::class);
    foreach (['work', 'automation', 'automation_pro'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    config(['queue.default' => 'database']);
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->admin = proUser('admin', 'Admina');
    $this->boss = proUser('employee', 'Boss');
    $this->other = proUser('employee', 'Other');
});

function proUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function proWork(bool $due = false): void
{
    $tenant = app(TenantContext::class)->current();
    if ($due) {
        Artisan::call('projektrack:automation:due');
    }
    // A worker over its memory limit stops after one job, and the process of a whole test run is over it.
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
}

/** @param array<string, mixed> $values */
function proIssue(string $title, array $values = []): Issue
{
    $level = isset($values['parent_id']) ? 'subtask' : 'task';
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === $level)->id;

    return app(Issues::class)->create(test()->project->id, ['title' => $title, 'issue_type_id' => $type, ...$values], [], test()->admin);
}

/**
 * @param  array<string, mixed>  $more
 * @param  list<array{do: string, settings: array<string, mixed>}>  $steps
 */
function proRule(string $trigger, array $steps, array $more = []): Rule
{
    $name = 'Rule '.(Rule::query()->count() + 1);
    auth()->logout();
    test()->flushSession()->actingAs(test()->admin)->post('/automation', ['name' => $name, 'project_id' => null, 'trigger' => $trigger, 'on' => [], 'query' => '', 'steps' => $steps, ...$more])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->where('name', $name)->firstOrFail();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

/** @return array{do: string, settings: array<string, mixed>} */
function say(string $text): array
{
    return ['do' => 'work.comment', 'settings' => ['text' => $text]];
}

it('follows the clock of the company', function () {
    $clock = app(Clock::class);
    $next = fn (array $on, string $after): ?string => $clock->next(['time' => '08:00', ...$on], CarbonImmutable::parse($after))?->toDateTimeString();

    expect($next(['every' => 'day'], '2026-12-01 06:59:00'))->toBe('2026-12-01 07:00:00')->and($next(['every' => 'day'], '2026-12-01 07:00:00'))->toBe('2026-12-02 07:00:00')
        // Friday to Monday; the last day of a short month; over the change of the clock.
        ->and($next(['every' => 'workday'], '2026-12-04 12:00:00'))->toBe('2026-12-07 07:00:00')
        ->and($next(['every' => 'week', 'weekday' => '3'], '2026-12-02 12:00:00'))->toBe('2026-12-09 07:00:00')
        ->and($next(['every' => 'month', 'monthday' => '31'], '2027-02-01 12:00:00'))->toBe('2027-02-28 07:00:00')
        ->and($next(['every' => 'day'], '2027-03-27 12:00:00'))->toBe('2027-03-28 06:00:00')
        ->and($next(['every' => 'never'], '2026-12-01 07:00:00'))->toBeNull()
        ->and($clock->after(2, 'workdays')->toDateTimeString())->toBe('2026-12-03 09:00:00')->and($clock->after(1, 'morning')->toDateTimeString())->toBe('2026-12-02 07:00:00')->and($clock->after(9999, 'days')->toDateString())->toBe('2027-12-02');
});

it('runs on a schedule for every task a query finds, branches and takes the sub-tasks along', function () {
    $epic = proIssue('Parent', ['priority' => 'high']);
    $child = proIssue('Child', ['parent_id' => $epic->id]);
    $low = proIssue('Low', ['priority' => 'low']);
    $rule = proRule('automation_pro.tasks', [
        ['do' => 'automation_pro.if', 'settings' => ['query' => 'priority = high AND customer = "Demo"', 'then' => [say('Hot {{task.key}}'), ['do' => 'automation_pro.each', 'settings' => ['relation' => 'work.subtasks', 'steps' => [say('Below {{task.key}}')]]]], 'else' => [say('Cold')]]],
        say('End'),
    ], ['on' => ['every' => 'day', 'time' => '08:00', 'weekday' => '', 'monthday' => ''], 'query' => 'title IN (Parent, Low)']);
    expect($rule->next_run_at->toDateTimeString())->toBe('2026-12-02 07:00:00');

    proWork(true);
    expect(Run::query()->count())->toBe(0);
    $this->travelTo('2026-12-02 07:00:30');
    proWork(true);
    $of = fn (Issue $i): array => IssueComment::query()->where('issue_id', $i->id)->orderBy('id')->pluck('body')->all();
    expect($of($epic))->toBe(['Hot PORT-1', 'End'])->and($of($child))->toBe(['Below PORT-2'])->and($of($low))->toBe(['Cold', 'End'])
        ->and($rule->refresh()->next_run_at->toDateTimeString())->toBe('2026-12-03 07:00:00')->and(Run::query()->pluck('status')->unique()->all())->toBe(['done']);
});

it('waits and then goes on where it stopped', function () {
    proRule('work.created', [say('Now'), ['do' => 'automation_pro.wait', 'settings' => ['unit' => 'workdays', 'amount' => '1']], say('Later {{task.status}}')]);
    $issue = proIssue('One');
    $this->travelTo('2026-12-01 09:05:00');
    proWork();
    $run = Run::query()->sole();
    // A comment counts as a change, or the template for quiet tasks would write every day.
    expect($issue->refresh()->updated_at->toDateTimeString())->toBe('2026-12-01 09:05:00');
    expect($run->status)->toBe('waiting')->and($run->resume_at->toDateTimeString())->toBe('2026-12-02 09:05:00');
    $this->travelTo('2026-12-02 09:04:00');
    proWork(true);
    expect(IssueComment::query()->count())->toBe(1);
    $this->travelTo('2026-12-02 09:05:30');
    proWork(true);
    proWork(true);
    expect(IssueComment::query()->where('issue_id', $issue->id)->orderBy('id')->pluck('body')->all())->toBe(['Now', 'Later To do'])->and($run->refresh()->status)->toBe('done');
});

it('asks for an approval and goes on with the answer', function () {
    Notification::fake();
    $rule = proRule('work.created', [['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id, $this->other->id], 'mode' => 'all', 'subject' => 'Start {{task.key}}?', 'days' => '2', 'then' => [say('Yes')], 'else' => [say('No')]]]]);
    $first = proIssue('One');
    $second = proIssue('Two');
    $third = proIssue('Three');
    proWork();
    Notification::assertSentToTimes($this->boss, ApprovalNotice::class, 3);
    $of = fn (string $key): Approval => Approval::query()->where('subject', "Start {$key}?")->sole();
    $answer = function (User $user, Approval $a, bool $yes, string $comment = '') {
        auth()->logout();

        return $this->flushSession()->actingAs($user)->post("/approvals/{$a->id}", ['approved' => $yes, 'comment' => $comment]);
    };

    // Only who was asked, and only once.
    $answer($this->admin, $of('PORT-1'), true)->assertNotFound();
    $answer($this->boss, $of('PORT-1'), true)->assertSessionHasNoErrors();
    $answer($this->boss, $of('PORT-1'), true)->assertSessionHasErrors('approval');
    proWork();
    expect(IssueComment::query()->count())->toBe(0);
    $this->get('/approvals')->assertInertia(fn (AssertableInertia $p) => $p->component('AutomationPro::Approvals', false)->has('open', 2)->has('done', 1));
    $answer($this->other, $of('PORT-1'), true)->assertSessionHasNoErrors();
    $answer($this->other, $of('PORT-2'), false)->assertSessionHasErrors('comment');
    $answer($this->other, $of('PORT-2'), false, 'Too early')->assertSessionHasNoErrors();
    proWork();
    expect(IssueComment::query()->where('issue_id', $first->id)->sole()->body)->toBe('Yes')->and(IssueComment::query()->where('issue_id', $second->id)->sole()->body)->toBe('No');

    $this->travelTo('2026-12-03 09:01:00');
    proWork(true);
    expect(IssueComment::query()->where('issue_id', $third->id)->sole()->body)->toBe('No')->and($of('PORT-3')->status)->toBe('expired');
    $answer($this->boss, $of('PORT-3'), true)->assertSessionHasErrors('approval');
    expect(Run::query()->where('automation_rule_id', $rule->id)->pluck('status')->unique()->all())->toBe(['done']);
});

it('is called by other systems and sends to them', function () {
    Notification::fake();
    Http::fake(['https://tools.example.com/*' => Http::sequence()->push('', 204)->push('', 500)]);
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return $host === 'tools.example.com' ? ['93.184.215.14'] : [];
        }
    });
    $this->actingAs($this->admin);
    // A connection holds a secret: making one asks who it is (S-1712).
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    foreach (['http://tools.example.com/x', 'https://localhost/x', 'https://10.0.0.1/x', 'https://u:p@tools.example.com/'] as $bad) {
        $this->post('/automation/connections', ['name' => 'Bad', 'direction' => 'out', 'url' => $bad])->assertSessionHasErrors('url');
    }
    $this->post('/automation/connections', ['name' => 'Tools', 'direction' => 'out', 'url' => 'https://tools.example.com/in'])->assertSessionHasNoErrors();
    $this->post('/automation/connections', ['name' => 'Shop', 'direction' => 'in'])->assertSessionHasNoErrors();
    $address = session('inertia.flash_data')['secret']['text'];
    [$out, $in] = [Connection::query()->where('direction', 'out')->sole(), Connection::query()->where('direction', 'in')->sole()];
    $this->get('/automation/connections')->assertInertia(fn (AssertableInertia $p) => $p->has('connections', 2)->missing('connections.0.secret')->missing('connections.0.token'));

    proRule('automation_pro.webhook', [
        ['do' => 'work.create', 'settings' => ['project' => $this->project->id, 'title' => '{{hook.title}}', 'description' => '{{hook.text}}', 'link' => '']],
        ['do' => 'automation_pro.mail', 'settings' => ['to' => '{{hook.from}}', 'subject' => 'Got it', 'text' => 'Thanks for **{{hook.title}}**']],
        ['do' => 'automation_pro.webhook', 'settings' => ['target' => $out->id, 'text' => 'New: {{hook.title}}']],
    ], ['on' => ['hook' => $in->id]]);
    auth()->logout();
    $this->flushSession();
    $this->postJson($address, ['title' => "Order 7\0", 'text' => 'Please', 'from' => 'kupac@example.com', 'project_id' => 'x'])->assertNoContent();
    $this->postJson(substr($address, 0, -3).'abc', ['title' => 'x'])->assertNotFound();
    proWork();
    expect(Issue::query()->sole()->only(['title', 'description']))->toBe(['title' => 'Order 7', 'description' => 'Please']);
    Notification::assertSentOnDemand(StepMail::class, fn (StepMail $n, array $channels, object $to): bool => $to->routes['mail'] === 'kupac@example.com' && ! str_contains($n->toMail($to)->introLines[0], '**O'));
    Http::assertSent(function ($request) use ($out): bool {
        preg_match('/^t=(\d+),v1=([a-f0-9]{64})\z/', $request->header('X-Signature')[0], $m);

        return $request['text'] === 'New: Order 7' && hash_equals(hash_hmac('sha256', "{$m[1]}.{$request->body()}", (string) $out->secret), $m[2]);
    });

    // A server that refuses fails the rule, and its owner hears of it.
    $this->postJson($address, ['title' => 'Two', 'from' => 'kupac@example.com'])->assertNoContent();
    proWork();
    expect(Run::query()->latest('id')->first()->log[3] ?? Run::query()->latest('id')->first()->log[2])->toMatchArray(['ok' => false, 'what' => '"Tools" answered with 500.']);
    Notification::assertSentTo($this->admin, RuleNotice::class);

    // Nobody else manages connections, and names that lead inside are refused when sending.
    $this->actingAs($this->boss)->get('/automation/connections')->assertForbidden();
    expect((new PublicAddress)->client('https://localhost.localdomain/x'))->toBeNull();
});

it('offers templates that can be saved as they are or after a choice', function () {
    $this->actingAs($this->admin)->get('/automation/new')->assertInertia(function (AssertableInertia $page) {
        $templates = $page->toArray()['props']['templates'];
        expect(count($templates))->toBeGreaterThanOrEqual(6);
        foreach ($templates as $t) {
            $content = json_decode(str_replace('"project":""', '"project":"'.$this->project->id.'"', str_replace('"who":""', '"who":"actor"', str_replace('"who":[]', '"who":["owner"]', (string) json_encode($t['content'])))), true);
            $this->post('/automation', ['name' => $t['name'], 'project_id' => null, ...$content])->assertSessionHasNoErrors();
        }
    });
});

it('asks AI only for who may, and nothing it wrote leaves without a person (PRD-AI-06, PRD-AI-07)', function () {
    $ai = fn (string $way, string $about = ''): array => ['do' => 'automation_pro.ai', 'settings' => ['way' => $way, 'text' => '{{task.title}}', 'about' => $about, 'language' => '']];
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{ai.answer}}']];
    $rule = fn (array $steps): array => ['name' => 'AI', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps];
    // Not offered while AI is off.
    $this->actingAs($this->admin)->post('/automation', $rule([$ai('summarize')]))->assertSessionHasErrors('steps.0.do');

    $fake = new class implements Gateway
    {
        /** @var list<mixed> */
        public array $asked = [];

        /** @var list<mixed> */
        public array $decided = [];

        public string $says = 'Bug';

        /** @var list<string|null> */
        public array $locales = [];

        public function available(User $user, string $useCase): bool
        {
            return true;
        }

        public function ask(User $user, string $useCase, array $data, string $task = '', ?string $locale = null, array $hide = [], ?string $rule = null): Answer
        {
            $this->asked[] = [$useCase, $data, $rule];
            $this->locales[] = $locale;

            return new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', $this->says);
        }

        public function decided(string $request, bool $accepted, ?string $userId): void
        {
            $this->decided[] = [$request, $accepted, $userId];
        }
    };
    $this->app->instance(Gateway::class, $fake);
    app(TenantModules::class)->enable('ai');
    app()->forgetScopedInstances();

    // A trial asks nobody.
    $approve = ['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id], 'mode' => 'one', 'subject' => 'Send?', 'days' => '', 'then' => [$mail], 'else' => []]];
    $sample = proIssue('Printer broken');
    $this->actingAs($this->admin)->postJson('/automation/try', [...$rule([$ai('summarize'), $mail]), 'item' => $sample->id])->assertOk()->assertJsonPath('log.1.ok', false);
    $this->postJson('/automation/try', [...$rule([$ai('summarize'), $approve]), 'item' => $sample->id])->assertOk()->assertJsonPath('log.2.ok', true);
    expect($fake->asked)->toBe([]);

    // What is wanted is an instruction: no words of a task, which anybody may have written (BL-174, AIG-1).
    $this->actingAs($this->admin)->post('/automation', $rule([$ai('draft', 'a reply to {{task.title}}')]))->assertSessionHasErrors('steps.0.settings.about');

    // Inside, the answer is used at once; only one of the choices counts.
    $sort = proRule('work.created', [$ai('classify', 'bug, question'), ['do' => 'work.edit', 'settings' => ['priority' => '', 'due_in' => '', 'add_labels' => '{{ai.answer}}', 'remove_labels' => '']]]);
    $issue = proIssue('Screen is black');
    proWork();
    expect(IssueLabel::query()->where('issue_id', $issue->id)->pluck('name')->all())->toBe(['bug'])
        ->and($fake->asked)->toBe([['automation_pro.steps', ['rules' => 'Screen is black'], $sort->id]])
        // In the language of the run, never left to the language of the person (S-1773).
        ->and($fake->locales)->toBe([app(TenantLanguages::class)->official($this->admin->preferredLocale())]);
    $fake->says = 'something else';
    proIssue('Other');
    proWork();
    expect(Run::query()->orderByDesc('id')->firstOrFail()->status)->toBe('failed');
    $this->actingAs($this->admin)->put("/automation/{$sort->id}/switch", ['enabled' => false]);

    // To a customer: not without approval, also when the rule was saved that way.
    Notification::fake();
    $fake->says = 'Dear customer';
    $bad = proRule('work.created', [$ai('draft', 'a reply'), $mail]);
    proIssue('Third');
    proWork();
    expect(Run::query()->orderByDesc('id')->firstOrFail()->status)->toBe('failed');
    Notification::assertNotSentTo(new AnonymousNotifiable, StepMail::class);
    $this->actingAs($this->admin)->put("/automation/{$bad->id}/switch", ['enabled' => false]);

    // Nor by way of a task another rule writes to the customer about (BL-174, AUT-3).
    $write = proRule('work.created', [$ai('draft', 'a reply'), ['do' => 'work.create', 'settings' => ['project' => $this->project->id, 'title' => '{{ai.answer}}', 'description' => '', 'link' => '']]], ['query' => 'title ~ detour']);
    $pass = proRule('work.created', [['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{task.title}}']]], ['query' => 'title ~ customer']);
    proIssue('A detour');
    proWork();
    expect(Issue::query()->where('title', 'Dear customer')->count())->toBe(1)->and(Run::query()->where('automation_rule_id', $pass->id)->where('status', '!=', 'skipped')->sole()->status)->toBe('failed');
    Notification::assertNotSentTo(new AnonymousNotifiable, StepMail::class);
    // Nor later, by a rule on the clock, until a person has written the title.
    $clock = proRule('automation_pro.tasks', [['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{task.title}}']]], ['on' => ['every' => 'day', 'time' => '12:00', 'weekday' => '', 'monthday' => ''], 'query' => 'title ~ customer']);
    $this->travelTo('2026-12-01 11:01:00');
    proWork(true);
    proWork();
    expect(Run::query()->where('automation_rule_id', $clock->id)->sole()->status)->toBe('failed');
    app(Issues::class)->change(Issue::query()->where('title', 'Dear customer')->sole()->id, ['title' => 'Good day, customer'], null, null, $this->admin);
    $this->travelTo('2026-12-02 11:01:00');
    proWork(true);
    proWork();
    expect(Run::query()->where('automation_rule_id', $clock->id)->latest('id')->firstOrFail()->status)->toBe('done');
    Notification::assertSentOnDemandTimes(StepMail::class, 1);
    Notification::fake();
    foreach ([$write, $pass, $clock] as $r) {
        $this->actingAs($this->admin)->put("/automation/{$r->id}/switch", ['enabled' => false]);
    }

    proRule('work.created', [$ai('draft', 'a reply'), $approve]);
    proIssue('Fourth');
    proWork();
    $approval = Approval::query()->firstOrFail();
    expect($approval->detail)->toContain('customer@example.test')->toEndWith("News\nDear customer");
    auth()->logout();
    $this->flushSession()->actingAs($this->boss)->post("/approvals/{$approval->id}", ['approved' => true])->assertSessionHasNoErrors();
    proWork();
    Notification::assertSentOnDemandTimes(StepMail::class, 1);
    expect($fake->decided)->toBe([['01JD8QA2H6W4C8E0G2J4L6N8Q0', true, $this->boss->id]]);
});

/*
 * BL-101: the policy for external sharing holds for the mail step.
 */

it('fails a mail step to an address outside the allowed domains, audits the refusal and mails the others (BL-101)', function () {
    Notification::fake();
    $mail = fn (string $to): array => ['do' => 'automation_pro.mail', 'settings' => ['to' => $to, 'subject' => 'News', 'text' => 'Hello']];
    // Saved before the policy: the rule is checked when it runs.
    $outside = proRule('work.created', [$mail('buyer@customer.test, spy@evil.example')]);
    $allowed = proRule('work.created', [$mail('Buyer@Customer.test')]);
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => 'customer.test'], $this->admin);
    app()->forgetScopedInstances();

    // A trial sends nothing and writes no refusal.
    $sample = proIssue('Sample');
    $this->actingAs($this->admin)->postJson('/automation/try', ['name' => 'T', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [$mail('spy@evil.example')], 'item' => $sample->id])->assertOk();
    expect(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(0);
    // The rules ran for the sample too; only what follows is counted.
    proWork();
    Notification::fake();
    AuditEntry::query()->where('action', 'external_sharing.refused')->delete();
    $this->actingAs($this->admin)->put("/automation/{$allowed->id}/switch", ['enabled' => false]);

    proIssue('Printer broken');
    proWork();

    $run = Run::query()->where('automation_rule_id', $outside->id)->orderByDesc('id')->firstOrFail();
    expect($run->status)->toBe('failed')->and($run->log[0]['ok'])->toBeFalse()->and($run->log[0]['what'])->toContain('customer.test')
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'automation', 'count' => 1, 'domains' => ['evil.example']]);
    // Nobody got a mail of the refused step, not even the allowed address next to it.
    Notification::assertNothingSent();

    $this->actingAs($this->admin)->put("/automation/{$outside->id}/switch", ['enabled' => false]);
    $this->put("/automation/{$allowed->id}/switch", ['enabled' => true]);
    proIssue('Second');
    proWork();
    Notification::assertSentOnDemandTimes(StepMail::class, 1);
    expect(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(1);
});

/*
 * BL-174: what the threat model of automation found.
 */

/** @param array<string, mixed> $more */
function proHook(array $more = []): array
{
    test()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs(test()->admin)->post('/automation/connections', ['name' => 'Hook', 'direction' => 'in', ...$more])->assertSessionHasNoErrors();

    return [Connection::query()->where('direction', 'in')->latest('id')->firstOrFail(), session('inertia.flash_data')['secret']];
}

it('goes on with a waiting run in the name of who started it, never of who took the rule over (BL-174, AUT-1)', function () {
    $rule = proRule('work.created', [['do' => 'automation_pro.wait', 'settings' => ['unit' => 'days', 'amount' => '1']], say('Later')]);
    $second = proUser('admin', 'Second');
    $first = proIssue('One');
    proWork();
    auth()->logout();
    $this->flushSession()->actingAs($second)->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    expect($rule->refresh()->owner_id)->toBe($second->id);
    $this->travelTo('2026-12-02 09:01:00');
    proWork(true);
    expect(IssueComment::query()->where('issue_id', $first->id)->sole()->author_id)->toBe($this->admin->id);

    // Who has no account any more takes no step, whoever owns the rule now.
    auth()->logout();
    $this->flushSession()->actingAs($this->admin)->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    expect($rule->refresh()->owner_id)->toBe($this->admin->id);
    $other = proIssue('Two');
    proWork();
    auth()->logout();
    $this->flushSession()->actingAs($second)->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    $this->admin->forceFill(['deactivated_at' => now()])->save();
    $this->travelTo('2026-12-03 09:02:00');
    proWork(true);
    expect(IssueComment::query()->where('issue_id', $other->id)->count())->toBe(0)->and(Run::query()->latest('id')->firstOrFail()->status)->toBe('stopped');
});

it('leaves a lasting trace of what a rule sent and of its kinds of steps (BL-174, AUT-2)', function () {
    Notification::fake();
    Http::fake(['https://tools.example.com/*' => Http::response('', 204)]);
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    $out = Connection::query()->create(['name' => 'Tools', 'direction' => 'out', 'url' => 'https://tools.example.com/in', 'secret' => 's']);
    $rule = proRule('work.created', [['do' => 'automation_pro.if', 'settings' => ['query' => 'title ~ One', 'then' => [['do' => 'automation_pro.mail', 'settings' => ['to' => 'a@one.example, b@one.example, c@two.example', 'subject' => 'S', 'text' => 'Private words']]], 'else' => []]], ['do' => 'automation_pro.webhook', 'settings' => ['target' => $out->id, 'text' => 'Private words']]]);
    proIssue('One');
    proWork();
    $mail = AuditEntry::query()->where('action', 'automation_pro.mail_sent')->sole();
    expect($mail->contextData())->toEqual(['rule' => $rule->id, 'count' => 3, 'domains' => ['one.example', 'two.example']])->and($mail->actor_id)->toBe($this->admin->id);
    expect(AuditEntry::query()->where('action', 'automation_pro.webhook_sent')->sole()->contextData())->toEqual(['rule' => $rule->id, 'connection' => 'Tools', 'host' => 'tools.example.com', 'answered' => true]);
    $steps = ['automation_pro.if', 'automation_pro.mail', 'automation_pro.webhook'];
    expect(AuditEntry::query()->where('action', 'automation.rule_saved')->sole()->contextData()['steps'])->toBe($steps);
    $this->actingAs($this->admin)->delete("/automation/{$rule->id}")->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'automation.rule_deleted')->sole()->contextData()['steps'])->toBe($steps);
});

it('takes a call only with its signature where one is asked for, and each only once (BL-174, AUT-5)', function () {
    [$connection, $made] = proHook(['signed' => true]);
    expect($made['key'])->toBeString()->toHaveLength(43)->and($connection->secret)->toBe($made['key']);
    proRule('automation_pro.webhook', [['do' => 'work.create', 'settings' => ['project' => $this->project->id, 'title' => '{{hook.title}}', 'description' => '', 'link' => '']]], ['on' => ['hook' => $connection->id]]);
    auth()->logout();
    $this->flushSession();
    $sign = fn (array $body, int $time, string $key): array => ['X-Signature' => "t={$time},v1=".hash_hmac('sha256', $time.'.'.json_encode($body), $key)];
    $body = ['title' => 'Signed'];
    $now = now()->getTimestamp();
    $this->postJson($made['text'], $body)->assertNotFound();
    $this->postJson($made['text'], $body, $sign($body, $now, 'wrong'))->assertNotFound();
    $this->postJson($made['text'], $body, $sign($body, $now - 301, $made['key']))->assertNotFound();
    $this->postJson($made['text'], ['title' => 'Other'], $sign($body, $now, $made['key']))->assertNotFound();
    $this->postJson($made['text'], $body, $sign($body, $now, $made['key']))->assertNoContent();
    // The same call again, by its sender or by somebody who read it: it arrived, and that is all.
    $this->postJson($made['text'], $body, $sign($body, $now, $made['key']))->assertNoContent();
    proWork();
    expect(Issue::query()->sole()->title)->toBe('Signed');
    $this->actingAs($this->admin)->get('/automation/connections')->assertInertia(fn (AssertableInertia $p) => $p->where('connections.0.signed', true));
});

it('counts the calls of a connection from all addresses together (BL-174, AUT-5)', function () {
    [, $made] = proHook();
    auth()->logout();
    $this->flushSession();
    foreach (range(1, 60) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($i % 5 + 1)])->postJson($made['text'], ['title' => 'x'])->assertNoContent();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->postJson($made['text'], ['title' => 'x'])->assertTooManyRequests();
});

it('takes one address at most from a word of a caller (BL-174, AUT-6)', function () {
    Notification::fake();
    [$connection, $made] = proHook();
    proRule('automation_pro.webhook', [['do' => 'automation_pro.mail', 'settings' => ['to' => 'team@example.com, {{hook.from}}', 'subject' => 'S', 'text' => 'T']]], ['on' => ['hook' => $connection->id]]);
    auth()->logout();
    $this->flushSession();
    $this->postJson($made['text'], ['from' => 'a@example.com, b@example.com'])->assertNoContent();
    proWork();
    $to = [];
    Notification::assertSentOnDemand(StepMail::class, function (StepMail $n, array $channels, object $who) use (&$to): bool {
        $to[] = $who->routes['mail'];

        return true;
    });
    expect(array_values(array_unique($to)))->toBe(['team@example.com', 'a@example.com']);
});

it('sends after an approval what was shown when it was asked for (BL-174, WFL-2)', function () {
    Notification::fake();
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{task.title}} is {{task.status}}']];
    proRule('work.created', [['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id], 'mode' => 'one', 'subject' => 'Send?', 'days' => '', 'then' => [['do' => 'work.move', 'settings' => ['status' => 'done']], $mail], 'else' => []]]]);
    $issue = proIssue('Harmless');
    proWork();
    $approval = Approval::query()->sole();
    expect($approval->detail)->toContain('customer@example.test')->toContain('Harmless is');
    app(Issues::class)->change($issue->id, ['title' => 'Something else'], null, null, $this->admin);
    auth()->logout();
    $this->flushSession()->actingAs($this->boss)->post("/approvals/{$approval->id}", ['approved' => true])->assertSessionHasNoErrors();
    proWork();
    // What the rule itself changed after the yes counts as it is now.
    Notification::assertSentOnDemand(StepMail::class, fn (StepMail $n, array $channels, object $to): bool => $n->toMail($to)->introLines[0] === 'Harmless is Done');
});

it('shows who is asked everything a yes lets go, and refuses a question with too much text (BL-174, review)', function () {
    Notification::fake();
    $mail = fn (string $text): array => ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => $text]];
    $ask = fn (array $then): array => ['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id], 'mode' => 'one', 'subject' => 'Send?', 'days' => '', 'then' => $then, 'else' => []]];
    // The subject stands above the text, in whatever order the database keeps the settings.
    $rule = proRule('work.created', [$ask([]), ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => 'After: {{task.title}}']]]);
    $version = RuleVersion::query()->findOrFail($rule->current_version_id);
    $content = $version->content;
    $content['steps'][1]['settings'] = array_reverse($content['steps'][1]['settings']);
    $version->update(['content' => $content]);
    proIssue('Quiet');
    proWork();
    expect(Approval::query()->sole()->detail)->toEndWith("News\nAfter: Quiet");
    $this->actingAs($this->admin)->put("/automation/{$rule->id}/switch", ['enabled' => false]);
    $long = proRule('work.created', [$ask([$mail(str_repeat('a', 5000)), $mail(str_repeat('b', 5000)), $mail(str_repeat('c', 5000))])]);
    proIssue('Loud');
    proWork();
    expect(Approval::query()->count())->toBe(1)->and(Run::query()->where('automation_rule_id', $long->id)->sole()->status)->toBe('failed');
});

it('keeps the words of a task apart from those of its sub-tasks after a yes (BL-174, review)', function () {
    Notification::fake();
    $say = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{task.title}} is {{task.status}}']];
    proRule('work.commented', [['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id], 'mode' => 'one', 'subject' => 'Send?', 'days' => '', 'then' => [['do' => 'automation_pro.each', 'settings' => ['relation' => 'work.subtasks', 'steps' => [['do' => 'work.move', 'settings' => ['status' => 'done']]]]], $say], 'else' => []]]]);
    $parent = proIssue('Parent');
    $child = proIssue('Child', ['parent_id' => $parent->id]);
    app(Issues::class)->comment($parent, 'Go', $this->admin);
    proWork();
    auth()->logout();
    $this->flushSession()->actingAs($this->boss)->post('/approvals/'.Approval::query()->sole()->id, ['approved' => true])->assertSessionHasNoErrors();
    proWork();
    expect($child->refresh()->status)->toBe('done');
    Notification::assertSentOnDemand(StepMail::class, fn (StepMail $n, array $channels, object $to): bool => $n->toMail($to)->introLines[0] === 'Parent is To do');
});

it('counts a yes only for the item it was asked about (BL-174, review)', function () {
    Notification::fake();
    $each = fn (array $steps): array => ['do' => 'automation_pro.each', 'settings' => ['relation' => 'work.subtasks', 'steps' => $steps]];
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{task.key}} {{task.title}}']];
    $rule = proRule('work.commented', [$each([['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id], 'mode' => 'one', 'subject' => '{{task.title}}?', 'days' => '', 'then' => [], 'else' => []]]]), $each([$mail])]);
    $parent = proIssue('Parent');
    foreach (['One', 'Two'] as $title) {
        proIssue($title, ['parent_id' => $parent->id])->forceFill(['title_unread' => true])->save();
    }
    app(Issues::class)->comment($parent, 'Go', $this->admin);
    foreach ([['One?', false], ['Two?', true]] as [$subject, $yes]) {
        proWork();
        auth()->logout();
        $this->flushSession()->actingAs($this->boss)->post('/approvals/'.Approval::query()->where('subject', $subject)->sole()->id, ['approved' => $yes, 'comment' => 'x'])->assertSessionHasNoErrors();
    }
    proWork();
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe('failed');
    Notification::assertSentOnDemandTimes(StepMail::class, 0);
});
