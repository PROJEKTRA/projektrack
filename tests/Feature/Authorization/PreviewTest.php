<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Authorization\TwoFactorRequirement;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/*
 * S-1786: an administrator looks at the program as a role or a person sees it, and changes nothing.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    app(TenantModules::class)->enable('work');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => 'Ada Admin']);
    app(RoleManager::class)->assign($this->admin, previewRole('admin'));
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function previewRole(string $key): Role
{
    return Role::query()->where('key', $key)->where('is_system', true)->firstOrFail();
}

function previewPerson(string $role, string $name = 'Emil Employee'): User
{
    $person = User::factory()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($person, previewRole($role));

    return $person;
}

it('shows the program as a role sees it, until one click ends it', function () {
    $role = previewRole('employee');
    $this->post(route('preview.role', $role->id))->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('preview', ['kind' => 'role', 'name' => $role->label()])
        ->where('auth.user.id', $this->admin->id)
        ->where('auth.permissions', fn ($rights): bool => $rights->contains('timesheets.book') && ! $rights->contains('core.roles.manage')));
    $this->get(route('admin.roles.index'))->assertForbidden();

    $this->delete(route('preview.destroy'))->assertRedirect(route('admin.roles.show', $role->id));
    $this->get(route('admin.roles.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('preview', null));

    foreach (['roles.preview.started', 'roles.preview.ended'] as $action) {
        $entry = AuditEntry::query()->where('action', $action)->sole();
        expect($entry->actor_id)->toBe($this->admin->id)->and($entry->subject_id)->toBe($role->id);
    }
});

it('shows the program as a person sees it, never with a right the administrator lacks', function () {
    $keeperRole = Role::query()->create(['key' => 'keeper', 'name' => 'Keeper'])->refresh();
    app(RoleManager::class)->grant($keeperRole, ['core.roles.manage', 'timesheets.view']);
    $keeper = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($keeper, $keeperRole);

    $this->actingAs($keeper)->post(route('preview.person', $this->admin->id))->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('preview', ['kind' => 'person', 'name' => 'Ada Admin'])
        ->where('auth.permissions', fn ($rights): bool => $rights->sort()->values()->all() === ['core.roles.manage', 'timesheets.view']));
    $this->get(route('admin.users.index'))->assertForbidden();
});

it('changes nothing while somebody only looks', function () {
    $this->post(route('preview.person', previewPerson('admin', 'Second Admin')->id))->assertRedirect(route('dashboard'));

    $this->from(route('profile.edit'))->patch(route('profile.update'), ['name' => 'Changed', 'email' => $this->admin->email], ['X-Inertia' => 'true'])
        ->assertRedirect(route('profile.edit'))->assertSessionHasErrors('preview');
    $this->patchJson(route('profile.update'), ['name' => 'Changed'])->assertForbidden()->assertJsonPath('message', __('core:preview.refused', [], 'en'));
    $this->patch(route('admin.roles.update', previewRole('employee')->id), ['take' => ['timesheets.book']])->assertForbidden();
    // Nor one preview inside another, nor a link that lets an app in.
    $this->post(route('preview.role', previewRole('employee')->id))->assertForbidden();
    $this->get(route('oauth.authorize'))->assertForbidden();

    expect($this->admin->fresh()->name)->toBe('Ada Admin')
        ->and(previewRole('employee')->permissionKeys())->toContain('timesheets.book');

    // Signing out works.
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});

it('keeps the rights of apps and the duty of a second factor as they are', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 'App', ['core:people'])['secret'];
    $this->post(route('preview.role', previewRole('employee')->id));
    $this->get(route('dashboard'))->assertOk();
    expect(app(Permissions::class)->allows($this->admin, 'core.roles.manage'))->toBeFalse()
        ->and(app(TwoFactorRequirement::class)->isRequired($this->admin))->toBeTrue();

    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    $this->flushSession();
    $this->getJson(route('api.v1.roles.index'), ['Authorization' => "Bearer {$secret}"])->assertOk();
});

it('refuses links that act, such as the file for the bank and the return from a sign-in provider', function (string $route, array $parameters) {
    $this->post(route('preview.role', previewRole('controller')->id));

    $this->get(route($route, $parameters))->assertForbidden();
    expect(AuditEntry::query()->where('action', 'bank.transfer_file_made')->exists())->toBeFalse();
})->with([
    ['bank.accounts.transfer', ['account' => '01kkkkkkkkkkkkkkkkkkkkkkkk']], ['sso.callback', ['provider' => '01kkkkkkkkkkkkkkkkkkkkkkkk']],
]);

it('ends by itself when the role, the person or the right to look is gone', function (string $gone) {
    $person = previewPerson('employee');
    $own = Role::query()->create(['key' => 'own', 'name' => 'Own'])->refresh();
    $this->post($gone === 'person' ? route('preview.person', $person->id) : route('preview.role', $own->id))->assertRedirect(route('dashboard'));
    match ($gone) {
        'person' => $person->forceFill(['deactivated_at' => now()])->save(),
        'role' => $own->delete(),
        'right' => DB::table('user_roles')->where('user_id', $this->admin->id)->delete(),
    };
    app(Permissions::class)->flush();

    $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('preview', null));
    // What is gone is still named.
    expect(AuditEntry::query()->where('action', 'roles.preview.ended')->sole()->subject_id)->toBe($gone === 'person' ? $person->id : $own->id);
})->with(['person', 'role', 'right']);

it('is only for who manages roles, and only inside the company', function () {
    $other = Tenant::factory()->create();
    $strangers = app(TenantContext::class)->run($other, fn (): array => [Role::query()->create(['key' => 'theirs', 'name' => 'Theirs'])->id, User::factory()->create()->id]);
    $this->post(route('preview.role', $strangers[0]))->assertNotFound();
    $this->post(route('preview.person', $strangers[1]))->assertNotFound();

    $this->actingAs(previewPerson('project_lead', 'Petra Manager'))->post(route('preview.role', previewRole('admin')->id))->assertForbidden();
});
