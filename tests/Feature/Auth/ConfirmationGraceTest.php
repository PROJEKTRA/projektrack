<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Auth\Confirmation;
use App\Auth\Oidc\IdentityProvider;
use App\Auth\TwoFactor\RecoveryCodes;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireGivenConfirmation;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Support\PublicAddress;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/*
 * S-1712: one re-confirmation unlocks the protected areas for a grace period; sensitive
 * actions ask every time.
 */

beforeEach(function () {
    // Confirm like a person here: nothing is answered for the tests.
    $this->answersConfirmations = false;
    Notification::fake();
    $this->travelTo('2026-12-01 09:00:00');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->codes = app(RecoveryCodes::class)->issue($this->admin);
    $this->actingAs($this->admin);
});

/** Confirms with the next recovery code, as the person on the confirmation page does. */
function confirmAsPerson(): TestResponse
{
    $codes = test()->codes;
    $code = array_shift($codes);
    test()->codes = $codes;

    return test()->post(route('password.confirm.store'), ['password' => $code])->assertSessionHasNoErrors();
}

/** @param array<string, mixed> $changes */
function inviteInput(array $changes = []): array
{
    return [...['name' => 'New Person', 'email' => 'new@example.test', 'roles' => [Role::query()->where('key', 'employee')->firstOrFail()->id]], ...$changes];
}

/** @return array<string, mixed> */
function coreSettings(?int $minutes): array
{
    return [...app(Settings::class)->values('core'), 'confirmation_minutes' => $minutes];
}

describe('the grace period', function () {
    it('opens every protected area with one confirmation and refuses a stale one', function () {
        $this->get('/admin/settings')->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->get('/admin/settings')->assertOk();
        $this->get('/admin/users')->assertOk();

        $this->travel(16)->minutes();
        $this->get('/admin/users')->assertRedirect(route('password.confirm'));
    });

    it('starts again with each protected action, but never lasts longer than an hour after the confirmation', function () {
        confirmAsPerson();

        foreach (['/admin/settings', '/admin/users', '/admin/settings', '/admin/users', '/admin/settings'] as $area) {
            $this->travel(11)->minutes();
            $this->get($area)->assertOk();
        }
        // 59 minutes after the confirmation, then 61.
        $this->travel(4)->minutes();
        $this->get('/admin/users')->assertOk();
        $this->travel(2)->minutes();
        $this->get('/admin/users')->assertRedirect(route('password.confirm'));
    });

    it('is not stretched by pages that are not protected', function () {
        confirmAsPerson();
        $this->travel(10)->minutes();
        $this->get('/dashboard')->assertOk();
        $this->travel(6)->minutes();
        $this->get('/admin/settings')->assertRedirect(route('password.confirm'));
    });

    it('keeps the fixed window for two-factor sign-in', function () {
        confirmAsPerson();
        $this->travel(10)->minutes();
        $this->get('/admin/settings')->assertOk();
        $this->travel(6)->minutes();

        $this->post('/user/two-factor-recovery-codes')->assertRedirect(route('password.confirm'));
    });

    it('keeps a window the operator shortened', function () {
        config(['auth.password_timeout' => 300]);
        confirmAsPerson();
        $this->travel(6)->minutes();
        $this->get('/admin/settings')->assertRedirect(route('password.confirm'));
    });
});

describe('the period of the company', function () {
    it('accepts 5 to 60 minutes only', function (int $minutes) {
        expect(fn () => app(Settings::class)->save('core', coreSettings($minutes), $this->admin))->toThrow(ValidationException::class);
    })->with([0, 4, 61, 1440]);

    it('uses what the administrator set', function (int $minutes) {
        app(Settings::class)->save('core', coreSettings($minutes), $this->admin);
        confirmAsPerson();

        $this->travel($minutes)->minutes();
        $this->get('/admin/settings')->assertOk();
        $this->travel($minutes + 1)->minutes();
        $this->get('/admin/settings')->assertRedirect(route('password.confirm'));
    })->with([5, 30]);

    it('asks again before the period becomes longer, not before it becomes shorter', function () {
        confirmAsPerson();
        $this->put('/admin/settings/core', coreSettings(30))->assertRedirect(route('password.confirm'));
        expect(app(Settings::class)->get('core.confirmation_minutes'))->toBeNull();

        confirmAsPerson();
        $this->put('/admin/settings/core', coreSettings(30))->assertSessionHasNoErrors();
        expect(app(Settings::class)->get('core.confirmation_minutes'))->toBe(30);

        $this->put('/admin/settings/core', coreSettings(10))->assertSessionHasNoErrors();
        expect(app(Settings::class)->get('core.confirmation_minutes'))->toBe(10);
    });
});

describe('sensitive actions', function () {
    it('asks although the person confirmed a minute ago', function () {
        confirmAsPerson();
        $this->travel(1)->minutes();
        $this->get('/admin/users')->assertOk();

        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();

        confirmAsPerson();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors()->assertRedirect();
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeTrue();

        // Every time for what weighs more, also for the person just invited.
        $this->delete('/admin/users/'.User::query()->where('email', 'new@example.test')->sole()->id)->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeTrue();
    });

    it('asks on the page itself inside an open period, so what was typed stays', function () {
        confirmAsPerson();

        $this->from('/admin/users')->withHeader('X-Inertia', 'true')->post('/admin/users', inviteInput())
            ->assertRedirect('/admin/users')->assertSessionHasErrors('confirmation');
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();
    });

    it('lets an action that validation refused be corrected without another code', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();

        $this->post('/admin/users', inviteInput(['roles' => []]))->assertSessionHasErrors('roles');
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeTrue();
    });

    it('gives the ticket for what was asked only', function () {
        $other = User::factory()->create();
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();

        $this->delete("/admin/users/{$other->id}")->assertRedirect(route('password.confirm'));
        expect(User::query()->whereKey($other->id)->exists())->toBeTrue();
    });

    it('does not start an update with the password given for the key of the backups', function () {
        $this->post('/admin/updates/key')->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/updates/start', ['to' => '99.0.0'])->assertRedirect(route('password.confirm'));
    });

    it('gives the ticket for five minutes only', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->travel(6)->minutes();

        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();
    });

    it('asks for a new API token, and leaves the code of a token that may issue to its form', function () {
        app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
        foreach (['crm', 'projects', 'rates', 'timesheets', 'service_reports', 'invoices'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        app()->forgetScopedInstances();
        confirmAsPerson();

        $this->post('/settings/api-tokens', ['name' => 'Export', 'scopes' => ['core:read'], 'days' => 30])->assertRedirect(route('password.confirm'));
        // The form of such a token has a code field of its own (BL-076): no second question before it.
        $this->post('/settings/api-tokens', ['name' => 'Issue', 'scopes' => ['invoices:issue'], 'days' => 30])->assertSessionHasErrors('code');

        // What was confirmed for the token that may issue does not make an ordinary one without asking.
        $this->travel(16)->minutes();
        $this->post('/settings/api-tokens', ['name' => 'Issue', 'scopes' => ['invoices:issue'], 'days' => 30])->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/settings/api-tokens', ['name' => 'Export', 'scopes' => ['core:read'], 'days' => 30])->assertRedirect(route('password.confirm'));
    });
});

describe('the bank account of the company', function () {
    beforeEach(function () {
        foreach (['crm', 'projects', 'rates', 'timesheets', 'service_reports', 'invoices'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        app()->forgetScopedInstances();
        app(Settings::class)->save('invoices', [...app(Settings::class)->values('invoices'), 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX'], $this->admin);
    });

    it('asks again before the bank details change, also when one is left out', function (string $name, mixed $value) {
        confirmAsPerson();
        $before = app(Settings::class)->get("invoices.{$name}");
        $input = [...app(Settings::class)->values('invoices'), $name => $value];
        if ($value === false) {
            unset($input[$name]);
        }

        $this->put('/admin/settings/invoices', $input)->assertRedirect(route('password.confirm'));
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get("invoices.{$name}"))->toBe($before);

        confirmAsPerson();
        $this->put('/admin/settings/invoices', $input)->assertSessionHasNoErrors();
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get("invoices.{$name}"))->toBe($value === false ? null : $value);
    })->with([
        'another IBAN' => ['iban', 'DE02 1203 0000 0000 2020 51'],
        'another BIC' => ['bic', 'BYLADEM1001'],
        'another bank' => ['bank', 'Other Bank'],
        'an emptied IBAN' => ['iban', null],
        'an omitted IBAN' => ['iban', false],
        'an omitted BIC' => ['bic', false],
        'an omitted bank' => ['bank', false],
    ]);

    it('leaves no ticket behind when the request it asked for needs none (S-1712, retest)', function () {
        $input = app(Settings::class)->values('invoices');
        $this->put('/admin/settings/invoices', [...$input, 'contact_name' => 'Test Contact'])->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->put('/admin/settings/invoices', [...$input, 'contact_name' => 'Test Contact'])->assertSessionHasNoErrors();

        $this->put('/admin/settings/invoices', [...$input, 'iban' => 'DE02 1203 0000 0000 2020 51'])->assertRedirect(route('password.confirm'));
    });

    // A save from a page asks on the page itself, also after the period: what was typed stays (S-1712).
    it('asks a save from a page on the page, not on another one', function () {
        $input = [...app(Settings::class)->values('invoices'), 'contact_name' => 'Test Contact'];
        $save = fn () => $this->from('/invoices/design')->put('/admin/settings/invoices', $input, ['X-Inertia' => 'true']);

        $save()->assertRedirect('/invoices/design')->assertSessionHasErrors('confirmation');
        // The page it goes back to renders, and names no sensitive action: its answer opens the area only.
        $this->get('/dashboard')->assertOk();
        $save()->assertSessionHasErrors(['confirmation_for' => 'area']);
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get('invoices.contact_name'))->not->toBe('Test Contact');

        confirmAsPerson();
        $save()->assertSessionHasNoErrors();
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get('invoices.contact_name'))->toBe('Test Contact');
    });

    it('does not ask when the bank details stay as they are', function () {
        confirmAsPerson();

        $this->put('/admin/settings/invoices', [...app(Settings::class)->values('invoices'), 'contact_name' => 'Test Contact'])->assertSessionHasNoErrors()->assertRedirect();
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get('invoices.contact_name'))->toBe('Test Contact');
    });

    // Since S-1870 the API writes settings, but never the ones the page asks a confirmation for (SetupApiTest has all of them).
    it('is not changed by the API, and no app writes settings', function () {
        $writing = collect(Route::getRoutes()->getRoutes())->filter(fn (RouteDefinition $route): bool => str_starts_with($route->uri(), 'api/v1/settings') && array_diff($route->methods(), ['GET', 'HEAD']) !== [])->values();
        expect($writing->map(fn (RouteDefinition $route): string => (string) $route->getName())->all())->toBe(['api.v1.settings.update'])
            ->and(GuardApiRequest::needsPerson($writing[0]))->toBeTrue();

        $before = app(Settings::class)->get('invoices.iban');
        $secret = app(ApiTokens::class)->create($this->admin, 't', ['core:admin'], 30)['secret'];
        app('auth')->forgetGuards();
        $this->withToken($secret)->putJson('/api/v1/settings/invoices', ['iban' => 'DE02 1203 0000 0000 2020 51'])->assertUnprocessable()->assertJsonValidationErrors('iban');
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get('invoices.iban'))->toBe($before);
    });
});

it('gives the session a new id with each confirmation and keeps what it holds', function () {
    $this->withSession(['kept' => 'yes'])->get('/dashboard')->assertOk();
    [$id, $token] = [session()->getId(), session()->token()];

    $this->withCookie(config()->string('session.cookie'), $id);
    confirmAsPerson();

    expect(session()->getId())->not->toBe($id)
        ->and(session()->getHandler()->read($id))->toBeEmpty()
        ->and(session()->token())->toBe($token)
        ->and(session('kept'))->toBe('yes');
    $this->get('/admin/users')->assertOk();
});

// S-2150: signing in with a code is as good as confirming with one, and the next one of the same kind asks nothing.
describe('fewer questions', function () {
    beforeEach(function () {
        $this->signIn = function (array $second = []): void {
            auth('web')->logout();
            session()->flush();
            app('auth')->forgetGuards();
            $this->post(route('login.store'), ['email' => $this->admin->email, 'password' => 'password'])->assertSessionHasNoErrors();
            if ($second !== []) {
                $this->post(route('two-factor.login.store'), $second)->assertSessionHasNoErrors();
            }
            $this->assertAuthenticatedAs($this->admin);
        };
        $this->strong = Role::query()->where('key', 'admin')->firstOrFail()->id;
    });

    it('opens the protected areas with the sign-in by code, for the period only', function () {
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);

        $this->get('/admin/settings')->assertOk();
        $this->get('/admin/users')->assertOk();
        $grace = AuditEntry::query()->where('action', 'auth.grace_opened_by_sign_in')->sole();
        expect($grace->contextData())->toEqual(['minutes' => 15, 'at_most_minutes' => 60])
            ->and($grace->actor_id)->toBe($this->admin->id);

        $this->travel(16)->minutes();
        $this->get('/admin/users')->assertRedirect(route('password.confirm'));
    });

    it('never lasts longer than an hour after the sign-in', function () {
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);
        foreach (range(1, 4) as $step) {
            $this->travel(14)->minutes();
            $this->get('/admin/users')->assertOk();
        }
        $this->travel(5)->minutes();
        $this->get('/admin/users')->assertRedirect(route('password.confirm'));
    });

    it('asks as before for a sensitive action and for the second factor itself after the sign-in', function () {
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);

        $this->post('/user/two-factor-recovery-codes')->assertRedirect(route('password.confirm'));
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();
    });

    it('does not count a sign-in with the password alone', function () {
        $this->admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        ($this->signIn)();
        expect(app(Confirmation::class)->isOpen(session()->driver()))->toBeFalse();
        $this->get('/settings/security')->assertRedirect(route('password.confirm'));
    });

    it('invites the next person without another question, for five minutes after the first', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->travel(3)->minutes();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();
        $this->travel(4)->minutes();
        $this->post('/admin/users', inviteInput(['email' => 'second@example.test']))->assertSessionHasNoErrors();
        expect(User::query()->where('email', 'second@example.test')->exists())->toBeTrue()
            ->and(AuditEntry::query()->where('action', 'auth.confirmation_reused')->sole()->contextData())->toEqual(['for' => 'users']);

        // Counted from the first one: the second does not start the time again.
        $this->travel(2)->minutes();
        $this->post('/admin/users', inviteInput(['email' => 'third@example.test']))->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'third@example.test')->exists())->toBeFalse();
    });

    it('asks for each person who gets a role that asks for a second factor', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();

        $this->post('/admin/users', inviteInput(['email' => 'second@example.test', 'roles' => [$this->strong]]))->assertRedirect(route('password.confirm'));
        $this->post('/admin/users', inviteInput(['email' => 'second@example.test', 'roles' => [inviteInput()['roles'][0], $this->strong]]))->assertRedirect(route('password.confirm'));
        // What is no role of the company is no ordinary one either.
        $this->post('/admin/users', inviteInput(['email' => 'second@example.test', 'roles' => ['01JD8QA2H6W4C8E0G2J4M6N8Q0']]))->assertRedirect(route('password.confirm'));
        $this->post('/admin/users', inviteInput(['email' => 'second@example.test', 'roles' => 'x']))->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'second@example.test')->exists())->toBeFalse();
    });

    it('opens nothing for the next one after an invitation of a strong role or a refused one', function (array $changes) {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/users', inviteInput($changes === ['strong'] ? ['roles' => [$this->strong]] : $changes));
        session()->forget('auth.confirm_ticket');

        $this->post('/admin/users', inviteInput(['email' => 'second@example.test']))->assertRedirect(route('password.confirm'));
    })->with(['a strong role' => [['strong']], 'refused' => [['roles' => []]]]);

    it('asks for each person who gets more than roles without weight', function (Closure $more) {
        app(TenantModules::class)->enable('projects');
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();

        $this->post('/admin/users', inviteInput(['email' => 'second@example.test', ...$more()]))->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'second@example.test')->exists())->toBeFalse();
    })->with([
        'projects' => [fn (): array => ['projects' => [['project' => 'x', 'role' => 'y']]]],
        'a role that may match payments' => [function (): array {
            $role = Role::query()->create(['key' => 'accounting', 'name' => 'Accounting', 'licensed_user_type' => UserType::Full]);
            DB::table('permissions')->insertOrIgnore(['key' => 'bank.match', 'module_key' => 'bank', 'risk_level' => 'normal']);
            DB::table('role_permissions')->insert(['tenant_id' => $role->tenant_id, 'role_id' => $role->id, 'permission_key' => 'bank.match']);

            return ['roles' => [$role->id]];
        }],
    ]);

    it('asks when a role got more weight between two invitations', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();
        Role::query()->where('key', 'employee')->firstOrFail()->forceFill(['requires_two_factor' => true])->save();
        $this->post('/admin/users', inviteInput(['email' => 'second@example.test']))->assertRedirect(route('password.confirm'));
    });

    it('asks for each invitation that is sent again', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();
        $person = User::query()->where('email', 'new@example.test')->sole();
        $this->post("/admin/users/{$person->id}/invite")->assertRedirect(route('password.confirm'));
    });

    it('does not take the sign-in for what an open computer must not do', function (string $name, string $method, string $url) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain(RequireGivenConfirmation::class);
        if ($url === '') {
            return;
        }
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);
        $this->call($method, str_replace('{me}', $this->admin->id, $url))->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        expect($this->call($method, str_replace('{me}', $this->admin->id, $url))->headers->get('Location'))->not->toBe(route('password.confirm'));
    })->with([
        ['security.edit', 'GET', '/settings/security'],
        ['sessions.destroy', 'DELETE', '/settings/sessions'],
        ['sessions.destroy-one', 'DELETE', '/settings/sessions/'.str_repeat('a', 64)],
        ['passkeys.destroy', 'DELETE', '/settings/passkeys/01jd8qa2h6w4c8e0g2j4m6n8q0'],
        ['admin.users.data.export', 'POST', '/admin/users/{me}/data'],
        ['admin.outside_people.data', 'POST', '/admin/outside-people/data'],
        ['invoices.looks.decide', '', ''],
        ['quotes.looks.decide', '', ''],
        ['service_reports.approve', '', ''],
    ]);

    it('asks when the page with the data of a person opens, and leads back to it', function (string $url) {
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);
        $url = str_replace('{me}', $this->admin->id, $url);
        $this->get($url)->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm.store'), ['password' => array_shift($this->codes)])->assertRedirect($url);
        expect(session()->has('auth.confirm_ticket'))->toBeFalse();
        $this->get($url)->assertOk();
    })->with(['/admin/users/{me}/data', '/admin/outside-people']);

    it('keeps the shorter window of the operator after the sign-in', function () {
        config(['auth.password_timeout' => 120]);
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);
        $this->get('/admin/users')->assertOk();
        $this->travel(3)->minutes();
        $this->get('/admin/users')->assertRedirect(route('password.confirm'));
    });

    it('does not count a return by "remember me", and nothing is left after signing out', function () {
        ($this->signIn)(['recovery_code' => array_shift($this->codes)]);
        $this->post(route('logout'));
        expect(session()->has('auth.signed_in_with_factor_at'))->toBeFalse();

        auth('web')->login($this->admin->refresh(), true);
        $cookie = [auth('web')->getRecallerName() => $this->admin->id.'|'.$this->admin->getRememberToken().'|'.$this->admin->password];
        session()->flush();
        app('auth')->forgetGuards();
        $this->withCookies($cookie)->get('/admin/users')->assertRedirect(route('password.confirm'));
        $this->assertAuthenticatedAs($this->admin);
    });

    it('opens no other action, and ends with the period', function () {
        app(Settings::class)->save('core', coreSettings(5), $this->admin);
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();
        $person = User::query()->where('email', 'new@example.test')->sole();

        $this->post("/admin/users/{$person->id}/password-link")->assertRedirect(route('password.confirm'));
        $this->put("/admin/users/{$person->id}", inviteInput(['roles' => [$this->strong]]))->assertRedirect(route('password.confirm'));
        $this->post('/admin/roles', ['name' => 'X'])->assertRedirect(route('password.confirm'));

        $this->withSession([Confirmation::CONFIRMED => now()->getTimestamp() - Confirmation::MAX_SECONDS - 1]);
        $this->post('/admin/users', inviteInput(['email' => 'second@example.test']))->assertRedirect(route('password.confirm'));
    });

    it('lets exactly these actions go on without another question', function () {
        $again = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route): bool => collect($route->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && preg_match('/^sensitive:[^,]+,(again|ordinary)$/', $m) === 1))
            ->map(fn (RouteDefinition $route): string => (string) $route->getName())->sort()->values()->all();
        expect($again)->toBe(['admin.users.store', 'invoices.finalize']);
    });
});

describe('a period left out', function () {
    it('counts as the default, so a shorter one is not made longer without asking', function (bool $omitted) {
        app(Settings::class)->save('core', coreSettings(5), $this->admin);
        confirmAsPerson();
        $input = coreSettings(null);
        if ($omitted) {
            unset($input['confirmation_minutes']);
        }

        $this->put('/admin/settings/core', $input)->assertRedirect(route('password.confirm'));
        app()->forgetScopedInstances();
        expect(app(Settings::class)->get('core.confirmation_minutes'))->toBe(5);
    })->with(['emptied' => false, 'omitted' => true]);
});

describe('a ticket', function () {
    it('is not used a second time by a request that read the session before it was spent', function () {
        $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        $ticket = session('auth.confirm_ticket');

        $this->post('/admin/users', inviteInput())->assertSessionHasNoErrors();
        // As that request read it: without what the first one opened for the next (S-2150).
        session()->forget('auth.confirm_repeats');
        $this->withSession(['auth.confirm_ticket' => $ticket]);

        $this->post('/admin/users', inviteInput(['email' => 'second@example.test']))->assertRedirect(route('password.confirm'));
        expect(User::query()->where('email', 'second@example.test')->exists())->toBeFalse();
    });

    it('goes to one of two requests that both found it waiting', function () {
        $confirmation = app(Confirmation::class);
        [$first, $second] = [new Store('a', new ArraySessionHandler(120)), new Store('b', new ArraySessionHandler(120))];
        $first->put(Confirmation::CONFIRMED, now()->getTimestamp());
        $confirmation->grant($first, 'users');
        $second->put($first->all());

        expect($confirmation->isFresh($first, 'users'))->toBeTrue()->and($confirmation->isFresh($second, 'users'))->toBeTrue();
        expect($confirmation->spend($first))->not->toBeNull()->and($confirmation->spend($second))->toBeNull();
    });

    it('is granted only if the dialog names what was asked', function () {
        $other = User::factory()->create();
        confirmAsPerson();
        $ask = fn () => $this->from('/admin/users')->withHeader('X-Inertia', 'true')->post('/admin/users', inviteInput());
        $ask()->assertSessionHasErrors(['confirmation', 'confirmation_for']);
        expect(session('errors')->first('confirmation_for'))->toBe('users');

        // A second tab asks for something else before the first dialog is answered.
        $this->from('/admin/users')->withHeader('X-Inertia', 'true')->delete("/admin/users/{$other->id}")->assertSessionHasErrors('confirmation');
        $this->post(route('password.confirm.store'), ['password' => $this->codes[1], 'subject' => 'users'])->assertSessionHasNoErrors();
        expect(session()->has('auth.confirm_ticket'))->toBeFalse();
        $this->delete("/admin/users/{$other->id}");
        expect(User::query()->whereKey($other->id)->exists())->toBeTrue();

        $ask();
        $this->post(route('password.confirm.store'), ['password' => $this->codes[2], 'subject' => 'users'])->assertSessionHasNoErrors();
        $ask();
        expect(User::query()->where('email', 'new@example.test')->exists())->toBeTrue();
    });

    it('is needed to link a sign-in account, and is used up by it', function () {
        $this->app->instance(PublicAddress::class, new class extends PublicAddress
        {
            protected function addresses(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        $issuer = 'https://login.example.com/tenant';
        Http::preventStrayRequests();
        Http::fake([$issuer.'/.well-known/openid-configuration' => Http::response(['issuer' => $issuer, 'authorization_endpoint' => $issuer.'/authorize', 'token_endpoint' => $issuer.'/token'])]);
        $provider = IdentityProvider::query()->create(['name' => 'Directory', 'issuer' => $issuer, 'client_id' => 'client-1', 'client_secret' => 'top secret']);
        $url = "/settings/accounts/{$provider->id}/connect";
        confirmAsPerson();

        $this->get($url)->assertRedirect(route('password.confirm'));
        confirmAsPerson();
        // The confirmation page follows with the request of the application: the browser itself leaves then.
        $version = (string) app(HandleInertiaRequests::class)->version(request());
        $answer = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->get($url)->assertStatus(409);
        expect((string) $answer->headers->get('X-Inertia-Location'))->toStartWith($issuer.'/authorize?');

        $this->flushHeaders()->get($url)->assertRedirect(route('password.confirm'));
    });
});

it('records each confirmation and each grace period, never what was typed', function () {
    $this->post(route('password.confirm.store'), ['password' => 'password'])->assertSessionHasErrors('password');
    expect(AuditEntry::query()->whereIn('action', ['auth.identity_confirmed', 'auth.grace_opened'])->count())->toBe(0);

    $this->post('/admin/users', inviteInput())->assertRedirect(route('password.confirm'));
    confirmAsPerson();

    $confirmed = AuditEntry::query()->where('action', 'auth.identity_confirmed')->sole();
    $grace = AuditEntry::query()->where('action', 'auth.grace_opened')->sole();
    expect($confirmed->contextData())->toEqual(['method' => 'recovery_code'])
        ->and($confirmed->actor_id)->toBe($this->admin->id)
        ->and($grace->contextData())->toEqual(['minutes' => 15, 'at_most_minutes' => 60, 'for' => 'users']);
});

it('marks exactly these routes as sensitive, and no route of the API', function () {
    $sensitive = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $route): bool => collect($route->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'sensitive:')))
        ->map(fn (RouteDefinition $route): string => (string) $route->getName())
        ->sort()->values()->all();

    $expected = [
        'admin.addresses.primary',
        'admin.data_reset.preview', 'admin.data_reset.show',
        'admin.departments.destroy', 'admin.departments.store', 'admin.departments.update',
        'admin.integrations.apps.destroy', 'admin.integrations.apps.store', 'admin.integrations.chat.destroy', 'admin.integrations.chat.store',
        'admin.integrations.providers.destroy', 'admin.integrations.providers.store',
        'admin.integrations.webhooks.destroy', 'admin.integrations.webhooks.store', 'admin.integrations.webhooks.update', 'admin.outside_people.remove',
        'admin.project_roles.update', 'admin.roles.destroy', 'admin.roles.store', 'admin.roles.update',
        'admin.settings.update',
        'admin.sign_in_networks.update', 'admin.updates.confirm', 'admin.updates.key', 'admin.updates.look', 'admin.updates.start',
        'admin.users.anonymize', 'admin.users.days', 'admin.users.deactivate', 'admin.users.destroy', 'admin.users.invite', 'admin.users.list', 'admin.users.password_link', 'admin.users.reactivate',
        'admin.users.set_password', 'admin.users.store', 'admin.users.unlock', 'admin.users.update',
        'ai.providers.destroy', 'ai.providers.store', 'ai.providers.update', 'ai.update', 'ai.uses.update',
        'api-tokens.store',
        'automation.runs_as',
        'crm.companies.prospect.destroy',
        'expenses.payee.forget', 'expenses.payee.save',
        'invoices.cancel', 'invoices.confirm', 'invoices.correct', 'invoices.credit', 'invoices.design.qr.store', 'invoices.finalize', 'invoices.fiscal',
        'passkeys.start',
        'sso.connect',
        'timesheets.privacy.update', 'timesheets.utilization.aim',
        'users.two-factor.reset',
        // The source of the Community edition has none of these.
        ...(is_dir(base_path('ee/modules')) ? ['automation_pro.accounts.destroy', 'automation_pro.accounts.store', 'automation_pro.accounts.update', 'automation_pro.connections.destroy', 'automation_pro.connections.store', 'einvoice_inbound.mailbox.remove', 'einvoice_inbound.mailbox.save', 'service_desk.mailboxes.destroy', 'service_desk.mailboxes.store', 'service_desk.mailboxes.test', 'service_desk.mailboxes.update'] : []),
    ];
    sort($expected);

    expect($sensitive)->toBe($expected);
});

it('closes to apps what asks for a confirmation on its page', function (string $name, bool $needsPerson) {
    $route = Route::getRoutes()->getByName($name);

    expect($route)->not->toBeNull()->and(GuardApiRequest::needsPerson($route))->toBe($needsPerson);
})->with([
    ['api.v1.invoices.finalize', true],
    ...(is_dir(__DIR__.'/../../../ee/modules') ? [['api.v1.automation_pro.connections.store', true], ['api.v1.automation_pro.connections.destroy', true], ['api.v1.automation_pro.accounts.store', true], ['api.v1.automation_pro.accounts.update', true], ['api.v1.automation_pro.accounts.destroy', true]] : []),
    ['api.v1.automation.runs_as', true],
    ['api.v1.crm.companies.prospect.destroy', true],
    // Pages of the administration (0.24): the data of people, modules, addresses and connections stay with a person.
    ['api.v1.users.data', true], ['api.v1.users.anonymize', true], ['api.v1.outside_people.data', true], ['api.v1.outside_people.remove', true],
    ['api.v1.modules.enable', true], ['api.v1.addresses.store', true], ['api.v1.connections.apps.store', true], ['api.v1.connections.webhooks.store', true], ['api.v1.connections.chat.set', true],
    // The rule every approval bills by is set on the page of the settings (S-1836); the one of a customer on its page, without a confirmation.
    ['api.v1.projects.rounding.update', true], ['api.v1.projects.rounding.client.update', false],
    // Who sees figures of people, and what they should reach (S-2036, S-2037).
    ['api.v1.timesheets.privacy.update', true], ['api.v1.timesheets.utilization.aim', true],
    ['api.v1.audit.index', false], ['api.v1.external_sharing.revoke', false],
]);

it('lets no page change a setting of the company without the password, only these', function () {
    // A setting with a page of its own must not be a weaker door than the page of all settings: a new route lands here.
    $open = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $r): bool => array_diff($r->methods(), ['GET', 'HEAD']) !== [] && ! str_starts_with((string) $r->getName(), 'api.')
            && in_array('permission:core.settings.manage', $r->gatherMiddleware(), true) && ! in_array(RequirePassword::class, $r->gatherMiddleware(), true))
        ->map(fn (RouteDefinition $r): string => (string) $r->getName())->sort()->values()->all();
    expect($open)->toBe([
        // Takes a link back, nothing more is shared.
        'admin.external_sharing.revoke', 'admin.external_sharing.revoke_all',
        // Whoever may see the figures goes on with what somebody who left has built (S-2049, S-1924).
        ...(is_dir(base_path('ee/modules')) ? ['controlling.dashboards.remove_left', 'controlling.dashboards.take_over', 'controlling.schedules.take_over'] : []),
        'dashboard.steps.skip', 'dashboard.steps.undo',
        // Only shows how an invoice would look.
        'invoices.live_sample',
        // The rules for the light of projects change no figure (S-1921).
        'projects.categories.update', 'projects.fields.update', 'projects.health_rules.update',
        'setup.samples.destroy', 'setup.samples.store',
    ]);
});

it('lets apps use only these routes of the administration and of data protection', function () {
    // A new route lands here: decide whether an app may use it (0.24).
    $open = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $r): bool => array_intersect(['scope:core:admin', 'scope:core:privacy', 'scope:core:people'], $r->gatherMiddleware()) !== [] && ! GuardApiRequest::needsPerson($r))
        ->map(fn (RouteDefinition $r): string => (string) $r->getName())->sort()->values()->all();
    expect($open)->toBe([
        'api.v1.audit.export', 'api.v1.audit.index', 'api.v1.audit.verify',
        // Look and languages (S-1870) and the system check (S-1871): their pages ask no confirmation.
        'api.v1.brand.edit', 'api.v1.brand.icon.destroy', 'api.v1.brand.icon.store', 'api.v1.brand.logo.destroy', 'api.v1.brand.logo.store', 'api.v1.brand.update',
        ...(is_dir(base_path('ee/modules')) ? ['api.v1.controlling.dashboards.left', 'api.v1.controlling.dashboards.remove_left', 'api.v1.controlling.dashboards.take_over', 'api.v1.controlling.schedules.take_over'] : []),
        'api.v1.doctor.index', 'api.v1.doctor.mail', 'api.v1.doctor.store',
        'api.v1.external_sharing.index', 'api.v1.external_sharing.revoke', 'api.v1.external_sharing.revoke_all',
        'api.v1.getting_started.skip', 'api.v1.getting_started.undo',
        'api.v1.languages.export', 'api.v1.languages.import', 'api.v1.languages.index', 'api.v1.languages.store', 'api.v1.languages.update',
        // The list of service categories (S-1829): the page asks no confirmation either.
        'api.v1.projects.categories.update', 'api.v1.projects.fields.update', 'api.v1.projects.health_rules.update',
        // Removes only what the program made itself and nothing of the company hangs on (S-1798); the page asks no confirmation either.
        'api.v1.samples.destroy', 'api.v1.samples.show', 'api.v1.samples.store', 'api.v1.settings.show',
        'api.v1.strings.destroy', 'api.v1.strings.index', 'api.v1.strings.update',
    ]);
});
