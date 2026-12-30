<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Ai\Answer;
use App\Ai\Gateway;
use App\Authorization\RoleManager;
use App\Automation\Automations;
use App\Automation\Happened;
use App\I18n\TenantLanguages;
use App\Integrations\Webhook;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactData;
use App\Settings\Settings;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Definition;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\RuleVersion;
use Modules\Automation\Domain\Run;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\ApprovalNotice;
use Modules\AutomationPro\Domain\Approvals;
use Modules\AutomationPro\Domain\Clock;
use Modules\AutomationPro\Domain\Connection;
use Modules\AutomationPro\Domain\Connections;
use Modules\AutomationPro\Domain\ProSteps;
use Modules\AutomationPro\Domain\StepMail;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Invoices\Domain\Invoice;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueLabel;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
function proIssue(string $title, array $values = [], ?User $by = null): Issue
{
    $level = isset($values['parent_id']) ? 'subtask' : 'task';
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === $level)->id;

    return app(Issues::class)->create(test()->project->id, ['title' => $title, 'issue_type_id' => $type, ...$values], [], $by ?? test()->admin);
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

        return $this->flushSession()->actingAs($user)->post("/approvals/{$a->id}", ['approved' => $yes, 'seen' => Approval::query()->findOrFail($a->id)->seen(), 'comment' => $comment]);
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

        public function provider(string $useCase): ?string
        {
            return null;
        }

        public function sends(string $useCase, string $category): bool
        {
            return true;
        }

        public function ask(User $user, string $useCase, array $data, string $task = '', ?string $locale = null, array $hide = [], ?string $rule = null, ?string $picture = null): Answer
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
    $this->flushSession()->actingAs($this->boss)->post("/approvals/{$approval->id}", ['approved' => true, 'seen' => Approval::query()->findOrFail($approval->id)->seen()])->assertSessionHasNoErrors();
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
    $this->flushSession()->actingAs($this->boss)->post("/approvals/{$approval->id}", ['approved' => true, 'seen' => Approval::query()->findOrFail($approval->id)->seen()])->assertSessionHasNoErrors();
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
    $this->flushSession()->actingAs($this->boss)->post('/approvals/'.Approval::query()->sole()->id, ['approved' => true, 'seen' => Approval::query()->sole()->seen()])->assertSessionHasNoErrors();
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
        $this->flushSession()->actingAs($this->boss)->post('/approvals/'.Approval::query()->where('subject', $subject)->sole()->id, ['approved' => $yes, 'seen' => Approval::query()->where('subject', $subject)->sole()->seen(), 'comment' => 'x'])->assertSessionHasNoErrors();
    }
    proWork();
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe('failed');
    Notification::assertSentOnDemandTimes(StepMail::class, 0);
});

/** An AI that always answers the same. */
function proAi(string $says): void
{
    app()->instance(Gateway::class, new class($says) implements Gateway
    {
        public function __construct(private string $says) {}

        public function available(User $user, string $useCase): bool
        {
            return true;
        }

        public function provider(string $useCase): ?string
        {
            return null;
        }

        public function sends(string $useCase, string $category): bool
        {
            return true;
        }

        public function ask(User $user, string $useCase, array $data, string $task = '', ?string $locale = null, array $hide = [], ?string $rule = null, ?string $picture = null): Answer
        {
            return new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', $this->says);
        }

        public function decided(string $request, bool $accepted, ?string $userId): void {}
    });
    app(TenantModules::class)->enable('ai');
    app()->forgetScopedInstances();
}

it('sends no answer of AI that somebody refused, and leaves the owner out where others are asked (S-1779, AUT-17, WFL-3)', function () {
    proAi('Dear customer');
    Notification::fake();
    $ai = ['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a reply', 'language' => '']];
    $ask = fn (array $who, string $subject): array => ['do' => 'automation_pro.approve', 'settings' => ['who' => $who, 'mode' => 'one', 'subject' => $subject, 'days' => '', 'then' => [], 'else' => []]];
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{ai.answer}}']];
    $rule = proRule('work.created', [$ai, $ask(['owner', $this->boss->id], 'One'), $ask([$this->other->id], 'Two'), $mail]);
    proIssue('A question');
    proWork();
    expect(Approval::query()->sole()->votes()->pluck('user_id')->all())->toBe([$this->boss->id]);
    foreach ([[$this->boss, 'One', false], [$this->other, 'Two', true]] as [$who, $subject, $yes]) {
        auth()->logout();
        $this->flushSession()->actingAs($who)->post('/approvals/'.Approval::query()->where('subject', $subject)->sole()->id, ['approved' => $yes, 'seen' => Approval::query()->where('subject', $subject)->sole()->seen(), 'comment' => 'x'])->assertSessionHasNoErrors();
        proWork();
    }
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe('failed');
    Notification::assertSentOnDemandTimes(StepMail::class, 0);
    $this->flushSession()->actingAs($this->admin)->put("/automation/{$rule->id}/switch", ['enabled' => false]);
    // Alone the owner can still say yes: a company may have one person.
    proRule('work.created', [$ai, $ask(['owner'], 'Alone'), $mail]);
    proIssue('Another');
    proWork();
    expect(Approval::query()->where('subject', 'Alone')->sole()->votes()->pluck('user_id')->all())->toBe([$this->admin->id]);
    // Somebody who left is nobody else to ask.
    proRule('work.created', [$ai, $ask(['owner', $this->boss->id], 'Left'), $mail]);
    $this->boss->forceFill(['deactivated_at' => now()])->save();
    // By somebody else: nobody approves their own request (S-1909).
    proIssue('Third', by: $this->other);
    proWork();
    expect(Approval::query()->where('subject', 'Left')->sole()->votes()->pluck('user_id')->all())->toBe([$this->admin->id]);
});

it('lets rules send only for who holds the right to (S-1779, AUT-12)', function () {
    Notification::fake();
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => 'x']];
    $rule = proRule('work.created', [$mail]);
    $role = Role::query()->where('key', 'admin')->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['automation_pro.send']);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin)->post('/automation', ['name' => 'No', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [$mail]])->assertSessionHasErrors('steps.0.do');
    proIssue('Third');
    proWork();
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe('failed');
    Notification::assertSentOnDemandTimes(StepMail::class, 0);
});

it('keeps addresses and what waits unreadable in the database, and shows the host only (S-1779, AUT-8, AUT-11)', function () {
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin)->post('/automation/connections', ['name' => 'Tools', 'direction' => 'out', 'url' => 'https://tools.example.com/hook/very-secret'])->assertSessionHasNoErrors();
    expect(DB::table('automation_connections')->value('url'))->not->toContain('tools.example.com')->and(Connection::query()->sole()->url)->toBe('https://tools.example.com/hook/very-secret');
    $this->get('/automation/connections')->assertDontSee('very-secret')->assertInertia(fn (AssertableInertia $page) => $page->where('connections.0.url', 'tools.example.com')->etc());
    proRule('work.created', [['do' => 'automation_pro.wait', 'settings' => ['unit' => 'days', 'amount' => '1']], ['do' => 'work.comment', 'settings' => ['text' => 'Hidden words']]]);
    proIssue('Waits');
    proWork();
    expect(DB::table('automation_runs')->where('status', 'waiting')->sole()->state)->not->toContain('Hidden words');
    $this->travel(2)->days();
    proWork(true);
    proWork();
    expect(IssueComment::query()->sole()->body)->toContain('Hidden words');
});

it('writes down once an hour that a connection was called, and that calls had no right signature (S-1779, AUT-15)', function () {
    $made = app(Connections::class)->create('Shop', 'in', null, $this->admin, true);
    $body = '{"title":"x"}';
    $call = function (string $key) use ($made, $body) {
        $time = now()->getTimestamp();

        return $this->call('POST', $made['secret'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $key)], $body);
    };
    foreach ([1, 2] as $_) {
        $call($made['key'])->assertNoContent();
        $call('wrong')->assertNotFound();
        $this->travel(1)->seconds();
    }
    $kinds = fn (string $event): int => AuditEntry::query()->where('action', $event)->count();
    expect($kinds('automation_pro.hook_called'))->toBe(1)->and($kinds('automation_pro.hook_refused'))->toBe(1);
    $this->travel(61)->minutes();
    $call($made['key'])->assertNoContent();
    expect($kinds('automation_pro.hook_called'))->toBe(2);
});

it('knows nothing of the connections and approvals of another company (S-1779, AUT-14)', function () {
    $connection = app(Connections::class)->create('Tools', 'in', null, $this->admin)['connection'];
    $approval = app(Approvals::class)->ask('Send?', null, [$this->boss->id], false, CarbonImmutable::now()->addDay(), $this->admin);
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, function (): void {
        expect(Connection::query()->count())->toBe(0)->and(Approval::query()->count())->toBe(0);
    });
    DB::table('automation_connections')->where('id', $connection->id)->update(['tenant_id' => $foreign->id]);
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin)->delete("/automation/connections/{$connection->id}")->assertNotFound();
    // The same person id asked from inside the other company finds nothing to decide.
    app(TenantContext::class)->run($foreign, function () use ($approval): void {
        expect(fn () => app(Approvals::class)->decide($approval->id, true, null, $this->boss, $approval->seen()))->toThrow(NotFoundHttpException::class);
    });
    expect(DB::table('automation_connections')->count())->toBe(1)->and($approval->refresh()->status)->toBe('open');
});

it('encrypts what is there already when it is updated (S-1779, AUT-8, AUT-11)', function () {
    $webhook = Webhook::query()->create(['name' => 'Hook', 'url' => 'https://tools.example.com/a/secret', 'secret' => 'x', 'events' => ['work.created'], 'active' => true, 'failures' => 0]);
    $connection = Connection::query()->create(['name' => 'Tools', 'direction' => 'out', 'url' => 'https://tools.example.com/b/secret', 'secret' => 'x']);
    $rule = proRule('work.created', [['do' => 'automation_pro.note', 'settings' => ['text' => 'x']]]);
    $run = Run::query()->create(['automation_rule_id' => $rule->id, 'version_no' => 1, 'status' => 'waiting', 'log' => [], 'state' => ['owner' => 'Somebody']]);
    $raw = fn (): array => [DB::table('webhooks')->value('url'), DB::table('automation_connections')->value('url'), DB::table('automation_runs')->value('state')];
    foreach ([['down', true], ['up', false], ['up', false]] as [$way, $plain]) {
        foreach (['database/migrations/2026_12_31_090100_encrypt_webhook_addresses', 'ee/modules/AutomationPro/Database/Migrations/2026_12_31_090200_encrypt_connection_addresses', 'modules/Automation/Database/Migrations/2026_12_31_090000_encrypt_state_of_runs'] as $file) {
            (require base_path("{$file}.php"))->{$way}();
        }
        foreach (['/a/secret', '/b/secret', 'Somebody'] as $i => $word) {
            expect(str_contains((string) $raw()[$i], $word))->toBe($plain);
        }
    }
    expect($webhook->refresh()->url)->toBe('https://tools.example.com/a/secret')->and($connection->refresh()->url)->toBe('https://tools.example.com/b/secret')->and($run->refresh()->state)->toBe(['owner' => 'Somebody']);
});

it('gives the right to send once to whoever manages rules when it is updated (S-1779, AUT-12)', function () {
    $migration = require base_path('ee/modules/AutomationPro/Database/Migrations/2026_12_31_090300_grant_automation_send.php');
    $has = fn (string $table): int => DB::table($table)->where('permission_key', 'automation_pro.send')->count();
    $before = [$has('role_permissions'), $has('project_role_permissions')];
    expect($before)->toBe([1, 1]);
    foreach (['role_permissions', 'project_role_permissions'] as $table) {
        DB::table($table)->where('permission_key', 'automation_pro.send')->delete();
    }
    DB::table('tenant_upgrades')->where('step', 'automation_pro.send')->delete();
    $migration->up();
    expect([$has('role_permissions'), $has('project_role_permissions')])->toBe($before);
    // Taken away afterwards it stays away.
    DB::table('role_permissions')->where('permission_key', 'automation_pro.send')->delete();
    $migration->up();
    expect($has('role_permissions'))->toBe(0);
});

it('sends the title a person approved, not one written while an earlier step ran (S-1779, AUT-16)', function () {
    Notification::fake();
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    $out = Connection::query()->create(['name' => 'Tools', 'direction' => 'out', 'url' => 'https://tools.example.com/in', 'secret' => 's']);
    proRule('work.created', [['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->boss->id], 'mode' => 'one', 'subject' => 'Send?', 'days' => '', 'then' => [
        ['do' => 'automation_pro.webhook', 'settings' => ['target' => $out->id, 'text' => 'First']],
        ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => 'About {{task.title}}']],
    ], 'else' => []]]]);
    $issue = proIssue('Harmless');
    proWork();
    // The receiver is slow, and somebody writes a new title meanwhile.
    Http::fake(function () use ($issue) {
        app(Issues::class)->change($issue->id, ['title' => 'Something else'], null, null, $this->admin);

        return Http::response('', 204);
    });
    auth()->logout();
    $this->flushSession()->actingAs($this->boss)->post('/approvals/'.Approval::query()->sole()->id, ['approved' => true, 'seen' => Approval::query()->sole()->seen()])->assertSessionHasNoErrors();
    proWork();
    expect($issue->refresh()->title)->toBe('Something else');
    Notification::assertSentOnDemand(StepMail::class, fn (StepMail $n, array $channels, object $to): bool => $n->toMail($to)->introLines[0] === 'About Harmless');
});

it('takes no step of a waiting run for who may not manage rules any more (S-1779, AUT-13)', function () {
    proRule('work.created', [['do' => 'automation_pro.wait', 'settings' => ['unit' => 'days', 'amount' => '1']], say('Later')]);
    proIssue('One');
    proWork();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['automation.manage']);
    $this->travelTo('2026-12-02 09:01:00');
    proWork(true);
    expect(IssueComment::query()->count())->toBe(0)->and(Run::query()->sole()->status)->toBe('stopped');
});

it('ends the call of a connection at an endless answer (S-1779, AUT-7)', function () {
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    $out = Connection::query()->create(['name' => 'Tools', 'direction' => 'out', 'url' => 'https://tools.example.com/in', 'secret' => 's']);
    $took = [];
    Http::fake(function ($request, array $options) use (&$took) {
        $took = [$options['sink']->write(str_repeat('a', 20480)), $options['sink']->write(str_repeat('a', 1048576))];

        return Http::response('', 204);
    });
    app(Connections::class)->send($out, ['x' => 1]);
    expect($took)->toBe([20480, 0]);
});

/** A step that drafts an invoice of one line. @return array{do: string, settings: array<string, mixed>} */
function invoiceStep(string $price): array
{
    $customer = Company::query()->firstOrFail();
    $customer->update(['currency' => 'BAM']);

    return ['do' => 'automation_pro.invoice', 'settings' => ['customer' => $customer->id, 'line' => 'Maintenance', 'quantity' => '1', 'price' => $price]];
}

function viewerRole(): Role
{
    $role = Role::query()->create(['name' => 'Viewer', 'key' => 'viewer'])->refresh();
    app(RoleManager::class)->grant($role, ['automation.view']);

    return $role;
}

/** What stands in a rule from before S-1944, which only looked at a price when it ran. */
function priceFromBefore(Rule $rule, string $price): void
{
    $version = RuleVersion::query()->findOrFail($rule->current_version_id);
    $content = $version->content;
    $content['steps'][0]['settings']['price'] = $price;
    DB::table('automation_rule_versions')->where('id', $version->id)->update(['content' => json_encode($content)]);
}

it('keeps the price of an invoice step in one spelling and drafts with it (S-1944)', function (string $sent, string $kept) {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    // The page sends "1.500,00" of a Bosnian as 1500.00; other programs may still send a comma.
    $rule = proRule('work.created', [invoiceStep($sent)]);
    expect(RuleVersion::query()->findOrFail($rule->current_version_id)->content['steps'][0]['settings']['price'])->toBe($kept);
    $this->get('/automation')->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.wrong', []));

    proIssue('One');
    proWork();
    expect(Run::query()->sole()->status)->toBe('done');
    $invoice = Invoice::query()->with('lines')->sole();
    expect($invoice->lines->sole()->net_minor)->toBe(150000)->and($invoice->currency)->toBe('BAM');
})->with([['1500.00', '1500.00'], ['1500,00', '1500.00'], ['1500', '1500']]);

it('refuses a price nobody can read when the rule is saved, by page and API, and saves nothing (S-1944)', function (string $price) {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $rule = ['name' => 'R', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [say('x'), invoiceStep($price)]];
    $said = 'The price cannot be read. An amount has at most two digits after the point, for example 450.00.';
    $this->actingAs($this->admin)->post('/automation', $rule)->assertSessionHasErrors(['steps.1.settings.price' => $said]);
    Sanctum::actingAs($this->admin, ['*']);
    $this->postJson('/api/v1/automation', $rule)->assertUnprocessable()->assertJsonPath('errors', ['steps.1.settings.price' => [$said]]);
    expect(Rule::query()->count())->toBe(0);
})->with(['1.500', '1.500,00', '1,500.00', '-5', '1234567890', 'abc']);

it('marks a rule from before whose price nobody can read, and drafts nothing until it is saved again (S-1944)', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $rule = proRule('work.created', [invoiceStep('450.00')]);
    priceFromBefore($rule, '1.500,00');
    $said = 'The price cannot be read. An amount has at most two digits after the point, for example 450.00.';
    $this->get('/automation')->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.wrong', ['steps.0.settings.price' => $said]));
    $this->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('rule.wrong', ['steps.0.settings.price' => $said]));
    proIssue('One');
    proWork();
    expect(Run::query()->sole()->status)->toBe('failed')->and(Invoice::query()->count())->toBe(0);
    $this->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasErrors('steps.0.settings.price');

    $this->put("/automation/{$rule->id}", ['name' => 'R', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [invoiceStep('1500.00')], 'version' => 1])->assertSessionHasNoErrors();
    $this->get('/automation')->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.wrong', []));
    proIssue('Two');
    proWork();
    expect(Invoice::query()->with('lines')->sole()->lines->sole()->net_minor)->toBe(150000);
});

it('finds such a price in a part of another step, and leaves alone what can be read or is filled in later (S-1944)', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $wrong = fn (string $price): array => app(Definition::class)->wrong([say('x'), ['do' => 'automation_pro.if', 'settings' => ['query' => 'priority = high', 'then' => [invoiceStep($price)], 'else' => []]]]);
    expect(array_keys($wrong('1.500,00')))->toBe(['steps.1.settings.then.0.settings.price'])
        ->and($wrong('1500,00'))->toBe([])->and($wrong('{{ hook.title }}'))->toBe([]);

    $rule = proRule('work.created', [invoiceStep('{{task.title}}')]);
    // A comma that could always be read goes on working.
    priceFromBefore($second = proRule('work.created', [invoiceStep('450.00')]), '1500,00');
    $this->put("/automation/{$second->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    proIssue('99.50');
    proWork();
    expect(Invoice::query()->with('lines')->get()->map(fn (Invoice $i) => $i->lines->sole()->net_minor)->sort()->values()->all())->toBe([9950, 150000])
        ->and($rule->refresh()->paused)->toBeNull();
});

it('shows the price to who may only see rules and lets nobody else change it (S-1944)', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $rule = proRule('work.created', [invoiceStep('1500.00')]);
    $change = ['name' => 'R', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [invoiceStep('1.00')], 'version' => 1];
    $viewer = proUser('employee', 'Viewer');
    app(RoleManager::class)->assign($viewer, viewerRole());
    app()->forgetScopedInstances();
    auth()->logout();
    $this->flushSession()->actingAs($viewer)->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('rule.steps.0.settings.price', '1500.00')->where('canManage', false));
    $this->put("/automation/{$rule->id}", $change)->assertForbidden();
    Sanctum::actingAs($viewer, ['*']);
    $this->putJson("/api/v1/automation/{$rule->id}", $change)->assertForbidden();
    expect($rule->refresh()->name)->not->toBe('R');
});

it('refuses such a price in a step that drafts a quote too, and keeps one it can read (S-1944, S-1892)', function () {
    app(TenantModules::class)->enable('quotes');
    app()->forgetScopedInstances();
    $rule = fn (string $price): array => ['name' => 'R', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation_pro.quote', 'settings' => ['customer' => Company::query()->firstOrFail()->id, 'title' => 'T', 'line' => 'L', 'quantity' => '1', 'price' => $price]]]];
    $this->actingAs($this->admin)->post('/automation', $rule('1.500,00'))->assertSessionHasErrors('steps.0.settings.price');
    $this->post('/automation', $rule('1500,00'))->assertSessionHasNoErrors();
    expect(RuleVersion::query()->sole()->content['steps'][0]['settings']['price'])->toBe('1500.00');
});

it('reads a price in the currency of the chosen customer and refuses digits it does not have (S-1944)', function (string $do, string $currency, string $price, ?string $said) {
    foreach (['invoices', 'quotes'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $step = invoiceStep($price);
    Company::query()->firstOrFail()->update(['currency' => $currency]);
    $step = ['do' => "automation_pro.{$do}", 'settings' => [...$step['settings'], 'title' => 'T']];
    $sent = $this->actingAs($this->admin)->post('/automation', ['name' => 'R', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [$step]]);
    $said === null ? $sent->assertSessionHasNoErrors() : $sent->assertSessionHasErrors(['steps.0.settings.price' => $said]);
    expect(Rule::query()->count())->toBe($said === null ? 1 : 0);
})->with(['invoice', 'quote'])->with([
    ['JPY', '1500', null],
    ['JPY', '1500.50', 'The price cannot be read. The customer has the currency JPY: an amount has no digits after the point, for example 450.'],
    ['KWD', '1.500', null],
    ['KWD', '1.5000', 'The price cannot be read. The customer has the currency KWD: an amount has at most 3 digits after the point, for example 450.000.'],
]);

it('shows the currency beside the price, and drafts nothing when the customer has another one since (S-1944)', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    proRule('work.created', [invoiceStep('12.50')]);
    $settings = collect(app(ProSteps::class)->actions($this->admin, null))->firstWhere('key', 'automation_pro.invoice')['settings'];
    expect($settings[0]['options'][0]['currency'])->toBe('BAM')->and($settings[3]['currency_of'])->toBe('customer');

    Company::query()->firstOrFail()->update(['currency' => 'JPY']);
    proIssue('One');
    proWork();
    $run = Run::query()->sole();
    expect($run->status)->toBe('failed')->and(array_last($run->log)['what'])->toContain('JPY')->and(Invoice::query()->count())->toBe(0);
});

it('shows a step somebody may not use as it is kept, without the names of its choices, and lets nobody wipe it', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $rule = proRule('work.created', [say('x'), ['do' => 'automation_pro.if', 'settings' => ['query' => 'priority = high', 'then' => [invoiceStep('1500.00')], 'else' => []]]]);
    $role = Role::query()->create(['name' => 'Rules only', 'key' => 'rules_only'])->refresh();
    app(RoleManager::class)->grant($role, ['automation.view', 'automation.manage', 'automation_pro.send', 'work.view']);
    $tarik = proUser('employee', 'Tarik');
    app(RoleManager::class)->assign($tarik, $role);
    app()->forgetScopedInstances();
    auth()->logout();
    $this->flushSession()->actingAs($tarik)->get("/automation/{$rule->id}")->assertInertia(function (AssertableInertia $p): void {
        $locked = array_values(array_filter($p->toArray()['props']['choices']['actions'], fn (array $a): bool => $a['locked'] ?? false));
        expect($locked)->toHaveCount(1)->and($locked[0]['key'])->toBe('automation_pro.invoice')->and($locked[0]['label'])->toBe('automation_pro:do.invoice')
            ->and(array_column($locked[0]['settings'], 'key'))->toBe(['customer', 'line', 'quantity', 'price'])->and($locked[0]['settings'][0]['options'])->toBe([])
            ->and($p->toArray()['props']['rule']['steps'][1]['settings']['then'][0]['settings']['price'])->toBe('1500.00');
    });
    $this->put("/automation/{$rule->id}", ['name' => 'R', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [invoiceStep('')], 'version' => 1])->assertSessionHasErrors('steps.0.do');
    expect($rule->refresh()->owner_id)->toBe($this->admin->id);
    // Whoever may use everything sees no locked step, and a new rule offers none.
    auth()->logout();
    $this->flushSession()->actingAs($this->admin)->get("/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('choices.actions', fn ($a): bool => collect($a)->where('locked', true)->isEmpty()));
});

/*
 * S-1889: a rule keeps a value for its later steps, and another one goes on after an approval.
 */

/** @return array{do: string, settings: array<string, mixed>} */
function keepAs(string $name, string $text): array
{
    return ['do' => 'automation_pro.keep', 'settings' => ['name' => $name, 'text' => $text]];
}

/**
 * @param  list<string>  $who
 * @return array{do: string, settings: array<string, mixed>}
 */
function askThem(array $who, string $subject): array
{
    return ['do' => 'automation_pro.approve', 'settings' => ['who' => $who, 'mode' => 'one', 'subject' => $subject, 'days' => '3', 'then' => [], 'else' => []]];
}

function answerIt(User $who, string $subject, bool $yes): void
{
    auth()->logout();
    test()->flushSession()->actingAs($who)->post('/approvals/'.Approval::query()->where('subject', $subject)->where('status', 'open')->sole()->id, ['approved' => $yes, 'seen' => Approval::query()->where('subject', $subject)->where('status', 'open')->sole()->seen(), 'comment' => 'because of the secret'])->assertSessionHasNoErrors();
}

it('keeps a value for later steps, also after a wait of three days, and forgets it with the run', function () {
    $wait = ['do' => 'automation_pro.wait', 'settings' => ['unit' => 'days', 'amount' => '3']];
    $rule = proRule('work.created', [keepAs('order', 'No. {{task.title}}'), $wait, say('Order: {{kept.order}}')]);
    $issue = proIssue('4711');
    proWork();
    app(Issues::class)->change($issue->id, ['title' => 'Something else'], null, null, $this->admin);
    $this->travel(73)->hours();
    proWork(true);
    $run = Run::query()->where('automation_rule_id', $rule->id)->sole();
    expect(IssueComment::query()->sole()->body)->toBe('Order: No. 4711')->and($run->status)->toBe('done')->and($run->state)->toBeNull()
        ->and($run->log[0]['what'])->toContain('order')->not->toContain('4711');
});

it('keeps at most 500 characters of a value, and never fills in words a value holds', function () {
    proRule('work.created', [keepAs('text', '{{task.title}}'), keepAs('long', str_repeat('ä', 600)), say('{{kept.text}}|{{kept.long}}')]);
    proIssue('{{person}} {{kept.long}}');
    proWork();
    expect(IssueComment::query()->sole()->body)->toBe('{{person}} {{kept.long}}|'.str_repeat('ä', 500));
});

it('keeps at most 20 values in a run', function () {
    $rule = proRule('work.created', [say('x')]);
    $source = app(Automations::class)->source('automation_pro');
    $values = array_fill_keys(array_map(fn (int $i): string => 'kept.'.chr(96 + $i), range(1, 20)), 'x');
    $act = fn (string $name) => $source->act('automation_pro.keep', ['name' => $name, 'text' => 'y'], new Happened('work.created', null, null, null, [], $values), $this->admin, false);
    expect($act('a')->values)->toBe(['kept.a' => 'y'])->and(fn () => $act('zz'))->toThrow(ValidationException::class)->and($rule->id)->not->toBeNull();
});

it('refuses a word nothing before has kept, and a name that is no word', function () {
    $save = fn (array $steps) => $this->actingAs($this->admin)->post('/automation', ['name' => 'No', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps]);
    $save([say('{{kept.order}}'), keepAs('order', 'x')])->assertSessionHasErrors('steps.0.settings.text');
    $save([keepAs('Order 1', 'x')])->assertSessionHasErrors('steps.0.settings.name');
    $save([keepAs('order', 'x'), say('{{kept.order}}')])->assertSessionHasNoErrors();
});

it('counts a value kept from words of AI as one of AI until a person says yes to it', function (?bool $yes) {
    proAi('Dear customer');
    Notification::fake();
    $ai = ['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a reply', 'language' => '']];
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{kept.second}}']];
    $rule = proRule('work.created', [$ai, keepAs('first', '{{ai.answer}}'), keepAs('second', 'Hello: {{kept.first}}'), ...($yes === null ? [] : [askThem([$this->boss->id], 'Send?')]), $mail]);
    proIssue('A question');
    proWork();
    if ($yes !== null) {
        expect(Approval::query()->sole()->detail)->toContain('Hello: Dear customer');
        answerIt($this->boss, 'Send?', $yes);
        proWork();
    }
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe($yes === true ? 'done' : 'failed');
    Notification::assertSentOnDemandTimes(StepMail::class, $yes === true ? 1 : 0);
})->with(['nobody asked' => [null], 'a no' => [false], 'a yes' => [true]]);

it('counts a value as one of AI that was kept after the yes', function () {
    proAi('Dear customer');
    Notification::fake();
    $ai = ['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a reply', 'language' => '']];
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{kept.text}}']];
    $rule = proRule('work.created', [askThem([$this->boss->id], 'Start?'), $ai, keepAs('text', '{{ai.answer}}'), $mail]);
    proIssue('A question');
    proWork();
    answerIt($this->boss, 'Start?', true);
    proWork();
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe('failed');
    Notification::assertSentOnDemandTimes(StepMail::class, 0);
});

it('starts another rule when an approval is given, refused or over, with subject and outcome only', function () {
    $note = fn (string $outcome): Rule => proRule('automation_pro.approval', [['do' => 'automation_pro.note', 'settings' => ['text' => '{{approval.subject}}: {{approval.outcome}} by {{person}}']]], ['on' => ['outcome' => $outcome]]);
    $rules = ['approved' => $note('approved'), 'refused' => $note('refused'), 'expired' => $note('expired')];
    proRule('work.created', [askThem([$this->boss->id], '{{task.title}}')]);
    foreach (['Yes', 'No', 'Late'] as $title) {
        proIssue($title);
    }
    proWork();
    answerIt($this->boss, 'Yes', true);
    answerIt($this->boss, 'No', false);
    proWork();
    $this->travel(4)->days();
    proWork(true);
    proWork(true);
    $said = fn (string $outcome): array => Run::query()->where('automation_rule_id', $rules[$outcome]->id)->where('status', 'done')->get()->map(fn (Run $r): string => $r->log[0]['what'])->all();
    // The outcome is said in the language of the company, as every word of a rule.
    $word = fn (string $status): string => __("automation_pro:status.{$status}", [], app(TenantLanguages::class)->official());
    expect($said('approved'))->toBe(["Note: Yes: {$word('approved')} by Boss"])->and($said('refused'))->toBe(["Note: No: {$word('refused')} by Boss"])->and($said('expired'))->toBe(["Note: Late: {$word('expired')} by"])
        ->and(json_encode(DB::table('automation_runs')->pluck('log')))->not->toContain('because of the secret');
});

it('keeps the mark of AI on the subject of an approval nobody said yes to', function (bool $yes) {
    proAi('Buy now');
    Notification::fake();
    $rule = proRule('automation_pro.approval', [['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => '{{approval.subject}}']]]);
    proRule('work.created', [['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a title', 'language' => '']], askThem([$this->boss->id], '{{ai.answer}}')]);
    proIssue('A question');
    proWork();
    answerIt($this->boss, 'Buy now', $yes);
    proWork();
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe($yes ? 'done' : 'failed');
    Notification::assertSentOnDemandTimes(StepMail::class, $yes ? 1 : 0);
})->with(['yes' => [true], 'no' => [false]]);

it('tells a decided approval once, also when two answers come at the same time', function () {
    proRule('work.created', [askThem([$this->boss->id], 'Once')]);
    proIssue('x');
    proWork();
    Event::fake([Happened::class]);
    answerIt($this->boss, 'Once', true);
    $id = Approval::query()->sole()->id;
    app(Approvals::class)->close($id);
    app(Approvals::class)->close($id);
    Event::assertDispatchedTimes(Happened::class, 1);
});

it('lets words of AI into a quote only after a person said yes to them (S-1892)', function (?bool $yes) {
    app(TenantModules::class)->enable('quotes');
    app()->forgetScopedInstances();
    proAi('Work on the start page');
    $ai = ['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a line', 'language' => '']];
    $quote = ['do' => 'automation_pro.quote', 'settings' => ['customer' => Company::query()->firstOrFail()->id, 'title' => 'Start page', 'line' => '{{ai.answer}}', 'quantity' => '1', 'price' => '80.00']];
    $rule = proRule('work.created', [$ai, ...($yes === null ? [] : [askThem([$this->boss->id], 'In a quote?')]), $quote]);
    proIssue('A question');
    proWork();
    if ($yes !== null) {
        answerIt($this->boss, 'In a quote?', $yes);
        proWork();
    }
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->status)->toBe($yes === true ? 'done' : 'failed')
        ->and(QuoteLine::query()->pluck('description')->all())->toBe($yes === true ? ['Work on the start page'] : []);
})->with(['nobody asked' => [null], 'a no' => [false], 'a yes' => [true]]);

/** Somebody who leads the project and may see neither invoices nor the names of contacts. */
function proLead(): User
{
    $lead = proUser('project_lead', 'Lena');
    ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();

    return $lead;
}

it('tells the subject of an approval only to who may see what it was about (S-1889, review)', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $lead = proLead();
    $note = ['trigger' => 'automation_pro.approval', 'on' => ['outcome' => ''], 'query' => '', 'conditions' => [], 'steps' => [['do' => 'automation_pro.note', 'settings' => ['text' => 'About {{approval.subject}}']]]];
    $theirs = app(Rules::class)->save(null, 'Of the lead', $this->project->id, $note, null, $lead);
    app(Rules::class)->switch($theirs, true, $lead);
    $ours = app(Rules::class)->save(null, 'Of the office', $this->project->id, $note, null, $this->admin);
    app(Rules::class)->switch($ours, true, $this->admin);
    proRule('invoices.finalized', [askThem([$this->boss->id], 'Invoice {{invoice.amount}}')]);
    proRule('work.created', [askThem([$this->boss->id], 'Task {{task.title}}')]);

    event(new Happened('invoices.finalized', null, $this->project->id, null, values: ['invoice.amount' => '12.500,00 EUR']));
    proIssue('Printer');
    proWork();
    answerIt($this->boss, 'Invoice 12.500,00 EUR', true);
    answerIt($this->boss, 'Task Printer', true);
    proWork();

    $log = fn (Rule $rule): array => array_map(fn (Run $r): string => $r->log[0]['what'], Run::query()->where('automation_rule_id', $rule->id)->orderBy('id')->get()->all());
    expect(implode('|', $log($theirs)))->toContain('Task Printer')->not->toContain('12.500')
        ->and(implode('|', $log($ours)))->toContain('Task Printer')->toContain('12.500');

    $asks = function (User $who, string $path): string {
        auth()->logout();
        app()->forgetScopedInstances();

        return (string) json_encode($this->flushSession()->actingAs($who)->get($path, ['Accept' => 'application/json'])->assertOk()->getContent());
    };
    $events = "/automation/events?trigger=automation_pro.approval&project_id={$this->project->id}";
    expect($asks($lead, $events))->toContain('Task Printer')->not->toContain('12.500')
        ->and($asks($this->admin, $events))->toContain('Task Printer')->toContain('12.500');
    // Neither from the log of a rule of somebody who may see it.
    foreach (['/automation/log', "/automation/{$ours->id}"] as $page) {
        expect($asks($lead, $page))->toContain('Task Printer')->not->toContain('12.500')->and($asks($this->admin, $page))->toContain('12.500');
    }
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    auth()->forgetGuards();
    app()->forgetScopedInstances();
    Sanctum::actingAs($lead->fresh(), ['automation:read']);
    foreach ([str_replace('/automation', '/api/v1/automation', $events), '/api/v1/automation/runs', "/api/v1/automation/{$ours->id}/runs"] as $path) {
        expect($this->getJson($path)->assertOk()->getContent())->toContain('Task Printer')->not->toContain('12.500');
    }
});

it('says nothing of an approval from before that does not know what it was about (S-1889, review)', function () {
    $rule = proRule('automation_pro.approval', [['do' => 'automation_pro.note', 'settings' => ['text' => 'About {{approval.subject}}']]]);
    proRule('work.created', [askThem([$this->boss->id], 'Task {{task.title}}')]);
    proIssue('Printer');
    proWork();
    DB::table('automation_approvals')->update(['about' => null]);
    answerIt($this->boss, 'Task Printer', true);
    proWork();
    expect(Run::query()->where('automation_rule_id', $rule->id)->sole()->log[0]['what'])->toContain('About')->not->toContain('Printer');
});

it('forgets a contact of a client in approvals (S-1783, review)', function () {
    Contact::query()->create(['company_id' => Company::query()->firstOrFail()->id, 'first_name' => 'Nora', 'last_name' => 'Neu', 'email_normalized' => 'nora@customer.test', 'invoice_recipient' => false]);
    $ask = fn (string $subject, ?string $detail): Approval => app(Approvals::class)->ask($subject, null, [$this->boss->id], false, CarbonImmutable::now()->addDay(), $this->admin, $detail);
    $named = $ask('Quote accepted by NORA NEU', 'Mail to nora@customer.test, says Nora Neu');
    $other = $ask('Nora is a word and Neumann a name', null);
    $data = app(ContactData::class);
    app()->setLocale('en');
    expect(array_column($data->found('nora@customer.test'), 'count', 'label'))->toHaveKey('Approvals', 1);
    $data->forget('nora@customer.test', $this->admin);
    expect("{$named->refresh()->subject} {$named->detail}")->not->toMatch('/nora/i')->toContain('Quote accepted by ')->toContain('Mail to ')
        ->and($other->refresh()->subject)->toBe('Nora is a word and Neumann a name');
});

it('keeps an approval for a year after the answer (S-1889, review)', function () {
    $ask = fn (string $subject): Approval => app(Approvals::class)->ask($subject, null, [$this->boss->id], false, CarbonImmutable::now()->addDays(3), $this->admin);
    $ask('Old');
    answerIt($this->boss, 'Old', true);
    $this->travel(364)->days();
    $ask('New');
    answerIt($this->boss, 'New', false);
    $ask('Open');
    $clean = function (): array {
        $tenant = app(TenantContext::class)->current();
        Artisan::call('projektrack:automation:prune-approvals');
        app(TenantContext::class)->set($tenant);

        return Approval::query()->orderBy('id')->pluck('subject')->all();
    };
    expect($clean())->toBe(['Old', 'New', 'Open']);
    $this->travel(2)->days();
    expect($clean())->toBe(['New', 'Open'])->and(DB::table('automation_approval_votes')->count())->toBe(2);
    expect(collect(app(Schedule::class)->events())->filter(fn ($e): bool => str_contains((string) $e->command, 'automation:prune-approvals')))->toHaveCount(1);
});
