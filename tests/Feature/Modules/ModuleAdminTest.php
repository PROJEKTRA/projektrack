<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;

/*
 * BL-071: Admin > Modules switches modules on and off for the tenant, with
 * everything a module requires, never under a module that still needs it.
 */

beforeEach(function () {
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
});

function asModuleAdmin(): void
{
    test()->actingAs(test()->admin)->withSession(['auth.password_confirmed_at' => time()]);
}

it('lists the modules with their state and what switching on would bring along', function () {
    asModuleAdmin();
    app(TenantModules::class)->enable('crm');

    $this->get('/admin/modules')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('admin/Modules')
        ->where('modules', function ($rows): bool {
            $rows = collect($rows)->keyBy('key');

            return $rows['crm']['enabled'] === true && $rows['crm']['name'] === 'crm:module_name'
                && $rows['projects']['enabled'] === false && $rows['projects']['plan'] === ['projects']
                && $rows['timesheets']['plan'] === ['projects', 'timesheets'];
        }));
});

it('switches a module on with what it requires and off again, audited', function () {
    asModuleAdmin();

    $this->post('/admin/modules/timesheets/enable')->assertSessionHasNoErrors()->assertRedirect('/admin/modules');
    app()->forgetScopedInstances();
    expect(app(TenantModules::class)->enabled())->toContain('crm', 'projects', 'timesheets');

    // Still needed by time sheets: refused, with a message.
    $this->post('/admin/modules/projects/disable')->assertSessionHasErrors('module');
    app()->forgetScopedInstances();
    expect(app(TenantModules::class)->isEnabled('projects'))->toBeTrue();

    $this->post('/admin/modules/timesheets/disable')->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(TenantModules::class)->isEnabled('timesheets'))->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'modules.disabled')->where('actor_id', $this->admin->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'modules.enabled')->where('actor_id', $this->admin->id)->count())->toBe(3);
});

it('lets nobody else switch modules, and asks for the password first', function () {
    $employee = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());

    $this->actingAs($employee)->withSession(['auth.password_confirmed_at' => time()])->get('/admin/modules')->assertForbidden();
    $this->post('/admin/modules/crm/enable')->assertForbidden();

    // Without a fresh password: to the confirmation, nothing switched.
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => 0])->post('/admin/modules/crm/enable')->assertRedirect();
    app()->forgetScopedInstances();
    expect(app(TenantModules::class)->isEnabled('crm'))->toBeFalse();
});

it('knows no module that does not exist and switches nothing in another tenant', function () {
    asModuleAdmin();
    $this->post('/admin/modules/nothing/enable')->assertNotFound();

    $this->post('/admin/modules/crm/enable')->assertSessionHasNoErrors();
    $other = Tenant::factory()->create();
    expect(app(TenantContext::class)->run($other, function (): bool {
        app()->forgetScopedInstances();

        return app(TenantModules::class)->isEnabled('crm');
    }))->toBeFalse();
});

it('names the token and the address when a module is switched through the API (SEC-48)', function () {
    $created = app(ApiTokens::class)->create($this->admin, 'a', ['core:admin'], 30);
    $this->withToken($created['secret'])->postJson('/api/v1/modules/crm/enable')->assertOk();

    $entry = AuditEntry::query()->where('action', 'modules.enabled')->where('subject_id', 'crm')->sole();
    expect($entry->contextData()['api_token'] ?? null)->toBe($created['token']->id)->and($entry->ip_address)->toBe('127.0.0.1');
});

it('lists and switches modules through the API with an admin token, as the screen does', function () {
    app(TenantModules::class)->enable('crm');
    $admin = app(ApiTokens::class)->create($this->admin, 'a', ['core:admin'], 30)['secret'];
    $read = app(ApiTokens::class)->create($this->admin, 'r', ['core:read'], 30)['secret'];

    $list = $this->withToken($admin)->getJson('/api/v1/modules')->assertOk()->json('data');
    expect(collect($list)->firstWhere('key', 'timesheets'))->toMatchArray(['enabled' => false, 'plan' => ['projects', 'timesheets']]);

    $this->withToken($admin)->postJson('/api/v1/modules/timesheets/enable')->assertOk()->assertJsonPath('data.enabled', true);
    $this->withToken($admin)->postJson('/api/v1/modules/projects/disable')->assertUnprocessable()->assertJsonValidationErrors('module');
    $this->withToken($admin)->postJson('/api/v1/modules/nothing/enable')->assertNotFound();
    $this->withToken($admin)->postJson('/api/v1/modules/timesheets/disable')->assertOk()->assertJsonPath('data.enabled', false);
    expect(AuditEntry::query()->where('action', 'modules.disabled')->count())->toBe(1);
    app('auth')->forgetGuards();

    // A token without the admin scope changes nothing.
    $this->withToken($read)->postJson('/api/v1/modules/timesheets/enable')->assertForbidden();
    expect(app(TenantModules::class)->isEnabled('timesheets'))->toBeFalse();
});
