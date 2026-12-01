<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Dashboard\Dashboard;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Modules\Crm\Domain\Companies;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-0936 "Getting started": steps are checked by what anybody in the tenant
 * did, and only by what happened in that tenant.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->admin = gettingStartedUser('admin');
});

function gettingStartedUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/**
 * A customer, a project with one billable package, a rate and an employee on it; no time yet.
 *
 * @return array{0: User, 1: string}
 */
function gettingStartedProject(User $actor): array
{
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $actor);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = gettingStartedUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $actor);

    return [$employee, $package->id];
}

it('checks "book first time entry" as soon as anybody in the tenant books time, and progress grows', function () {
    [$employee, $package] = gettingStartedProject($this->admin);
    $steps = fn (): array => array_column($this->actingAs($this->admin)->get('/dashboard')->assertOk()->inertiaProps('steps'), 'done', 'label');

    $before = $steps();
    expect(array_keys($before))->toEqualCanonicalizing(['core:dashboard.step.team', 'rates:dashboard.step', 'crm:dashboard.step', 'projects:dashboard.step', 'timesheets:dashboard.step', 'service_reports:dashboard.step', 'invoices:dashboard.step'])
        ->and($before['timesheets:dashboard.step'])->toBeFalse();

    app(Timesheets::class)->book($employee, $package, '2026-11-02', 30, 'Analysis');

    $after = $steps();
    expect($after['timesheets:dashboard.step'])->toBeTrue()
        ->and(count(array_filter($after)))->toBe(count(array_filter($before)) + 1);
});

it('never checks a step by what happened in another tenant', function () {
    [$employee, $package] = gettingStartedProject($this->admin);
    app(Timesheets::class)->book($employee, $package, '2026-11-02', 30, 'Analysis');

    app(TenantContext::class)->run(Tenant::factory()->create(), function () {
        app(TenantModules::class)->enable('invoices');
        $done = array_column(app(Dashboard::class)->steps(), 'done', 'label');
        expect($done)->toHaveCount(7)->and(array_filter($done))->toBe([]);
    });
    expect(array_column(app(Dashboard::class)->steps(), 'done', 'label')['timesheets:dashboard.step'])->toBeTrue();
});
