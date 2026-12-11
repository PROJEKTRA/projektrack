<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Domain\Companies;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkPackage;

/*
 * S-0914: the command palette finds only what the person may open.
 */

beforeEach(function () {
    foreach (['crm', 'projects', 'timesheets'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->worker = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->worker, Role::query()->where('key', 'employee')->firstOrFail());
    app()->forgetScopedInstances();
    $company = app(Companies::class)->create(['company' => ['name' => 'GG Synthetic 100%', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE123456789'], 'address' => ['line1' => 'Weg 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'country_code' => 'DE']], $this->admin);
    $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    $this->project = app(Projects::class)->create(['name' => 'GG Operations', 'company_id' => $company->id, 'currency' => 'EUR', 'billing_model' => 'time_and_materials', 'status' => 'active'], $this->admin, $lead->id);
    app()->forgetScopedInstances();
    $this->find = function (User $user, string $words): array {
        app()->forgetScopedInstances();

        return collect($this->actingAs($user)->postJson('/search', ['words' => $words])->assertOk()->json('groups'))->mapWithKeys(fn (array $g): array => [$g['module'] => array_column($g['hits'], 'title')])->all();
    };
});

it('finds customers and projects, and offers to book time', function () {
    $package = WorkPackage::query()->where('project_id', $this->project->id)->first()
        ?? WorkPackage::query()->create(['project_id' => $this->project->id, 'wbs_code' => '1', 'path' => '1', 'sort_order' => 1, 'name' => 'Support', 'status' => 'open', 'billable' => true]);
    $found = ($this->find)($this->admin, 'gg op');
    expect($found['projects'])->toBe(['GG Operations'])
        ->and($found['timesheets'])->toBe(["{$package->wbs_code} {$package->name}"])
        ->and($found)->not->toHaveKey('crm');
    expect(($this->find)($this->admin, 'GG')['crm'])->toBe(['GG Synthetic 100%'])
        ->and(($this->find)($this->admin, '0%')['crm'])->toBe(['GG Synthetic 100%'])
        // A pattern of the database is plain text here.
        ->and(($this->find)($this->admin, 'G%c'))->toBe([]);
});

it('shows nothing a person may not open, and nothing of a module that is off', function () {
    expect(($this->find)($this->worker, 'gg'))->toBe([]);
    app(TenantModules::class)->disable('timesheets');
    expect(($this->find)($this->admin, 'gg'))->toHaveKeys(['crm', 'projects'])->not->toHaveKey('timesheets');
    auth()->logout();
    $this->postJson('/search', ['words' => 'gg'])->assertUnauthorized();
});
