<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\PersonLeft;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\RuleVersion;
use Modules\Automation\Domain\Run;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\ApprovalNotice;
use Modules\AutomationPro\Domain\Approvals;
use Modules\AutomationPro\Domain\StepMail;
use Modules\AutomationPro\Domain\Vote;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * S-1909: approvals in several steps, one after the other and side by side.
 */

beforeEach(function () {
    // A Friday, 15:00 in Sarajevo.
    $this->travelTo('2027-03-05 14:00:00');
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Demo d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetInstance(InstanceLicense::class);
    foreach (['work', 'automation', 'automation_pro'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    config(['queue.default' => 'database']);
    Notification::fake();
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $viewer = Role::query()->create(['key' => 'sees', 'name' => 'Sees'])->refresh();
    app(RoleManager::class)->grant($viewer, ['work.view']);
    foreach (['selma' => 'admin', 'amra' => 'sees', 'emir' => 'sees', 'tarik' => 'sees', 'lena' => 'sees'] as $name => $role) {
        $this->{$name} = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => ucfirst($name)]);
        app(RoleManager::class)->assign($this->{$name}, Role::query()->where('key', $role)->firstOrFail());
    }
    app()->forgetScopedInstances();
});

function stepWork(bool $due = false): void
{
    $tenant = app(TenantContext::class)->current();
    $due && Artisan::call('projektrack:automation:due');
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $data */
function stepSends(User $as, string $method, string $path, array $data = []): TestResponse
{
    auth()->forgetGuards();
    app()->forgetScopedInstances();

    return test()->flushSession()->actingAs($as)->call($method, $path, $data);
}

/**
 * @param  list<string>  $who
 * @return array<string, mixed>
 */
function stepOf(string $name, array $who, string $mode = 'one', string $days = '3'): array
{
    return ['step' => $name, 'who' => $who, 'mode' => $mode, 'days' => $days];
}

/**
 * A rule that asks in steps when a task is made, and comments the outcome.
 *
 * @param  list<array<string, mixed>>  $steps
 * @param  list<array<string, mixed>>|null  $then
 */
function stepRule(array $steps, ?array $then = null, string $subject = 'Send {{task.title}}?'): Rule
{
    $say = fn (string $text): array => ['do' => 'work.comment', 'settings' => ['text' => $text]];
    $settings = [...$steps[0], 'more' => array_slice($steps, 1), 'subject' => $subject, 'then' => $then ?? [$say('Yes')], 'else' => [$say('No')]];
    $name = 'Rule '.(Rule::query()->count() + 1);
    stepSends(test()->selma, 'POST', '/automation', ['name' => $name, 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation_pro.approve', 'settings' => $settings]]])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->where('name', $name)->sole();
    stepSends(test()->selma, 'PUT', "/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

function stepTask(string $title, ?User $by = null): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $issue = app(Issues::class)->create(test()->project->id, ['title' => $title, 'issue_type_id' => $type], [], $by ?? test()->lena);
    stepWork();

    return $issue;
}

function stepAnswer(User $who, bool $yes, string $comment = '', ?string $seen = null): TestResponse
{
    $approval = Approval::query()->latest('id')->firstOrFail();
    $response = stepSends($who, 'POST', "/approvals/{$approval->id}", ['approved' => $yes, 'comment' => $comment, 'seen' => $seen ?? $approval->seen()]);
    stepWork();

    return $response;
}

/** @return array{open: int, done: int} */
function stepLists(User $who): array
{
    $page = stepSends($who, 'GET', '/approvals')->assertOk()->viewData('page');

    return ['open' => count($page['props']['open']), 'done' => count($page['props']['done'])];
}

function stepSaid(): array
{
    return IssueComment::query()->orderBy('id')->pluck('body')->all();
}

it('asks one step after the other, and only the people whose turn it is', function () {
    stepRule([stepOf('Network', [$this->emir->id, $this->tarik->id]), stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    expect(stepLists($this->emir))->toBe(['open' => 1, 'done' => 0])->and(stepLists($this->tarik)['open'])->toBe(1)->and(stepLists($this->amra))->toBe(['open' => 0, 'done' => 0]);
    Notification::assertNotSentTo($this->amra, ApprovalNotice::class);
    $id = Approval::query()->sole()->id;
    // Whose turn it is not learns nothing, not even that there is something.
    stepSends($this->amra, 'GET', "/approvals/{$id}")->assertNotFound();
    stepAnswer($this->amra, true)->assertNotFound();

    stepAnswer($this->emir, true, 'Fine')->assertSessionHasNoErrors();
    expect(stepLists($this->tarik))->toBe(['open' => 0, 'done' => 1])->and(stepLists($this->amra)['open'])->toBe(1)->and(stepSaid())->toBe([])
        ->and(Run::query()->sole()->status)->toBe('waiting');
    Notification::assertSentToTimes($this->amra, ApprovalNotice::class, 1);
    stepSends($this->amra, 'GET', "/approvals/{$id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('AutomationPro::Approval', false)
        ->where('approval.steps.0.name', 'Network')->where('approval.steps.0.state', 'done')->has('approval.steps.0.people', 1)->where('approval.steps.0.people.0.name', 'Emir')->where('approval.steps.0.people.0.comment', 'Fine')
        ->where('approval.steps.1.state', 'now')->where('approval.steps.1.people.0.name', 'Amra')->where('approval.step', 2)->etc());
    stepAnswer($this->tarik, true)->assertSessionHasErrors('approval');
    stepAnswer($this->amra, true)->assertSessionHasNoErrors();
    expect(stepSaid())->toBe(['Yes'])->and(Approval::query()->sole()->status)->toBe('approved')->and(Run::query()->sole()->status)->toBe('done');
    $vote = Vote::query()->where('user_id', $this->emir->id)->sole();
    expect($vote->shown_hash)->toBe(Approval::query()->sole()->shown())->and($vote->decided_at)->not->toBeNull();
});

it('asks side by side and waits for all of them, in any order', function (array $order) {
    stepRule([stepOf('Both', [$this->emir->id, $this->tarik->id], 'all'), stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    stepAnswer($this->{$order[0]}, true)->assertSessionHasNoErrors();
    expect(Approval::query()->sole()->position)->toBe(1);
    stepAnswer($this->{$order[1]}, true)->assertSessionHasNoErrors();
    expect(Approval::query()->sole()->position)->toBe(2);
})->with(['Emir first' => [['emir', 'tarik']], 'Tarik first' => [['tarik', 'emir']]]);

it('ends with a no, asks nobody after it, and shows the reason to who set it off', function () {
    stepRule([stepOf('Network', [$this->emir->id]), stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    stepAnswer($this->emir, false)->assertSessionHasErrors('comment');
    stepAnswer($this->emir, false, 'Too early')->assertSessionHasNoErrors();
    expect(stepSaid())->toBe(['No'])->and(stepLists($this->amra))->toBe(['open' => 0, 'done' => 0]);
    Notification::assertNotSentTo($this->amra, ApprovalNotice::class);
    stepSends($this->lena, 'GET', '/approvals/'.Approval::query()->sole()->id)->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('approval.steps.0.state', 'refused')->where('approval.steps.0.people.0.comment', 'Too early')->where('approval.steps.1.state', 'later')->where('approval.seen', null)->etc());
    stepSends($this->lena, 'GET', '/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('asked', 1)->etc());
});

it('counts silence as no when the time of the step is over, and names nobody as slow', function () {
    stepRule([stepOf('Network', [$this->emir->id], 'one', '1'), stepOf('Owner', [$this->amra->id, $this->tarik->id], 'all', '3')]);
    stepTask('News');
    stepAnswer($this->emir, true)->assertSessionHasNoErrors();
    $approval = Approval::query()->sole();
    // The clock of a step begins with the step, on Friday at 15:00.
    expect($approval->due_at->toIso8601ZuluString())->toBe('2027-03-08T14:00:00Z')->and(Run::query()->sole()->resume_at->toIso8601ZuluString())->toBe('2027-03-08T14:00:00Z');
    $this->travelTo('2027-03-07 14:00:00');
    stepWork(true);
    expect(stepSaid())->toBe([]);
    $this->travelTo('2027-03-08 14:00:30');
    stepWork(true);
    stepWork(true);
    expect(stepSaid())->toBe(['No'])->and($approval->refresh()->status)->toBe('expired');
    stepSends($this->lena, 'GET', "/approvals/{$approval->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('approval.status', 'expired')->where('approval.steps.1.state', 'over')->has('approval.steps.1.people', 0)->has('approval.votes', 1)->etc());
    stepAnswer($this->amra, true)->assertSessionHasErrors('approval');
});

it('does not wait for somebody who left, and stops when nobody is left', function () {
    stepRule([stepOf('Both', [$this->emir->id, $this->tarik->id], 'all'), stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    stepAnswer($this->emir, true)->assertSessionHasNoErrors();
    $leave = function (User $user): void {
        $user->forceFill(['deactivated_at' => now()])->save();
        Event::dispatch(new PersonLeft($user, $this->selma));
        stepWork();
    };
    $leave($this->tarik);
    expect(Approval::query()->sole()->position)->toBe(2);
    $leave($this->amra);
    expect(Approval::query()->sole()->status)->toBe('stopped')->and(Run::query()->sole()->status)->toBe('failed')->and(stepSaid())->toBe([]);
    Notification::assertSentTo($this->selma, RuleNotice::class);
});

it('begins anew when what would be sent was changed, and tells who answered why', function () {
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => 'About {{task.title}}']];
    stepRule([stepOf('Network', [$this->emir->id]), stepOf('Owner', [$this->amra->id])], [$mail], 'Send it?');
    $issue = stepTask('Old words');
    stepAnswer($this->emir, true)->assertSessionHasNoErrors();
    $old = Approval::query()->sole();
    expect($old->detail)->toContain('About Old words');
    app(Issues::class)->change($issue->id, ['title' => 'New words'], null, null, $this->selma);
    // Also before the queue was at it: the answer itself looks.
    stepSends($this->amra, 'POST', "/approvals/{$old->id}", ['approved' => true, 'seen' => $old->seen()])->assertSessionHasErrors('approval');
    stepWork();
    $new = Approval::query()->sole();
    expect($new->attempt)->toBe(2)->and($new->position)->toBe(1)->and($new->status)->toBe('open')->and($new->detail)->toContain('About New words')
        ->and(stepLists($this->emir)['open'])->toBe(1)->and(stepLists($this->amra)['open'])->toBe(0);
    $told = fn (User $u): int => Notification::sent($u, ApprovalNotice::class, fn (ApprovalNotice $n): bool => $n->message() === 'automation_pro:notice.anew')->count();
    expect($told($this->emir))->toBe(1)->and($told($this->amra))->toBe(1);
    stepAnswer($this->emir, true, seen: $old->seen())->assertSessionHasErrors('approval');
    stepAnswer($this->emir, true, seen: $new->seen())->assertSessionHasNoErrors();
    stepAnswer($this->amra, true)->assertSessionHasNoErrors();
    Notification::assertSentOnDemand(StepMail::class, fn (StepMail $m): bool => str_contains(serialize($m), 'About New words') && ! str_contains(serialize($m), 'Old words'));
});

it('begins anew by itself when the task is changed, and not for a change that is not sent', function () {
    $mail = ['do' => 'automation_pro.mail', 'settings' => ['to' => 'customer@example.test', 'subject' => 'News', 'text' => 'About {{task.title}}']];
    stepRule([stepOf('Network', [$this->emir->id]), stepOf('Owner', [$this->amra->id])], [$mail], 'Send it?');
    $issue = stepTask('Old words');
    app(Issues::class)->change($issue->id, ['description' => 'Not in the mail'], null, null, $this->selma);
    stepWork();
    expect(Approval::query()->sole()->attempt)->toBe(1);
    app(Issues::class)->change($issue->id, ['title' => 'New words'], null, null, $this->selma);
    stepWork();
    expect(Approval::query()->sole()->attempt)->toBe(2);
});

it('asks nobody to approve their own request', function () {
    $rule = stepRule([stepOf('Network', [$this->emir->id, $this->tarik->id]), stepOf('Owner', [$this->amra->id])]);
    stepTask('News', $this->emir);
    expect(Vote::query()->pluck('user_id')->all())->toBe([$this->tarik->id]);
    stepAnswer($this->emir, true)->assertNotFound();
    // Nobody else in a step: said at once, before anybody has worked.
    stepTask('Other', $this->amra);
    expect(Approval::query()->count())->toBe(1)->and(Run::query()->where('automation_rule_id', $rule->id)->latest('id')->firstOrFail()->status)->toBe('failed');
});

it('says on the task only that it waits, and the way to it only to who is part of it', function () {
    stepRule([stepOf('Network', [$this->emir->id]), stepOf('Owner', [$this->amra->id])]);
    $issue = stepTask('News');
    $id = Approval::query()->sole()->id;
    stepSends($this->tarik, 'GET', "/tasks/{$issue->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('approval', ['url' => null])->etc());
    stepSends($this->emir, 'GET', "/tasks/{$issue->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('approval', ['url' => "/approvals/{$id}"])->etc());
    stepSends($this->tarik, 'GET', "/approvals/{$id}")->assertNotFound();
    stepAnswer($this->emir, false, 'No');
    stepSends($this->emir, 'GET', "/tasks/{$issue->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('approval', null)->etc());
});

it('keeps the one round of a rule from before, with the same people', function () {
    $rule = stepRule([stepOf('', [$this->emir->id, $this->lena->id])]);
    // As it was saved before there were steps.
    $version = RuleVersion::query()->where('automation_rule_id', $rule->id)->sole();
    $content = $version->content;
    unset($content['steps'][0]['settings']['more'], $content['steps'][0]['settings']['step']);
    DB::table($version->getTable())->where('id', $version->id)->update(['content' => json_encode($content)]);
    stepTask('News');
    expect(Vote::query()->orderBy('user_id')->pluck('user_id')->all())->toBe(collect([$this->emir->id, $this->lena->id])->sort()->values()->all());
    stepAnswer($this->emir, true)->assertSessionHasNoErrors();
    expect(stepSaid())->toBe(['Yes']);
});

it('takes five steps at most and names the one that is wrong', function () {
    $send = fn (array $more): TestResponse => stepSends($this->selma, 'POST', '/automation', ['name' => 'Long', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation_pro.approve', 'settings' => [...stepOf('', [$this->emir->id]), 'subject' => 'Send?', 'more' => $more, 'then' => [], 'else' => []]]]]);
    $send(array_fill(0, 5, stepOf('', [$this->amra->id])))->assertSessionHasErrors('steps.0.settings.more');
    $send([stepOf('', [$this->amra->id]), stepOf('', [])])->assertSessionHasErrors('steps.0.settings.more.1.who');
});

it('reads and answers by the API, step by step, but not for a connected app', function () {
    stepRule([stepOf('Network', [$this->emir->id]), stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    $id = Approval::query()->sole()->id;
    app(RoleManager::class)->grant(Role::query()->where('key', 'sees')->firstOrFail(), ['core.api_tokens.manage']);
    $call = function (User $user, string $method, array $data = [], ?string $app = null) use ($id): TestResponse {
        auth()->forgetGuards();
        app()->forgetScopedInstances();
        $made = $user->createToken('t', ['automation_pro:read', 'automation_pro:write'], now()->addDay());
        $app === null || ApiToken::query()->whereKey($made->accessToken->getKey())->update(['app_id' => $app]);

        return $this->flushSession()->withToken($made->plainTextToken)->json($method, "/api/v1/approvals/{$id}", $data);
    };
    $seen = $call($this->emir, 'GET')->assertOk()->assertJsonPath('steps.0.state', 'now')->json('seen');
    $call($this->emir, 'POST', ['approved' => true, 'seen' => '1-2-x'])->assertUnprocessable();
    // Nobody answers what they did not read, neither a program nor a form (L6).
    $call($this->emir, 'POST', ['approved' => true])->assertUnprocessable()->assertJsonValidationErrorFor('seen');
    stepSends($this->emir, 'POST', "/approvals/{$id}", ['approved' => true])->assertSessionHasErrors('seen');
    $call($this->emir, 'POST', ['approved' => true, 'seen' => $seen], '01JD8QA2H6W4C8E0G2J4L6N8Q0')->assertForbidden();
    $call($this->tarik, 'GET')->assertNotFound();
    expect(Approval::query()->sole()->position)->toBe(1);
    $call($this->emir, 'POST', ['approved' => true, 'seen' => $seen])->assertOk();
    expect(Approval::query()->sole()->position)->toBe(2);
});

it('knows nothing of an approval of another company', function () {
    stepRule([stepOf('Network', [$this->emir->id]), stepOf('Owner', [$this->amra->id])]);
    $issue = stepTask('News');
    $approval = Approval::query()->sole();
    app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($approval, $issue): void {
        $all = app(Approvals::class);
        $all->changed('work', $issue->id);
        $all->left($this->emir);
        expect($all->waiting('work', $issue->id, $this->emir))->toBeNull()->and(fn () => $all->find($approval->id, $this->emir))->toThrow(NotFoundHttpException::class);
    });
    expect($approval->refresh()->status)->toBe('open');
});

/* S-2001: a deputy answers for who is away. */

function stepAway(User $away, User $deputy, string $from = '2027-03-08', string $to = '2027-03-19'): void
{
    AbsenceRequest::query()->create(['user_id' => $away->id, 'type' => 'vacation', 'start_date' => $from, 'end_date' => $to, 'half_start' => false, 'half_end' => false, 'halves' => 20, 'status' => 'approved', 'deputy_id' => $deputy->id]);
}

function stepDeputies(bool $on = true): void
{
    app(TenantModules::class)->enable('absences');
    app()->forgetScopedInstances();
    app(Settings::class)->save('absences', ['deputies_decide' => $on], test()->selma, only: true);
    app()->forgetScopedInstances();
}

it('lets a deputy answer while somebody is away, and keeps both names (S-2001)', function () {
    stepDeputies();
    stepAway($this->amra, $this->emir);
    stepRule([stepOf('Owner', [$this->amra->id], days: '14'), stepOf('Last', [$this->tarik->id])]);
    stepTask('News');
    $id = Approval::query()->sole()->id;
    // Not before the absence begins.
    expect(stepLists($this->emir)['open'])->toBe(0);
    stepAnswer($this->emir, true)->assertNotFound();
    stepSends($this->emir, 'GET', "/approvals/{$id}")->assertNotFound();

    $this->travelTo('2027-03-10 08:00:00');
    stepSends($this->emir, 'GET', '/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('open', 1)->where('open.0.for', 'Amra')->etc());
    stepAnswer($this->emir, true, 'Fine')->assertSessionHasNoErrors();
    $vote = Vote::query()->where('user_id', $this->amra->id)->sole();
    expect($vote->approved)->toBeTrue()->and($vote->decided_by)->toBe($this->emir->id)->and(Approval::query()->sole()->position)->toBe(2);
    stepSends($this->emir, 'GET', "/approvals/{$id}")->assertInertia(fn (AssertableInertia $p) => $p->where('approval.steps.0.people.0.name', 'Amra')->where('approval.steps.0.people.0.by', 'Emir')->etc());
    // Amra comes too late, and is told so.
    stepAnswer($this->amra, true)->assertSessionHasErrors('approval');
    expect(AuditEntry::query()->where('action', 'automation_pro.approved')->sole()->context)->toContain($this->amra->id);
});

it('ends the right of a deputy with the absence, also for a page left open (S-2001)', function () {
    stepDeputies();
    stepAway($this->amra, $this->emir);
    stepRule([stepOf('Owner', [$this->amra->id], days: '30')]);
    stepTask('News');
    $this->travelTo('2027-03-19 08:00:00');
    expect(stepLists($this->emir)['open'])->toBe(1);
    $this->travelTo('2027-03-20 08:00:00');
    stepAnswer($this->emir, true, seen: Approval::query()->sole()->seen())->assertNotFound();
    expect(Vote::query()->sole()->approved)->toBeNull();
});

it('never lets a deputy answer about their own request, and tells the owner of the rule (S-2001)', function () {
    stepDeputies();
    stepAway($this->amra, $this->emir, '2027-03-01');
    stepRule([stepOf('Owner', [$this->amra->id])]);
    stepTask('News', $this->emir);
    expect(stepLists($this->emir)['open'])->toBe(0);
    stepAnswer($this->emir, true)->assertNotFound();
    Notification::assertSentTo($this->selma, ApprovalNotice::class, fn (ApprovalNotice $n): bool => $n->message() === 'automation_pro:notice.away' && $n->arguments()['name'] === 'Amra');
    // The one who wrote the rule cannot either.
    stepAway($this->tarik, $this->selma, '2027-03-01');
    stepRule([stepOf('Owner', [$this->tarik->id])], subject: 'Second?');
    stepTask('More');
    stepSends($this->selma, 'POST', '/approvals/'.Approval::query()->where('subject', 'Second?')->sole()->id, ['approved' => true, 'seen' => Approval::query()->where('subject', 'Second?')->sole()->seen()])->assertNotFound();
});

it('gives one person one voice (S-2001)', function () {
    stepDeputies();
    stepAway($this->amra, $this->emir, '2027-03-01');
    stepRule([stepOf('Both', [$this->amra->id, $this->emir->id], 'all'), stepOf('Last', [$this->amra->id])]);
    stepTask('News');
    stepAnswer($this->emir, true)->assertSessionHasNoErrors();
    expect(Approval::query()->sole()->position)->toBe(1)->and(stepLists($this->emir)['open'])->toBe(0);
    stepAnswer($this->emir, true)->assertSessionHasErrors('approval');
    stepAnswer($this->amra, true)->assertSessionHasNoErrors();
    // Also in a later step: who spoke already is not a second person.
    expect(Approval::query()->sole()->position)->toBe(2)->and(stepLists($this->emir)['open'])->toBe(0);
});

it('asks for a second factor first where the role of who is away needs one (S-2001)', function () {
    stepDeputies();
    Role::query()->where('key', 'sees')->update(['requires_two_factor' => true]);
    $this->emir->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    // Only the role of Amra asks for it.
    $plain = Role::query()->create(['key' => 'plain', 'name' => 'Plain'])->refresh();
    app(RoleManager::class)->grant($plain, ['work.view']);
    DB::table('user_roles')->where('user_id', $this->emir->id)->update(['role_id' => $plain->id]);
    stepAway($this->amra, $this->emir, '2027-03-01');
    stepRule([stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    stepSends($this->emir->refresh(), 'GET', '/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('open', 0)->where('secondFactor', ['Amra'])->etc());
    stepAnswer($this->emir, true)->assertNotFound();
});

it('shows a deputy nothing where the company does not want it (S-2001)', function () {
    stepDeputies(false);
    stepAway($this->amra, $this->emir, '2027-03-01');
    stepRule([stepOf('Owner', [$this->amra->id])]);
    stepTask('News');
    expect(stepLists($this->emir)['open'])->toBe(0);
    stepAnswer($this->emir, true)->assertNotFound();
});

it('never lets a deputy answer who is named in a step of their own, and tells the owner of the rule', function () {
    stepDeputies();
    stepAway($this->amra, $this->emir, '2027-03-01');
    stepRule([stepOf('First', [$this->amra->id]), stepOf('Last', [$this->emir->id])]);
    stepTask('News');
    expect(stepLists($this->emir)['open'])->toBe(0);
    stepAnswer($this->emir, true)->assertNotFound();
    expect(Approval::query()->sole()->position)->toBe(1);
    Notification::assertSentTo($this->selma, ApprovalNotice::class, fn (ApprovalNotice $n): bool => $n->message() === 'automation_pro:notice.away' && $n->arguments()['name'] === 'Amra');
});

it('shows who only set the rule off the outcome and the reason, never what goes out', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'sees')->firstOrFail(), ['core.api_tokens.manage']);
    stepRule([stepOf('Owner', [$this->amra->id])], [['do' => 'automation_pro.mail', 'settings' => ['to' => 'client@example.com', 'subject' => 'News', 'text' => 'We charge 4,711.00 EUR']]]);
    stepTask('News', $this->lena);
    $approval = Approval::query()->sole();
    $detail = fn (User $who, string $path, string $at): mixed => data_get(stepSends($who, 'GET', $path)->assertOk()->viewData('page')['props'], $at);
    $page = "/approvals/{$approval->id}";
    expect($detail($this->amra, $page, 'approval.detail'))->toContain('4,711.00')->and($detail($this->selma, $page, 'approval.detail'))->toContain('4,711.00')->and($detail($this->lena, $page, 'approval.detail'))->toBeNull();
    stepAnswer($this->amra, false, 'Too much')->assertSessionHasNoErrors();
    $list = stepSends($this->lena, 'GET', '/approvals')->assertOk()->viewData('page')['props'];
    $token = $this->lena->createToken('t', ['automation_pro:read'], now()->addDay())->plainTextToken;
    auth()->forgetGuards();
    app()->forgetScopedInstances();
    $api = $this->flushSession()->withToken($token)->getJson("/api/v1/approvals/{$approval->id}")->assertOk()->assertJsonPath('detail', null)->getContent();
    expect(json_encode($list))->not->toContain('4,711.00')->and($api)->not->toContain('4,711.00')->toContain('Too much');
});

it('stops an approval that would begin for the eleventh time', function () {
    stepRule([stepOf('First', [$this->amra->id]), stepOf('Last', [$this->tarik->id])], [['do' => 'automation_pro.mail', 'settings' => ['to' => 'client@example.com', 'subject' => 'News', 'text' => 'About {{task.title}}']]]);
    $issue = stepTask('News');
    for ($i = 1; $i < 10; $i++) {
        app()->forgetScopedInstances();
        app(Issues::class)->change($issue->id, ['title' => "News {$i}"], null, null, $this->lena);
        stepWork();
    }
    expect(Approval::query()->sole()->attempt)->toBe(10)->and(Approval::query()->sole()->status)->toBe('open');
    app()->forgetScopedInstances();
    app(Issues::class)->change($issue->id, ['title' => 'News again'], null, null, $this->lena);
    stepWork();
    expect(Approval::query()->sole()->only(['status', 'why', 'attempt']))->toEqual(['status' => 'stopped', 'why' => 'often', 'attempt' => 10]);
    Notification::assertSentOnDemandTimes(StepMail::class, 0);
});
