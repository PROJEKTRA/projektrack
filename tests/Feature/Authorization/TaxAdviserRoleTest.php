<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\PermissionCatalog;
use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;

/*
 * S-1737, scenario "Adviser role": a system role for an external tax adviser that reads the
 * books and changes nothing.
 */

const ADVISER_RIGHTS = ['bank.view', 'invoices.view'];

beforeEach(function () {
    foreach (['invoices', 'bank', 'expenses'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->adviser = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->adviser, Role::query()->where('key', 'tax_adviser')->firstOrFail());
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

it('is a system role with two-factor that reads invoices and the bank and nothing else', function () {
    $role = Role::query()->where('key', 'tax_adviser')->firstOrFail();

    expect([$role->is_system, $role->is_portal, $role->requires_two_factor])->toBe([true, false, true])
        ->and($role->permissionKeys())->toBe(ADVISER_RIGHTS)
        ->and(array_values(array_filter(app(PermissionCatalog::class)->keys(), fn (string $key): bool => $this->adviser->can($key))))->toEqualCanonicalizing(ADVISER_RIGHTS);
});

it('is offered only rights to view by every module', function () {
    foreach (app(ModuleRegistry::class)->all() as $module) {
        foreach ($module->roleDefaults['tax_adviser'] ?? [] as $permission) {
            expect($permission)->toEndWith('.view');
        }
        expect($module->projectRoleDefaults['tax_adviser'] ?? [])->toBe([]);
    }
});

it('reads the invoices, the books for the accountant and the bank', function (string $url) {
    $this->actingAs($this->adviser)->get($url)->assertOk();
})->with(['/invoices', '/invoices/recurring', '/invoices/accounting', '/invoices/accounting/export?format=csv', '/bank', '/bank/cash']);

it('has no route that changes something behind a right it holds', function () {
    $open = [];
    foreach (Route::getRoutes() as $route) {
        if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === []) {
            continue;
        }
        $needed = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                $needed[] = substr($middleware, strlen('permission:'));
            }
        }
        if ($needed !== [] && array_diff($needed, ADVISER_RIGHTS) === []) {
            $open[] = $route->uri();
        }
    }

    expect($open)->toBe([]);
});

it('can not create or change documents or book anything', function (string $method, string $url) {
    $this->actingAs($this->adviser)->{$method}(str_replace('{id}', '01m9tesfy87850wf1hwsjbwp0w', $url), [])->assertForbidden();
})->with([
    ['post', '/invoices'], ['put', '/invoices/{id}'], ['delete', '/invoices/{id}'], ['post', '/invoices/{id}/finalize'],
    ['post', '/invoices/{id}/cancel'], ['post', '/invoices/{id}/payments'], ['put', '/invoices/{id}/note'],
    ['post', '/bank/accounts'], ['post', '/bank/accounts/{id}/import'], ['post', '/bank/transactions/{id}/match'],
    ['post', '/bank/transactions/{id}/receipts'], ['post', '/bank/cash/entries'], ['post', '/expenses'],
    ['post', '/dashboard/steps/skip'], ['post', '/admin/users'],
]);

it('gives companies that exist already the role once, with the rights of the modules they have used', function () {
    $role = Role::query()->where('key', 'tax_adviser')->firstOrFail();
    DB::table('role_permissions')->where('role_id', $role->id)->delete();
    DB::table('user_roles')->where('role_id', $role->id)->delete();
    $role->delete();
    DB::table('tenant_upgrades')->delete();
    $upgrade = require database_path('migrations/2026_12_23_230200_add_tax_adviser_role.php');

    $upgrade->up();
    $added = Role::query()->where('key', 'tax_adviser')->firstOrFail();
    expect([$added->is_system, $added->requires_two_factor, $added->template_key])->toBe([true, true, 'tax_adviser'])
        ->and($added->permissionKeys())->toBe(ADVISER_RIGHTS);

    app(RoleManager::class)->revokePermissions($added, ['bank.view']);
    $upgrade->up();
    expect($added->permissionKeys())->toBe(['invoices.view']);
});

// The list of projects feeds the dialog of a new invoice only; who may not create gets none.
it('is not given the projects of the company with the list of invoices', function () {
    app(TenantModules::class)->enable('projects');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    Project::query()->create(['number' => 'P-00001', 'name' => 'Secret', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    app()->forgetScopedInstances();

    $this->actingAs($this->adviser)->get('/invoices')->assertInertia(fn (AssertableInertia $page) => $page->where('projects', []));
});

// The update grants the role rights that exist already: that is no change of those rights.
it('leaves a right as it is when it is granted again', function () {
    $catalog = app(PermissionCatalog::class);
    $catalog->persist(['invoices.view']);
    $row = fn (): object => DB::table('permissions')->where('key', 'invoices.view')->sole();
    $before = $row();

    $this->travel(1)->hours();
    $catalog->persist(['invoices.view', 'bank.view']);
    expect($row())->toEqual($before);

    DB::table('permissions')->where('key', 'invoices.view')->update(['module_key' => 'old']);
    $catalog->persist(['invoices.view']);
    expect($row()->module_key)->toBe('invoices')->and($row()->updated_at)->not->toBe($before->updated_at);
});
