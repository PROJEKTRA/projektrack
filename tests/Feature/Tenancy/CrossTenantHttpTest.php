<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\SkippedStep;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\CompanyDay;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpenseRate;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-0902, S-0906: every module route over HTTP, from a second tenant with the ids
 * of the first, and from users without the right. Routes are read from the router,
 * so a new one fails here until it is covered.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    app(TenantModules::class)->enable('absences');
    app(TenantModules::class)->enable('quotes');
    app(TenantModules::class)->enable('expenses');
    $this->home = $this->tenant;
    $this->ids = xtWorld();
    $this->before = xtState();
    $this->other = Tenant::factory()->withDomain('other.test')->create();
    [$this->intruder, $this->foreignProject] = app(TenantContext::class)->run($this->other, function () {
        app(TenantModules::class)->enable('invoices');
        app(TenantModules::class)->enable('absences');
        app(TenantModules::class)->enable('quotes');
        app(TenantModules::class)->enable('expenses');
        app()->forgetScopedInstances();
        $intruder = xtUser('admin');
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Intruder customer', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Intruder project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        return [$intruder, $project];
    });
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function xtUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @return array<string, string> route parameter => id of the first tenant */
function xtWorld(): array
{
    $admin = xtUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE00 0000', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $admin);
    app()->forgetScopedInstances();
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Victim customer', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'zugferd'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Billing', 'email' => 'billing@customer.test', 'invoice_recipient' => true]],
    ], $admin);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Victim project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $contract->id], null);
    $worker = xtUser('employee');
    $member = ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $worker->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $rule = app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $admin);
    $jobRole = JobRole::query()->create(['name' => 'Junior Consultant']);
    $assignment = UserJobRole::query()->create(['user_id' => $worker->id, 'job_role_id' => $jobRole->id, 'valid_from' => '2026-01-01']);
    $approved = app(Timesheets::class)->book($worker, $package->id, '2026-10-05', 60, 'Analysis');
    app(Timesheets::class)->submitWeek($worker, '2026-10-05');
    app(Timesheets::class)->approve($admin, [$approved->id]);
    $submitted = app(Timesheets::class)->book($worker, $package->id, '2026-10-13', 30, 'Waiting');
    app(Timesheets::class)->submitWeek($worker, '2026-10-13');
    // A running timer of the first tenant, which no request of the second may stop.
    app(Timers::class)->start($worker, $package->id);
    $report = app(Reports::class)->generate($project->id, '2026-10-01', '2026-10-31', true, $admin);
    $line = ['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard'];
    $draft = app(Invoices::class)->draft($company->id, '2026-10-01', '2026-10-31', [$line], $admin);
    $issued = app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draft($company->id, '2026-10-01', '2026-10-31', [$line], $admin), $admin);
    // An absence of the first tenant that waits, and a day off of its company.
    $absence = app(Absences::class)->request($worker, ['type' => 'vacation', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'half_start' => false, 'half_end' => false, 'note' => 'Victim note', 'deputy_id' => null]);
    $companyDay = CompanyDay::query()->create(['day' => '2026-12-24', 'name' => 'Victim closure']);
    // A quote of the first tenant that waits for its customer.
    $quote = app(Quotes::class)->create($company->id, 'Victim quote', $admin);
    app(Quotes::class)->save($quote, ['title' => 'Victim quote', 'valid_until' => '2026-12-31', 'discount_ppm' => 0, 'intro' => null, 'closing' => null, 'lines' => [['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Victim work', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '100', 'unit_cost' => '60', 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included']]], $admin, true);
    app(Quotes::class)->send($quote, [], $admin);
    // An expense of the first tenant that waits, and the rate it was counted at.
    $expenseRate = ExpenseRate::query()->create(['type' => 'mileage', 'name' => 'Victim car', 'rate' => '0.30', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    $expense = Expense::query()->create(['user_id' => $worker->id, 'project_id' => $project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Victim trip', 'quantity' => '10', 'rate_id' => $expenseRate->id, 'unit_rate' => '0.30', 'amount_minor' => 300, 'tax_minor' => 0, 'currency' => 'EUR', 'rebillable' => true, 'status' => 'submitted']);
    app()->forgetScopedInstances();

    return [
        'company' => $company->id, 'project' => $project->id, 'contract' => $contract->id, 'package' => $package->id, 'member' => $member->id, 'rule' => $rule->id,
        'entry' => $approved->id, 'report' => $report->id, 'invoice' => $issued->id, 'assignment' => $assignment->id,
        'absence' => $absence->id, 'person' => $worker->id, 'company_day' => $companyDay->id, 'quote' => $quote->id, 'expense' => $expense->id, 'expense_rate' => $expenseRate->id,
        // Not in addresses.
        'draft' => $draft->id, 'submitted' => $submitted->id, 'worker' => $worker->id, 'job_role' => $jobRole->id,
    ];
}

/**
 * The tenant-owned models of the Community modules, read from the folders, so
 * a new model is part of "changes nothing" without being listed here.
 *
 * @return list<class-string<Model>>
 */
function xtModuleModels(): array
{
    $models = [];
    foreach (glob(base_path('modules/*/Domain/*.php')) ?: [] as $file) {
        $class = 'Modules\\'.basename(dirname($file, 2)).'\\Domain\\'.basename($file, '.php');
        if (class_exists($class) && is_subclass_of($class, Model::class) && in_array(BelongsToTenant::class, class_uses_recursive($class), true)) {
            $models[] = $class;
        }
    }

    return $models;
}

/** @return array<string, string> everything of the first tenant, as stored */
function xtState(): array
{
    return app(TenantContext::class)->run(test()->home, function (): array {
        $state = [];
        // Every model of every module (BL-033).
        foreach (xtModuleModels() as $model) {
            $state[$model] = $model::query()->orderBy('id')->get()->toJson();
        }

        return $state;
    });
}

/** @return array<string, mixed> input that passes validation, so a refusal is about the right and not about the input */
function xtPayload(string $name): array
{
    $company = ['name' => 'Taken over', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 1, 'einvoice_format' => 'pdf'];

    return [
        'crm.companies.update' => $company,
        'api.v1.crm.companies.update' => $company,
        'projects.update' => ['name' => 'Taken over', 'company_id' => test()->ids['company'], 'billing_model' => 'internal', 'currency' => 'EUR'],
        'projects.members.store' => ['user_id' => test()->intruder->id, 'project_role_id' => test()->intruder->id],
        'projects.contracts.store' => ['number' => 'X', 'contract_type' => 'retainer', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0],
        'projects.contracts.update' => ['number' => 'X', 'contract_type' => 'retainer', 'status' => 'closed', 'rounding_minutes' => 60, 'minimum_minutes' => 0],
        'projects.wbs.store' => ['name' => 'X', 'billable' => true],
        'projects.wbs.update' => ['name' => 'X', 'billable' => false],
        'projects.wbs.move' => ['parent_id' => null, 'place' => 0],
        'api.v1.projects.wbs.people' => ['owner_id' => null, 'assignee_ids' => []],
        'rates.end' => ['valid_to' => '2026-12-31'],
        'rates.end_role' => ['valid_to' => '2026-10-31'],
        'api.v1.rates.end_role' => ['valid_to' => '2026-10-31'],
        'rates.entry_rate' => ['rate' => '1', 'currency' => 'EUR', 'reason' => 'A reason that is long enough'],
        'api.v1.rates.entry_rate' => ['rate' => '1', 'currency' => 'EUR', 'reason' => 'A reason that is long enough'],
        'absences.people.update' => ['year' => 2026, 'halves' => 1, 'carried_halves' => 0],
        'api.v1.absences.people.update' => ['year' => 2026, 'halves' => 1, 'carried_halves' => 0],
        'quotes.update' => $quote = ['title' => 'Taken over', 'valid_until' => '2026-12-31', 'lines' => []],
        'api.v1.quotes.update' => $quote,
        'quotes.decide' => $decision = ['decision' => 'accept', 'decided_on' => '2026-11-05'],
        'api.v1.quotes.decide' => $decision,
        'quotes.project' => $start = ['name' => 'Taken over', 'start_date' => '2026-12-01'],
        'api.v1.quotes.project' => $start,
        'expenses.update' => $trip = ['project_id' => test()->ids['project'], 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Taken over', 'quantity' => '1'],
        'api.v1.expenses.update' => $trip,
        'expenses.rates.end' => ['valid_to' => '2026-11-03'],
        'api.v1.expenses.rates.end' => ['valid_to' => '2026-11-03'],
        'invoices.expenses.store' => ['ids' => [test()->ids['expense']]],
        'api.v1.invoices.expenses.store' => ['ids' => [test()->ids['expense']]],
        'timesheets.correct' => ['minutes' => 0, 'reason' => 'x'],
        'timesheets.approvals.decide' => ['ids' => [test()->ids['submitted']], 'decision' => 'approve'],
        'service_reports.store' => ['project_id' => test()->ids['project'], 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'],
        'invoices.update' => ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []],
        'invoices.finalize' => ['seen' => str_repeat('0', 64)],
        'invoices.credit' => ['reason' => 'x', 'lines' => ['1' => '1']],
        'invoices.tax_case' => ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'A reason that is long enough'],
        'invoices.pay' => ['amount' => '1', 'paid_on' => '2026-11-05'],
        'invoices.send' => ['recipients' => ['billing@customer.test']],
        'invoices.fiscal' => ['fiscal_reference' => 'FR-TEST-0001'],
        'api.v1.invoices.update' => ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []],
        'api.v1.invoices.finalize' => ['seen' => str_repeat('0', 64)],
        'api.v1.invoices.credit' => ['reason' => 'x', 'lines' => ['1' => '1']],
        'api.v1.invoices.tax_case' => ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'A reason that is long enough'],
        'api.v1.invoices.pay' => ['amount' => '1', 'paid_on' => '2026-11-05'],
        'api.v1.invoices.currency' => ['currency' => 'BAM'],
        'api.v1.invoices.send' => ['recipients' => ['billing@customer.test']],
        'api.v1.invoices.fiscal' => ['fiscal_reference' => 'FR-TEST-0001'],
    ][$name] ?? [];
}

/**
 * The address of a route on a host; a signed route (S-0954) gets a valid
 * signature for the user, so the checks behind the signature are tested.
 *
 * @param  array<string, string>|null  $signed  route parameters of a signed route
 */
function xtUrl(string $root, string $name, string $path, ?array $signed): string
{
    if ($signed === null) {
        return "{$root}/{$path}";
    }
    URL::forceRootUrl($root);
    try {
        return URL::temporarySignedRoute($name, now()->addMinutes(5), [...$signed, 'for' => auth()->id()]);
    } finally {
        URL::forceRootUrl(null);
    }
}

/** @return list<array{0: string, 1: string, 2: string, 3: array<string, string>|null}> name, method, path of every module route, parameters of a signed one */
function xtRoutes(bool $api, bool $withIdsOnly): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RouteDefinition $route */
        $module = collect($route->gatherMiddleware())->first(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'module:'));
        // Licensing runs on the instance of the licensor only and cannot be switched on elsewhere.
        if ($module === null || $module === 'module:licensing' || str_starts_with($route->uri(), 'api/') !== $api || ($withIdsOnly && $route->parameterNames() === [])) {
            continue;
        }
        $path = $route->uri();
        $parameters = [];
        foreach ($route->parameterNames() as $parameter) {
            // The file format of a report download is no id.
            $value = $parameter === 'format' ? 'pdf' : null;
            if ($value === null) {
                expect(test()->ids)->toHaveKey($parameter);
                $value = test()->ids[$parameter];
            }
            $path = str_replace('{'.$parameter.'}', $value, $path);
            $parameters[$parameter] = $value;
        }
        $routes[] = [(string) $route->getName(), array_values(array_diff($route->methods(), ['HEAD']))[0], $path, in_array('signed', $route->gatherMiddleware(), true) ? $parameters : null];
    }
    expect($routes)->not->toBe([]);

    return $routes;
}

it('compares every model of every module', function () {
    expect(xtModuleModels())->toContain(Company::class, Invoice::class, ServiceReport::class, TimeEntry::class, RateRule::class, ProjectMember::class)
        ->and(count(xtModuleModels()))->toBeGreaterThanOrEqual(26)
        ->and(array_keys($this->before))->toHaveCount(count(xtModuleModels()));
});

it('answers every web address with an id of another tenant as missing and changes nothing', function () {
    $this->actingAs($this->intruder);
    // The same user works in the own tenant: the refusals below are about the ids.
    $this->get('http://other.test/invoices')->assertOk();
    $this->get("http://other.test/projects/{$this->foreignProject->id}")->assertOk();

    $wrong = [];
    foreach (xtRoutes(false, true) as [$name, $method, $path, $signed]) {
        foreach ($name !== '' && str_starts_with($name, 'invoices.') ? [$path, str_replace($this->ids['invoice'], $this->ids['draft'], $path)] : [$path] as $address) {
            $status = $this->call($method, xtUrl('http://other.test', $name, $address, $signed), xtPayload($name))->getStatusCode();
            if ($status !== 404) {
                $wrong[] = "{$method} {$name}: {$status}";
            }
        }
    }

    expect($wrong)->toBe([])->and(xtState())->toBe($this->before);
});

it('answers every API address with an id of another tenant as missing and changes nothing', function () {
    $secret = app(TenantContext::class)->run($this->other, fn (): string => app(ApiTokens::class)->create($this->intruder, 't', ['crm:read', 'crm:write', 'projects:read', 'projects:write', 'timesheets:read', 'timesheets:write', 'service_reports:read', 'service_reports:write', 'invoices:read', 'invoices:write', 'invoices:issue', 'rates:write', 'absences:read', 'absences:write', 'rates:read', 'quotes:read', 'quotes:write', 'expenses:read', 'expenses:write'], 30)['secret']);
    $this->withToken($secret)->getJson('http://other.test/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->foreignProject->id);
    $this->getJson('http://other.test/api/v1/crm/companies')->assertOk()->assertJsonCount(1, 'data');

    $wrong = [];
    foreach (xtRoutes(true, true) as [$name, $method, $path]) {
        $status = $this->json($method, "http://other.test/{$path}", xtPayload($name))->getStatusCode();
        if ($status !== 404) {
            $wrong[] = "{$method} {$name}: {$status}";
        }
    }
    expect($wrong)->toBe([]);
    $this->postJson('http://other.test/api/v1/invoices/from-report', ['report_id' => $this->ids['report']])->assertNotFound();
    $this->putJson('http://other.test/api/v1/timesheets/entries', ['work_package_id' => $this->ids['package'], 'date' => '2026-11-03', 'minutes' => 60])->assertUnprocessable();
    $this->getJson('http://other.test/api/v1/timesheets/entries?from=2026-10-01&to=2026-10-31')->assertOk()->assertJsonCount(0, 'data');
    // The intruder has no timer; the running timer of the first tenant stays.
    $this->postJson('http://other.test/api/v1/timesheets/timer/stop', ['ended_at' => '2026-11-05T09:00'])->assertOk()->assertExactJson(['minutes' => 0]);
    expect(xtState())->toBe($this->before);
});

it('never accepts the token of one tenant at another', function () {
    $secret = app(TenantContext::class)->run($this->other, fn (): string => app(ApiTokens::class)->create($this->intruder, 't', ['projects:read'], 30)['secret']);

    $this->withToken($secret)->getJson('http://localhost/api/v1/projects')->assertUnauthorized();
});

it('refuses ids of another tenant inside the input', function () {
    $this->actingAs($this->intruder);
    $at = fn (string $path): string => "http://other.test/{$path}";
    $project = "projects/{$this->foreignProject->id}";
    $ids = $this->ids;
    $period = ['project_id' => $ids['project'], 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'];
    $memberRole = app(TenantContext::class)->run($this->other, fn (): string => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id);

    $this->post($at('projects'), ['name' => 'x', 'company_id' => $ids['company'], 'billing_model' => 'internal', 'currency' => 'EUR'])->assertSessionHasErrors('company_id');
    $this->post($at("{$project}/members"), ['user_id' => $ids['worker'], 'project_role_id' => $memberRole])->assertNotFound();
    $this->post($at("{$project}/work-packages"), ['name' => 'x', 'billable' => true, 'parent_id' => $ids['package']])->assertNotFound();
    $this->post($at("{$project}/work-packages"), ['name' => 'x', 'billable' => true, 'contract_id' => $ids['contract']])->assertSessionHasErrors('contract_id');
    $this->put($at("{$project}/contracts/{$ids['contract']}"), xtPayload('projects.contracts.update'))->assertNotFound();
    // S-0942: a person of the first tenant is never owner or assignee in the second.
    $own = app(TenantContext::class)->run($this->other, fn (): string => app(WorkBreakdown::class)->add($this->foreignProject, ['name' => 'Own', 'billable' => true], null)->id);
    $this->put($at("{$project}/work-packages/{$own}"), ['name' => 'Own', 'billable' => true, 'owner_id' => $ids['worker']])->assertSessionHasErrors('owner_id');
    $this->put($at("{$project}/work-packages/{$own}"), ['name' => 'Own', 'billable' => true, 'assignee_ids' => [$ids['worker']]])->assertSessionHasErrors('assignee_ids');
    $this->delete($at("{$project}/members/{$ids['member']}"))->assertNotFound();
    $this->putJson($at('timesheets/cells'), ['work_package_id' => $ids['package'], 'date' => '2026-11-03', 'minutes' => 60])->assertUnprocessable()->assertJsonValidationErrors('work_package_id');
    $this->putJson($at('timesheets/cells'), ['work_package_id' => $ids['package'], 'date' => '2026-10-13', 'minutes' => 0]);
    $this->post($at('timesheets/timer'), ['work_package_id' => $ids['package']])->assertSessionHasErrors('work_package_id');
    $this->post($at('timesheets/approvals'), ['ids' => [$ids['submitted']], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post($at('timesheets/approvals'), ['ids' => [$ids['submitted']], 'decision' => 'reject', 'reason' => 'x'])->assertSessionHasNoErrors();
    $this->post($at('absences/approvals'), ['ids' => [$ids['absence']], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post($at('absences'), ['type' => 'vacation', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'deputy_id' => $ids['worker']])->assertSessionHasErrors('deputy_id');
    $this->post($at('expenses/approvals'), ['ids' => [$ids['expense']], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post($at('expenses'), ['project_id' => $ids['project'], 'type' => 'hotel', 'spent_on' => '2026-11-03', 'description' => 'X', 'amount' => '1'])->assertSessionHasErrors('project_id');
    $this->post($at('quotes'), ['company_id' => $ids['company'], 'title' => 'X'])->assertNotFound();
    foreach (['project' => 'project', 'company' => 'company', 'user' => 'worker', 'job_role' => 'job_role'] as $scope => $key) {
        $this->post($at('rates'), ['scope' => $scope, 'scope_id' => $ids[$key], 'rate' => '1', 'currency' => 'EUR', 'valid_from' => '2026-01-01'])->assertSessionHasErrors('scope_id');
    }
    $this->post($at('rates/job-roles/assign'), ['user_id' => $ids['worker'], 'job_role_id' => $ids['job_role'], 'valid_from' => '2026-01-01'])->assertNotFound();
    $this->post($at('rates/margin/value'), ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
    $this->post($at('service-reports'), $period)->assertNotFound();
    $this->post($at('invoices'), ['company_id' => $ids['company'], 'service_from' => '2026-10-01', 'service_to' => '2026-10-31'])->assertNotFound();
    $this->post($at('invoices/from-time'), $period)->assertNotFound();
    $this->post($at('invoices/from-report'), ['report_id' => $ids['report']])->assertNotFound();
    $this->put($at("admin/users/{$ids['worker']}"), ['roles' => []])->assertNotFound();

    expect(xtState())->toBe($this->before);
    app(TenantContext::class)->run($this->other, function () {
        expect(Invoice::query()->count())->toBe(0)->and(ServiceReport::query()->count())->toBe(0)->and(RateRule::query()->count())->toBe(0)->and(TimeEntry::query()->count())->toBe(0)->and(ProjectMember::query()->count())->toBe(0);
    });
});

// S-0936: a skipped step of "Getting started" belongs to the tenant that skipped it.
it('keeps a skipped step in the tenant that skipped it', function () {
    $this->actingAs($this->intruder)->post('http://other.test/dashboard/steps/skip', ['step' => 'crm:dashboard.step'])->assertRedirect();
    $this->postJson('http://other.test/dashboard/steps/undo', ['step' => 'crm:dashboard.step']);
    $this->post('http://other.test/dashboard/steps/skip', ['step' => 'projects:dashboard.step'])->assertRedirect();

    expect(app(TenantContext::class)->run($this->home, fn (): int => SkippedStep::query()->count()))->toBe(0)
        ->and(app(TenantContext::class)->run($this->other, fn (): array => SkippedStep::query()->pluck('step')->all()))->toBe(['projects:dashboard.step']);
});

it('lists nothing of another tenant', function (string $path) {
    $page = (string) $this->actingAs($this->intruder)->get("http://other.test/{$path}")->assertOk()->getContent();

    foreach ($this->ids as $key => $id) {
        expect(str_contains($page, $id))->toBeFalse("{$path} shows {$key}");
    }
    expect($page)->not->toContain('Victim');
})->with(['crm/companies', 'projects', 'timesheets?date=2026-10-05', 'timesheets/day?date=2026-10-13', 'timesheets/approvals', 'timesheets/periods?month=2026-10', 'rates', 'rates/margin?from=2026-10-01&to=2026-10-31', 'service-reports', 'invoices', 'invoices?show=open', 'admin/users', 'dashboard', 'absences?year=2026', 'absences/team?month=2026-12', 'absences/approvals', 'absences/manage?year=2026', 'quotes', 'expenses?month=2026-11', 'expenses/approvals?month=2026-11', 'expenses/rates']);

it('refuses every module route a role does not hold and changes nothing', function (?string $role, array $allowed) {
    $user = $role === null ? User::factory()->withTwoFactor()->create(['locale' => 'en']) : xtUser($role);
    app()->forgetScopedInstances();
    $this->actingAs($user);

    $wrong = [];
    foreach (xtRoutes(false, false) as [$name, $method, $path, $signed]) {
        if (in_array($name, $allowed, true)) {
            continue;
        }
        $status = $this->call($method, xtUrl('http://localhost', $name, $path, $signed), xtPayload($name))->getStatusCode();
        // Hidden reports look like missing ones.
        $expected = str_starts_with($name, 'service_reports.') && str_contains($path, $this->ids['report']) ? 404 : 403;
        if ($status !== $expected) {
            $wrong[] = "{$method} {$name}: {$status}";
        }
    }

    expect($wrong)->toBe([])->and(xtState())->toBe($this->before);
})->with([
    'no role' => [null, ['expenses.receipt', 'projects.index']],
    // An absence one may not decide on is answered as missing.
    'employee' => ['employee', ['expenses.index', 'expenses.store', 'expenses.submit', 'expenses.update', 'expenses.destroy', 'absences.cancel', 'absences.index', 'absences.store', 'absences.team', 'expenses.receipt', 'projects.index', 'timesheets.index', 'timesheets.day', 'timesheets.book', 'timesheets.timer.start', 'timesheets.timer.stop', 'timesheets.timer.discard', 'timesheets.submit']],
    'external' => ['external', ['expenses.index', 'expenses.store', 'expenses.submit', 'expenses.update', 'expenses.destroy', 'expenses.receipt', 'projects.index', 'timesheets.index', 'timesheets.day', 'timesheets.book', 'timesheets.timer.start', 'timesheets.timer.stop', 'timesheets.timer.discard', 'timesheets.submit']],
    'project lead of no project' => ['project_lead', ['expenses.index', 'expenses.store', 'expenses.submit', 'expenses.update', 'expenses.destroy', 'absences.cancel', 'quotes.index', 'quotes.store', 'quotes.show', 'quotes.update', 'quotes.discard', 'quotes.pdf', 'quotes.docx', 'quotes.send', 'quotes.link', 'quotes.decide', 'quotes.project', 'absences.index', 'absences.store', 'absences.team', 'expenses.receipt', 'projects.index', 'projects.store', 'crm.companies.index', 'crm.companies.show', 'timesheets.index', 'timesheets.day', 'timesheets.book', 'timesheets.timer.start', 'timesheets.timer.stop', 'timesheets.timer.discard', 'timesheets.submit']],
]);
