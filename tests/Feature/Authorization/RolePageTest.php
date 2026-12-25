<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\PermissionCatalog;
use App\Authorization\Permissions;
use App\Authorization\RoleAdministration;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\I18n\StringCatalog;
use App\Integrations\OauthApps;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/*
 * S-1785: the roles of the company, their rights in plain words, and roles of the company's own.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    app(TenantModules::class)->enable('work');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, shipped('admin'));
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function shipped(string $key): Role
{
    return Role::query()->where('key', $key)->where('is_system', true)->firstOrFail();
}

function roleInProjects(string $key): ProjectRole
{
    return ProjectRole::query()->where('key', $key)->firstOrFail();
}

/** Somebody who manages roles by an own role with these rights. */
function roleKeeper(array $rights = []): User
{
    $role = Role::query()->create(['key' => 'keeper', 'name' => 'Keeper'])->refresh();
    app(RoleManager::class)->grant($role, ['core.roles.manage', ...$rights]);
    $keeper = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($keeper, $role);

    return $keeper;
}

it('says every right of every module in plain words', function () {
    $catalog = app(PermissionCatalog::class);
    $texts = app(StringCatalog::class);
    foreach ($catalog->keys() as $right) {
        foreach (['', '_help'] as $part) {
            expect($texts->message('en', $catalog->nameOf($right).$part))->toBeString("The right {$right} has no text{$part}.");
        }
        foreach ($catalog->info($right)->needs as $needed) {
            expect($catalog->has($needed))->toBeTrue("{$right} needs {$needed}, which does not exist.");
        }
    }
    // Where a role in projects gives a right, the page offers it there.
    foreach (app(ModuleRegistry::class)->all() as $module) {
        foreach (array_unique(array_merge(...array_values($module->projectRoleDefaults) ?: [[]])) as $right) {
            expect($catalog->info($right)->project)->toBeTrue("{$right} is given in projects.");
        }
    }
});

it('shows every role with its purpose, its people and its rights, money first', function () {
    app(TenantModules::class)->enable('rates');
    $this->get('/admin/roles')->assertInertia(fn (AssertableInertia $p) => $p->component('admin/Roles')
        ->has('roles', 9)->has('projectRoles', 3)
        ->where('roles.0.name', 'Administrator')->where('roles.0.people', 1)->where('roles.0.two_factor', true)->where('roles.0.full', true)
        ->where('roles.0.description', 'Runs the workspace: people, roles, modules and settings.')
        ->where('groups.0.key', 'money')->where('groups.1.key', 'core')
        ->where('groups.0.rights', fn ($rights) => collect($rights)->pluck('key')->contains('rates.view_cost')));

    $money = collect(app(RoleAdministration::class)->groups($this->admin))->firstWhere('key', 'money');
    expect(collect($money['rights'])->every(fn (array $r): bool => $r['sensitive']))->toBeTrue();
    // A module that is switched off has no rights to give.
    expect(collect(app(RoleAdministration::class)->groups($this->admin))->pluck('key'))->not->toContain('bank');
});

it('opens only for who manages roles, after a fresh confirmation', function () {
    $this->answersConfirmations = false;
    $role = shipped('employee');
    $this->patch("/admin/roles/{$role->id}", ['give' => ['core.audit.view']])->assertRedirect(route('password.confirm'));
    expect($role->permissionKeys())->not->toContain('core.audit.view');

    $this->actingAs(User::factory()->withTwoFactor()->create())->get('/admin/roles')->assertForbidden();
    $this->patch("/admin/roles/{$role->id}", ['give' => ['core.audit.view']])->assertForbidden();
});

it('gives and takes rights from the next click on, and says so in the audit log', function () {
    $role = shipped('employee');
    $person = User::factory()->create();
    app(RoleManager::class)->assign($person, $role);

    $this->patch("/admin/roles/{$role->id}", ['give' => ['core.strings.customize'], 'take' => ['timesheets.book']])->assertSessionHasNoErrors()->assertRedirect("/admin/roles/{$role->id}");

    $can = app(Permissions::class)->of($person->fresh());
    expect($can)->toContain('core.strings.customize', 'timesheets.view')->not->toContain('timesheets.book')
        // What a person needs a full license for makes the role a full one (ADR-0003).
        ->and($role->fresh()->licensed_user_type)->toBe(UserType::Full)
        ->and(AuditEntry::query()->where('action', 'permissions.changed')->where('actor_id', $this->admin->id)->where('subject_id', $role->id)->get()
            ->map(fn (AuditEntry $e): array => $e->contextData())->all())
        ->toEqual([['kind' => 'role', 'granted' => ['core.strings.customize'], 'revoked' => []], ['kind' => 'role', 'granted' => [], 'revoked' => ['timesheets.book']]]);
});

it('gives nobody a right the person who gives it does not hold', function () {
    app(TenantModules::class)->enable('invoices');
    $keeper = roleKeeper(['timesheets.view']);
    $plain = Role::query()->create(['key' => 'plain', 'name' => 'Plain']);

    $this->actingAs($keeper)->patch("/admin/roles/{$plain->id}", ['give' => ['invoices.finalize']])->assertForbidden();
    $this->patch("/admin/roles/{$plain->id}", ['give' => ['timesheets.view']])->assertRedirect();
    expect($plain->permissionKeys())->toBe(['timesheets.view']);

    // A role with more than the own rights is not touched at all: not taken from, not copied, not deleted.
    $more = shipped('controller');
    $this->patch("/admin/roles/{$more->id}", ['take' => ['timesheets.view']])->assertForbidden();
    $this->post('/admin/roles', ['from' => $more->id, 'name' => 'Mine'])->assertForbidden();
    $this->patch('/admin/project-roles/'.roleInProjects('project_lead')->id, ['take' => ['work.view']])->assertForbidden();
    $this->get("/admin/roles/{$more->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('admin/Role')->where('role.change', false)
        ->where('groups', fn ($groups) => collect($groups)->flatMap(fn ($g) => $g['rights'])->where('allowed', true)->pluck('key')->sort()->values()->all() === ['core.roles.manage', 'timesheets.view']));

    // Rights of a module that is switched off count as well.
    app(TenantModules::class)->disable('invoices');
    $hidden = Role::query()->create(['key' => 'hidden', 'name' => 'Hidden']);
    app(RoleManager::class)->grant($hidden, ['invoices.finalize']);
    $this->patch("/admin/roles/{$hidden->id}", ['name' => 'Known'])->assertForbidden();
});

it('never locks the company out', function () {
    $admin = shipped('admin');
    $this->patch("/admin/roles/{$admin->id}", ['take' => ['core.roles.manage']])->assertSessionHasErrors('take');
    $this->patch("/admin/roles/{$admin->id}", ['two_factor' => false])->assertSessionHasErrors('take');
    $this->delete("/admin/roles/{$admin->id}")->assertForbidden();
    $this->patch("/admin/roles/{$admin->id}", ['name' => 'Boss'])->assertForbidden();

    // Taken by mistake, and nobody else holds it: an administrator gives it back.
    $this->patch("/admin/roles/{$admin->id}", ['take' => ['core.audit.export']])->assertSessionHasNoErrors()->assertRedirect();
    expect($admin->permissionKeys())->not->toContain('core.audit.export')->toContain('core.roles.manage');
    $this->patch("/admin/roles/{$admin->id}", ['give' => ['core.audit.export']])->assertRedirect();
    expect($admin->permissionKeys())->toContain('core.audit.export');
});

it('makes a role of the company from another one, and deletes it once nobody has it', function () {
    $this->post('/admin/roles', ['from' => shipped('employee')->id, 'name' => 'Trainee'])->assertSessionHasNoErrors();
    $role = Role::query()->where('name', 'Trainee')->sole();
    expect($role->permissionKeys())->toBe(shipped('employee')->permissionKeys())
        // What a module suggests later goes to the shipped role only.
        ->and([$role->is_system, $role->template_key])->toBe([false, null]);
    $this->post('/admin/roles', ['from' => shipped('employee')->id, 'name' => 'Trainee'])->assertSessionHasErrors('name');
    $this->patch("/admin/roles/{$role->id}", ['name' => 'Apprentice', 'description' => 'Learns the work.', 'two_factor' => true])->assertRedirect();
    expect([$role->fresh()->name, $role->fresh()->description, $role->fresh()->requires_two_factor])->toBe(['Apprentice', 'Learns the work.', true]);

    // It is given to people under its name.
    $person = User::factory()->create();
    $this->put("/admin/users/{$person->id}", ['roles' => [$role->id]])->assertSessionHasNoErrors()->assertRedirect();
    $this->get('/admin/users')->assertInertia(fn (AssertableInertia $p) => $p->where('roles', fn ($roles) => collect($roles)->pluck('text')->contains('Apprentice')));

    $this->delete("/admin/roles/{$role->id}")->assertSessionHasErrors('role');
    app(RoleManager::class)->revoke($person, $role);
    $this->delete("/admin/roles/{$role->id}")->assertSessionHasNoErrors()->assertRedirect('/admin/roles');
    expect(Role::query()->whereKey($role->id)->exists())->toBeFalse()
        ->and(AuditEntry::query()->whereIn('action', ['roles.created', 'roles.updated', 'roles.deleted'])->orderBy('seq')->pluck('action')->all())->toBe(['roles.created', 'roles.updated', 'roles.deleted']);
});

it('keeps the rights of a module that is switched off when a role changes', function () {
    app(TenantModules::class)->enable('bank');
    app(TenantModules::class)->disable('bank');
    $role = shipped('controller');
    $this->patch("/admin/roles/{$role->id}", ['give' => ['core.strings.customize']])->assertRedirect();
    expect($role->permissionKeys())->toContain('bank.view', 'core.strings.customize');
    $this->patch("/admin/roles/{$role->id}", ['take' => ['bank.view']])->assertSessionHasErrors('take.0');
});

it('gives in projects only what counts in a project, and nothing to people at clients', function () {
    $member = roleInProjects('project_member');
    $this->patch("/admin/project-roles/{$member->id}", ['give' => ['work.delete'], 'take' => ['work.comment']])->assertSessionHasNoErrors()->assertRedirect("/admin/roles/{$member->id}");
    expect($member->permissionKeys())->toContain('work.delete')->not->toContain('work.comment');
    $this->patch("/admin/project-roles/{$member->id}", ['give' => ['core.users.manage']])->assertSessionHasErrors('give');

    $this->patch('/admin/roles/'.shipped('customer')->id, ['give' => ['work.view']])->assertForbidden();
    $this->post('/admin/roles', ['from' => shipped('customer')->id, 'name' => 'Guest'])->assertForbidden();
});

it('knows nothing of the roles of another company', function () {
    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): Role => shipped('employee'));
    $this->get("/admin/roles/{$foreign->id}")->assertNotFound();
    $this->patch("/admin/roles/{$foreign->id}", ['give' => ['core.audit.view']])->assertNotFound();
    $this->post('/admin/roles', ['from' => $foreign->id, 'name' => 'Theirs'])->assertNotFound();
    $this->delete("/admin/roles/{$foreign->id}")->assertNotFound();
    expect(DB::table('role_permissions')->where('role_id', $foreign->id)->where('permission_key', 'core.audit.view')->exists())->toBeFalse();
});

it('brings service agents and product owners, without a right that opens money', function () {
    foreach (['rates', 'invoices', 'quotes', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    foreach (['service_agent', 'product_owner'] as $key) {
        $rights = shipped($key)->permissionKeys();
        expect($rights)->toContain('work.edit', 'timesheets.book')
            ->and(array_filter($rights, fn (string $right): bool => app(PermissionCatalog::class)->info($right)->sensitive))->toBe([]);
    }
});

it('does the same over the API', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 'Roles', ['core:people'])['secret'];
    $this->withToken($secret);
    $this->getJson('/api/v1/roles')->assertOk()->assertJsonCount(9, 'roles')->assertJsonPath('groups.0.key', 'money')->assertJsonPath('groups.0.rights.0.key', 'projects.budget.view');
    $id = $this->postJson('/api/v1/roles', ['from' => shipped('employee')->id, 'name' => 'Trainee'])->assertCreated()->json('id');
    $this->patchJson("/api/v1/roles/{$id}", ['give' => ['core.audit.view'], 'take' => ['timesheets.book']])->assertOk();
    expect(Role::query()->findOrFail($id)->permissionKeys())->toContain('core.audit.view')->not->toContain('timesheets.book');
    $this->patchJson('/api/v1/project-roles/'.roleInProjects('project_viewer')->id, ['give' => ['work.comment']])->assertOk();
    $this->deleteJson("/api/v1/roles/{$id}")->assertNoContent();
    $this->patchJson('/api/v1/roles/'.shipped('admin')->id, ['take' => ['core.roles.manage']])->assertUnprocessable();
});

it('lets only a short-lived token with a scope of its own change roles over the API (security review of S-1785)', function () {
    $tokens = app(ApiTokens::class);
    expect($tokens->create($this->admin, 'people', ['core:people'], 365)['token']->expires_at->diffInDays(now(), true))->toBeLessThanOrEqual(30)
        ->and(app(OauthApps::class)->scopes())->not->toHaveKey('core:people');
    $this->flushSession();
    auth()->forgetGuards();
    $role = shipped('employee')->id;
    $this->withToken($tokens->create($this->admin, 'admin', ['core:admin'])['secret']);
    $this->patchJson(route('api.v1.roles.update', $role), ['give' => ['core.users.manage']])->assertForbidden();
    $this->postJson(route('api.v1.roles.store'), ['from' => $role, 'name' => 'Copy'])->assertForbidden();
    $this->deleteJson(route('api.v1.roles.destroy', $role))->assertForbidden();
    $this->patchJson(route('api.v1.project_roles.update', roleInProjects('project_member')->id), ['give' => ['work.edit']])->assertForbidden();
});

it('copies only rights the page shows (security review of S-1785)', function () {
    app(TenantModules::class)->disable('timesheets');
    $this->post(route('admin.roles.store'), ['from' => shipped('employee')->id, 'name' => 'Trainee'])->assertRedirect();
    expect(shipped('employee')->permissionKeys())->toContain('timesheets.book')
        ->and(Role::query()->where('name', 'Trainee')->sole()->permissionKeys())->not->toContain('timesheets.book')->not->toBeEmpty();
});

it('refuses names that look like a shipped role or hide something (security review of S-1785)', function (string $name) {
    $this->post(route('admin.roles.store'), ['from' => shipped('employee')->id, 'name' => $name])->assertSessionHasErrors('name');
    expect(Role::query()->whereNotNull('name')->exists())->toBeFalse();
})->with(['Employee', ' administrator', 'Zaposlenik', "Train\u{200B}ee", "Trainee\u{202E}", "Two\nlines", "Administrator\u{3164}", "Service\u{00A0} agent"]);

it('leaves the administrator able to manage somebody with a right the administrator role lost (security review of S-1785)', function () {
    app(TenantModules::class)->enable('expenses');
    $person = User::factory()->create();
    app(RoleManager::class)->assign($person, shipped('employee'));
    $this->patch(route('admin.roles.update', shipped('admin')->id), ['take' => ['expenses.submit']])->assertSessionHasNoErrors()->assertRedirect();
    app(TenantModules::class)->disable('expenses');
    app(Permissions::class)->flush();

    $this->post(route('admin.users.deactivate', $person->id))->assertSessionHasNoErrors()->assertRedirect();
    expect($person->refresh()->deactivated_at)->not->toBeNull();
});
