<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Project;

/*
 * S-1742: the result of the period on the dashboard. Income is what was issued, net, by issue date,
 * credit notes and cancellations taken off; expenses are what was approved, by the day spent, without
 * the tax the company gets back. Base currency only.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-09-10 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('expenses');
    app(TenantModules::class)->enable('invoices');
    $this->controller = resUser('controller');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], resUser('admin'));
    app()->forgetScopedInstances();
});

function resUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @return ?array<string, mixed> */
function resResult(User $user): ?array
{
    app()->forgetScopedInstances();

    return test()->actingAs($user)->get('/dashboard')->assertOk()->inertiaProps('result');
}

function resCompany(): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Customer', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], test()->controller);
}

function resIssue(Company $company, string $price): Invoice
{
    $draft = app(Invoices::class)->draft($company->id, now()->startOfMonth()->toDateString(), now()->toDateString(), [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard']], test()->controller);

    return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
}

/** @param array<string, mixed> $more */
function resExpense(Project $project, string $on, int $amount, int $tax = 0, array $more = []): Expense
{
    return Expense::query()->create([
        'user_id' => test()->controller->id, 'project_id' => $project->id, 'type' => 'transport', 'spent_on' => $on, 'description' => 'Ticket',
        'amount_minor' => $amount, 'tax_minor' => $tax, 'currency' => 'EUR', 'rebillable' => false, 'status' => 'approved', ...$more,
    ]);
}

function resProject(Company $company): Project
{
    return Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

it('shows income, expense and result per month of three months', function () {
    $company = resCompany();
    $project = resProject($company);
    resIssue($company, '100.00');
    resExpense($project, '2026-09-04', 11900, 1900); // the tax comes back: 100.00

    $this->travelTo('2026-10-12 09:00:00');
    $second = resIssue($company, '50.00');
    app(Invoices::class)->credit($second, [(int) $second->lines()->firstOrFail()->position => 1000], 'Price reduced', $this->controller);
    resExpense($project, '2026-10-02', 2500);
    // Not a cost of the company yet, and never a draft of an invoice.
    resExpense($project, '2026-10-03', 77700, 0, ['status' => 'submitted']);
    app(Invoices::class)->draft($company->id, '2026-10-01', '2026-10-12', [['description' => 'Later', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '999.00', 'rate_class' => 'standard']], $this->controller);

    $this->travelTo('2026-11-05 09:00:00');
    app(Invoices::class)->cancel(resIssue($company, '30.00'), $this->controller);
    resExpense($project, '2026-11-03', 700);

    $result = resResult($this->controller);
    expect($result['currency'])->toBe('EUR')->and($result['labels'])->toHaveCount(12)->and($result['labels'][0])->toBe('2025-12')->and($result['labels'][11])->toBe('2026-11')
        ->and(array_slice($result['income'], 9))->toBe([10000, 4000, 0])
        ->and(array_slice($result['expense'], 9))->toBe([10000, 2500, 700])
        ->and($result['totals'])->toEqual(['income' => 14000, 'expense' => 13200, 'result' => 800])
        ->and($result['partial'])->toBeFalse();
});

it('replaces the older chart of invoices where it is shown, so two figures never disagree', function () {
    $keys = fn (User $user): array => array_column($this->actingAs($user)->get('/dashboard')->inertiaProps('charts'), 'key');

    expect($keys($this->controller))->not->toContain('invoices.months')
        ->and(__('core:dashboard.result_scope', ['currency' => 'EUR'], 'en'))->toContain('not recorded here');
});

it('does not add another currency and says that it is left out', function () {
    $project = resProject(resCompany());
    resExpense($project, '2026-09-04', 500);
    resExpense($project, '2026-09-05', 90000, 0, ['currency' => 'CHF']);

    $result = resResult($this->controller);
    expect($result['totals']['expense'])->toBe(500)->and($result['partial'])->toBeTrue();
});

it('asks for data with a way to write an invoice and to enter an expense', function () {
    $result = resResult($this->controller);
    expect($result['totals'])->toEqual(['income' => 0, 'expense' => 0, 'result' => 0])
        ->and(array_column($result['links'], 'href'))->toBe(['/invoices?new=1', '/expenses?new=1']);
});

it('counts nothing of another company', function () {
    app(TenantContext::class)->run(Tenant::factory()->create(), function (): void {
        $company = Company::query()->create(['number' => 'C-9', 'name' => 'Other', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = resProject($company);
        $user = User::factory()->create();
        resExpense($project, '2026-09-04', 500, 0, ['user_id' => $user->id]);
        Invoice::query()->create(['kind' => 'invoice', 'status' => 'finalized', 'company_id' => $company->id, 'currency' => 'EUR', 'locale' => 'en', 'service_from' => '2026-09-01', 'service_to' => '2026-09-05', 'issue_date' => '2026-09-06', 'net_minor' => 40000, 'tax_minor' => 0, 'gross_minor' => 40000]);
    });

    expect(resResult($this->controller)['totals'])->toEqual(['income' => 0, 'expense' => 0, 'result' => 0]);
});

it('shows no card to who may not see all figures, or with a side switched off', function () {
    expect(resResult(resUser('employee')))->toBeNull()
        ->and(resResult(resUser('project_lead')))->toBeNull();

    app(TenantModules::class)->disable('expenses');
    expect(resResult($this->controller))->toBeNull();
});
