<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Auth\LoginThrottle;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\I18n\LanguageChangeRefused;
use App\I18n\StringCatalog;
use App\I18n\TenantLanguages;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\InvitationLink;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;

/*
 * S-0931: invitations and roles.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, userRole('admin'));
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
});

function userRole(string $key): Role
{
    return Role::query()->where('key', $key)->firstOrFail();
}

it('invites a person with a role and a link, never a password', function () {
    $this->post('/admin/users', ['name' => 'New Person', 'email' => 'new@example.test', 'roles' => [userRole('employee')->id]])->assertSessionHasNoErrors();
    $person = User::query()->where('email', 'new@example.test')->sole();

    // An invitation of its own since BL-071.
    Notification::assertSentTo($person, InvitationLink::class);
    expect(AuditEntry::query()->where('action', 'users.invited')->sole()->contextData())->toBe(['roles' => ['employee']]);
    $this->get('/admin/users')->assertInertia(fn (AssertableInertia $p) => $p->component('admin/Users')->has('users.data', 2));
    $this->post('/admin/users', ['name' => 'Again', 'email' => 'new@example.test', 'roles' => [userRole('employee')->id]])->assertSessionHasErrors('email');
    $this->post('/admin/users', ['name' => 'None', 'email' => 'none@example.test', 'roles' => []])->assertSessionHasErrors('roles');
});

it('stores the address as sign-in compares it', function () {
    $this->post('/admin/users', ['name' => 'Ana', 'email' => ' Ana@Example.test', 'roles' => [userRole('employee')->id]])->assertSessionHasNoErrors();
    $this->post('/admin/users', ['name' => 'Ana', 'email' => 'ana@example.test', 'roles' => [userRole('employee')->id]])->assertSessionHasErrors('email');
});

it('never lets the last administrator delete the own account', function () {
    $this->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('password');
    expect(User::query()->whereKey($this->admin->id)->exists())->toBeTrue();
});

it('keeps legal texts out of language files without the permission', function () {
    $role = userRole('controller');
    app(RoleManager::class)->grant($role, ['core.strings.customize']);
    $editor = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($editor, $role);
    $languages = app(TenantLanguages::class);
    $languages->copy('en', 'fr', 'Français', 'ltr', $this->admin);
    $id = 'invoices:legal_notice.reverse_charge';
    expect(fn () => $languages->import('fr', [$id => 'Changed'], $editor))->toThrow(LanguageChangeRefused::class);
    expect($languages->import('fr', [$id => app(StringCatalog::class)->message('en', $id)], $editor))->toBe(1);
    expect($languages->import('fr', ['core:common.save' => 'Enregistrer'], $editor))->toBe(1);
});

it('changes roles, but not the own ones', function () {
    $person = User::factory()->create();
    $this->put("/admin/users/{$person->id}", ['roles' => [userRole('controller')->id]])->assertSessionHasNoErrors();
    $this->put("/admin/users/{$person->id}", ['roles' => [userRole('employee')->id]])->assertSessionHasNoErrors();
    expect(app(Permissions::class)->roleIdsOf($person))->toBe([userRole('employee')->id]);
    $this->put("/admin/users/{$this->admin->id}", ['roles' => []])->assertForbidden();
});

it('never hands out or takes away more than the actor holds', function () {
    $role = userRole('project_lead');
    app(RoleManager::class)->grant($role, ['core.users.manage']);
    $lead = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($lead, $role);
    $person = User::factory()->create();

    $this->actingAs($lead)->post('/admin/users', ['name' => 'X', 'email' => 'x@example.test', 'roles' => [userRole('admin')->id]])->assertForbidden();
    $this->put("/admin/users/{$person->id}", ['roles' => [userRole('admin')->id]])->assertForbidden();
    $this->put("/admin/users/{$this->admin->id}", ['roles' => []])->assertForbidden();
    $this->put("/admin/users/{$person->id}", ['roles' => [userRole('employee')->id]])->assertSessionHasNoErrors();
    $this->put("/admin/users/{$person->id}", ['roles' => [userRole('customer')->id]])->assertNotFound();
});

it('still hands out the roles of a module that was switched off, but never a right the actor would lack when it comes back', function () {
    app(TenantModules::class)->enable('bank');
    app(TenantModules::class)->disable('bank');
    expect(userRole('admin')->permissionKeys())->toContain('bank.view');

    $this->post('/admin/users', ['name' => 'Second Admin', 'email' => 'second@example.test', 'roles' => [userRole('admin')->id]])->assertSessionHasNoErrors()->assertRedirect();
    $second = User::query()->where('email', 'second@example.test')->sole();
    $this->put("/admin/users/{$second->id}", ['roles' => [userRole('controller')->id]])->assertSessionHasNoErrors()->assertRedirect();
    expect($second->roles()->pluck('key')->all())->toBe(['controller']);

    // Without the right of the bank in the own role, a role that has it stays out of reach, switched on or off.
    app(RoleManager::class)->revokePermissions(userRole('admin'), ['bank.match']);
    $this->post('/admin/users', ['name' => 'Third', 'email' => 'third@example.test', 'roles' => [userRole('controller')->id]])->assertForbidden();
    app(TenantModules::class)->enable('bank');
    $this->post('/admin/users', ['name' => 'Third', 'email' => 'third@example.test', 'roles' => [userRole('controller')->id]])->assertForbidden();
    expect(User::query()->where('email', 'third@example.test')->exists())->toBeFalse();
});

it('keeps out of reach who may do more in a project or with a module that is off, for every change of a person', function () {
    app(TenantModules::class)->enable('bank');
    app(TenantModules::class)->disable('bank');
    $helpdesk = Role::factory()->create(['key' => 'helpdesk']);
    app(RoleManager::class)->grant($helpdesk, ['core.users.manage', ...array_diff(userRole('controller')->permissionKeys(), ['bank.match'])]);
    $actor = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($actor, $helpdesk);
    $controller = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($controller, userRole('controller'));

    // The bank is off, but its rights come back with it.
    $this->actingAs($actor)->delete("/users/{$controller->id}/two-factor")->assertForbidden();
    $this->post("/admin/users/{$controller->id}/password-link")->assertForbidden();

    // A right that only a project gives counts as well.
    app(TenantModules::class)->enable('projects');
    $lead = User::factory()->withTwoFactor()->create();
    $company = Company::query()->create(['number' => 'C-1', 'name' => 'Kunde', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-1', 'name' => 'Lead', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $role = ProjectRole::query()->where('key', 'project_lead')->sole();
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => $role->id]);
    app(RoleManager::class)->revokePermissions($helpdesk, $role->permissionKeys());
    $this->post("/admin/users/{$lead->id}/password-link")->assertForbidden();
    expect($lead->refresh()->two_factor_secret)->not->toBeNull();

    // The administrator reaches both.
    $this->actingAs($this->admin)->post("/admin/users/{$lead->id}/password-link")->assertRedirect()->assertSessionHasNoErrors();
    $this->delete("/users/{$controller->id}/two-factor")->assertRedirect();
});

it('needs the permission, a fresh password and the own tenant', function () {
    $employee = User::factory()->create();
    app(RoleManager::class)->assign($employee, userRole('employee'));
    $this->actingAs($employee)->get('/admin/users')->assertForbidden();
    $this->post('/admin/users', [])->assertForbidden();

    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), fn () => User::factory()->create());
    $this->actingAs($this->admin)->put("/admin/users/{$foreign->id}", ['roles' => []])->assertNotFound();

    $this->travel(20)->minutes();
    $this->post('/admin/users', ['name' => 'X', 'email' => 'x@example.test', 'roles' => [userRole('employee')->id]])->assertRedirect('/user/confirm-password');
});

describe('sign-in locks (BL-005)', function () {
    it('shows a lock with the time left and lifts it, audited with the actor and without the address', function () {
        $person = User::factory()->create(['email' => 'locked@example.test']);
        foreach (range(1, 5) as $attempt) {
            app(LoginThrottle::class)->failed('locked@example.test');
        }
        $this->travel(5)->minutes();

        $this->get('/admin/users')->assertInertia(fn (AssertableInertia $p) => $p->where('users.data', fn ($rows): bool => collect($rows)->firstWhere('id', $person->id)['locked_seconds'] === 600
            && collect($rows)->firstWhere('id', $this->admin->id)['locked_seconds'] === 0));

        $this->post("/admin/users/{$person->id}/unlock")->assertRedirect('/admin/users');

        expect(app(LoginThrottle::class)->availableIn('locked@example.test'))->toBe(0);
        $entry = AuditEntry::query()->where('action', 'auth.unlocked')->sole();
        expect($entry->actor_id)->toBe($this->admin->id)
            ->and($entry->subject_id)->toBe($person->id)
            ->and($entry->contextData())->toBe([])
            ->and(json_encode($entry->toArray()))->not->toContain('locked@example.test');
    });

    it('lifts a lock over the API with the admin scope and the permission', function () {
        $person = User::factory()->create(['email' => 'locked@example.test']);
        foreach (range(1, 5) as $attempt) {
            app(LoginThrottle::class)->failed('locked@example.test');
        }
        $secret = app(ApiTokens::class)->create($this->admin, 'ops', ['core:admin'], 30)['secret'];
        $read = app(ApiTokens::class)->create($this->admin, 'read', ['core:read'], 30)['secret'];
        auth()->forgetGuards();

        $this->withToken($read)->postJson("/api/v1/users/{$person->id}/unlock")->assertForbidden();
        auth()->forgetGuards();
        $this->withToken($secret)->postJson("/api/v1/users/{$person->id}/unlock")->assertOk()->assertExactJson(['id' => $person->id, 'locked_seconds' => 0]);
        expect(app(LoginThrottle::class)->availableIn('locked@example.test'))->toBe(0);
    });

    it('never lifts the lock of the own account or of someone holding more than the actor, on web and API (SEC-31)', function () {
        $role = userRole('project_lead');
        app(RoleManager::class)->grant($role, ['core.users.manage']);
        $lead = User::factory()->withTwoFactor()->create(['email' => 'lead@example.test']);
        app(RoleManager::class)->assign($lead, $role);
        foreach (['admin@example.test', 'lead@example.test'] as $email) {
            foreach (range(1, 5) as $attempt) {
                app(LoginThrottle::class)->failed($email);
            }
        }
        $this->admin->forceFill(['email' => 'admin@example.test'])->save();

        $this->actingAs($lead)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/admin/users/{$this->admin->id}/unlock")->assertForbidden();
        $this->post("/admin/users/{$lead->id}/unlock")->assertForbidden();
        $secret = app(ApiTokens::class)->create($lead, 'ops', ['core:admin'], 30)['secret'];
        auth()->forgetGuards();
        $this->withToken($secret)->postJson("/api/v1/users/{$this->admin->id}/unlock")->assertForbidden();
        auth()->forgetGuards();
        $this->withToken($secret)->postJson("/api/v1/users/{$lead->id}/unlock")->assertForbidden();

        expect(app(LoginThrottle::class)->availableIn('admin@example.test'))->toBeGreaterThan(0)
            ->and(app(LoginThrottle::class)->availableIn('lead@example.test'))->toBeGreaterThan(0)
            ->and(AuditEntry::query()->where('action', 'auth.unlocked')->exists())->toBeFalse();
    });

    it('lifts only the running lock, so the next lock still doubles (SEC-31)', function () {
        $person = User::factory()->create(['email' => 'locked@example.test']);
        $throttle = app(LoginThrottle::class);
        foreach (range(1, 5) as $attempt) {
            $first = $throttle->failed('locked@example.test');
        }
        expect($first)->toBe(LoginThrottle::FIRST_LOCK);

        $this->post("/admin/users/{$person->id}/unlock")->assertRedirect('/admin/users');
        expect($throttle->availableIn('locked@example.test'))->toBe(0);

        foreach (range(1, 4) as $attempt) {
            expect($throttle->failed('locked@example.test'))->toBe(0);
        }
        expect($throttle->failed('locked@example.test'))->toBe(2 * LoginThrottle::FIRST_LOCK);
    });

    it('needs the permission, a fresh password, the own tenant and a rate limit', function () {
        $person = User::factory()->create(['email' => 'locked@example.test']);
        foreach (range(1, 5) as $attempt) {
            app(LoginThrottle::class)->failed('locked@example.test');
        }
        $employee = User::factory()->create();
        app(RoleManager::class)->assign($employee, userRole('employee'));
        $this->actingAs($employee)->post("/admin/users/{$person->id}/unlock")->assertForbidden();

        $other = Tenant::factory()->withDomain('other.test')->create();
        $intruder = app(TenantContext::class)->run($other, function (): User {
            $user = User::factory()->withTwoFactor()->create();
            app(RoleManager::class)->assign($user, userRole('admin'));

            return $user;
        });
        $this->actingAs($intruder)->post("http://other.test/admin/users/{$person->id}/unlock")->assertNotFound();
        $secret = app(TenantContext::class)->run($other, fn (): string => app(ApiTokens::class)->create($intruder, 'ops', ['core:admin'], 30)['secret']);
        auth()->forgetGuards();
        $this->withToken($secret)->postJson("http://other.test/api/v1/users/{$person->id}/unlock")->assertNotFound();
        app(TenantContext::class)->run($this->tenant, function () {
            expect(app(LoginThrottle::class)->availableIn('locked@example.test'))->toBeGreaterThan(0)
                ->and(AuditEntry::query()->where('action', 'auth.unlocked')->exists())->toBeFalse();
        });

        $route = Route::getRoutes()->getByName('admin.users.unlock');
        expect($route?->gatherMiddleware())->toContain(RequirePassword::class, 'permission:core.users.manage')
            ->and(collect($route?->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue();
    });
});

it('shows when each person last signed in, from the audit log', function () {
    $person = User::factory()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($person, userRole('employee'));
    $this->travelTo('2026-12-01 08:00:00');
    event(new Login('web', $person, false));
    $this->travelTo('2026-12-03 09:30:00');
    event(new Login('web', $person, false));
    $this->travelBack();

    $rows = collect($this->get('/admin/users')->assertOk()->inertiaProps('users.data'))->keyBy('id');
    expect($rows[$person->id]['last_login'])->toStartWith('2026-12-03T09:30:00')
        ->and($rows[$this->admin->id]['last_login'])->toBeNull();
});
