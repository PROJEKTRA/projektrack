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
use App\Settings\Settings;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1828: the margin of a contract and a work package beside its progress, and
 * the percent complete that a person enters. Money in minor units.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->controller = mgUser('controller');
    $this->employee = mgUser('employee');
    $this->lead = mgUser('project_lead');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ([[$this->employee, 'project_member'], [$this->lead, 'project_lead']] as [$user, $role]) {
        ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    }
    $this->contract = mgContract('SOW-1', 'time_and_material');
    $this->package = mgPackage('Consulting', ['contract_id' => $this->contract->id]);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
});

function mgUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function mgContract(string $number, string $type): Contract
{
    return Contract::query()->create(['project_id' => test()->project->id, 'number' => $number, 'contract_type' => $type, 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
}

/** @param array<string, mixed> $values */
function mgPackage(string $name, array $values = [], ?WorkPackage $parent = null): WorkPackage
{
    return app(WorkBreakdown::class)->add(test()->project, ['name' => $name, 'billable' => true, ...$values], $parent?->id);
}

function mgCost(): void
{
    app(Rates::class)->add('tenant', null, '58', 'EUR', '2026-01-01', test()->controller, 'cost');
}

function mgApproved(WorkPackage $package, string $date, int $minutes): void
{
    $entry = app(Timesheets::class)->book(test()->employee, $package->id, $date, $minutes, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);
}

/** @param array<string, int> $minor by work package */
function mgBought(array $minor): void
{
    app()->instance(PurchasedCosts::class, new class($minor) implements PurchasedCosts
    {
        /** @param array<string, int> $minor */
        public function __construct(private array $minor) {}

        public function byWorkPackage(string|array $projectIds, string $currency, ?string $from = null, ?string $to = null): array
        {
            return $this->minor;
        }

        public function exist(string $projectId): bool
        {
            return true;
        }
    });
}

/** @return array<string, mixed> */
function mgPage(User $user): array
{
    return test()->actingAs($user->fresh())->get('/projects/'.test()->project->id)->assertOk()->inertiaProps('project');
}

/** @return array<string, mixed> */
function mgTotals(Contract $contract, ?User $user = null): array
{
    return collect(mgPage($user ?? test()->controller)['contracts'])->firstWhere('id', $contract->id)['totals'];
}

/** @return array<string, mixed> */
function mgRow(WorkPackage $package, ?User $user = null): array
{
    return collect(mgPage($user ?? test()->controller)['work_packages'])->firstWhere('id', $package->id);
}

function mgSeller(): void
{
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], mgUser('admin'));
    app()->forgetScopedInstances();
}

/** An issued invoice for something at a flat price. */
function mgInvoice(string $price, ?string $contract, ?string $project = null): Invoice
{
    $draft = app(Invoices::class)->draft(test()->company->id, '2026-11-01', '2026-11-19', [['description' => 'Milestone', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard']], test()->controller);
    $draft->update(['project_id' => $project ?? test()->project->id, 'contract_number' => $contract]);

    return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
}

it('shows the margin of a contract and a work package: value minus cost and purchases', function () {
    mgCost();
    // 50 h at 100.00 and 58.00, and purchases of 300.00.
    foreach (range(2, 6) as $day) {
        mgApproved($this->package, "2026-11-0{$day}", 600);
    }
    mgBought([$this->package->id => 30_000]);

    $margin = ['margin_minor' => 180_000, 'margin_percent' => 36];
    expect(mgTotals($this->contract))->toMatchArray(['sales_minor' => 500_000, 'cost_minor' => 290_000, 'purchased_minor' => 30_000, 'margin_from_invoices' => 0, ...$margin])
        ->and(mgRow($this->package))->toMatchArray($margin);
    // A lead sees neither value nor cost, and so no margin.
    expect(mgTotals($this->contract, $this->lead))->not->toHaveKeys(['margin_minor', 'margin_percent', 'margin_from_invoices'])
        ->and(mgRow($this->package, $this->lead))->not->toHaveKeys(['margin_minor', 'margin_percent']);
});

it('shows no margin where time has no cost, and says how many entries have none', function () {
    mgApproved($this->package, '2026-11-03', 60);
    expect(mgTotals($this->contract))->toMatchArray(['without_cost' => 1, 'margin_minor' => null, 'margin_percent' => null])
        ->and(mgRow($this->package))->toMatchArray(['without_cost' => 1, 'margin_minor' => null]);
});

it('gives a loss below zero and no percent without income', function () {
    mgCost();
    $free = mgPackage('Own work', ['contract_id' => $this->contract->id, 'billable' => false]);
    mgApproved($free, '2026-11-03', 60);
    expect(mgTotals($this->contract))->toMatchArray(['sales_minor' => 0, 'margin_minor' => -5_800, 'margin_percent' => null])
        ->and(mgRow($free))->toMatchArray(['margin_minor' => -5_800, 'margin_percent' => null]);
});

it('takes what was invoiced at a fixed price, less cancelled and credited, not hours times rate', function () {
    mgSeller();
    mgCost();
    $fixed = mgContract('SOW-2', 'fixed_price');
    $package = mgPackage('Launch', ['contract_id' => $fixed->id]);
    mgApproved($package, '2026-11-03', 600);
    expect(mgTotals($fixed))->toMatchArray(['margin_from_invoices' => 1, 'invoiced_net_minor' => 0, 'invoices_left_out' => 0, 'margin_minor' => -58_000, 'margin_percent' => null]);

    mgInvoice('2000.00', 'SOW-2');
    $second = mgInvoice('500.00', 'SOW-2');
    $third = mgInvoice('400.00', 'SOW-2');
    // One of the other contract counts there, one without a contract number nowhere: two contracts are possible.
    mgInvoice('70.00', 'SOW-1');
    mgInvoice('30.00', null);
    app(Invoices::class)->cancel($second, $this->controller);
    app(Invoices::class)->credit($third, [1 => 10_000], 'Less was delivered.', $this->controller);

    expect(mgTotals($fixed))->toMatchArray(['invoiced_net_minor' => 230_000, 'invoices_left_out' => 1, 'margin_minor' => 172_000, 'margin_percent' => 75])
        // The price is of the contract, not of one of its packages.
        ->and(mgRow($package))->toMatchArray(['margin_minor' => null])
        // And the contract by hours keeps its value.
        ->and(mgTotals($this->contract))->toMatchArray(['margin_from_invoices' => 0, 'margin_minor' => 0]);
});

/** As a person makes it: for the customer, naming the contract, without a project. */
function mgFree(string $price, ?string $contract): Invoice
{
    $draft = app(Invoices::class)->draft(test()->company->id, '2026-11-01', '2026-11-19', [['description' => 'Milestone', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard']], test()->controller);
    app(Invoices::class)->setReferences($draft, ['contract_number' => $contract], test()->controller);

    return app(Invoices::class)->finalizeUnseen($draft->refresh(), test()->controller);
}

it('counts an invoice written by hand that names the contract, with its corrections', function () {
    mgSeller();
    $fixed = mgContract('SOW-2', 'fixed_price');
    mgPackage('Launch', ['contract_id' => $fixed->id]);
    expect(mgFree('2000.00', 'SOW-2')->project_id)->toBeNull();
    mgFree('90.00', 'OTHER');
    mgFree('80.00', null);
    expect(mgTotals($fixed))->toMatchArray(['invoiced_net_minor' => 200_000, 'invoices_left_out' => 0]);

    // Credited in part, and the credit note taken back: all of it counts again.
    $second = mgFree('1000.00', 'SOW-2');
    $note = app(Invoices::class)->credit($second, [1 => 20_000], 'Less was delivered.', $this->controller);
    expect(mgTotals($fixed)['invoiced_net_minor'])->toBe(280_000);
    app(Invoices::class)->cancel($note, $this->controller, 'By mistake.');
    expect(mgTotals($fixed)['invoiced_net_minor'])->toBe(300_000);
    app(Invoices::class)->cancel($second->refresh(), $this->controller);
    expect(mgTotals($fixed)['invoiced_net_minor'])->toBe(200_000);
});

it('leaves an expense passed on out, also in a credit note for it', function () {
    mgSeller();
    $fixed = mgContract('SOW-2', 'fixed_price');
    mgPackage('Launch', ['contract_id' => $fixed->id]);
    $draft = app(Invoices::class)->draft($this->company->id, '2026-11-01', '2026-11-19', array_map(fn (string $price): array => ['description' => 'Line', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard'], ['1000.00', '200.00']), $this->controller);
    $draft->update(['project_id' => $this->project->id, 'contract_number' => 'SOW-2']);
    DB::table('invoice_lines')->where('invoice_id', $draft->id)->where('position', 2)->update(['expense_id' => (string) Str::ulid()]);
    $invoice = app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->controller);
    expect(mgTotals($fixed)['invoiced_net_minor'])->toBe(100_000);
    app(Invoices::class)->credit($invoice, [2 => 20_000], 'Paid by the customer.', $this->controller);
    expect(mgTotals($fixed)['invoiced_net_minor'])->toBe(100_000);
    app(Invoices::class)->credit($invoice->refresh(), [1 => 10_000], 'Less was delivered.', $this->controller);
    expect(mgTotals($fixed)['invoiced_net_minor'])->toBe(90_000);
});

it('shows no margin of a package whose time is on a contract with an agreed price', function () {
    mgCost();
    $fixed = mgContract('SOW-2', 'fixed_price');
    $package = mgPackage('Launch', ['contract_id' => $fixed->id]);
    mgApproved($package, '2026-11-03', 600);
    $package->update(['contract_id' => $this->contract->id]);
    expect(mgRow($package)['margin_minor'])->toBeNull();
});

it('counts a down payment and its final invoice once', function () {
    mgSeller();
    config(['projektrack.down_payments' => ['DE' => ['registered']]]);
    $this->contract->update(['contract_type' => 'fixed_price']);
    $down = app(Invoices::class)->downPayment($this->company->id, $this->project->id, 'EUR', ['standard' => 100_000], 300_000, null, 'SOW-1', $this->controller);
    $down = app(Invoices::class)->finalizeUnseen($down, $this->controller)->refresh();
    // The only contract of the project: no number is needed.
    expect(mgTotals($this->contract))->toMatchArray(['invoiced_net_minor' => 30_000, 'margin_minor' => 30_000, 'margin_percent' => 100]);
    app(Invoices::class)->pay($down, '2026-11-19', $down->gross_minor, null, $this->controller);
    $final = app(Invoices::class)->draft($this->company->id, '2026-11-01', '2026-11-19', [['description' => 'Whole price', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '1000.00', 'rate_class' => 'standard']], $this->controller);
    $final->update(['project_id' => $this->project->id, 'contract_number' => 'SOW-1']);
    app(Invoices::class)->takeOff($final->refresh(), [$down->id], $this->controller);
    $final = app(Invoices::class)->finalizeUnseen($final->refresh(), $this->controller);
    expect($final->net_minor)->toBe(70_000)->and(mgTotals($this->contract)['invoiced_net_minor'])->toBe(100_000);
    // With the final invoice cancelled the down payment is what is left.
    app(Invoices::class)->cancel($final->refresh(), $this->controller);
    expect(mgTotals($this->contract)['invoiced_net_minor'])->toBe(30_000);
});

it('counts what an app or a person without the right to invoices may not see nowhere', function () {
    $this->contract->update(['contract_type' => 'fixed_price']);
    $role = Role::query()->create(['key' => 'mg_values', 'name' => 'Values'])->refresh();
    app(RoleManager::class)->grant($role, ['projects.view', 'rates.view_sales', 'rates.view_cost']);
    $user = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($user, $role);
    app()->forgetScopedInstances();
    expect(mgTotals($this->contract, $user))->not->toHaveKeys(['margin_minor', 'invoiced_net_minor', 'margin_from_invoices']);
});

it('takes the percent of a package from the ones below it, weighted by planned hours', function () {
    $parent = mgPackage('All');
    $inner = mgPackage('Inner', [], $parent);
    $a = mgPackage('A', ['planned_minutes' => 600, 'percent_complete' => 100], $inner);
    $b = mgPackage('B', ['planned_minutes' => 1800, 'percent_complete' => 20], $parent);
    expect(mgRow($parent)['percent_complete'])->toBe(40)->and(mgRow($inner)['percent_complete'])->toBe(100)->and(mgRow($b)['percent_complete'])->toBe(20);

    // One without planned hours weighs as the others do on average: (600 x 100 + 1800 x 20) / 3600.
    $c = mgPackage('C', [], $parent);
    expect(mgRow($parent)['percent_complete'])->toBe(26);

    // Without any plan each counts the same; 100 only when all are done.
    WorkPackage::query()->update(['planned_minutes' => null]);
    $b->update(['percent_complete' => 100]);
    $c->update(['percent_complete' => 99]);
    expect(mgRow($parent)['percent_complete'])->toBe(99);
    $c->update(['percent_complete' => 100]);
    expect(mgRow($parent)['percent_complete'])->toBe(100);

    // The plan shows the same.
    $items = collect($this->actingAs($this->lead->fresh())->get("/projects/{$this->project->id}/plan")->assertOk()->inertiaProps('items'));
    expect($items->firstWhere('id', $parent->id)['percent'])->toBe(100);
});

it('lets who manages the packages enter the percent, not for a package with others below', function () {
    $child = mgPackage('Child', [], $this->package);
    $url = fn (WorkPackage $p): string => "/projects/{$this->project->id}/work-packages/{$p->id}";
    $this->actingAs($this->lead->fresh())->put($url($child), ['name' => 'Child', 'billable' => true, 'percent_complete' => 60])->assertSessionHasNoErrors()->assertRedirect();
    expect(mgRow($child, $this->lead)['percent_complete'])->toBe(60)->and(mgRow($this->package, $this->lead)['percent_complete'])->toBe(60);

    $this->put($url($child), ['name' => 'Child', 'billable' => true, 'percent_complete' => 101])->assertSessionHasErrors('percent_complete');
    $this->put($url($this->package), ['name' => 'Consulting', 'billable' => true, 'percent_complete' => 10])->assertSessionHasErrors(['percent_complete' => __('projects:errors.percent_below')]);
    // Closing one says nothing about its percent.
    $this->put($url($child), ['name' => 'Child', 'billable' => true, 'status' => 'closed'])->assertSessionHasNoErrors()->assertRedirect();
    expect($child->refresh()->percent_complete)->toBe(60);
    $this->actingAs($this->employee->fresh())->put($url($child), ['name' => 'Child', 'billable' => true, 'percent_complete' => 70])->assertForbidden();
});

it('gives figures, margin and percent through the API, each with its own right', function () {
    mgCost();
    mgApproved($this->package, '2026-11-03', 60);
    foreach (['controller', 'project_lead'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->sole(), ['core.api_tokens.manage']);
    }
    app()->forgetScopedInstances();
    $figures = "/api/v1/projects/{$this->project->id}/figures";
    Sanctum::actingAs($this->controller->fresh(), ['projects:read', 'rates:read', 'projects:write']);
    $this->getJson($figures)->assertOk()->assertJsonPath('currency', 'EUR')->assertJsonPath('work_packages.0.margin_minor', 4_200)->assertJsonPath('work_packages.0.percent_complete', 0)
        ->assertJsonPath('contracts.0.number', 'SOW-1')->assertJsonPath('contracts.0.totals.margin_percent', 42);
    $margin = $this->getJson('/api/v1/rates/margin?from=2026-11-01&to=2026-11-30')->assertOk()->json('data.0');
    expect($margin)->toMatchArray(['number' => 'P-00001', 'currency' => 'EUR', 'minutes' => 60, 'sales_minor' => 10_000, 'cost_minor' => 5_800, 'margin_minor' => 4_200]);
    $this->getJson('/api/v1/rates/margin?from=2026-11-30&to=2026-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');

    app()->forgetScopedInstances();
    Sanctum::actingAs($this->lead->fresh(), ['projects:read', 'rates:read', 'projects:write']);
    $this->getJson('/api/v1/rates/margin?from=2026-11-01&to=2026-11-30')->assertForbidden();
    $plan = "/api/v1/projects/{$this->project->id}/work-packages/{$this->package->id}/plan";
    $this->putJson($plan, ['percent_complete' => 60])->assertOk()->assertJsonPath('percent_complete', 60);
    expect($this->getJson($figures)->assertOk()->assertJsonPath('work_packages.0.percent_complete', 60)->json('work_packages.0'))->not->toHaveKeys(['margin_minor', 'sales_minor', 'cost_minor']);
});
