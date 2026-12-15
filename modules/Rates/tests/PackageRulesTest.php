<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\SurchargeRule;

/*
 * BL-102: a paste of work packages is not taken back while a rate rule or a
 * surcharge rule is set for one of its packages; nothing else would refuse it,
 * the rules have no foreign key to a package.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    app(TenantModules::class)->enable('rates');
    $admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->base = "/projects/{$project->id}/work-packages/paste";
    $this->paste = $this->actingAs($admin)->postJson($this->base, ['rows' => [['name' => 'Consulting']]])->assertCreated()->json('paste_id');
    $this->package = WorkPackage::query()->sole();
});

it('refuses the undo while a rate rule is set for a package', function () {
    RateRule::query()->create(['kind' => 'sales', 'scope' => 'work_package', 'scope_id' => $this->package->id, 'rate' => '95', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);

    $message = $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->json('errors.paste_id.0');

    expect($message)->toContain('rate rules')->and(WorkPackage::query()->count())->toBe(1);
});

it('refuses the undo while a surcharge rule is set for a package', function () {
    SurchargeRule::query()->create(['kind' => 'night', 'scope' => 'work_package', 'scope_id' => $this->package->id, 'mode' => 'percent', 'value' => '25', 'valid_from' => '2026-01-01']);

    $message = $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->json('errors.paste_id.0');

    expect($message)->toContain('surcharge rules')->and(WorkPackage::query()->count())->toBe(1);
});

it('takes the paste back when the rules are for the project or the whole tenant only', function () {
    RateRule::query()->create(['kind' => 'sales', 'scope' => 'project', 'scope_id' => $this->package->project_id, 'rate' => '95', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    RateRule::query()->create(['kind' => 'sales', 'scope' => 'tenant', 'scope_id' => null, 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertOk();

    expect(WorkPackage::query()->count())->toBe(0);
});
