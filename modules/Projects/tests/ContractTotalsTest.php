<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\WorkValues;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ContractBudgetAlert;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Http\ProjectView;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-0942 planned cost of a work package against approved time, value and
 * cost; S-0944 and S-0945 totals per contract (BL-044). Money in minor units,
 * time in whole minutes.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->controller = ctUser('controller');
    $this->employee = ctUser('employee');
    $this->lead = ctUser('project_lead');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ctJoin($this->employee, 'project_member');
    ctJoin($this->lead, 'project_lead');
    // Rounded up to 15 minutes with a minimum of 15, and a budget of 10 h.
    $this->contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minutes' => 600, 'rounding_minutes' => 15, 'minimum_minutes' => 15]);
    $this->other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-04', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $this->contract->id, 'planned_minutes' => 600], null);
    $this->second = app(WorkBreakdown::class)->add($this->project, ['name' => 'Operations', 'billable' => true, 'contract_id' => $this->other->id], null);
    $this->loose = app(WorkBreakdown::class)->add($this->project, ['name' => 'Internal', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    app(Rates::class)->add('tenant', null, '60', 'EUR', '2026-01-01', $this->controller, 'cost');
});

function ctUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function ctJoin(User $user, string $role): void
{
    ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
}

/** Booked, submitted and approved. */
function ctApproved(WorkPackage $package, string $date, int $minutes): TimeEntry
{
    $entry = app(Timesheets::class)->book(test()->employee, $package->id, $date, $minutes, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);

    return $entry->refresh();
}

/** @return array<string, mixed> the project as the page shows it to the user */
function ctPage(User $user): array
{
    $project = test()->actingAs($user)->get('/projects/'.test()->project->id)->assertOk()->inertiaProps('project');
    expect($project)->toBeArray();

    return $project;
}

/** @return array<string, mixed> */
function ctPackage(User $user, WorkPackage $package): array
{
    return collect(ctPage($user)['work_packages'])->firstWhere('id', $package->id);
}

/** @return array<string, mixed> */
function ctTotals(User $user, Contract $contract): array
{
    return collect(ctPage($user)['contracts'])->firstWhere('id', $contract->id)['totals'];
}

function ctSeller(): void
{
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], ctUser('admin'));
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $changes */
function ctPackageInput(array $changes = []): array
{
    return array_replace(['name' => 'Consulting', 'billable' => true, 'contract_id' => test()->contract->id, 'planned_minutes' => 600], $changes);
}

it('compares the plan of a work package with its approved time, value and cost (S-0942)', function () {
    $this->actingAs($this->controller)->put("/projects/{$this->project->id}/work-packages/{$this->package->id}", ctPackageInput(['planned_cost_minor' => 60000]))->assertSessionHasNoErrors();
    ctApproved($this->package, '2026-11-03', 90);
    // Not approved yet: not part of the actual figures.
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-17', 30, 'Draft');

    expect(ctPackage($this->controller, $this->package))->toMatchArray([
        'planned_minutes' => 600, 'approved_minutes' => 90, 'billable_minutes' => 90, 'booked_minutes' => 120,
        'planned_cost_minor' => 60000, 'cost_minor' => 9000, 'without_cost' => 0, 'sales_minor' => 15000, 'without_sales' => 0,
    ]);
    // A project lead sees time, never cost or sales values.
    $lead = ctPackage($this->lead, $this->package);
    expect($lead)->toMatchArray(['planned_minutes' => 600, 'approved_minutes' => 90, 'billable_minutes' => 90])
        ->and($lead)->not->toHaveKeys(['planned_cost_minor', 'cost_minor', 'without_cost', 'sales_minor', 'without_sales']);
});

it('lets only people who may see cost set the planned cost of a work package (S-0942)', function () {
    $url = "/projects/{$this->project->id}/work-packages/{$this->package->id}";
    $this->actingAs($this->controller)->put($url, ctPackageInput(['planned_cost_minor' => -1]))->assertSessionHasErrors('planned_cost_minor');
    $this->put($url, ctPackageInput(['planned_cost_minor' => 1_000_000_000_001]))->assertSessionHasErrors('planned_cost_minor');
    $this->put($url, ctPackageInput(['planned_cost_minor' => 45050]))->assertSessionHasNoErrors();
    expect($this->get("/projects/{$this->project->id}")->inertiaProps('form.can.cost'))->toBeTrue();

    $this->actingAs($this->lead)->put($url, ctPackageInput(['planned_cost_minor' => 1]))->assertForbidden();
    // The lead's own changes keep the planned cost the lead cannot see.
    $this->put($url, ctPackageInput(['name' => 'Consulting and design']))->assertSessionHasNoErrors();
    expect($this->package->refresh()->planned_cost_minor)->toBe(45050)->and($this->package->name)->toBe('Consulting and design')
        ->and($this->get("/projects/{$this->project->id}")->inertiaProps('form.can.cost'))->toBeFalse();

    $this->actingAs($this->lead)->post("/projects/{$this->project->id}/work-packages", ['name' => 'New', 'billable' => true, 'planned_cost_minor' => 100])->assertForbidden();
    $this->actingAs($this->controller)->post("/projects/{$this->project->id}/work-packages", ['name' => 'New', 'billable' => true, 'planned_cost_minor' => 100])->assertSessionHasNoErrors();
    expect(WorkPackage::query()->where('name', 'New')->sole()->planned_cost_minor)->toBe(100);
});

it('sums the approved time of a contract, its rounded billable time and the budget left (S-0944)', function () {
    // 22 minutes are billed as 30 by the rule of the contract; the original 22 count against the budget (ADR-0010).
    ctApproved($this->package, '2026-11-03', 22);
    ctApproved($this->second, '2026-11-03', 60);
    ctApproved($this->loose, '2026-11-03', 45);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-17', 120, 'Not approved');

    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 22, 'billable_minutes' => 30, 'budget_minutes' => 600, 'remaining_minutes' => 578, 'sales_minor' => 5000, 'cost_minor' => 2200])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 60, 'billable_minutes' => 60, 'budget_minutes' => null, 'remaining_minutes' => null, 'sales_minor' => 10000, 'cost_minor' => 6000]);
    $lead = ctTotals($this->lead, $this->contract);
    expect($lead)->toMatchArray(['approved_minutes' => 22, 'billable_minutes' => 30])
        ->and($lead)->not->toHaveKeys(['budget_minutes', 'remaining_minutes', 'sales_minor', 'cost_minor', 'planned_cost_minor', 'invoiced_minutes', 'not_invoiced_minutes', 'invoiced_sales_minor', 'not_invoiced_sales_minor']);
});

it('runs the budget of a contract over without hiding it (S-0944)', function () {
    $this->contract->update(['budget_minutes' => 60]);
    ctApproved($this->package, '2026-11-03', 90);

    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 90, 'remaining_minutes' => -30]);
});

it('values each day of a contract with the rate of its day and leaves out values it cannot add (rate change, currencies)', function () {
    // From the middle of the month the rate is 120.
    app(Rates::class)->add('tenant', null, '120', 'EUR', '2026-11-15', $this->controller);
    ctApproved($this->second, '2026-11-10', 60);
    ctApproved($this->second, '2026-11-16', 60);
    expect(ctTotals($this->controller, $this->other))->toMatchArray(['sales_minor' => 22000, 'without_sales' => 0, 'cost_minor' => 12000, 'without_cost' => 0]);

    // A sales rate in another currency without a rate of exchange leaves the entry without a value: counted, never guessed.
    app(Rates::class)->add('user', $this->employee->id, '110', 'USD', '2026-01-01', $this->controller);
    ctApproved($this->second, '2026-11-17', 60);
    expect(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 180, 'sales_minor' => 22000, 'without_sales' => 1, 'cost_minor' => 18000, 'without_cost' => 0])
        ->and(ctPackage($this->controller, $this->second))->toMatchArray(['sales_minor' => 22000, 'without_sales' => 1]);

    // Values in euro are not added to a project that now bills in another currency.
    $this->project->update(['currency' => 'USD']);
    expect(ctTotals($this->controller, $this->other))->toMatchArray(['sales_minor' => 0, 'without_sales' => 3, 'cost_minor' => 0, 'without_cost' => 3]);
});

it('leaves an issued invoice as it is when its time is corrected by API (S-1869)', function () {
    ctSeller();
    $entry = ctApproved($this->second, '2026-11-04', 480);
    $invoice = app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    $line = fn (): array => (array) DB::table('invoice_lines')->where('invoice_id', $invoice->id)->sole();
    $before = $line();
    expect((int) $before['minutes'])->toBe(480);

    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->controller->fresh(), 't', ['timesheets:approve'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson("/api/v1/timesheets/entries/{$entry->id}/corrections", ['minutes' => 450, 'reason' => 'Left earlier'])->assertCreated();
    app('auth')->forgetGuards();
    $this->withoutToken();

    expect($line())->toEqual($before)
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['billable_minutes' => 450, 'invoiced_minutes' => 480, 'not_invoiced_minutes' => -30]);
});

it('splits the billable time of a contract into invoiced and not yet invoiced, corrections included (S-0945)', function () {
    ctSeller();
    $entry = ctApproved($this->package, '2026-11-03', 60);
    ctApproved($this->second, '2026-11-04', 30);
    $draft = app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller);

    // A draft is not an invoice yet.
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['billable_minutes' => 60, 'invoiced_minutes' => 0, 'not_invoiced_minutes' => 60, 'sales_minor' => 10000, 'invoiced_sales_minor' => 0, 'not_invoiced_sales_minor' => 10000]);

    $invoice = app(Invoices::class)->finalizeUnseen($draft, $this->controller);
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['invoiced_minutes' => 60, 'not_invoiced_minutes' => 0, 'invoiced_sales_minor' => 10000, 'not_invoiced_sales_minor' => 0])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['invoiced_minutes' => 30, 'not_invoiced_minutes' => 0, 'invoiced_sales_minor' => 5000]);

    // A correction after the invoice is not on it: 15 minutes and their value are to be credited.
    app(Timesheets::class)->correct($this->controller, $entry, 45, 'Shorter than booked.');
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 45, 'billable_minutes' => 45, 'invoiced_minutes' => 60, 'not_invoiced_minutes' => -15, 'sales_minor' => 7500, 'invoiced_sales_minor' => 10000, 'not_invoiced_sales_minor' => -2500, 'remaining_minutes' => 555]);

    // A cancelled invoice bills nothing any more.
    app(Invoices::class)->cancel($invoice, $this->controller);
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['invoiced_minutes' => 0, 'not_invoiced_minutes' => 45, 'invoiced_sales_minor' => 0, 'not_invoiced_sales_minor' => 7500]);
});

it('reads the figures of a project with a fixed number of queries, summed in the database (performance budget)', function () {
    ctSeller();
    ctApproved($this->package, '2026-11-03', 60);
    $count = function (): int {
        app(ProjectView::class)->details($this->project->refresh(), $this->controller);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ProjectView::class)->details($this->project->refresh(), $this->controller);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // Agreed prices also read what was invoiced; their time is on an invoice from before the contract was changed.
    $this->other->update(['contract_type' => 'retainer']);
    $before = $count();
    foreach (range(1, 4) as $i) {
        $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => "SOW-2026-1{$i}", 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0, 'budget_minutes' => 600]);
        $package = app(WorkBreakdown::class)->add($this->project, ['name' => "More {$i}", 'billable' => true, 'contract_id' => $contract->id], null);
        ctApproved($package, '2026-11-0'.(3 + $i), 30);
        ctApproved($package, '2026-11-1'.$i, 30);
    }
    app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    Contract::query()->where('number', 'like', 'SOW-2026-1%')->update(['contract_type' => 'retainer']);

    expect($count())->toBe($before)
        ->and(collect(ctPage($this->controller)['contracts'])->sum('totals.invoiced_minutes'))->toBe(300);
});

it('sets the plan of a work package over the API only with scope, permission and the right to see cost (S-0942)', function () {
    foreach (['controller', 'project_lead', 'employee'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
    $token = function (User $user, array $scopes): string {
        app('auth')->forgetGuards();

        return app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    };
    $url = "/api/v1/projects/{$this->project->id}/work-packages/{$this->package->id}/plan";

    $this->withToken($token($this->controller, ['projects:read']))->putJson($url, ['planned_minutes' => 1200])->assertForbidden();
    $this->withToken($token($this->employee, ['projects:write']))->putJson($url, ['planned_minutes' => 1200])->assertForbidden();
    // The planned cost also needs the scopes of rates (SEC-26).
    $this->withToken($token($this->controller, ['projects:write', 'rates:write']))->putJson($url, ['planned_cost_minor' => 'much'])->assertUnprocessable();
    $this->withToken($token($this->controller, ['projects:write', 'rates:write', 'rates:read']))->putJson($url, ['planned_minutes' => 1200, 'planned_cost_minor' => 50000])
        ->assertOk()->assertJson(['id' => $this->package->id, 'planned_minutes' => 1200, 'planned_cost_minor' => 50000]);

    $lead = $token($this->lead, ['projects:write', 'projects:read']);
    $this->withToken($lead)->putJson($url, ['planned_cost_minor' => 1])->assertForbidden();
    $response = $this->withToken($lead)->putJson($url, ['planned_minutes' => 900])->assertOk();
    expect($response->json())->not->toHaveKey('planned_cost_minor')
        ->and($this->package->refresh()->planned_minutes)->toBe(900)->and($this->package->planned_cost_minor)->toBe(50000);

    // The figures of the contracts come with the project.
    ctApproved($this->package, '2026-11-03', 30);
    $this->withToken($lead)->getJson("/api/v1/projects/{$this->project->id}")->assertOk()
        ->assertJsonPath('contracts.0.totals.approved_minutes', 30)->assertJsonMissingPath('contracts.0.totals.sales_minor');
});

it('never counts the time, values or invoices of another tenant', function () {
    ctSeller();
    ctApproved($this->package, '2026-11-03', 60);
    app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    expect(app(ApprovedMinutes::class)->byWorkPackage($this->project->id))->toHaveKey($this->package->id)
        ->and(app(WorkValues::class)->byWorkPackage($this->project->id, 'EUR'))->toHaveKey($this->package->id)
        ->and(app(BilledWork::class)->byWorkPackage($this->project->id, 'EUR'))->toHaveKey($this->package->id);

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, function () {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Foreign', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        return [$project, app(WorkBreakdown::class)->add($project, ['name' => 'Foreign', 'billable' => true], null)];
    });
    app(TenantContext::class)->run($other, function () {
        expect(app(ApprovedMinutes::class)->byWorkPackage($this->project->id))->toBe([])
            ->and(app(WorkValues::class)->byWorkPackage($this->project->id, 'EUR'))->toBe([])
            ->and(app(BilledWork::class)->byWorkPackage($this->project->id, 'EUR'))->toBe([]);
    });

    $this->actingAs($this->controller)->put("/projects/{$foreign[0]->id}/work-packages/{$foreign[1]->id}", ctPackageInput(['planned_cost_minor' => 1]))->assertNotFound();
    $this->put("/projects/{$this->project->id}/work-packages/{$foreign[1]->id}", ctPackageInput(['planned_cost_minor' => 1]))->assertNotFound();
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $this->withToken(app(ApiTokens::class)->create($this->controller, 't', ['projects:write'], 30)['secret'])
        ->putJson("/api/v1/projects/{$foreign[0]->id}/work-packages/{$foreign[1]->id}/plan", ['planned_minutes' => 1])->assertNotFound();
    expect(app(TenantContext::class)->run($other, fn () => $foreign[1]->refresh()->planned_minutes))->toBeNull();
});

it('values the time of a work package as the invoice line does, rounded once per package and rate (FIN-08)', function () {
    ctSeller();
    app(Rates::class)->add('tenant', null, '95', 'EUR', '2026-11-01', $this->controller);
    // 10 minutes at 95.00 are 15.8333 each; rounded once the three are 47.50, rounded each 47.49.
    foreach (['2026-11-03', '2026-11-04', '2026-11-05'] as $day) {
        ctApproved($this->second, $day, 10);
    }
    expect(ctPackage($this->controller, $this->second))->toMatchArray(['billable_minutes' => 30, 'sales_minor' => 4750])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['sales_minor' => 4750]);

    $invoice = app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    expect((int) $invoice->lines()->sum('net_minor'))->toBe(4750)
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['invoiced_sales_minor' => 4750, 'not_invoiced_sales_minor' => 0]);
});

it('refuses to change the currency of a project once money or time is held in it (FIN-10)', function () {
    $url = "/projects/{$this->project->id}";
    $input = fn (string $currency, array $more = []): array => ['name' => 'GG', 'company_id' => $this->company->id, 'billing_model' => 'time_and_material', 'currency' => $currency, ...$more];
    // Nothing held yet: the currency may change.
    $this->actingAs($this->controller)->put($url, $input('USD'))->assertSessionHasNoErrors();
    $this->put($url, $input('EUR'))->assertSessionHasNoErrors();

    $this->package->update(['planned_cost_minor' => 100]);
    $this->put($url, $input('USD'))->assertSessionHasErrors('currency');
    $this->package->update(['planned_cost_minor' => null]);

    $this->put($url, $input('EUR', ['budget_minor' => 5000]))->assertSessionHasNoErrors();
    $this->put($url, $input('USD'))->assertSessionHasErrors('currency');
    $this->put($url, $input('USD', ['budget_minor' => null]))->assertSessionHasErrors('currency');
    $this->project->update(['budget_minor' => null]);

    ctApproved($this->package, '2026-11-03', 60);
    $this->put($url, $input('USD'))->assertSessionHasErrors('currency');
    // The rest of the project may still change.
    $this->put($url, $input('EUR', ['name' => 'GG renamed']))->assertSessionHasNoErrors();
    expect($this->project->refresh()->currency)->toBe('EUR')->and($this->project->name)->toBe('GG renamed');
});

it('knows whether a project has an invoice, a draft included (FIN-10)', function () {
    ctSeller();
    ctApproved($this->package, '2026-11-03', 60);
    expect(app(BilledWork::class)->hasInvoices($this->project->id))->toBeFalse();

    app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller);
    expect(app(BilledWork::class)->hasInvoices($this->project->id))->toBeTrue();
});

it('counts invoiced entries without a value in the project currency instead of losing them (FIN-10)', function () {
    ctSeller();
    ctApproved($this->package, '2026-11-03', 60);
    app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['invoiced_minutes' => 60, 'invoiced_sales_minor' => 10000, 'invoiced_without_sales' => 0]);

    // A currency changed before the refusal existed: the invoiced time is counted, its value not guessed.
    $this->project->update(['currency' => 'USD']);
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['invoiced_minutes' => 60, 'invoiced_sales_minor' => 0, 'invoiced_without_sales' => 1]);
    expect(ctTotals($this->lead, $this->contract))->not->toHaveKey('invoiced_without_sales');
});

it('counts the work packages of a contract without a planned cost (FIN-11)', function () {
    app(WorkBreakdown::class)->add($this->project, ['name' => 'Design', 'billable' => true, 'contract_id' => $this->contract->id], null);
    $this->package->update(['planned_cost_minor' => 60000]);

    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['planned_cost_minor' => 60000, 'without_planned_cost' => 1])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['planned_cost_minor' => null, 'without_planned_cost' => 1])
        ->and(ctTotals($this->lead, $this->contract))->not->toHaveKey('without_planned_cost');
});

it('names the sales value plainly and notes how it is rounded, in every language of the module (FIN-11, FIN-08)', function () {
    $strings = fn (string $locale): array => json_decode((string) file_get_contents(__DIR__."/../lang/{$locale}/projects.json"), true);
    expect($strings('en')['figures.value'])->toBe('Sales value (net, at rates)')
        ->and($strings('en'))->toHaveKeys(['figures.value_note', 'figures.credit', 'figures.credit_value', 'figures.invoiced_without_sales', 'figures.without_planned_cost', 'errors.currency_held', 'errors.planned_hours', 'errors.planned_cost']);
    foreach (['bs', 'de', 'ar'] as $locale) {
        expect($strings($locale))->toHaveKeys(['figures.value', 'figures.value_note', 'figures.credit', 'figures.credit_value', 'figures.invoiced_without_sales', 'figures.without_planned_cost', 'errors.currency_held', 'errors.planned_hours', 'errors.planned_cost'])
            ->and($strings($locale)['figures.value'])->not->toBe('Sales value (net, at rates)');
    }
});

it('gives an API token sales, cost and invoiced figures only with the scopes of rates and invoices (SEC-26)', function () {
    ctSeller();
    $this->package->update(['planned_cost_minor' => 60000]);
    ctApproved($this->package, '2026-11-03', 60);
    app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $get = function (array $scopes): array {
        app('auth')->forgetGuards();
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        $project = $this->withToken($secret)->getJson("/api/v1/projects/{$this->project->id}")->assertOk()->json();

        return [collect($project['contracts'])->firstWhere('id', $this->contract->id)['totals'], collect($project['work_packages'])->firstWhere('id', $this->package->id)];
    };
    $money = ['sales_minor', 'without_sales', 'cost_minor', 'without_cost', 'planned_cost_minor'];
    $invoiced = ['invoiced_minutes', 'not_invoiced_minutes', 'invoiced_sales_minor', 'not_invoiced_sales_minor', 'invoiced_without_sales'];

    [$totals, $package] = $get(['projects:read']);
    expect($totals)->toMatchArray(['approved_minutes' => 60])->not->toHaveKeys([...$money, ...$invoiced])
        ->and($package)->toMatchArray(['approved_minutes' => 60])->not->toHaveKeys($money);

    [$totals, $package] = $get(['projects:read', 'invoices:read']);
    expect($totals)->toMatchArray(['invoiced_minutes' => 60])->not->toHaveKeys([...$money, 'invoiced_sales_minor']);

    [$totals, $package] = $get(['projects:read', 'rates:read', 'invoices:read']);
    expect($totals)->toHaveKeys([...$money, ...$invoiced])->toMatchArray(['sales_minor' => 10000, 'invoiced_sales_minor' => 10000])
        ->and($package)->toMatchArray(['planned_cost_minor' => 60000, 'cost_minor' => 6000]);

    // A session is not narrowed by scopes.
    expect(ctTotals($this->controller, $this->contract))->toHaveKeys([...$money, ...$invoiced]);
});

it('sets the planned cost over the API only with the scope to change rates (SEC-26)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $token = function (array $scopes): string {
        app('auth')->forgetGuards();

        return app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
    };
    $url = "/api/v1/projects/{$this->project->id}/work-packages/{$this->package->id}/plan";

    $this->withToken($token(['projects:write']))->putJson($url, ['planned_cost_minor' => 100])->assertForbidden();
    $this->withToken($token(['projects:write', 'rates:read']))->putJson($url, ['planned_cost_minor' => 100])->assertForbidden();
    $response = $this->withToken($token(['projects:write']))->putJson($url, ['planned_minutes' => 60])->assertOk();
    expect($response->json())->not->toHaveKey('planned_cost_minor')->and($this->package->refresh()->planned_cost_minor)->toBeNull();

    $this->withToken($token(['projects:write', 'rates:write', 'rates:read']))->putJson($url, ['planned_cost_minor' => 100])
        ->assertOk()->assertJson(['planned_cost_minor' => 100]);
});

/*
 * P-4 (QA report 0.10, section 6): time counts at the contract its work
 * package had when the time was booked. A package moved to another contract
 * takes no history along.
 */

it('counts time at the contract its work package had when it was booked, also its value, cost and invoice (P-4)', function () {
    ctSeller();
    $early = ctApproved($this->package, '2026-11-03', 60);
    // Booked before the move and approved after it: still time of the first contract.
    $draft = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 30, 'Draft') ?? throw new LogicException('Not booked.');
    $this->actingAs($this->controller)->put("/projects/{$this->project->id}/work-packages/{$this->package->id}", ctPackageInput(['contract_id' => $this->other->id]))->assertSessionHasNoErrors();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-04');
    app(Timesheets::class)->approve($this->controller, [$draft->id]);
    ctApproved($this->package, '2026-11-10', 45);

    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 90, 'billable_minutes' => 90, 'remaining_minutes' => 510, 'sales_minor' => 15000, 'cost_minor' => 9000])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 45, 'billable_minutes' => 45, 'sales_minor' => 7500, 'cost_minor' => 4500])
        // The work package itself shows all of its time.
        ->and(ctPackage($this->controller, $this->package))->toMatchArray(['approved_minutes' => 135, 'billable_minutes' => 135, 'sales_minor' => 22500, 'cost_minor' => 13500]);

    app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['invoiced_minutes' => 90, 'not_invoiced_minutes' => 0, 'invoiced_sales_minor' => 15000, 'not_invoiced_sales_minor' => 0])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['invoiced_minutes' => 45, 'not_invoiced_minutes' => 0, 'invoiced_sales_minor' => 7500, 'not_invoiced_sales_minor' => 0]);

    // A correction belongs to the contract of the entry it corrects.
    app(Timesheets::class)->correct($this->controller, $early, 45, 'Shorter than booked.');
    expect(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 75, 'billable_minutes' => 75, 'not_invoiced_minutes' => -15, 'not_invoiced_sales_minor' => -2500])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 45, 'not_invoiced_minutes' => 0]);
});

it('warns at the hour budget of a contract only for time booked on it, not for the history of a package moved onto it (P-4)', function () {
    ctApproved($this->package, '2026-11-03', 480);
    $this->other->update(['budget_minutes' => 600]);
    $this->package->update(['contract_id' => $this->other->id]);
    ctApproved($this->package, '2026-11-04', 30);

    expect(ContractBudgetAlert::query()->where('contract_id', $this->contract->id)->where('budget', 'hours')->pluck('threshold_pct')->all())->toBe([70])
        ->and(ContractBudgetAlert::query()->where('contract_id', $this->other->id)->count())->toBe(0)
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 30, 'remaining_minutes' => 570]);
});

it('fills the contract of time booked before with the contract its work package has now (P-4)', function () {
    $entry = ctApproved($this->package, '2026-11-03', 60);
    $correction = app(Timesheets::class)->correct($this->controller, $entry, 45, 'Shorter than booked.');
    $loose = ctApproved($this->loose, '2026-11-03', 30);
    $draft = app(Timesheets::class)->book($this->employee, $this->second->id, '2026-11-17', 30, 'Draft') ?? throw new LogicException('Not booked.');
    // A package moved before the update: only its contract of now is known.
    $moving = app(WorkBreakdown::class)->add($this->project, ['name' => 'Moving', 'billable' => true, 'contract_id' => $this->other->id], null);
    $moved = ctApproved($moving, '2026-11-04', 15);
    $moving->update(['contract_id' => $this->contract->id]);
    $before = DB::table('time_entries')->orderBy('id')->get(['id', 'duration_minutes', 'billable_minutes', 'status', 'approved_at', 'updated_at'])->toArray();
    // As before the column existed; approved entries are never changed through the model.
    DB::table('time_entries')->update(['contract_id' => null]);

    (require base_path('modules/Timesheets/Database/Migrations/2026_12_10_100100_fill_contract_of_time_entries.php'))->up();

    expect(DB::table('time_entries')->whereIn('id', [$entry->id, $correction->id, $moved->id])->pluck('contract_id')->unique()->all())->toBe([$this->contract->id])
        ->and(DB::table('time_entries')->where('id', $draft->id)->value('contract_id'))->toBe($this->other->id)
        ->and(DB::table('time_entries')->where('id', $loose->id)->value('contract_id'))->toBeNull()
        // Nothing else of an entry changes.
        ->and(DB::table('time_entries')->orderBy('id')->get(['id', 'duration_minutes', 'billable_minutes', 'status', 'approved_at', 'updated_at'])->toArray())->toEqual($before)
        ->and(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 60]);
});

/*
 * P-5 (QA report 0.10, section 6): a parent work package shows its own figures
 * and those including its sub-packages.
 */

it('shows a parent work package with its own figures and with those of its sub-packages included (P-5)', function () {
    ctSeller();
    $this->other->update(['contract_type' => 'retainer']);
    $count = function (): int {
        app(ProjectView::class)->details($this->project->refresh(), $this->controller);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ProjectView::class)->details($this->project->refresh(), $this->controller);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $this->package->update(['planned_cost_minor' => 60000]);
    ctApproved($this->package, '2026-11-03', 60);
    $before = $count();

    $child = app(WorkBreakdown::class)->add($this->project, ['name' => 'Workshops', 'billable' => true, 'contract_id' => $this->contract->id, 'planned_minutes' => 120, 'planned_cost_minor' => 20000], $this->package->id);
    $grandchild = app(WorkBreakdown::class)->add($this->project, ['name' => 'Preparation', 'billable' => true, 'contract_id' => $this->other->id, 'planned_minutes' => 60], $child->id);
    ctApproved($child, '2026-11-03', 30);
    ctApproved($grandchild, '2026-11-04', 15);
    app(Timesheets::class)->book($this->employee, $grandchild->id, '2026-11-17', 30, 'Not approved');

    $parent = ctPackage($this->controller, $this->package);
    // Its own figures stay as they were.
    expect($parent)->toMatchArray(['planned_minutes' => 600, 'booked_minutes' => 60, 'approved_minutes' => 60, 'billable_minutes' => 60, 'sales_minor' => 10000, 'planned_cost_minor' => 60000, 'cost_minor' => 6000])
        ->and($parent['including_children'])->toBe([
            'planned_minutes' => 780, 'booked_minutes' => 135, 'approved_minutes' => 105, 'billable_minutes' => 105,
            'sales_minor' => 17500, 'without_sales' => 0, 'planned_cost_minor' => 80000, 'without_planned_cost' => 1, 'cost_minor' => 10500, 'without_cost' => 0, 'purchased_minor' => 0,
            // Below the plan and still open (S-1917).
            'deviation_minutes' => null, 'deviation_percent' => null, 'left_minutes' => 675, 'cost_total_minor' => 10500, 'deviation_cost_minor' => null, 'deviation_cost_percent' => null,
            // One of them stands on a contract with an agreed price (S-1828).
            'margin_minor' => null, 'margin_percent' => null,
        ])
        ->and(ctPackage($this->controller, $child)['including_children'])->toMatchArray(['planned_minutes' => 180, 'booked_minutes' => 75, 'approved_minutes' => 45, 'sales_minor' => 7500, 'planned_cost_minor' => 20000, 'without_planned_cost' => 1, 'cost_minor' => 4500])
        // A package without sub-packages has only its own figures.
        ->and(ctPackage($this->controller, $grandchild))->not->toHaveKey('including_children')
        ->and(ctPackage($this->controller, $this->second))->not->toHaveKey('including_children');

    // Time without values for those who may not see them.
    $lead = ctPackage($this->lead, $this->package)['including_children'];
    expect($lead)->toBe(['planned_minutes' => 780, 'booked_minutes' => 135, 'approved_minutes' => 105, 'billable_minutes' => 105, 'deviation_minutes' => null, 'deviation_percent' => null, 'left_minutes' => 675]);

    // Over the API values need the scope rates:read as well (SEC-26).
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $secret = app(ApiTokens::class)->create($this->controller, 't', ['projects:read'], 30)['secret'];
    $api = collect($this->withToken($secret)->getJson("/api/v1/projects/{$this->project->id}")->assertOk()->json('work_packages'))->firstWhere('id', $this->package->id);
    expect($api['including_children'])->toBe(['planned_minutes' => 780, 'booked_minutes' => 135, 'approved_minutes' => 105, 'billable_minutes' => 105, 'deviation_minutes' => null, 'deviation_percent' => null, 'left_minutes' => 675]);

    // Summed from the figures already read: no query per package.
    expect($count())->toBe($before);
});

/*
 * Finance review of P-4 (QA report 0.11): the parts per contract add up to
 * the value of a package and of an invoice line, and the time is valued and
 * rounded by the terms of the contract it was booked on.
 */

it('splits the value of a package and of an invoice line over its contracts so the parts add up to them (FIN-11, 0.11)', function () {
    ctSeller();
    $third = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-05', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    // One minute at 100.00 is 1.6667: two minutes are 3.33, each minute rounded alone 1.67.
    ctApproved($this->second, '2026-11-03', 1);
    $this->second->update(['contract_id' => $third->id]);
    ctApproved($this->second, '2026-11-04', 1);

    $parts = fn (string $key): array => [ctTotals($this->controller, $this->other)[$key], ctTotals($this->controller, $third)[$key]];
    expect(ctPackage($this->controller, $this->second))->toMatchArray(['sales_minor' => 333])
        ->and(array_sum($parts('sales_minor')))->toBe(333);

    $invoice = app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-19', $this->controller), $this->controller);
    expect((int) $invoice->lines()->sum('net_minor'))->toBe(333)
        ->and(array_sum($parts('invoiced_sales_minor')))->toBe(333)
        ->and(array_sum($parts('not_invoiced_sales_minor')))->toBe(0);
});

it('values and rounds time by the terms of the contract it was booked on, also when the package moved before the approval (FIN-12, 0.11)', function () {
    app(Rates::class)->add('contract', $this->contract->id, '150', 'EUR', '2026-01-01', $this->controller);
    $entry = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 22, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $this->package->update(['contract_id' => $this->other->id]);
    app(Timesheets::class)->approve($this->controller, [$entry->id]);

    // 22 minutes rounded up to 30 by the first contract, at its rate of 150.00.
    expect($entry->refresh()->billable_minutes)->toBe(30)
        ->and(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 22, 'billable_minutes' => 30, 'sales_minor' => 7500])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 0, 'sales_minor' => 0]);
});

it('rounds the time of a person on a package and day per contract after a move on that day (FIN-13, 0.11)', function () {
    // The first contract rounds up to 15 minutes with a minimum of 15, the other not at all.
    ctApproved($this->package, '2026-11-03', 10);
    $this->package->update(['contract_id' => $this->other->id]);
    $later = ctApproved($this->package, '2026-11-03', 10);

    expect($later->billable_minutes)->toBe(10)
        ->and(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 10, 'billable_minutes' => 15])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 10, 'billable_minutes' => 10]);
});

it('keeps a correction of a day with time on two contracts on the contract of the entry it corrects (FIN-14, 0.11)', function () {
    $first = ctApproved($this->package, '2026-11-03', 10);
    $this->package->update(['contract_id' => $this->other->id]);
    ctApproved($this->package, '2026-11-03', 10);

    // 20 minutes on the first contract are billed as 30 there; the other contract keeps its 10.
    expect(app(Timesheets::class)->correct($this->controller, $first, 20, 'Longer than booked.')->billable_minutes)->toBe(15)
        ->and(ctTotals($this->controller, $this->contract))->toMatchArray(['approved_minutes' => 20, 'billable_minutes' => 30])
        ->and(ctTotals($this->controller, $this->other))->toMatchArray(['approved_minutes' => 10, 'billable_minutes' => 10]);
});

it('does not merge time booked on another contract into a rejected entry (FIN-14, 0.11)', function () {
    $submitted = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 30, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $this->package->update(['contract_id' => $this->other->id]);
    $draft = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 20, 'More') ?? throw new LogicException('Not booked.');

    app(Timesheets::class)->reject($this->controller, [$submitted->id], 'Please split.');

    expect([$submitted->refresh()->status, $submitted->duration_minutes, $submitted->contract_id])->toBe(['rejected', 30, $this->contract->id])
        ->and([$draft->refresh()->status, $draft->duration_minutes, $draft->contract_id])->toBe(['draft', 20, $this->other->id]);
});

it('changes the returned entry a week cell shows, not the draft on the other contract beside it (BL-114)', function () {
    $returned = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $this->package->update(['contract_id' => $this->other->id]);
    $draft = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 30, 'More') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->reject($this->controller, [$returned->id], 'Please split.');

    // The screen shows the entry booked first; the box is changed from 1:00 to 0:45.
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 45, 'Analysis');

    expect([$returned->refresh()->duration_minutes, $draft->refresh()->duration_minutes])->toBe([45, 30]);
});

it('adds time measured by itself to the draft on the contract of now, leaving the returned entry on its own', function () {
    $returned = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $this->package->update(['contract_id' => $this->other->id]);
    $draft = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 30, 'More') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->reject($this->controller, [$returned->id], 'Please split.');

    app(Timesheets::class)->addTo($this->employee, $this->package->id, '2026-11-03', 15, null);

    expect([$returned->refresh()->duration_minutes, $returned->contract_id, $draft->refresh()->duration_minutes])->toBe([60, $this->contract->id, 45]);
});

it('notes that contract totals split the value of each package and rate by contract, in every language of the module (FIN-15, 0.11)', function () {
    $note = fn (string $locale): string => json_decode((string) file_get_contents(__DIR__."/../lang/{$locale}/projects.json"), true)['figures.value_note'];
    expect($note('en'))->toContain('contract')->toContain('planned cost')
        ->and($note('bs'))->toContain('ugovor')
        ->and($note('de'))->toContain('Vertrag')
        ->and($note('ar'))->toContain('العقد');
});
