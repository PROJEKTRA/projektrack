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
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\ExchangeRate;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\Rates\Domain\Valuation;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1831: which rate counts and why, and no rate that is obviously a slip.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('rates');
    $this->travelTo('2026-11-05 09:00:00');
    $this->controller = whichUser('controller');
    $this->employee = whichUser('employee');
    $this->company = whichCompany('C-00001');
    $this->project = whichProject('P-00001', $this->company);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true], null);
});

function whichUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function whichCompany(string $number): Company
{
    return Company::query()->create(['number' => $number, 'name' => "Demo {$number}", 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function whichProject(string $number, Company $company): Project
{
    $project = Project::query()->create(['number' => $number, 'name' => $number, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ([test()->employee, test()->controller] as $user) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    }

    return $project;
}

function whichRate(string $scope, ?string $id, string $rate, string $kind = 'sales', ?string $role = null): RateRule
{
    return app(Rates::class)->add($scope, $id, $rate, 'EUR', '2026-01-01', test()->controller, $kind, $role);
}

/** @return array<string, string> kind => rate frozen at the approval of one hour */
function whichFrozen(string $packageId, ?string $role = null): array
{
    $times = app(Timesheets::class);
    $entry = $times->book(test()->employee, $packageId, '2026-11-03', 60, null, jobRoleId: $role);
    $times->submitWeek(test()->employee, '2026-11-03');
    $times->approve(test()->controller, [$entry->id]);

    return Valuation::query()->where('time_entry_id', $entry->id)->orderBy('kind')->pluck('rate', 'kind')->all();
}

/** Where the page of the project sends somebody to set a rate; null when it has one. */
function whichMissing(): ?string
{
    app()->forgetScopedInstances();
    $said = null;
    test()->actingAs(test()->controller)->get('/projects/'.test()->project->id)->assertOk()->assertInertia(function (AssertableInertia $p) use (&$said): void {
        $said = $p->toArray()['props']['project']['rate_missing'];
    });

    return $said;
}

it('takes the value by the job of the project and the cost by the job of the person, and says so (S-1831)', function () {
    [$senior, $consultant] = [JobRole::query()->create(['name' => 'Senior']), JobRole::query()->create(['name' => 'Consultant'])];
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $senior->id, 'valid_from' => '2026-01-01']);
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $consultant->id]);
    foreach ([[$senior, '150', '90'], [$consultant, '100', '60']] as [$role, $sales, $cost]) {
        whichRate('job_role', $role->id, $sales);
        whichRate('job_role', $role->id, $cost, 'cost');
    }
    expect(whichFrozen($this->package->id, $consultant->id))->toBe(['cost' => '90.0000', 'sales' => '100.0000']);
});

it('keeps the rate agreed on a work package, and the rate of a second customer (S-1831)', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'S-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $agreed = app(WorkBreakdown::class)->add($this->project, ['name' => 'Agreed', 'billable' => true, 'contract_id' => $contract->id], null);
    whichRate('work_package', $agreed->id, '85.5');
    whichRate('contract', $contract->id, '120');
    whichRate('company', $this->company->id, '110');
    $other = whichProject('P-00002', $second = whichCompany('C-00002'));
    $theirs = app(WorkBreakdown::class)->add($other, ['name' => 'Work', 'billable' => true], null);
    whichRate('company', $second->id, '95');
    // Later the first customer pays more: nothing of the second one changes.
    app(Rates::class)->add('company', $this->company->id, '130', 'EUR', '2026-11-01', $this->controller);

    $rate = fn (string $package): ?string => app(Rates::class)->resolve($this->employee->id, $package, '2026-11-03')?->rate;
    expect([$rate($agreed->id), $rate($this->package->id), $rate($theirs->id)])->toBe(['85.5000', '130.0000', '95.0000']);
});

it('says on the project that its time has no rate yet, as long as none can price it (S-1831)', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'S-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $url = "/rates?project={$this->project->id}";
    // A rate of a contract without a work package on it, of a role nobody has here, of another person, one that ended, and a cost rate.
    $role = JobRole::query()->create(['name' => 'Consultant']);
    whichRate('contract', $contract->id, '95');
    whichRate('project', $this->project->id, '95', role: $role->id);
    whichRate('job_role', $role->id, '95');
    whichRate('user', whichUser('employee')->id, '95');
    app(Rates::class)->end(whichRate('tenant', null, '95'), '2026-11-04', $this->controller);
    whichRate('tenant', null, '60', 'cost');
    expect(whichMissing())->toBe($url);
    // The dialog opens with the project chosen.
    $this->get($url)->assertInertia(fn (AssertableInertia $p) => $p->where('prefill', ['scope' => 'project', 'scope_id' => $this->project->id]));

    $this->package->update(['contract_id' => $contract->id]);
    expect(whichMissing())->toBeNull();
    $this->package->update(['contract_id' => null]);
    expect(whichMissing())->toBe($url);
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $role->id]);
    expect(whichMissing())->toBeNull();
});

it('says nothing about a rate where none is needed, or to somebody who may not set one (S-1831)', function () {
    expect(whichMissing())->not->toBeNull();
    $lead = whichUser('project_lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $this->actingAs($lead)->get("/projects/{$this->project->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('project.rate_missing', null));

    $this->package->update(['billable' => false]);
    expect(whichMissing())->toBeNull();
    $this->package->update(['billable' => true]);
    $this->project->update(['billing_model' => 'fixed_price']);
    expect(whichMissing())->toBeNull();
});

it('refuses a sales rate of 0 and takes a cost of 0 (S-1831)', function () {
    $data = ['scope' => 'tenant', 'currency' => 'EUR', 'valid_from' => '2026-11-01'];
    foreach (['0', '0,00', '0.0000'] as $zero) {
        $this->actingAs($this->controller)->post('/rates', [...$data, 'rate' => $zero])->assertSessionHasErrors(['rate' => __('rates:errors.sales_zero')]);
    }
    $this->post('/rates', [...$data, 'rate' => '0', 'kind' => 'cost'])->assertSessionHasNoErrors()->assertRedirect();
    $this->post('/rates', [...$data, 'rate' => '0,01'])->assertSessionHasNoErrors()->assertRedirect();

    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.override_entry']);
    app()->forgetScopedInstances();
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);
    $this->actingAs($this->controller->fresh())->post("/rates/entries/{$entry->id}", ['rate' => '0', 'currency' => 'EUR', 'reason' => 'agreed with the customer'])->assertSessionHasErrors(['rate' => __('rates:errors.sales_zero')]);
});

it('refuses first and last days from 2100 on, and exchange rates before 1970 (S-1831)', function () {
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'tenant', 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2100-01-01'])->assertSessionHasErrors('valid_from');
    $this->post('/rates', ['scope' => 'tenant', 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2099-12-31'])->assertSessionHasNoErrors();
    $rule = RateRule::query()->sole();
    $this->post("/rates/{$rule->id}/end", ['valid_to' => '9999-12-31'])->assertSessionHasErrors('valid_to');
    $held = UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => JobRole::query()->create(['name' => 'Senior'])->id, 'valid_from' => '2026-01-01']);
    $this->post("/rates/job-roles/{$held->id}/end", ['valid_to' => '2100-01-01'])->assertSessionHasErrors('valid_to');
    $this->post('/rates/exchange', ['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0,9', 'rate_date' => '0001-01-01'])->assertSessionHasErrors('rate_date');
});

it('refuses a job role that differs only in case or spaces, and names the one there is (S-1831)', function () {
    $role = JobRole::query()->create(['name' => 'Viši savjetnik']);
    foreach (['viši savjetnik', 'VIŠI  SAVJETNIK'] as $name) {
        $this->actingAs($this->controller)->post('/rates/job-roles', ['name' => $name])->assertSessionHasErrors(['name' => __('rates:errors.role_similar', ['name' => 'Viši savjetnik'])]);
    }
    // Its own name may change in case; another role may not take it.
    $this->put("/rates/job-roles/{$role->id}", ['name' => 'Viši Savjetnik'])->assertSessionHasNoErrors();
    $other = JobRole::query()->create(['name' => 'Savjetnik']);
    $this->put("/rates/job-roles/{$other->id}", ['name' => 'viši savjetnik'])->assertSessionHasErrors('name');
    // Two that were alike before stay, and one of them can be retired. MySQL and MariaDB never held two.
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        return;
    }
    $twin = JobRole::query()->create(['name' => 'SAVJETNIK']);
    $this->put("/rates/job-roles/{$twin->id}", ['name' => 'SAVJETNIK', 'retired' => true])->assertSessionHasNoErrors();
    expect($twin->refresh()->retired_at)->not->toBeNull();
});

it('lists rates and exchange rates by the API, the cost only to who may see it (S-1831)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    whichRate('tenant', null, '0');
    $sales = whichRate('company', $this->company->id, '95');
    $cost = whichRate('tenant', null, '60', 'cost');
    Sanctum::actingAs($this->controller->fresh(), ['rates:read']);
    $this->getJson('/api/v1/rates/rules')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('pages', 1);
    $this->getJson('/api/v1/rates/rules?kind=cost')->assertOk()->assertExactJson(['data' => [['id' => $cost->id, 'kind' => 'cost', 'scope' => 'tenant', 'scope_id' => null, 'job_role_id' => null, 'rate' => '60.0000', 'currency' => 'EUR', 'valid_from' => '2026-01-01', 'valid_to' => null]], 'page' => 1, 'pages' => 1]);
    $this->getJson('/api/v1/rates/rules?kind=other')->assertJsonValidationErrors('kind');
    $day = ['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0,9', 'rate_date' => '2026-11-03'];
    $this->postJson('/api/v1/rates/exchange', $day)->assertForbidden();

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.view_cost']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->controller->fresh(), ['rates:read', 'rates:write']);
    expect(collect($this->getJson('/api/v1/rates/rules')->assertOk()->json('data'))->pluck('kind')->unique()->all())->toBe(['sales'])
        ->and($this->getJson('/api/v1/rates/rules?kind=cost')->assertOk()->json('data'))->toBe([]);

    $made = $this->postJson('/api/v1/rates/exchange', $day)->assertCreated()->json();
    expect($made)->toMatchArray(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0.9000000000', 'rate_date' => '2026-11-03'])->and(ExchangeRate::query()->sole()->created_by)->toBe($this->controller->id);
    $this->postJson('/api/v1/rates/exchange', [...$day, 'to_currency' => 'BAM', 'from_currency' => 'EUR'])->assertJsonValidationErrors(['rate' => __('rates:errors.fixed')]);
    $this->getJson('/api/v1/rates/exchange')->assertOk()->assertExactJson(['data' => [$made], 'page' => 1, 'pages' => 1]);
    expect($sales->refresh()->rate)->toBe('95.0000');

    app()->forgetScopedInstances();
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    Sanctum::actingAs($this->employee->fresh(), ['rates:read']);
    $this->getJson('/api/v1/rates/rules')->assertForbidden();
    $this->getJson('/api/v1/rates/exchange')->assertForbidden();
});
