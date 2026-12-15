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
use Modules\ServiceReports\Domain\ServiceReport;

/*
 * BL-102: a paste of work packages is not taken back while a service report was
 * made for one of its packages; the report has no foreign key to a package.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    app(TenantModules::class)->enable('service_reports');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->base = "/projects/{$this->project->id}/work-packages/paste";
    $this->paste = $this->actingAs($this->admin)->postJson($this->base, ['rows' => [['name' => 'Consulting']]])->assertCreated()->json('paste_id');
    $this->package = WorkPackage::query()->sole();
});

function reportFor(string $scope, ?string $scopeId): ServiceReport
{
    return ServiceReport::query()->create([
        'number' => 'SR-2026-0001', 'version' => 1, 'project_id' => test()->project->id, 'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'locale' => 'en',
        'with_amounts' => false, 'snapshot' => '{}', 'content_hash' => str_repeat('a', 64), 'created_by' => test()->admin->id, 'scope' => $scope, 'scope_id' => $scopeId,
    ]);
}

it('refuses the undo while a service report was made for a package', function () {
    reportFor('work_package', $this->package->id);

    $message = $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->json('errors.paste_id.0');

    expect($message)->toContain('service report')->and(WorkPackage::query()->count())->toBe(1);
});

it('takes the paste back when the report is for the whole project', function () {
    reportFor('project', null);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertOk();

    expect(WorkPackage::query()->count())->toBe(0);
});
