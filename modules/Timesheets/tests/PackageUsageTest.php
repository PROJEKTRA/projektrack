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
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\PackageUse;
use Modules\Projects\Domain\NoPackageUse;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/*
 * BL-055: a pasted work package is not taken back while time hangs on it.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    $this->travelTo('2026-11-05 09:00:00');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->worker = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->worker, Role::query()->where('key', 'employee')->firstOrFail());
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->worker->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $this->base = "/projects/{$project->id}/work-packages/paste";
    $this->paste = $this->actingAs($this->admin)->postJson($this->base, ['rows' => [['name' => 'Consulting']]])->assertCreated()->json('paste_id');
    $this->package = WorkPackage::query()->sole();
});

it('refuses the undo while time is booked on a package', function () {
    app(Timesheets::class)->book($this->worker, $this->package->id, '2026-11-03', 60, null);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1);
});

it('refuses the undo while a timer runs on a package', function () {
    app(Timers::class)->start($this->worker, $this->package->id);

    expect(app(PackageUse::class)->used([$this->package->id]))->toBe([$this->package->id]);
    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1);
});

it('lets the database refuse when the module does not know of the use', function () {
    app(Timesheets::class)->book($this->worker, $this->package->id, '2026-11-03', 60, null);
    app()->bind(PackageUse::class, NoPackageUse::class);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1);
});

it('takes the paste back when nothing hangs on it', function () {
    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertOk();

    expect(WorkPackage::query()->count())->toBe(0);
});
