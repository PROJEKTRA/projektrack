<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Ai\Answer;
use App\Ai\Gateway;
use App\Api\ApiTokens;
use App\Auth\AuthenticateUser;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Integrations\OauthApps;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseSeats;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use App\Users\People;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\AutomationPro\Domain\Account;
use Modules\AutomationPro\Domain\Accounts;
use Modules\AutomationPro\Domain\Approval;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Rates\Domain\JobRole;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * S-2006: a rule of the company runs as an account that belongs to nobody.
 */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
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
    // Everybody may see tasks and rules; only the desk may change tasks, and only Lena may use accounts besides the administrator.
    $this->desk = deskRole('desk', ['work.view', 'work.edit', 'work.assign', 'work.comment', 'work.transition']);
    $this->maker = deskRole('maker', ['work.view', 'work.create', 'automation.view', 'automation.manage', 'automation.run_manual', 'automation.logs.view']);
    $this->lender = deskRole('lender', ['work.view', 'automation.view', 'automation.manage', 'automation_pro.service_actor.manage']);
    $this->selma = accountDesk('Selma', Role::query()->where('key', 'admin')->firstOrFail());
    $this->amra = accountDesk('Amra', Role::query()->where('key', 'admin')->firstOrFail());
    $this->emir = accountDesk('Emir', $this->maker);
    $this->lena = accountDesk('Lena', $this->lender);
});

/** @param list<string> $rights */
function deskRole(string $key, array $rights): Role
{
    $role = Role::query()->create(['key' => $key, 'name' => ucfirst($key)])->refresh();
    app(RoleManager::class)->grant($role, $rights);

    return $role;
}

function accountDesk(string $name, Role $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, $role);
    app()->forgetScopedInstances();

    return $user;
}

/** @param array<string, mixed> $data */
function deskSends(User $as, string $method, string $path, array $data = []): TestResponse
{
    app()->forgetScopedInstances();

    return test()->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($as)->call($method, $path, $data);
}

/** @param list<Role>|null $roles */
function deskAccount(?array $roles = null, string $name = 'Service desk'): User
{
    deskSends(test()->selma, 'POST', '/automation/accounts', ['name' => $name, 'roles' => array_map(fn (Role $r): string => $r->id, $roles ?? [test()->desk])])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();

    return User::query()->where('name', $name)->sole();
}

/** @param list<array{do: string, settings: array<string, mixed>}> $steps */
function accountRule(array $steps, array $more = [], ?User $by = null): Rule
{
    deskSends($by ?? test()->selma, 'POST', '/automation', ['name' => 'Support', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps, ...$more])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->sole();
    deskSends($by ?? test()->selma, 'PUT', "/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

function deskLends(Rule $rule, ?User $account, ?User $by = null): TestResponse
{
    return deskSends($by ?? test()->selma, 'PUT', "/automation/{$rule->id}/runs-as", ['runs_as' => $account?->id, 'version' => app(Rules::class)->version($rule->refresh())->version_no]);
}

function deskTask(string $title = 'Printer', ?User $by = null): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $issue = app(Issues::class)->create(test()->project->id, ['title' => $title, 'issue_type_id' => $type], [], $by ?? test()->amra);
    deskWorks();

    return $issue->refresh();
}

function deskWorks(): void
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
}

$raise = [['do' => 'work.edit', 'settings' => ['priority' => 'high', 'due_in' => '', 'add_labels' => '', 'remove_labels' => '']]];

it('has nothing to sign in with, and could not use it', function () {
    $account = deskAccount();
    expect($account->user_type)->toBe(UserType::Service)->and($account->two_factor_secret)->toBeNull()->and($account->email)->toEndWith('.invalid')->and($account->routeNotificationForMail())->toBeNull();
    $made = AuditEntry::query()->where('action', 'automation_pro.account_created')->sole();
    expect($made->actor_id)->toBe($this->selma->id)->and($made->contextData()['roles'] ?? null)->toEqual(['desk']);

    // Even with a password, a link or a token somebody slipped in, it stays outside.
    $account->forceFill(['password' => Hash::make('Synthetic-Pass-2027')])->save();
    expect(app(AuthenticateUser::class)(Request::create('/login', 'POST', ['email' => $account->email, 'password' => 'Synthetic-Pass-2027'])))->toBeNull();
    Password::broker()->sendResetLink(['email' => $account->email]);
    Notification::assertNothingSentTo($account);
    app(RoleManager::class)->grant($this->desk, ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $asks = function (User $as): TestResponse {
        $secret = app(ApiTokens::class)->create($as, 't', ['work:read'])['secret'];
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();

        return $this->flushSession()->withToken($secret)->getJson('/api/v1/tasks');
    };
    $asks(accountDesk('Tarik', $this->desk))->assertOk();
    $asks($account)->assertUnauthorized();
});

it('is no person: not in the lists, not to be changed there, and it costs no license', function () {
    $full = app(LicenseSeats::class)->used(UserType::Full);
    $free = app(PlanLimit::class)->missing(0, 1);
    $account = deskAccount();
    expect(app(LicenseSeats::class)->used(UserType::Full))->toBe($full)
        ->and(app(PlanLimit::class)->missing(0, 1))->toBe($free)
        ->and(array_map(fn (User $u): string => $u->name, app(People::class)->page('')->items()))->not->toContain('Service desk');
    deskSends($this->selma, 'PUT', "/admin/users/{$account->id}", ['roles' => [$this->maker->id]])->assertNotFound();
    deskSends($this->selma, 'POST', "/admin/users/{$account->id}/deactivate")->assertNotFound();
    deskSends($this->selma, 'GET', "/admin/users/{$account->id}/data")->assertNotFound();
    // Nobody can name it where people are chosen: in a rule, or as a member of a project.
    $people = json_encode($this->flushSession()->actingAs($this->selma)->getJson('/automation/choices')->assertOk()->json());
    expect($people)->toContain('Amra')->not->toContain('Service desk');
});

it('gets no role in a project by its id either, and the API of people does not know it', function () {
    $account = deskAccount();
    $role = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    $member = ['user_id' => $account->id, 'project_role_id' => $role->id];
    deskSends($this->selma, 'POST', "/projects/{$this->project->id}/members", $member)->assertNotFound();
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->flushSession();
    Sanctum::actingAs($this->selma->fresh(), ['*']);
    $this->postJson("/api/v1/projects/{$this->project->id}/members", $member)->assertNotFound();
    $this->getJson("/api/v1/users/{$account->id}")->assertNotFound();
    $this->putJson("/api/v1/users/{$account->id}", ['roles' => [$this->maker->id]])->assertNotFound();
    expect(ProjectMember::query()->where('user_id', $account->id)->exists())->toBeFalse()->and($account->refresh()->user_type)->toBe(UserType::Service);
});

it('gives an account only roles the maker could hand out', function () {
    $give = fn (User $as, array $roles, string $name = 'Bot') => deskSends($as, 'POST', '/automation/accounts', ['name' => $name, 'roles' => array_map(fn (Role $r): string => $r->id, $roles)]);
    $give($this->emir, [$this->maker])->assertForbidden();
    $give($this->lena, [$this->desk])->assertForbidden();
    $give($this->selma, [Role::query()->where('key', 'admin')->firstOrFail()])->assertForbidden();
    expect(Account::query()->count())->toBe(0)->and(User::query()->where('user_type', 'service')->count())->toBe(0);

    // One with less than Lena has is hers to make; one that has more is not hers to change.
    $little = deskRole('little', ['work.view']);
    $give($this->lena, [$little], 'Reader')->assertSessionHasNoErrors();
    $desk = deskAccount();
    deskSends($this->lena, 'PUT', "/automation/accounts/{$desk->id}", ['name' => 'Mine', 'roles' => [$little->id]])->assertForbidden();
    deskSends($this->lena, 'DELETE', "/automation/accounts/{$desk->id}")->assertForbidden();
    expect($desk->refresh()->name)->toBe('Service desk')->and(app(Permissions::class)->roleIdsOf($desk))->toBe([$this->desk->id]);
    $reader = User::query()->where('name', 'Reader')->sole();
    deskSends($this->selma, 'PUT', "/automation/accounts/{$reader->id}", ['name' => 'Reads', 'roles' => [$little->id, $this->desk->id]])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(Permissions::class)->allows($reader->refresh(), 'work.edit'))->toBeTrue()->and($reader->name)->toBe('Reads')->and($reader->user_type)->toBe(UserType::Service);
});

it('makes five at most', function () {
    foreach (range(1, Accounts::MAX) as $n) {
        deskAccount(name: "Bot {$n}");
    }
    deskSends($this->selma, 'POST', '/automation/accounts', ['name' => 'One more', 'roles' => [$this->desk->id]])->assertSessionHasErrors('name');
    deskSends($this->selma, 'DELETE', '/automation/accounts/'.User::query()->where('name', 'Bot 1')->sole()->id)->assertSessionHasNoErrors();
    deskAccount(name: 'One more');
    expect(Account::query()->count())->toBe(Accounts::MAX);
});

it('writes the account and the rule into the history', function () use ($raise) {
    $account = deskAccount();
    $rule = accountRule($raise);
    deskLends($rule, $account)->assertSessionHasNoErrors();
    $issue = deskTask();
    expect($issue->priority)->toBe('high')->and(Run::query()->sole()->status)->toBe('done');
    $event = IssueEvent::query()->where('issue_id', $issue->id)->where('field', 'priority')->sole();
    expect($event->actor_id)->toBe($account->id)->and($event->rule)->toBe('Support');
    $audit = AuditEntry::query()->where('action', 'automation.rule_runs_as')->sole();
    expect($audit->actor_id)->toBe($this->selma->id)->and($audit->contextData()['account'] ?? null)->toBe($account->id);
});

it('goes on when the person who set it up leaves', function () use ($raise) {
    $rule = accountRule($raise);
    deskLends($rule, deskAccount());
    $this->selma->forceFill(['deactivated_at' => now()])->save();
    expect(deskTask()->priority)->toBe('high')->and($rule->refresh()->paused)->toBeNull();
});

it('lets nobody use an account that may do more than they may', function () use ($raise) {
    $account = deskAccount();
    $mine = accountRule([['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'New']]], by: $this->emir);
    // Emir has no right to use accounts, Lena has it but may not change tasks.
    deskLends($mine, $account, $this->emir)->assertForbidden();
    deskLends($mine, $account, $this->lena)->assertForbidden();
    expect($mine->refresh()->runs_as_id)->toBeNull();
    deskSends($this->selma, 'DELETE', "/automation/{$mine->id}");

    $rule = accountRule($raise);
    deskLends($rule, $account)->assertSessionHasNoErrors();
    $change = ['name' => 'Taken over', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'version' => 1, 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'More']]]];
    foreach ([$this->emir, $this->lena] as $who) {
        deskSends($who, 'PUT', "/automation/{$rule->id}", $change)->assertForbidden();
        deskSends($who, 'PUT', "/automation/{$rule->id}/switch", ['enabled' => true])->assertForbidden();
        deskSends($who, 'PUT', "/automation/{$rule->id}/runs-as", ['runs_as' => null, 'version' => 1])->assertForbidden();
        deskSends($who, 'DELETE', "/automation/{$rule->id}")->assertForbidden();
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();
        $this->flushSession();
        app(RoleManager::class)->grant($who === $this->emir ? $this->maker : $this->lender, ['core.api_tokens.manage']);
        app()->forgetScopedInstances();
        Sanctum::actingAs($who->fresh(), ['automation:write']);
        $this->putJson("/api/v1/automation/{$rule->id}", $change)->assertForbidden();
        $this->putJson("/api/v1/automation/{$rule->id}/switch", ['enabled' => true])->assertForbidden();
        $this->putJson("/api/v1/automation/{$rule->id}/runs-as", ['runs_as' => null, 'version' => 1])->assertForbidden();
        app('auth')->forgetGuards();
    }
    expect($rule->refresh()->only(['name', 'runs_as_id', 'owner_id']))->toBe(['name' => 'Support', 'runs_as_id' => $account->id, 'owner_id' => $this->selma->id]);
    // Stopping it is always possible for who manages rules.
    deskSends($this->emir, 'PUT', "/automation/{$rule->id}/switch", ['enabled' => false])->assertSessionHasNoErrors();
    expect($rule->refresh()->enabled)->toBeFalse();
});

it('keeps the account when somebody with all its rights changes the rule', function () use ($raise) {
    $account = deskAccount();
    $rule = accountRule($raise);
    deskLends($rule, $account);
    deskSends($this->amra, 'PUT', "/automation/{$rule->id}", ['name' => 'Better', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'version' => 1, 'steps' => $raise])->assertSessionHasNoErrors();
    expect($rule->refresh()->runs_as_id)->toBe($account->id)->and($rule->name)->toBe('Better');
    // It is there for the company only: a project has its own people.
    deskSends($this->amra, 'PUT', "/automation/{$rule->id}", ['name' => 'Better', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'version' => 2, 'steps' => $raise])->assertSessionHasErrors('project_id');
    deskLends($rule, null)->assertSessionHasNoErrors();
    deskSends($this->amra, 'PUT', "/automation/{$rule->id}", ['name' => 'Better', 'project_id' => $this->project->id, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'version' => 2, 'steps' => $raise])->assertSessionHasNoErrors();
    deskLends($rule, $account)->assertSessionHasErrors('runs_as');
});

it('tells the administrators when the account may not do a step', function () use ($raise) {
    $rule = accountRule($raise);
    deskLends($rule, deskAccount());
    app(RoleManager::class)->revokePermissions($this->desk, ['work.edit']);
    app()->forgetScopedInstances();
    expect(deskTask()->priority)->not->toBe('high');
    $run = Run::query()->sole();
    expect($run->status)->toBe('failed')->and($run->log[0]['what'])->toBe(__('automation:run.right', [], 'bs'));
    Notification::assertSentTo([$this->selma, $this->amra], RuleNotice::class);
    Notification::assertNothingSentTo($this->emir);
});

it('keeps the steps closed while the account cannot be used', function () use ($raise) {
    $account = deskAccount();
    $rule = accountRule($raise);
    deskLends($rule, $account);
    app(TenantModules::class)->disable('automation_pro');
    app()->forgetScopedInstances();
    expect(deskTask()->priority)->not->toBe('high')->and($rule->refresh()->paused)->toBe('account');
    Notification::assertSentTo([$this->selma, $this->amra], RuleNotice::class);

    // What Emir wrote now would run with the rights of the account when the module comes back.
    deskSends($this->emir, 'PUT', "/automation/{$rule->id}", ['name' => 'Waiting', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'version' => 1, 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'x']]]])->assertForbidden();
    deskSends($this->emir, 'PUT', "/automation/{$rule->id}/switch", ['enabled' => true])->assertForbidden();
    deskSends($this->amra, 'GET', "/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('canWrite', false)->where('canTakeBack', true)->where('accounts', []));

    // Given to a person it runs again, with the rights of that person.
    deskLends($rule, null, $this->amra)->assertSessionHasNoErrors();
    expect($rule->refresh()->only(['runs_as_id', 'owner_id', 'paused']))->toBe(['runs_as_id' => null, 'owner_id' => $this->amra->id, 'paused' => null])->and(deskTask('Scanner')->priority)->toBe('high');
});

it('stands still without a license for business, says why, and can be given to a person', function () use ($raise) {
    $rule = accountRule($raise);
    deskLends($rule, deskAccount());
    DB::table('instance_licenses')->update(['is_active' => false]);
    app()->forgetInstance(InstanceLicense::class);
    app()->forgetScopedInstances();
    expect(deskTask()->priority)->not->toBe('high')->and($rule->refresh()->paused)->toBe('account');
    deskSends($this->amra, 'GET', "/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('canTakeBack', true)->where('accounts', []));
    deskLends($rule, null, $this->amra)->assertSessionHasNoErrors();
    expect($rule->refresh()->only(['runs_as_id', 'paused']))->toBe(['runs_as_id' => null, 'paused' => null])->and(deskTask('Scanner')->priority)->toBe('high');
});

it('stands still when the account is deleted, and the name stays in the history', function () use ($raise) {
    $account = deskAccount();
    $rule = accountRule($raise);
    deskLends($rule, $account);
    $first = deskTask();
    deskSends($this->selma, 'DELETE', "/automation/accounts/{$account->id}")->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(deskTask('Scanner')->priority)->not->toBe('high')->and($rule->refresh()->paused)->toBe('account')->and(app(Permissions::class)->roleIdsOf($account))->toBe([]);
    $this->flushSession()->actingAs($this->amra)->get("/tasks/{$first->id}")->assertOk()->assertSee('Service desk');
});

it('is asked for nothing', function () {
    // Amra makes the task, so somebody else is asked (S-1909).
    $ask = [['do' => 'automation_pro.approve', 'settings' => ['subject' => 'Go?', 'who' => ['owner', $this->selma->id], 'mode' => 'all', 'days' => '2', 'then' => [], 'else' => []]]];
    $rule = accountRule($ask);
    deskLends($rule, deskAccount());
    deskTask();
    expect(Approval::query()->sole()->votes()->pluck('user_id')->all())->toBe([$this->selma->id]);
});

it('goes by the clock without a right to make rules', function () {
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'Morning']]], ['trigger' => 'automation_pro.schedule', 'on' => ['every' => 'day', 'time' => '08:00', 'weekday' => '', 'monthday' => '']]);
    deskLends($rule, deskAccount())->assertSessionHasNoErrors();
    $tenant = app(TenantContext::class)->current();
    $this->travel(1)->days();
    Artisan::call('projektrack:automation:due');
    app(TenantContext::class)->set($tenant);
    deskWorks();
    expect(Run::query()->sole()->status)->toBe('done');
});

it('tries a rule with the rights of the person, and starts it only for what they may see', function () {
    $rule = accountRule([['do' => 'work.edit', 'settings' => ['priority' => 'high', 'due_in' => '', 'add_labels' => '', 'remove_labels' => '']]], ['trigger' => 'work.manual']);
    deskLends($rule, deskAccount());
    $issue = deskTask();
    // Emir sees the task and presses the button; the rule does what the account may.
    app()->forgetScopedInstances();
    expect(app(Engine::class)->start($rule->refresh(), $issue->id, $this->emir->fresh())->status)->toBe('done')->and($issue->refresh()->priority)->toBe('high');
    $blind = accountDesk('Tarik', deskRole('blind', ['automation.run_manual']));
    deskSends($blind, 'POST', "/automation/{$rule->id}/start", ['item' => $issue->id])->assertNotFound();
    // Emir may not take this step himself, so a trial of it is refused like the rule would be.
    $this->flushSession()->actingAs($this->emir->fresh())->postJson('/automation/try', ['name' => 'T', 'project_id' => null, 'trigger' => 'work.manual', 'on' => [], 'query' => '', 'item' => $issue->id, 'steps' => [['do' => 'work.edit', 'settings' => ['priority' => 'low', 'due_in' => '', 'add_labels' => '', 'remove_labels' => '']]]])
        ->assertOk()->assertJsonPath('log.0.ok', false);
    expect($issue->refresh()->priority)->toBe('high');
});

it('knows no account of another company', function () {
    $account = deskAccount();
    $here = app(TenantContext::class)->current();
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, function () use ($account): void {
        app()->forgetScopedInstances();
        expect(app(Accounts::class)->usable($account->id))->toBeNull()->and(Account::query()->count())->toBe(0)->and(app(Accounts::class)->all()->all())->toBe([]);
    });
    app(TenantContext::class)->set($here);
    app()->forgetScopedInstances();
    $foreign = app(TenantContext::class)->run($other, fn (): User => User::factory()->create(['user_type' => 'service', 'name' => 'Foreign']));
    app()->forgetScopedInstances();
    foreach ([['PUT', ['name' => 'x', 'roles' => [$this->desk->id]]], ['DELETE', []]] as [$method, $data]) {
        deskSends($this->selma, $method, "/automation/accounts/{$foreign->id}", $data)->assertNotFound();
    }
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'x']]]);
    deskLends($rule, $foreign)->assertNotFound();
});

it('lists, makes and changes accounts over the API, and lets a rule run as one', function () {
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'x']]]);
    app('auth')->forgetGuards();
    $this->flushSession();
    Sanctum::actingAs($this->selma->fresh(), ['automation:read', 'automation:write', 'automation_pro:read', 'automation_pro:write']);
    $id = $this->postJson('/api/v1/automation-accounts', ['name' => 'Service desk', 'roles' => [$this->desk->id]])->assertCreated()->json('id');
    $this->putJson("/api/v1/automation-accounts/{$id}", ['name' => 'Desk', 'roles' => [$this->desk->id]])->assertOk();
    $this->getJson('/api/v1/automation-accounts')->assertOk()->assertJsonPath('data.0.name', 'Desk')->assertJsonPath('data.0.roles.0.id', $this->desk->id)->assertJsonMissing(['email' => User::query()->findOrFail($id)->email]);
    $this->putJson("/api/v1/automation/{$rule->id}/runs-as", ['runs_as' => $id, 'version' => 2])->assertUnprocessable();
    $this->putJson("/api/v1/automation/{$rule->id}/runs-as", ['runs_as' => $id, 'version' => 1])->assertOk()->assertJsonPath('runs_as.name', 'Desk');
    $this->deleteJson("/api/v1/automation-accounts/{$id}")->assertOk();
    $this->getJson('/api/v1/automation-accounts')->assertOk()->assertJsonCount(0, 'data');
});

it('has a page for who may use accounts, and a choice on rules of the company', function () {
    $account = deskAccount();
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'x']]]);
    deskSends($this->selma, 'GET', '/automation/accounts')->assertInertia(fn (AssertableInertia $p) => $p->component('AutomationPro::Accounts', false)->where('accounts.0.name', 'Service desk')->where('accounts.0.may_change', true)->missing('accounts.0.email'));
    deskSends($this->lena, 'GET', '/automation/accounts')->assertInertia(fn (AssertableInertia $p) => $p->where('accounts.0.may_change', false));
    deskSends($this->emir, 'GET', '/automation/accounts')->assertForbidden();
    deskSends($this->selma, 'GET', "/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('accounts', [['id' => $account->id, 'name' => 'Service desk']])->where('rule.runs_as', null));
    deskSends($this->lena, 'GET', "/automation/{$rule->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('accounts', []));
    // A new rule is nobody's yet: its form is open.
    deskSends($this->emir, 'GET', '/automation/new')->assertInertia(fn (AssertableInertia $p) => $p->where('canManage', true)->where('canWrite', true));
});

it('has no session either, whatever it was made with (S-2006, review)', function () {
    $account = deskAccount();
    deskSends($account, 'GET', '/dashboard')->assertRedirect(route('login'));
    $this->assertGuest();
});

it('asks for the account again while it switches or deletes a rule (S-2006, review)', function () {
    $account = deskAccount();
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'x']]]);
    app(Rules::class)->switch($rule, false, $this->selma);
    // Read before the other person let it run as the account.
    $seen = Rule::query()->findOrFail($rule->id);
    deskLends($rule, $account)->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(fn () => app(Rules::class)->switch($seen, true, $this->emir))->toThrow(HttpException::class)
        ->and(fn () => app(Rules::class)->delete($seen, $this->emir))->toThrow(HttpException::class)
        ->and($rule->refresh()->enabled)->toBeFalse()->and($rule->owner_id)->toBe($this->selma->id);
});

it('holds the rule and the company while it counts and asks (S-2006, review)', function () {
    $asked = [];
    $open = DB::transactionLevel();
    DB::listen(function ($query) use (&$asked, $open): void {
        if (DB::transactionLevel() > $open) {
            $asked[] = str_replace('`', '"', $query->sql);
        }
    });
    $first = function (Closure $does) use (&$asked): string {
        $asked = [];
        $does();

        return $asked[0] ?? '';
    };
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'x']]]);
    expect($first(fn () => app(Accounts::class)->create('Bot', [$this->desk->id], $this->selma)))->toContain('from "tenants"')->toEndWith('for update')
        ->and($first(fn () => app(Rules::class)->switch($rule, true, $this->selma)))->toContain('from "automation_rules"')->toEndWith('for update')
        ->and($first(fn () => app(Rules::class)->delete($rule, $this->selma)))->toContain('from "automation_rules"')->toEndWith('for update');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks.');

it('lets no connected app write or switch on what runs as an account (S-2006, review)', function () {
    $account = deskAccount();
    $rule = accountRule([['do' => 'automation.notify', 'settings' => ['to' => [$this->amra->id], 'text' => 'x']]]);
    $app = app(OauthApps::class)->create('Planner', ['https://app.example.com/back'], ['automation:read', 'automation:write'], true, 60, $this->selma)['app'];
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $call = function (bool $byApp, string $method, string $path, array $data = []) use ($app, $rule): TestResponse {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $made = $this->selma->fresh()->createToken('t', ['automation:read', 'automation:write'], now()->addHour());
        if ($byApp) {
            $made->accessToken->forceFill(['app_id' => $app->id])->save();
        }

        return $this->flushSession()->withToken($made->plainTextToken)->json($method, "/api/v1/automation/{$rule->id}{$path}", $data);
    };
    $content = ['name' => 'Support', 'project_id' => null, 'trigger' => 'work.created', 'on' => (object) [], 'query' => '', 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => [$this->emir->id], 'text' => 'y']]]];
    // One of the person's own it may change.
    $call(true, 'PUT', '', [...$content, 'version' => 1])->assertOk();
    deskLends($rule, $account)->assertSessionHasNoErrors();
    $call(true, 'PUT', '', [...$content, 'version' => 2])->assertForbidden();
    $call(true, 'DELETE', '')->assertForbidden();
    // To stop it is always right.
    $call(true, 'PUT', '/switch', ['enabled' => false])->assertOk();
    $call(true, 'PUT', '/switch', ['enabled' => true])->assertForbidden();
    expect($rule->refresh()->enabled)->toBeFalse();
    $call(false, 'PUT', '/switch', ['enabled' => true])->assertOk();
    $call(false, 'PUT', '', [...$content, 'version' => 2])->assertOk();
    $call(false, 'DELETE', '')->assertSuccessful();
});

it('does not let the author alone wave words of AI through where others are asked (S-2006, WFL-3, review)', function () {
    app()->instance(Gateway::class, new class implements Gateway
    {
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
            return new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', 'Dear customer');
        }

        public function decided(string $request, bool $accepted, ?string $userId): void {}
    });
    app(TenantModules::class)->enable('ai');
    app()->forgetScopedInstances();
    app(RoleManager::class)->grant($this->desk, ['ai.use', 'ai.automate']);
    $account = deskAccount();
    $rule = accountRule([
        ['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a reply', 'language' => '']],
        ['do' => 'automation_pro.approve', 'settings' => ['who' => [$this->selma->id, $this->amra->id], 'mode' => 'one', 'subject' => 'Send?', 'days' => '', 'then' => [], 'else' => []]],
    ]);
    deskLends($rule, $account)->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    // By somebody who is not asked: nobody approves their own request (S-1909).
    deskTask(by: $this->emir);
    expect(Approval::query()->sole()->votes()->pluck('user_id')->all())->toBe([$this->amra->id]);
});

it('is nobody with a vacation, a rate or an account for expenses (S-2006, review)', function () {
    foreach (['rates', 'absences', 'expenses', 'timesheets'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $id = deskAccount()->id;
    $job = JobRole::query()->create(['name' => 'Developer'])->id;
    $allowance = ['year' => 2027, 'halves' => 50, 'carried_halves' => 0];
    foreach ([
        ['PUT', "/absences/people/{$id}", $allowance],
        ['PUT', route('absences.overtime.update', $id, false), ['valid_from' => '2027-01-01', 'status' => 'exempt']],
        ['POST', '/job-roles/assign', ['user_id' => $id, 'job_role_id' => $job, 'valid_from' => '2027-02-01']],
        ['POST', '/project-roles', ['project_id' => $this->project->id, 'user_id' => $id, 'job_role_id' => $job]],
    ] as [$method, $path, $data]) {
        deskSends($this->selma, $method, str_starts_with($path, '/absences') ? $path : "/rates{$path}", $data)->assertNotFound();
    }
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->selma->fresh(), ['*']);
    $this->flushSession()->putJson("/api/v1/absences/people/{$id}", $allowance)->assertNotFound();
    $this->putJson('/api/v1/expenses/payee-account', ['holder' => 'Demo', 'iban' => 'BA391290079401028494', 'user_id' => $id])->assertNotFound();
});

it('is not offered among the people to keep when the data is emptied (S-2006, review)', function () {
    config(['projektrack.data_reset.company' => $this->tenant->slug]);
    Artisan::call('projektrack:data-reset:grant', ['email' => $this->selma->email, '--company' => $this->tenant->slug]);
    $account = deskAccount();
    $portal = User::factory()->create(['user_type' => UserType::Portal]);
    $people = array_column(deskSends($this->selma, 'GET', '/admin/data-reset')->assertOk()->inertiaProps('people'), 'id');
    expect($people)->toContain($this->amra->id, $portal->id)->not->toContain($account->id);
});
