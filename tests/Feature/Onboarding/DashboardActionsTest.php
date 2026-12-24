<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Inertia\Testing\AssertableInertia;

/*
 * S-1742: quick actions on the dashboard. A person sees only what they may do in modules that are on.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR']);
    foreach (['invoices', 'expenses', 'bank'] as $module) {
        app(TenantModules::class)->enable($module);
    }
});

function actionUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @return list<string> */
function quickActions(object $test, User $user): array
{
    $labels = $test->actingAs($user)->get('/dashboard')->inertiaProps('actions');

    return array_column($labels, 'label');
}

it('shows the quick actions a person may use', function () {
    // In this order: write an invoice, upload a receipt, assign payments.
    expect(quickActions($this, actionUser('controller')))->toBe(['invoices:dashboard.write', 'expenses:dashboard.upload', 'bank:dashboard.assign']);
    $actions = $this->actingAs(actionUser('controller'))->get('/dashboard')->inertiaProps('actions');
    $hrefs = array_column($actions, 'href', 'label');
    expect($hrefs['invoices:dashboard.write'])->toBe('/invoices?new=1')->and($hrefs['expenses:dashboard.upload'])->toBe('/expenses?new=1')->and($hrefs['bank:dashboard.assign'])->toBe('/bank');
});

it('does not offer an action the person may not use or a module that is off', function () {
    $employee = actionUser('employee');
    expect(quickActions($this, $employee))->toBe(['expenses:dashboard.upload']);

    app(TenantModules::class)->disable('bank');
    app(TenantModules::class)->disable('expenses');
    app()->forgetScopedInstances();
    expect(quickActions($this, actionUser('controller')))->toBe(['invoices:dashboard.write']);
});

it('sends the actions with the page', function () {
    $this->actingAs(actionUser('controller'))->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->has('actions', 3));
});
