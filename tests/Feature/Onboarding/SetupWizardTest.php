<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/*
 * S-1713: one guided setup over the steps of "Getting started", in the order of a first setup.
 */

beforeEach(function () {
    foreach (['invoices', 'rates'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
});

it('walks the open steps in the order of a first setup and starts at the first open one (S-1713)', function () {
    $this->actingAs($this->admin)->get('/setup')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('admin/Setup', false)
        ->where('steps', fn ($steps) => array_slice(array_column($steps->toArray(), 'label'), 0, 4) === ['core:dashboard.step.basics', 'invoices:dashboard.seller_step', 'core:dashboard.step.brand', 'invoices:dashboard.numbering_step'])
        ->where('current', 0));
});

it('is only for who may set the company up (S-1713)', function () {
    $employee = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();

    $this->actingAs($employee)->get('/setup')->assertForbidden();
});

it('resumes after a skipped step (S-1713)', function () {
    $this->actingAs($this->admin)->post('/dashboard/steps/skip', ['step' => 'core:dashboard.step.basics']);
    app()->forgetScopedInstances();

    $this->get('/setup')->assertInertia(fn (AssertableInertia $p) => $p->where('current', 1)->where('steps.0.skipped', true));
});

it('does not take the numbers of other documents for the invoice numbering (S-1713, review)', function () {
    DB::table('number_sequences')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => app(TenantContext::class)->current()->id, 'document_type' => 'quote', 'period_key' => '2026', 'next_value' => 2, 'created_at' => now(), 'updated_at' => now()]);

    $done = array_column($this->actingAs($this->admin)->get('/setup')->inertiaProps('steps'), 'done', 'label');

    expect($done['invoices:dashboard.numbering_step'])->toBeFalse();
});

it('opens by itself once, at the first sign-in of an administrator of a new company (S-1713)', function () {
    $this->tenant->forceFill(['setup_offered_at' => null])->save();
    $employee = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());
    $second = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($second, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();

    // Somebody who may not set the company up neither gets it nor uses it up.
    $this->actingAs($employee)->get('/dashboard')->assertOk();
    expect($this->tenant->refresh()->setup_offered_at)->toBeNull();

    $this->actingAs($this->admin)->get('/dashboard')->assertRedirect('/setup');
    $this->get('/setup')->assertOk();
    // Left without finishing: the overview opens, and no other administrator is sent there.
    $this->get('/dashboard')->assertOk();
    $this->actingAs($second)->get('/dashboard')->assertOk();
    expect($this->tenant->refresh()->setup_offered_at)->not->toBeNull();
});

it('does not open by itself for the companies of the tests and of the browser tests (S-1713)', function () {
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();

    expect($this->tenant->setup_offered_at)->not->toBeNull();
});
