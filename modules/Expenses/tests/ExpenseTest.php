<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\I18n\TenantLanguages;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\CompanyBasics;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpensePayment;
use Modules\Expenses\Domain\ExpenseRate;
use Modules\Expenses\Domain\PersonalExpenses;
use Modules\Expenses\Domain\UndoneExpensePayment;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceExpense;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;

/*
 * S-0999: expenses with receipt, approval and billing to the customer.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('expenses');
    app(TenantModules::class)->enable('invoices');
    $this->controller = expUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], expUser('admin'));
    app()->forgetScopedInstances();
    $this->company = expCompany('Customer');
    $this->project = expProject('P-00001', $this->company);
    $this->employee = expUser('employee');
    expMember($this->project, $this->employee, 'project_member');
    $this->rate = ExpenseRate::query()->create(['type' => 'mileage', 'name' => 'Car', 'rate' => '0.30', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
});

function expUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function expCompany(string $name): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], test()->controller);
}

function expProject(string $number, Company $company): Project
{
    $project = Project::query()->create(['number' => $number, 'name' => "Project {$number}", 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);

    return $project;
}

function expMember(Project $project, User $user, string $role): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $more */
function enterExpense(array $more = [], ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->employee)->post('/expenses', [
        'project_id' => test()->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Customer visit', 'quantity' => '120', 'rebillable' => true, ...$more,
    ]);
}

/** @param array<string, mixed> $more */
function enterReceipt(string $amount, array $more = []): TestResponse
{
    return enterExpense(['type' => 'hotel', 'quantity' => null, 'amount' => $amount, 'description' => 'Two nights', ...$more]);
}

function lastExpense(): Expense
{
    return Expense::query()->orderByDesc('id')->firstOrFail();
}

/** @param list<string> $ids */
function decideExpenses(array $ids, string $decision = 'approve', ?string $reason = null, ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->controller)->post('/expenses/approvals', ['ids' => $ids, 'decision' => $decision, 'reason' => $reason]);
}

/** Enters, hands in and approves. */
function approvedExpense(TestResponse $entered): Expense
{
    $entered->assertSessionHasNoErrors();
    $expense = lastExpense();
    test()->actingAs(test()->employee)->post('/expenses/submit', ['ids' => [$expense->id]])->assertSessionHasNoErrors();
    decideExpenses([$expense->id])->assertSessionHasNoErrors();
    expect($expense->refresh()->status)->toBe('approved');

    return $expense;
}

function expDraft(?Company $company = null): Invoice
{
    return app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-11-01', '2026-11-04', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100.00', 'rate_class' => 'standard']], test()->controller);
}

/** @param list<string> $ids */
function billExpenses(Invoice $invoice, array $ids): TestResponse
{
    return test()->actingAs(test()->controller)->post("/invoices/{$invoice->id}/expenses", ['ids' => $ids]);
}

it('turns 120 km at 0.30 EUR with a receipt into 36.00 EUR the customer can be billed', function () {
    $expense = approvedExpense(enterExpense(['receipt' => UploadedFile::fake()->image('ticket.png', 20, 20)]));
    expect($expense->amount_minor)->toBe(3600)->and($expense->currency)->toBe('EUR')->and($expense->receipt_id)->not->toBeNull();

    $invoice = expDraft();
    $this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('expenses', 1)->where('expenses.0.net_minor', 3600));
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();

    $line = InvoiceLine::query()->where('expense_id', $expense->id)->firstOrFail();
    expect($line->net_minor)->toBe(3600)->and($line->description)->toContain('Mileage', '120 km', 'Customer visit')
        ->and($invoice->refresh()->net_minor)->toBe(13600);
    $this->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('expenses', 0));
});

it('rounds a rated amount once, half up', function () {
    ExpenseRate::query()->whereKey($this->rate->id)->update(['rate' => '0.4250']);
    enterExpense(['quantity' => '0,3'])->assertSessionHasNoErrors();
    expect(lastExpense()->amount_minor)->toBe(13);
    enterExpense(['quantity' => '0.10'])->assertSessionHasNoErrors();
    expect(lastExpense()->amount_minor)->toBe(4);
});

it('takes the rate of the day and keeps it on the expense', function () {
    $this->actingAs($this->controller)->put("/expenses/rates/{$this->rate->id}", ['valid_to' => '2026-11-02'])->assertSessionHasNoErrors();
    $this->post('/expenses/rates', ['type' => 'mileage', 'name' => 'Car', 'rate' => '0,50', 'currency' => 'eur', 'valid_from' => '2026-11-03'])->assertSessionHasNoErrors();

    enterExpense(['spent_on' => '2026-11-02', 'quantity' => '10'])->assertSessionHasNoErrors();
    expect(lastExpense()->amount_minor)->toBe(300);
    enterExpense(['spent_on' => '2026-11-03', 'quantity' => '10'])->assertSessionHasNoErrors();
    expect(lastExpense()->amount_minor)->toBe(500);
    // The old rate does not count on the new day, and there is no per diem rate at all.
    enterExpense(['rate_id' => $this->rate->id])->assertSessionHasErrors('rate_id');
    enterExpense(['type' => 'per_diem', 'quantity' => '1'])->assertSessionHasErrors('rate_id');
    // Who may add a rate is told where, and is not sent to an administrator.
    enterExpense(['type' => 'per_diem', 'quantity' => '1'])->assertSessionHasErrors(['rate_id' => __('expenses:errors.rate', [], 'en')]);
    expMember($this->project, $this->controller, 'project_member');
    enterExpense(['type' => 'per_diem', 'quantity' => '1'], $this->controller)->assertSessionHasErrors(['rate_id' => __('expenses:errors.rate_own', [], 'en')]);
    // With two rates on one day the person has to say which.
    ExpenseRate::query()->create(['type' => 'mileage', 'name' => 'Bicycle', 'rate' => '0.10', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    enterExpense()->assertSessionHasErrors('rate_id');
});

it('refuses what makes no sense', function (array $more, string $field) {
    enterExpense($more)->assertSessionHasErrors($field);
    expect(Expense::query()->count())->toBe(0);
})->with([
    'the future' => [['spent_on' => '2026-11-06'], 'spent_on'],
    'no quantity' => [['quantity' => null], 'quantity'],
    'nothing driven' => [['quantity' => '0'], 'quantity'],
    'a negative quantity' => [['quantity' => '-5'], 'quantity'],
    'no amount' => [['type' => 'hotel'], 'amount'],
    'a fraction of a cent' => [['type' => 'hotel', 'amount' => '10.005'], 'amount'],
    'tax above half' => [['type' => 'hotel', 'amount' => '10', 'tax' => '5'], 'tax'],
    'an unknown currency' => [['type' => 'hotel', 'amount' => '10', 'currency' => 'XQQ'], 'currency'],
    'an unknown type' => [['type' => 'yacht'], 'type'],
]);

it('does not book on a project the person is not in', function () {
    $other = expProject('P-00002', $this->company);
    enterExpense(['project_id' => $other->id])->assertSessionHasErrors('project_id');
});

it('takes only receipts that are what they say', function () {
    enterExpense(['receipt' => UploadedFile::fake()->createWithContent('receipt.pdf', '<html><script>alert(1)</script></html>')])->assertSessionHasErrors('receipt');
    expect(Expense::query()->count())->toBe(0);
});

it('shows a receipt to the person and the approver only, and deletes it with the draft', function () {
    enterExpense(['receipt' => UploadedFile::fake()->image('ticket.png', 20, 20)])->assertSessionHasNoErrors();
    $expense = lastExpense();
    $this->get("/expenses/{$expense->id}/receipt")->assertOk();
    $colleague = expUser('employee');
    expMember($this->project, $colleague, 'project_member');
    $this->actingAs($colleague)->get("/expenses/{$expense->id}/receipt")->assertNotFound();
    // A draft is private, also from those who decide later.
    $this->actingAs($this->controller)->get("/expenses/{$expense->id}/receipt")->assertNotFound();
    $this->actingAs($this->employee)->post('/expenses/submit', ['ids' => [$expense->id]]);
    $this->actingAs($this->controller)->get("/expenses/{$expense->id}/receipt")->assertOk();
    $this->actingAs($this->employee)->delete("/expenses/{$expense->id}")->assertSessionHasErrors('expense');

    decideExpenses([$expense->id], 'reject', 'Wrong day');
    $this->actingAs($this->employee)->delete("/expenses/{$expense->id}")->assertSessionHasNoErrors();
    expect(Expense::query()->count())->toBe(0)->and(StoredFile::query()->where('context', 'receipts')->count())->toBe(0);
});

it('replaces a receipt', function () {
    enterExpense(['receipt' => UploadedFile::fake()->image('a.png', 20, 20)])->assertSessionHasNoErrors();
    $expense = lastExpense();
    $first = $expense->receipt_id;
    $this->post("/expenses/{$expense->id}", ['project_id' => $this->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Customer visit', 'quantity' => '100', 'rebillable' => '1', 'receipt' => UploadedFile::fake()->image('b.png', 30, 30)])->assertSessionHasNoErrors();
    expect($expense->refresh()->receipt_id)->not->toBe($first)->and($expense->amount_minor)->toBe(3000)->and(StoredFile::query()->whereKey($first)->exists())->toBeFalse();
});

it('lets nobody decide on an own expense', function () {
    expMember($this->project, $this->controller, 'project_member');
    enterExpense([], $this->controller)->assertSessionHasNoErrors();
    $own = lastExpense();
    $this->post('/expenses/submit', ['ids' => [$own->id]]);
    decideExpenses([$own->id]);
    expect($own->refresh()->status)->toBe('submitted');
});

it('lets a project lead decide on the own project only, and an employee on none', function () {
    $lead = expUser('project_lead');
    expMember($this->project, $lead, 'project_lead');
    enterExpense()->assertSessionHasNoErrors();
    $here = lastExpense();
    $other = expProject('P-00002', $this->company);
    expMember($other, $this->employee, 'project_member');
    enterExpense(['project_id' => $other->id])->assertSessionHasNoErrors();
    $there = lastExpense();
    $this->post('/expenses/submit', ['ids' => [$here->id, $there->id]]);

    $this->actingAs($lead)->get('/expenses/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('waiting', 1)->where('waiting.0.id', $here->id));
    decideExpenses([$here->id, $there->id], as: $lead);
    expect($here->refresh()->status)->toBe('approved')->and($there->refresh()->status)->toBe('submitted');
    $this->actingAs($this->employee)->get('/expenses/approvals')->assertForbidden();
    decideExpenses([$there->id], as: $this->employee)->assertForbidden();
});

it('sends an expense back with a reason, to be corrected and handed in again', function () {
    enterExpense()->assertSessionHasNoErrors();
    $expense = lastExpense();
    $this->post('/expenses/submit', ['ids' => [$expense->id]]);
    decideExpenses([$expense->id], 'reject')->assertSessionHasErrors('reason');
    decideExpenses([$expense->id], 'reject', 'Too far')->assertSessionHasNoErrors();
    expect($expense->refresh()->status)->toBe('rejected')->and($expense->reject_reason)->toBe('Too far')
        ->and(AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'expenses.returned')->count())->toBe(1);
    $this->actingAs($this->employee)->post("/expenses/{$expense->id}", ['project_id' => $this->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Customer visit', 'quantity' => '90', 'rebillable' => true])->assertSessionHasNoErrors();
    expect($expense->refresh()->status)->toBe('draft')->and($expense->reject_reason)->toBeNull()->and($expense->amount_minor)->toBe(2700);
});

it('keeps an approved expense as it is', function () {
    $expense = approvedExpense(enterExpense());
    $this->actingAs($this->employee)->post("/expenses/{$expense->id}", ['project_id' => $this->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'x', 'quantity' => '900'])->assertSessionHasErrors('expense');
    $this->delete("/expenses/{$expense->id}")->assertSessionHasErrors('expense');
    expect(fn () => $expense->refresh()->update(['amount_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $expense->refresh()->delete())->toThrow(LogicException::class)
        ->and(AuditEntry::query()->where('action', 'expenses.approved')->count())->toBe(1);
});

it('gives an approved expense back only while no invoice holds it', function () {
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->get('/expenses/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('decided.0.invoice.href', "/invoices/{$invoice->id}"));
    decideExpenses([$expense->id], 'reject', 'Mistake')->assertSessionHasErrors('ids');
    expect($expense->refresh()->status)->toBe('approved');

    $this->delete("/invoices/{$invoice->id}/expenses/{$expense->id}")->assertSessionHasNoErrors();
    expect($invoice->refresh()->net_minor)->toBe(10000);
    decideExpenses([$expense->id], 'reject', 'Mistake')->assertSessionHasNoErrors();
    expect($expense->refresh()->status)->toBe('rejected');
});

it('bills the net amount of a receipt, as the company gets the tax back', function () {
    $expense = approvedExpense(enterReceipt('107.00', ['tax' => '7.00']));
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    expect(InvoiceLine::query()->where('expense_id', $expense->id)->firstOrFail()->net_minor)->toBe(10000)
        ->and($invoice->refresh()->net_minor)->toBe(20000)
        ->and(app(Invoices::class)->finalizeUnseen($invoice, $this->controller)->tax_minor)->toBe(3800);
});

it('converts an expense at the rate of its day', function () {
    $expense = approvedExpense(enterReceipt('195.583', ['currency' => 'BAM', 'amount' => '195.58']));
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    // 195.58 BAM at the fixed 1.95583 is 99.9985 EUR.
    expect(InvoiceLine::query()->where('expense_id', $expense->id)->firstOrFail()->net_minor)->toBe(10000);

    $dollars = approvedExpense(enterReceipt('10.00', ['currency' => 'USD']));
    billExpenses($invoice, [$dollars->id])->assertSessionHasErrors('ids');
});

it('bills an expense once, until its invoice is cancelled', function () {
    $expense = approvedExpense(enterExpense());
    $first = expDraft();
    billExpenses($first, [$expense->id])->assertSessionHasNoErrors();
    $second = expDraft();
    billExpenses($second, [$expense->id])->assertSessionHasErrors('ids');

    $issued = app(Invoices::class)->finalizeUnseen($first->refresh(), $this->controller);
    expect($issued->net_minor)->toBe(13600);
    // Not on an issued invoice either.
    $more = approvedExpense(enterExpense(['quantity' => '10']));
    billExpenses($issued, [$more->id])->assertSessionHasErrors();
    $this->delete("/invoices/{$issued->id}/expenses/{$expense->id}")->assertSessionHasErrors();

    app(Invoices::class)->cancel($issued, $this->controller);
    billExpenses($second, [$expense->id])->assertSessionHasNoErrors();
    expect(InvoiceExpense::query()->where('active_key', $expense->id)->count())->toBe(1);
});

it('frees the expense when the draft is thrown away', function () {
    $expense = approvedExpense(enterExpense());
    $first = expDraft();
    billExpenses($first, [$expense->id])->assertSessionHasNoErrors();
    $this->delete("/invoices/{$first->id}")->assertSessionHasNoErrors();
    billExpenses(expDraft(), [$expense->id])->assertSessionHasNoErrors();
});

it('keeps the expense on the corrected draft', function () {
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $issued = app(Invoices::class)->finalizeUnseen($invoice->refresh(), $this->controller);
    $this->actingAs($this->controller)->post("/invoices/{$issued->id}/correct", ['reason' => 'Wrong period'])->assertSessionHasNoErrors();
    $copy = Invoice::query()->where('replaces_id', $issued->id)->firstOrFail();
    expect(InvoiceExpense::query()->where('active_key', $expense->id)->firstOrFail()->invoice_id)->toBe($copy->id)
        ->and($copy->lines()->where('expense_id', $expense->id)->count())->toBe(1);
    $this->delete("/invoices/{$copy->id}/expenses/{$expense->id}")->assertSessionHasNoErrors();
    expect($copy->refresh()->net_minor)->toBe(10000);
});

it('prices an expense again when an invoice is corrected under another VAT status', function (string $before, array $billed, string $after, array $corrected) {
    app(Settings::class)->save('invoices', ['vat_status' => $before], expUser('admin'), only: true);
    app()->forgetScopedInstances();
    $expense = approvedExpense(enterReceipt('119.00', ['tax' => '19.00']));
    $invoice = app(Invoices::class)->draft($this->company->id, '2026-11-01', '2026-11-04', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '0', 'rate_class' => 'standard']], $this->controller);
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $issued = app(Invoices::class)->finalizeUnseen($invoice->refresh(), $this->controller);
    expect([$issued->net_minor, $issued->tax_minor])->toBe($billed);

    app(CompanyBasics::class)->change(['vat_status' => $after, 'vat_status_from' => '2026-11-01', 'vat_status_confirmed' => true], expUser('admin'));
    app()->forgetScopedInstances();
    $copy = app(Invoices::class)->correct($issued->refresh(), $this->controller);
    $totals = app(Invoices::class)->preview($copy->refresh())['totals'];
    expect([$copy->net_minor, $totals?->taxMinor])->toBe($corrected);
})->with([
    'in the VAT system since' => ['small_business', [11900, 0], 'registered', [10000, 1900]],
    'no longer in it' => ['registered', [10000, 1900], 'small_business', [11900, 0]],
]);

it('does not hold an expense on a plain copy', function () {
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/copy")->assertSessionHasNoErrors();
    $copy = Invoice::query()->whereKeyNot($invoice->id)->firstOrFail();
    // Nor does it bill it a second time as a plain line.
    expect($copy->lines()->pluck('description')->all())->toBe(['Work'])->and($copy->net_minor)->toBe(10000)->and(InvoiceExpense::query()->count())->toBe(1);
});

it('keeps expense lines when the other lines are edited, and the currency fixed', function () {
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $this->put("/invoices/{$invoice->id}", ['service_from' => '2026-11-01', 'service_to' => '2026-11-04', 'lines' => [['description' => 'Work', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => '100.00', 'rate_class' => 'standard']]])->assertSessionHasNoErrors();
    expect($invoice->refresh()->net_minor)->toBe(23600);
    $this->put("/invoices/{$invoice->id}/currency", ['currency' => 'BAM'])->assertSessionHasErrors('currency');
});

it('offers only approved expenses the customer of the invoice pays for', function () {
    approvedExpense(enterExpense(['rebillable' => false]));
    enterExpense()->assertSessionHasNoErrors();
    $mine = approvedExpense(enterExpense(['quantity' => '1']));
    $invoice = expDraft(expCompany('Somebody else'));
    $this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('expenses', 0));
    billExpenses($invoice, [$mine->id])->assertSessionHasErrors('ids');
    $this->get('/invoices/'.expDraft()->id)->assertInertia(fn (AssertableInertia $p) => $p->has('expenses', 1)->where('expenses.0.id', $mine->id));
});

it('offers nothing when the module is off', function () {
    approvedExpense(enterExpense());
    app(TenantModules::class)->disable('expenses');
    app()->forgetScopedInstances();
    $this->actingAs($this->controller)->get('/invoices/'.expDraft()->id)->assertInertia(fn (AssertableInertia $p) => $p->has('expenses', 0));
});

it('keeps rates with those who may manage them', function () {
    $this->actingAs($this->employee)->get('/expenses/rates')->assertForbidden();
    $this->post('/expenses/rates', ['type' => 'mileage', 'name' => 'X', 'rate' => '9', 'currency' => 'EUR', 'valid_from' => '2026-01-01'])->assertForbidden();
    $this->actingAs($this->controller)->post('/expenses/rates', ['type' => 'hotel', 'name' => 'X', 'rate' => '0', 'currency' => 'EUR', 'valid_from' => '2026-01-01'])->assertSessionHasErrors(['type', 'rate']);
});

it('does the same over the API', function () {
    $token = fn (User $user, array $scopes): array => ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($user, 'Test', $scopes, 30)['secret']];
    // Tokens are for who may manage them; each user still decides only on others.
    $person = expUser('admin');
    expMember($this->project, $person, 'project_member');
    $read = $token($person, ['expenses:read']);
    $write = $token($person, ['expenses:read', 'expenses:write']);
    $approver = $token(expUser('admin'), ['expenses:read', 'expenses:write', 'invoices:read', 'invoices:write']);
    auth()->logout();
    $input = ['project_id' => $this->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Visit', 'quantity' => '120', 'rebillable' => true];
    $this->postJson('/api/v1/expenses', $input, $read)->assertForbidden();
    auth()->forgetGuards();
    $id = $this->postJson('/api/v1/expenses', $input, $write)->assertOk()->assertJsonPath('amount_minor', 3600)->json('id');
    $this->getJson('/api/v1/expenses?month=2026-11', $write)->assertOk()->assertJsonPath('data.0.id', $id);
    $this->postJson('/api/v1/expenses/submit', ['ids' => [$id]], $write)->assertOk()->assertJsonPath('submitted', 1);
    $this->getJson('/api/v1/expenses/approvals', $write)->assertOk()->assertExactJson(['data' => []]);

    auth()->forgetGuards();
    $this->getJson('/api/v1/expenses/approvals', $approver)->assertOk()->assertJsonPath('data.0.id', $id);
    $this->postJson('/api/v1/expenses/approvals', ['ids' => [$id], 'decision' => 'approve'], $approver)->assertOk()->assertJsonPath('decided', 1);
    $invoice = expDraft();
    $this->getJson("/api/v1/invoices/{$invoice->id}/expenses", $approver)->assertOk()->assertJsonPath('data.0.net_minor', 3600);
    $this->postJson("/api/v1/invoices/{$invoice->id}/expenses", ['ids' => [$id]], $approver)->assertOk();
    expect($invoice->refresh()->net_minor)->toBe(13600);
    $this->deleteJson("/api/v1/invoices/{$invoice->id}/expenses/{$id}", [], $approver)->assertOk();
    expect($invoice->refresh()->net_minor)->toBe(10000);
});

/*
 * Findings of the reviews before 0.13.
 */
/** @param array<string, mixed> $more */
function editExpense(Expense $expense, array $more = []): TestResponse
{
    return test()->actingAs(test()->employee)->post("/expenses/{$expense->id}", ['project_id' => test()->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Customer visit', 'quantity' => '90', 'rebillable' => true, ...$more]);
}

it('takes the tax off a receipt only where the company gets it back', function (string $country, string $status, string $type, string $currency, int $net) {
    $this->tenant->update(['country_code' => $country, 'base_currency' => $country === 'BA' ? 'BAM' : 'EUR']);
    app(Settings::class)->save('invoices', ['vat_status' => $status, 'legal_texts_confirmed' => true], expUser('admin'));
    app()->forgetScopedInstances();
    $expense = approvedExpense(enterReceipt('117.00', ['type' => $type, 'tax' => '17.00', 'currency' => $currency]));
    $row = $this->actingAs($this->controller)->get('/invoices/'.expDraft()->id)->assertOk()->inertiaProps('expenses')[0];
    expect($row['id'])->toBe($expense->id)->and($row['net_minor'])->toBe($net);
})->with([
    'registered in Germany' => ['DE', 'registered', 'hotel', 'EUR', 10000],
    'a small business pays the tax itself' => ['DE', 'small_business', 'hotel', 'EUR', 11700],
    'tax of another country' => ['DE', 'registered', 'hotel', 'BAM', 11700],
    'registered in Bosnia and Herzegovina' => ['BA', 'registered', 'transport', 'BAM', 10000],
    'a hotel in Bosnia and Herzegovina' => ['BA', 'registered', 'hotel', 'BAM', 11700],
    'a meal in Bosnia and Herzegovina' => ['BA', 'registered', 'meals', 'BAM', 11700],
    'not registered in Bosnia and Herzegovina' => ['BA', 'not_registered', 'transport', 'BAM', 11700],
]);

it('offers new expenses also behind 500 billed ones', function () {
    $invoice = expDraft();
    $rows = $held = [];
    foreach (range(1, 501) as $i) {
        $id = strtolower((string) Str::ulid());
        $rows[] = ['id' => $id, 'tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'project_id' => $this->project->id, 'type' => 'other', 'spent_on' => '2026-10-01', 'description' => "Old {$i}", 'amount_minor' => 100, 'tax_minor' => 0, 'currency' => 'EUR', 'rebillable' => true, 'status' => 'approved'];
        $held[] = ['id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id, 'invoice_id' => $invoice->id, 'expense_id' => $id, 'active_key' => $id, 'spent_on' => '2026-10-01'];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('expenses')->insert($chunk);
    }
    foreach (array_chunk($held, 100) as $chunk) {
        DB::table('invoice_expenses')->insert($chunk);
    }
    $new = approvedExpense(enterExpense());
    $this->actingAs($this->controller)->get('/invoices/'.expDraft()->id)->assertInertia(fn (AssertableInertia $p) => $p->has('expenses', 1)->where('expenses.0.id', $new->id));
});

it('says on the line what was paid and the rate it was converted at', function () {
    $expense = approvedExpense(enterReceipt('195.58', ['currency' => 'BAM']));
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $line = InvoiceLine::query()->where('expense_id', $expense->id)->firstOrFail();
    expect($line->description)->toContain('195.58')->toContain('1 EUR = 1.95583 BAM')
        ->and(json_encode(AuditEntry::query()->where('action', 'invoices.expenses_added')->sole()->context))->toContain('1.95583')->toContain('19558');
});

it('says how many days a per diem is', function () {
    ExpenseRate::query()->create(['type' => 'per_diem', 'name' => 'Germany', 'rate' => '28', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    $expense = approvedExpense(enterExpense(['type' => 'per_diem', 'quantity' => '3']));
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    expect($expense->amount_minor)->toBe(8400)->and(InvoiceLine::query()->where('expense_id', $expense->id)->firstOrFail()->description)->toContain('days: 3');
});

it('counts the lines of a draft from 1, expenses last', function () {
    [$one, $two] = [approvedExpense(enterExpense()), approvedExpense(enterExpense(['description' => 'Way back']))];
    $invoice = expDraft();
    billExpenses($invoice, [$one->id, $two->id])->assertSessionHasNoErrors();
    $line = fn (string $text): array => ['description' => $text, 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '10.00', 'rate_class' => 'standard'];
    $lines = fn (): array => $invoice->lines()->get()->map(fn (InvoiceLine $l): string => "{$l->position} ".Str::afterLast($l->description, ': '))->all();
    $this->put("/invoices/{$invoice->id}", ['service_from' => '2026-11-01', 'service_to' => '2026-11-04', 'lines' => [$line('A'), $line('B')]])->assertSessionHasNoErrors();
    expect($lines())->toBe(['1 A', '2 B', '3 Customer visit', '4 Way back']);
    $this->delete("/invoices/{$invoice->id}/expenses/{$one->id}")->assertSessionHasNoErrors();
    expect($lines())->toBe(['1 A', '2 B', '3 Way back']);
});

it('warns when an expense is later than the period of the invoice', function () {
    // A PDF alone to a business in Germany has a warning of its own.
    $this->company->update(['einvoice_format' => 'zugferd']);
    $expense = approvedExpense(enterExpense(['spent_on' => '2026-11-05']));
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    expect(app(Invoices::class)->preview($invoice->refresh())['warnings'])->toBe(['expense_after_period']);
    $invoice->update(['service_to' => '2026-11-05']);
    expect(app(Invoices::class)->preview($invoice->refresh())['warnings'])->toBe([]);
});

it('taxes an expense like the service: reduced, and not at all where the customer owes the tax', function () {
    $expense = approvedExpense(enterExpense(['quantity' => '1000']));
    $invoice = expDraft();
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/expenses", ['ids' => [$expense->id], 'rate_class' => 'reduced'])->assertSessionHasNoErrors();
    // 100.00 at 19 % and 300.00 at 7 %.
    expect(app(Invoices::class)->preview($invoice->refresh())['totals']?->taxMinor)->toBe(4000);

    $abroad = expCompany('Abroad');
    CompanyTaxProfile::query()->where('company_id', $abroad->id)->update(['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345675']);
    $this->project->update(['company_id' => $abroad->id]);
    $other = approvedExpense(enterExpense());
    $invoice = expDraft($abroad);
    billExpenses($invoice, [$other->id])->assertSessionHasNoErrors();
    $preview = app(Invoices::class)->preview($invoice->refresh());
    expect($preview['totals']?->taxMinor)->toBe(0)->and($preview['totals']?->netMinor)->toBe(13600);
});

it('keeps what was approved once, with the receipt somebody looked at', function () {
    $expense = approvedExpense(enterExpense(['receipt' => UploadedFile::fake()->image('a.png', 20, 20)]));
    $first = $expense->receipt_id;
    decideExpenses([$expense->id], 'reject', 'Mistake')->assertSessionHasNoErrors();
    $this->actingAs($this->employee)->delete("/expenses/{$expense->id}")->assertSessionHasErrors('expense');
    expect(fn () => $expense->refresh()->delete())->toThrow(LogicException::class);
    editExpense($expense, ['receipt' => UploadedFile::fake()->image('b.png', 30, 30)])->assertSessionHasNoErrors();
    expect($expense->refresh()->receipt_id)->not->toBe($first)->and(StoredFile::query()->whereKey($first)->exists())->toBeTrue()
        ->and(json_encode(AuditEntry::query()->where('action', 'expenses.changed')->sole()->context))->toContain((string) $first)->toContain('3600');
});

it('writes down who handed in, changed, deleted and looked at a receipt', function () {
    enterExpense(['receipt' => UploadedFile::fake()->image('a.png', 20, 20)])->assertSessionHasNoErrors();
    $expense = lastExpense();
    $this->get("/expenses/{$expense->id}/receipt")->assertOk();
    $this->post('/expenses/submit', ['ids' => [$expense->id]])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->get("/expenses/{$expense->id}/receipt")->assertOk();
    decideExpenses([$expense->id], 'reject', 'Wrong')->assertSessionHasNoErrors();
    editExpense($expense)->assertSessionHasNoErrors();
    $this->delete("/expenses/{$expense->id}")->assertSessionHasNoErrors();
    // The person looking at the own receipt is nothing to write down.
    expect(AuditEntry::query()->where('action', 'like', 'expenses.%')->orderBy('id')->pluck('action')->all())
        ->toEqualCanonicalizing(['expenses.submitted', 'expenses.receipt_opened', 'expenses.rejected', 'expenses.changed', 'expenses.removed']);
});

it('does not let two leads of a project approve each other', function () {
    [$one, $two] = [expUser('project_lead'), expUser('project_lead')];
    expMember($this->project, $one, 'project_lead');
    expMember($this->project, $two, 'project_lead');
    enterExpense([], $one)->assertSessionHasNoErrors();
    $expense = lastExpense();
    $this->post('/expenses/submit', ['ids' => [$expense->id]])->assertSessionHasNoErrors();
    $this->actingAs($two)->get('/expenses/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('waiting', 0));
    decideExpenses([$expense->id], as: $two);
    expect($expense->refresh()->status)->toBe('submitted');
    decideExpenses([$expense->id]);
    expect($expense->refresh()->status)->toBe('approved');
});

it('does not approve what was handed in again after the list was read', function () {
    enterExpense()->assertSessionHasNoErrors();
    $expense = lastExpense();
    $this->post('/expenses/submit', ['ids' => [$expense->id]]);
    $this->travel(1)->minutes();
    $seen = $this->actingAs($this->controller)->get('/expenses/approvals')->inertiaProps('seen');
    $this->travel(1)->minutes();
    decideExpenses([$expense->id], 'reject', 'Wrong', expUser('controller'));
    editExpense($expense, ['quantity' => '900'])->assertSessionHasNoErrors();
    $this->post('/expenses/submit', ['ids' => [$expense->id]]);
    foreach ([$seen, CarbonImmutable::parse($seen)->setTimezone('+05:00')->toIso8601String()] as $moment) {
        $this->actingAs($this->controller)->post('/expenses/approvals', ['ids' => [$expense->id], 'decision' => 'approve', 'seen' => $moment])->assertSessionHasNoErrors();
        expect($expense->refresh()->status)->toBe('submitted');
    }
});

it('tells a person once about several expenses that came back', function () {
    enterExpense()->assertSessionHasNoErrors();
    enterExpense(['spent_on' => '2026-11-02'])->assertSessionHasNoErrors();
    $ids = Expense::query()->pluck('id')->all();
    $this->post('/expenses/submit', ['ids' => $ids]);
    decideExpenses($ids, 'reject', 'Wrong project')->assertSessionHasNoErrors();
    $notice = AppNotification::query()->where('type', 'expenses.returned')->sole();
    expect(json_encode($notice->data))->toContain('2026-11-02')->toContain('"count":2');
});

it('finds the project of a day when the person was still in it', function () {
    ProjectMember::query()->where('user_id', $this->employee->id)->update(['left_on' => '2026-11-04']);
    $this->actingAs($this->employee)->get('/expenses')->assertInertia(fn (AssertableInertia $p) => $p->has('projects', 0));
    $this->get('/expenses?on=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p->has('projects', 1));
    $this->get('/expenses?on=2027-01-01')->assertInertia(fn (AssertableInertia $p) => $p->has('projects', 0));
    enterExpense()->assertSessionHasNoErrors();
});

it('lets a returned expense be corrected after its project was closed', function () {
    enterExpense()->assertSessionHasNoErrors();
    $expense = lastExpense();
    $this->post('/expenses/submit', ['ids' => [$expense->id]]);
    decideExpenses([$expense->id], 'reject', 'Wrong');
    $this->project->update(['status' => 'closed']);
    editExpense($expense)->assertSessionHasNoErrors();
    expect($expense->refresh()->amount_minor)->toBe(2700);
    editExpense($expense, ['spent_on' => '2026-11-04'])->assertSessionHasErrors('project_id');
});

it('refuses more tax than any country asks for', function (string $tax, bool $fine) {
    $response = enterReceipt('100.00', ['tax' => $tax]);
    $fine ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('tax');
})->with([['21.26', true], ['22.01', false]]);

it('says when nothing was handed in', function () {
    $expense = approvedExpense(enterExpense());
    $this->actingAs($this->employee)->post('/expenses/submit', ['ids' => [$expense->id]])->assertSessionHasErrors('ids');
});

it('takes receipts up to 10 MB and stores them outside the web root', function () {
    enterExpense(['receipt' => UploadedFile::fake()->create('big.pdf', 10 * 1024 + 1, 'application/pdf')])->assertSessionHasErrors('receipt');
    enterExpense(['receipt' => UploadedFile::fake()->image('a.png', 20, 20)])->assertSessionHasNoErrors();
    $file = StoredFile::query()->where('context', 'receipts')->sole();
    expect(config("filesystems.disks.{$file->disk}.root"))->not->toContain(public_path())->and($file->storage_key)->not->toContain('a.png');
});

it('leaves no file behind when the expense is not saved', function () {
    Expense::created(fn () => null);
    StoredFile::created(fn () => throw new LogicException('Refused.'));
    try {
        enterExpense(['receipt' => UploadedFile::fake()->image('a.png', 20, 20)])->assertServerError();
    } finally {
        StoredFile::flushEventListeners();
        StoredFile::clearBootedModels();
        Expense::clearBootedModels();
    }
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('deletes a rate nobody used, and keeps a used one', function () {
    $wrong = ExpenseRate::query()->create(['type' => 'mileage', 'name' => 'Typo', 'rate' => '30', 'currency' => 'EUR', 'valid_from' => '2026-11-05']);
    enterExpense()->assertSessionHasNoErrors();
    $this->delete("/expenses/rates/{$wrong->id}")->assertForbidden();
    $this->actingAs($this->controller)->delete("/expenses/rates/{$wrong->id}")->assertSessionHasNoErrors();
    $this->delete("/expenses/rates/{$this->rate->id}")->assertSessionHasErrors('rate');
    expect(ExpenseRate::query()->pluck('name')->all())->toBe(['Car'])->and(AuditEntry::query()->where('action', 'expenses.rate.deleted')->count())->toBe(1);
});

it('tells an API client which line is an expense and asks for the scope of expenses', function () {
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $admin = expUser('admin');
    $token = fn (array $scopes): array => ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($admin, 'Test', $scopes, 30)['secret']];
    [$some, $all] = [$token(['invoices:read']), $token(['invoices:read', 'expenses:read', 'expenses:write'])];
    expMember($this->project, $admin, 'project_member');
    auth()->logout();
    $this->getJson("/api/v1/invoices/{$invoice->id}", $some)->assertOk()->assertJsonPath('lines.0.expense_id', null)->assertJsonPath('lines.1.expense_id', $expense->id);
    $this->getJson("/api/v1/invoices/{$invoice->id}/expenses", $some)->assertForbidden();
    auth()->forgetGuards();
    $this->getJson("/api/v1/invoices/{$invoice->id}/expenses", $all)->assertOk();
    // Left out, the customer pays for it.
    $id = $this->postJson('/api/v1/expenses', ['project_id' => $this->project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Visit', 'quantity' => '1'], $all)->assertOk()->json('id');
    expect(Expense::query()->findOrFail($id)->rebillable)->toBeTrue();
});

it('puts the expense on the e-invoice', function () {
    $this->company->update(['einvoice_format' => 'zugferd']);
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $content = app(Invoices::class)->finalizeUnseen($invoice->refresh(), $this->controller)->content();
    expect($content['xml'] ?? null)->toBeString()->toContain('Customer visit')->toContain('<ram:LineID>2</ram:LineID>')->toContain('136.00');
});

/*
 * BL-080: approved expenses marked as paid back to the person.
 */
/** @param list<string> $ids */
function payBack(array $ids, string $on = '2026-11-05', ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->controller)->post('/expenses/approvals/paid-back', ['ids' => $ids, 'paid_back_on' => $on]);
}

/** @param list<string> $ids */
function undoPayBack(array $ids, ?string $reason = 'Booked twice', ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->controller)->post('/expenses/approvals/paid-back/undo', ['ids' => $ids, 'reason' => $reason]);
}

it('marks an approved expense as paid back and leaves its amounts and approval as they were', function () {
    $expense = approvedExpense(enterExpense(['receipt' => UploadedFile::fake()->image('ticket.png', 20, 20)]));
    $before = $expense->only(['amount_minor', 'tax_minor', 'currency', 'unit_rate', 'quantity', 'status', 'decided_by', 'decided_at', 'approved_at', 'receipt_id', 'rebillable']);
    $payments = fn (): array => DB::table('expense_payments')->where('expense_id', $expense->id)->get(['paid_back_on', 'paid_by'])->map(fn (object $p): array => [substr((string) $p->paid_back_on, 0, 10), $p->paid_by])->all();

    payBack([$expense->id])->assertSessionHasNoErrors();

    expect($payments())->toBe([['2026-11-05', $this->controller->id]])
        ->and($expense->refresh()->only(array_keys($before)))->toEqual($before)
        ->and($expense->amount_minor)->toBe(3600)
        ->and(AuditEntry::query()->where('action', 'expenses.paid_back')->sole()->actor_id)->toBe($this->controller->id);
    $context = json_encode(AuditEntry::query()->where('action', 'expenses.paid_back')->sole()->context);
    expect($context)->toContain('2026-11-05')->toContain('3600');
    // Once only.
    payBack([$expense->id])->assertSessionHasErrors('ids');
    expect(DB::table('expense_payments')->count())->toBe(1);
    // The approved expense itself stays closed for changes.
    expect(fn () => $expense->refresh()->update(['amount_minor' => 1]))->toThrow(LogicException::class);
});

it('takes a day that is neither in the future nor before the approval, in the time zone of the company', function () {
    $this->travelTo('2026-11-05 23:30:00');
    $expense = approvedExpense(enterExpense());
    // 23:30 UTC is the 6th in Berlin: the approval and today are both the 6th.
    payBack([$expense->id], '2026-11-07')->assertSessionHasErrors('paid_back_on');
    payBack([$expense->id], '2026-11-05')->assertSessionHasErrors('paid_back_on');
    payBack([$expense->id], 'yesterday')->assertSessionHasErrors('paid_back_on');
    payBack([$expense->id], '')->assertSessionHasErrors('paid_back_on');
    expect(DB::table('expense_payments')->count())->toBe(0);
    payBack([$expense->id], '2026-11-06')->assertSessionHasNoErrors();
    expect(DB::table('expense_payments')->count())->toBe(1);
});

it('refuses the whole choice when one expense was approved after the day', function () {
    // 22:45 UTC on the 5th is 23:45 in Berlin; half an hour later it is the 6th there.
    $this->travelTo('2026-11-05 22:45:00');
    enterExpense()->assertSessionHasNoErrors();
    $first = lastExpense();
    enterExpense(['spent_on' => '2026-11-04'])->assertSessionHasNoErrors();
    $second = Expense::query()->whereKeyNot($first->id)->sole();
    $this->actingAs($this->employee)->post('/expenses/submit', ['ids' => [$first->id, $second->id]])->assertSessionHasNoErrors();
    decideExpenses([$first->id])->assertSessionHasNoErrors();
    $this->travel(30)->minutes();
    decideExpenses([$second->id])->assertSessionHasNoErrors();
    payBack([$first->id, $second->id], '2026-11-05')->assertSessionHasErrors('paid_back_on');
    expect(DB::table('expense_payments')->count())->toBe(0);
    payBack([$first->id, $second->id], '2026-11-06')->assertSessionHasNoErrors();
    expect(DB::table('expense_payments')->count())->toBe(2);
});

it('marks only approved expenses of others, and only for those who may approve company wide', function () {
    $lead = expUser('project_lead');
    expMember($this->project, $lead, 'project_lead');
    enterExpense()->assertSessionHasNoErrors();
    $waiting = lastExpense();
    $approved = approvedExpense(enterExpense(['quantity' => '10']));
    $this->post('/expenses/submit', ['ids' => [$waiting->id]]);

    payBack([$waiting->id])->assertSessionHasErrors('ids');
    // A lead decides on the project, but money goes back through the company roles.
    payBack([$approved->id], as: $lead)->assertForbidden();
    undoPayBack([$approved->id], as: $lead)->assertForbidden();
    payBack([$approved->id], as: $this->employee)->assertForbidden();
    $this->actingAs($lead)->get('/expenses/approvals/export')->assertForbidden();
    expect(DB::table('expense_payments')->count())->toBe(0);

    // Not the own expense either.
    $controller = $this->controller;
    expMember($this->project, $controller, 'project_member');
    enterExpense([], $controller)->assertSessionHasNoErrors();
    $own = lastExpense();
    $this->actingAs($controller)->post('/expenses/submit', ['ids' => [$own->id]]);
    $other = expUser('controller');
    decideExpenses([$own->id], as: $other)->assertSessionHasNoErrors();
    payBack([$own->id], as: $controller)->assertSessionHasErrors('ids');
    payBack([$own->id], as: $other)->assertSessionHasNoErrors();
});

it('takes the mark back only with a reason, and writes both down', function () {
    $expense = approvedExpense(enterExpense());
    payBack([$expense->id])->assertSessionHasNoErrors();
    undoPayBack([$expense->id], null)->assertSessionHasErrors('reason');
    undoPayBack([$expense->id], '')->assertSessionHasErrors('reason');
    undoPayBack([$expense->id], str_repeat('x', 501))->assertSessionHasErrors('reason');
    expect(DB::table('expense_payments')->count())->toBe(1);

    undoPayBack([$expense->id], 'Transfer was returned')->assertSessionHasNoErrors();
    expect(DB::table('expense_payments')->count())->toBe(0)->and($expense->refresh()->status)->toBe('approved')->and($expense->amount_minor)->toBe(3600);
    $entry = AuditEntry::query()->where('action', 'expenses.paid_back_undone')->sole();
    expect($entry->actor_id)->toBe($this->controller->id)->and(json_encode($entry->context))->toContain('Transfer was returned')->toContain('2026-11-05');
    // Nothing to take back any more.
    undoPayBack([$expense->id])->assertSessionHasErrors('ids');
    // It can be marked again, and the audit log keeps every step.
    payBack([$expense->id], '2026-11-05')->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'like', 'expenses.paid_back%')->count())->toBe(3);
});

it('keeps an undone payment in the records, and counts only the one that stands (S-1832)', function () {
    $expense = approvedExpense(enterExpense());
    $this->actingAs($this->controller)->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => 'TR-1'])->assertSessionHasNoErrors();
    $first = DB::table('expense_payments')->sole();
    $this->travel(2)->hours();
    $other = expUser('controller');
    undoPayBack([$expense->id], 'Transfer was returned', $other)->assertSessionHasNoErrors();
    $row = fn (string $query = ''): ?array => collect($this->actingAs($this->controller)->get("/expenses/approvals?month=2026-11{$query}")->assertOk()->inertiaProps('decided'))->firstWhere('id', $expense->id);
    $undone = ['paid_back_on' => '2026-11-05', 'reference' => 'TR-1', 'paid_by' => $this->controller->name, 'undone_at' => now()->toIso8601String(), 'undone_by' => $other->name, 'reason' => 'Transfer was returned'];
    expect($row())->toMatchArray(['paid_back_on' => null, 'paid_reference' => null, 'undone_payments' => [$undone]])
        ->and($row('&payment=open'))->not->toBeNull()->and($row('&payment=paid'))->toBeNull()
        // The bank may still know it by its id.
        ->and(UndoneExpensePayment::query()->sole()->id)->toBe($first->id);

    // Paid again: both are known, only the second counts.
    $this->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => 'TR-2'])->assertSessionHasNoErrors();
    expect($row('&payment=paid'))->toMatchArray(['paid_back_on' => '2026-11-05', 'paid_reference' => 'TR-2', 'undone_payments' => [$undone]]);
    $file = (string) $this->get('/expenses/approvals/export?month=2026-11&payment=paid')->assertOk()->getContent();
    expect(substr_count($file, $expense->id))->toBe(1)->and($file)->toContain('TR-2')->not->toContain('TR-1');
    // Undone twice: the latest comes first.
    $this->travel(1)->hours();
    undoPayBack([$expense->id], 'Again wrong')->assertSessionHasNoErrors();
    expect(array_column($row()['undone_payments'] ?? [], 'reason'))->toBe(['Again wrong', 'Transfer was returned'])
        // The person who asks for the own data gets them too.
        ->and(array_column(app(PersonalExpenses::class)->export(User::query()->findOrFail($expense->user_id))['expenses'][0]['payments_undone'], 'because'))->toBe(['Again wrong', 'Transfer was returned'])
        ->and(fn () => UndoneExpensePayment::query()->firstOrFail()->update(['reason' => 'Other']))->toThrow(LogicException::class)
        ->and(fn () => UndoneExpensePayment::query()->firstOrFail()->delete())->toThrow(LogicException::class);
    // The person sees whether it is paid, not the mistakes of who pays.
    $own = collect($this->actingAs($this->employee)->get('/expenses?month=2026-11')->inertiaProps('expenses'))->firstWhere('id', $expense->id);
    expect($own)->not->toBeNull()->not->toHaveKey('undone_payments');
});

it('does not give back an expense that was paid back', function () {
    $expense = approvedExpense(enterExpense());
    payBack([$expense->id])->assertSessionHasNoErrors();
    decideExpenses([$expense->id], 'reject', 'Mistake')->assertSessionHasErrors('ids');
    expect($expense->refresh()->status)->toBe('approved');
    undoPayBack([$expense->id])->assertSessionHasNoErrors();
    decideExpenses([$expense->id], 'reject', 'Mistake')->assertSessionHasNoErrors();
    expect($expense->refresh()->status)->toBe('rejected');
});

it('does not mark an expense that was given back', function () {
    $expense = approvedExpense(enterExpense());
    decideExpenses([$expense->id], 'reject', 'Mistake')->assertSessionHasNoErrors();
    payBack([$expense->id])->assertSessionHasErrors('ids');
});

it('shows paid back or open on the list, filters it and exports what is shown', function () {
    $paid = approvedExpense(enterExpense(['description' => 'Paid one']));
    $open = approvedExpense(enterExpense(['description' => 'Open one', 'quantity' => '10']));
    payBack([$paid->id])->assertSessionHasNoErrors();
    $page = fn (string $query): array => $this->actingAs($this->controller)->get("/expenses/approvals?month=2026-11{$query}")->assertOk()->inertiaProps('decided');

    expect(collect($page(''))->pluck('paid_back_on', 'id')->all())->toBe([$paid->id => '2026-11-05', $open->id => null])
        ->and(collect($page('&payment=open'))->pluck('id')->all())->toBe([$open->id])
        ->and(collect($page('&payment=paid'))->pluck('id')->all())->toBe([$paid->id])
        ->and(collect($page('&payment=nonsense'))->pluck('id')->all())->toHaveCount(2);

    $all = $this->actingAs($this->controller)->get('/expenses/approvals/export?month=2026-11')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect($all->getContent())->toContain('Paid one')->toContain('Open one')->toContain('3600')->toContain('2026-11-05');
    $onlyOpen = $this->get('/expenses/approvals/export?month=2026-11&payment=open')->getContent();
    expect($onlyOpen)->toContain('Open one')->not->toContain('Paid one');
    $onlyPaid = $this->get('/expenses/approvals/export?month=2026-11&payment=paid')->getContent();
    expect($onlyPaid)->toContain('Paid one')->not->toContain('Open one')
        ->and(AuditEntry::query()->where('action', 'expenses.exported')->count())->toBe(3);
    $this->get('/expenses/approvals/export?month=2026-11&format=exe')->assertSessionHasErrors('format');
    $this->actingAs($this->employee)->get('/expenses/approvals/export?month=2026-11')->assertForbidden();
});

it('does not let a spreadsheet run what a person typed in the export', function () {
    $expense = approvedExpense(enterExpense(['description' => '=HYPERLINK("http://x.test")']));
    $csv = $this->actingAs($this->controller)->get('/expenses/approvals/export?month=2026-11')->getContent();
    expect($csv)->toContain("\"'=HYPERLINK")->and($expense->id)->not->toBeNull();
});

it('shows the person the mark on the own list', function () {
    $expense = approvedExpense(enterExpense());
    payBack([$expense->id])->assertSessionHasNoErrors();
    $this->actingAs($this->employee)->get('/expenses?month=2026-11')->assertInertia(fn (AssertableInertia $p) => $p->where('expenses.0.paid_back_on', '2026-11-05'));
});

it('pays back, lists, exports and takes back over the API', function () {
    $token = fn (User $user, array $scopes): array => ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($user, 'Test', $scopes, 30)['secret']];
    $expense = approvedExpense(enterExpense());
    $payer = $token(expUser('admin'), ['expenses:read', 'expenses:write']);
    $reader = $token(expUser('admin'), ['expenses:read']);
    $lead = expUser('project_lead');
    expMember($this->project, $lead, 'project_lead');
    $leadToken = $token($lead, ['expenses:read', 'expenses:write']);
    auth()->logout();

    $this->postJson('/api/v1/expenses/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05'], $reader)->assertForbidden();
    auth()->forgetGuards();
    $this->postJson('/api/v1/expenses/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05'], $leadToken)->assertForbidden();
    auth()->forgetGuards();
    $this->postJson('/api/v1/expenses/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-06'], $payer)->assertUnprocessable();
    auth()->forgetGuards();
    $this->postJson('/api/v1/expenses/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05'], $payer)->assertOk()->assertJsonPath('paid_back', 1);
    auth()->forgetGuards();
    $this->getJson('/api/v1/expenses/approved?month=2026-11&payment=paid', $payer)->assertOk()->assertJsonPath('data.0.id', $expense->id)->assertJsonPath('data.0.paid_back_on', '2026-11-05')->assertJsonPath('data.0.amount_minor', 3600);
    auth()->forgetGuards();
    $this->getJson('/api/v1/expenses/approved?month=2026-11&payment=open', $payer)->assertOk()->assertExactJson(['data' => []]);
    auth()->forgetGuards();
    $this->get('/api/v1/expenses/approved/export?month=2026-11&payment=paid', $payer)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    auth()->forgetGuards();
    $this->postJson('/api/v1/expenses/paid-back/undo', ['ids' => [$expense->id]], $payer)->assertUnprocessable();
    auth()->forgetGuards();
    $this->postJson('/api/v1/expenses/paid-back/undo', ['ids' => [$expense->id], 'reason' => 'Wrong person'], $payer)->assertOk()->assertJsonPath('undone', 1);
    expect(DB::table('expense_payments')->count())->toBe(0)->and($expense->refresh()->amount_minor)->toBe(3600);
});

it('finds no expense of another tenant and marks nothing there', function () {
    $expense = approvedExpense(enterExpense());
    payBack([$expense->id])->assertSessionHasNoErrors();
    $paid = DB::table('expense_payments')->count();

    $other = Tenant::factory()->withDomain('other.test')->create();
    $secret = app(TenantContext::class)->run($other, function (): string {
        app(TenantModules::class)->enable('expenses');
        app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
        app()->forgetScopedInstances();

        return app(ApiTokens::class)->create(expUser('controller'), 'Test', ['expenses:read', 'expenses:write'], 30)['secret'];
    });
    app()->forgetScopedInstances();
    auth()->logout();
    $auth = ['Authorization' => "Bearer {$secret}"];
    $at = fn (string $path): string => "http://other.test/api/v1/expenses{$path}";

    $this->getJson($at('/approved?month=2026-11'), $auth)->assertOk()->assertExactJson(['data' => []]);
    auth()->forgetGuards();
    $this->postJson($at('/paid-back/undo'), ['ids' => [$expense->id], 'reason' => 'Hostile'], $auth)->assertUnprocessable();
    auth()->forgetGuards();
    $this->postJson($at('/paid-back'), ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05'], $auth)->assertUnprocessable();
    expect(DB::table('expense_payments')->count())->toBe($paid)->and($expense->refresh()->amount_minor)->toBe(3600);
});

/*
 * Review of the late additions of BL-080: month filter, export columns, reference, double submit.
 */
/** @return list<array<string, string>> the rows of a CSV export, keyed by the English header */
function expExportedRows(string $csv): array
{
    $lines = array_values(array_filter(explode("\r\n", ltrim($csv, "\xEF\xBB\xBF"))));
    $cells = fn (string $line): array => str_getcsv($line, ';', '"', '');
    $head = $cells((string) array_shift($lines));

    return array_map(fn (string $line): array => array_combine($head, $cells($line)), $lines);
}

/** Days later the session has passed its lifetime: signed in again. */
function expLater(string $at): void
{
    test()->travelTo($at);
    test()->flushSession();
    test()->withSession(['auth.password_confirmed_at' => time()]);
}

it('lists what is open in every month and what is paid back in the month it was paid back in', function () {
    $this->travelTo('2026-11-28 09:00:00');
    $late = approvedExpense(enterExpense(['spent_on' => '2026-11-28', 'description' => 'Paid in December']));
    $early = approvedExpense(enterExpense(['spent_on' => '2026-11-10', 'description' => 'Paid in November', 'quantity' => '10']));
    $open = approvedExpense(enterExpense(['spent_on' => '2026-11-03', 'description' => 'Still open', 'quantity' => '20']));
    expLater('2026-11-29 09:00:00');
    payBack([$early->id], '2026-11-29')->assertSessionHasNoErrors();
    expLater('2026-12-05 09:00:00');
    payBack([$late->id], '2026-12-05')->assertSessionHasNoErrors();
    $export = fn (string $query): string => $this->actingAs($this->controller)->get("/expenses/approvals/export?{$query}")->assertOk()->getContent();
    $ids = fn (string $query): array => collect($this->actingAs($this->controller)->get("/expenses/approvals?{$query}")->assertOk()->inertiaProps('decided'))->pluck('id')->sort()->values()->all();

    // Spent on 28 November, paid back on 5 December: part of the payout of December.
    expect($export('month=2026-12&payment=paid'))->toContain('Paid in December')->not->toContain('Paid in November')->not->toContain('Still open')
        ->and($export('month=2026-11&payment=paid'))->toContain('Paid in November')->not->toContain('Paid in December')
        // What is open comes whatever the month was spent in, and the month asked for does not cut it.
        ->and($export('month=2026-12&payment=open'))->toContain('Still open')->not->toContain('Paid in')
        ->and($export('month=2026-10&payment=open'))->toContain('Still open')
        // All of them stay where they were spent.
        ->and($export('month=2026-12'))->not->toContain('Still open')->not->toContain('Paid in December')
        ->and($ids('month=2026-12&payment=open'))->toBe([$open->id])
        ->and($ids('month=2026-12&payment=paid'))->toBe([$late->id])
        ->and($ids('month=2026-11'))->toBe(collect([$late->id, $early->id, $open->id])->sort()->values()->all());
});

it('exports quantity, rate, id, who paid and approved, the receipt and the payment reference', function () {
    $expense = approvedExpense(enterExpense(['receipt' => UploadedFile::fake()->image('ticket.png', 20, 20)]));
    $this->actingAs($this->controller)->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => 'TX-2026-11-0042'])->assertSessionHasNoErrors();
    $withoutReceipt = approvedExpense(enterExpense(['quantity' => '10', 'description' => 'No receipt']));

    $rows = collect(expExportedRows($this->actingAs($this->controller)->get('/expenses/approvals/export?month=2026-11')->assertOk()->getContent()))->keyBy('Expense ID');
    $row = $rows[$expense->id];
    expect($row['Quantity'])->toBe((string) $expense->quantity)->and($row['Rate per unit'])->toBe((string) $expense->unit_rate)
        ->and($row['Approved by'])->toBe($this->controller->name)->and($row['Paid back by'])->toBe($this->controller->name)
        // 09:00 UTC is 10:00 in Berlin.
        ->and($row['Approved at'])->toBe('2026-11-05 10:00 +01:00')
        ->and($row['Receipt'])->toBe('Yes')->and($rows[$withoutReceipt->id]['Receipt'])->toBe('No')
        ->and($row['Paid back on'])->toBe('2026-11-05')->and($row['Payment reference'])->toBe('TX-2026-11-0042')
        ->and($rows[$withoutReceipt->id]['Paid back by'])->toBe('')->and($rows[$withoutReceipt->id]['Payment reference'])->toBe('');
});

it('writes the amount and the tax as decimals of the currency next to the minor units', function (string $currency, string $amount, string $tax, int $minor, int $taxMinor, string $decimal, string $taxDecimal) {
    $expense = approvedExpense(enterReceipt($amount, ['currency' => $currency, 'tax' => $tax]));
    expect($expense->amount_minor)->toBe($minor)->and($expense->tax_minor)->toBe($taxMinor);

    $row = expExportedRows($this->actingAs($this->controller)->get('/expenses/approvals/export?month=2026-11')->assertOk()->getContent())[0];
    expect($row['Amount in minor units, with tax'])->toBe((string) $minor)->and($row['Amount, with tax'])->toBe($decimal)
        ->and($row['Tax in minor units'])->toBe((string) $taxMinor)->and($row['Tax'])->toBe($taxDecimal)->and($row['Currency'])->toBe($currency);
})->with([
    'two decimals' => ['EUR', '36', '5.75', 3600, 575, '36.00', '5.75'],
    'no decimals' => ['JPY', '3600', '500', 3600, 500, '3600', '500'],
    'three decimals' => ['KWD', '12.345', '1.5', 12345, 1500, '12.345', '1.500'],
]);

it('exports the amount of a mileage expense, 120 km at 0.30, as 36.00', function () {
    $expense = approvedExpense(enterExpense());
    expect($expense->amount_minor)->toBe(3600);
    expect(expExportedRows($this->actingAs($this->controller)->get('/expenses/approvals/export?month=2026-11')->getContent())[0]['Amount, with tax'])->toBe('36.00');
});

it('keeps a reference of the payment, writes it down, shows it and exports it', function () {
    $expense = approvedExpense(enterExpense());
    $this->actingAs($this->controller)->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => '  SEPA 2026-11-05 / 0042  '])->assertSessionHasNoErrors();

    expect(DB::table('expense_payments')->where('expense_id', $expense->id)->value('reference'))->toBe('SEPA 2026-11-05 / 0042')
        ->and(json_encode(AuditEntry::query()->where('action', 'expenses.paid_back')->sole()->context))->toContain('SEPA 2026-11-05');
    $page = $this->get('/expenses/approvals?month=2026-11')->assertOk()->inertiaProps('decided');
    expect($page[0]['paid_reference'])->toBe('SEPA 2026-11-05 / 0042');
    $this->actingAs($this->employee)->get('/expenses?month=2026-11')->assertInertia(fn (AssertableInertia $p) => $p->where('expenses.0.paid_reference', 'SEPA 2026-11-05 / 0042'));
    // The reference is gone with the mark, so the audit log of the undo keeps it.
    undoPayBack([$expense->id], 'Wrong account')->assertSessionHasNoErrors();
    expect(json_encode(AuditEntry::query()->where('action', 'expenses.paid_back_undone')->sole()->context))->toContain('SEPA 2026-11-05');
});

it('takes no reference that is too long or holds a line break, and none is optional', function () {
    $expense = approvedExpense(enterExpense());
    $pay = fn (mixed $reference): TestResponse => $this->actingAs($this->controller)->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => $reference]);

    $pay(str_repeat('x', 121))->assertSessionHasErrors('reference');
    $pay("A\nB")->assertSessionHasErrors('reference');
    $pay("A\tB")->assertSessionHasErrors('reference');
    $pay(['A'])->assertSessionHasErrors('reference');
    expect(DB::table('expense_payments')->count())->toBe(0);
    $pay('')->assertSessionHasNoErrors();
    expect(DB::table('expense_payments')->sole()->reference)->toBeNull();
    undoPayBack([$expense->id])->assertSessionHasNoErrors();
    $pay(str_repeat('ž', 120))->assertSessionHasNoErrors();
    expect(mb_strlen((string) DB::table('expense_payments')->sole()->reference))->toBe(120);
});

it('takes the reference over the API as well', function () {
    $token = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create(expUser('admin'), 'Test', ['expenses:read', 'expenses:write'], 30)['secret']];
    $expense = approvedExpense(enterExpense());
    auth()->logout();

    $this->postJson('/api/v1/expenses/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => str_repeat('x', 121)], $token)->assertUnprocessable()->assertJsonValidationErrors('reference');
    auth()->forgetGuards();
    $this->postJson('/api/v1/expenses/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05', 'reference' => 'TX-1'], $token)->assertOk()->assertJsonPath('paid_back', 1);
    auth()->forgetGuards();
    $this->getJson('/api/v1/expenses/approved?month=2026-11&payment=paid', $token)->assertOk()->assertJsonPath('data.0.paid_reference', 'TX-1');
});

it('answers like none can be marked when the same expense was marked meanwhile, and not with an error page', function () {
    $first = approvedExpense(enterExpense());
    $second = approvedExpense(enterExpense(['quantity' => '10']));
    $armed = true;
    // Another request marks the second expense between the check and the insert.
    ExpensePayment::creating(function (ExpensePayment $payment) use (&$armed, $second): void {
        if ($armed && $payment->expense_id === $second->id) {
            $armed = false;
            DB::table('expense_payments')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id, 'expense_id' => $second->id, 'paid_back_on' => '2026-11-04', 'paid_by' => $this->controller->id, 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    payBack([$first->id, $second->id])->assertSessionHasErrors('ids');
    // Nothing of this call stays, not the row of the first expense either (the row of the other request shares the transaction of the test and goes with it).
    expect(DB::table('expense_payments')->pluck('expense_id')->all())->toBe([])
        ->and(AuditEntry::query()->where('action', 'expenses.paid_back')->count())->toBe(0);
});

it('marks the ones that can be marked and leaves ones already paid back as they were', function () {
    $paid = approvedExpense(enterExpense());
    $open = approvedExpense(enterExpense(['quantity' => '10']));
    payBack([$paid->id], '2026-11-05')->assertSessionHasNoErrors();
    expLater('2026-11-07 09:00:00');

    payBack([$paid->id, $open->id], '2026-11-07')->assertSessionHasNoErrors();
    expect(DB::table('expense_payments')->count())->toBe(2)
        ->and(substr((string) DB::table('expense_payments')->where('expense_id', $paid->id)->value('paid_back_on'), 0, 10))->toBe('2026-11-05')
        ->and(substr((string) DB::table('expense_payments')->where('expense_id', $open->id)->value('paid_back_on'), 0, 10))->toBe('2026-11-07');
});

it('offers the dialog of a new expense at once for who may submit (S-1742)', function () {
    $this->actingAs($this->employee)->get('/expenses?new=1')->assertInertia(fn ($p) => $p->where('newDialog', true));
    $this->actingAs($this->employee)->get('/expenses')->assertInertia(fn ($p) => $p->where('newDialog', false));
    $this->actingAs($this->controller)->get('/expenses?new=1')->assertInertia(fn ($p) => $p->where('newDialog', $this->controller->can('expenses.submit')));
});

it('writes the exports with money in a language somebody has read (S-1773, review)', function () {
    approvedExpense(enterExpense());
    app(TenantModules::class)->enable('absences');
    $admin = expUser('admin');
    app(TenantLanguages::class)->setActive('fr', true, $admin);
    $own = app(TenantLanguages::class)->official();
    $admin->update(['locale' => 'fr']);
    app()->forgetScopedInstances();
    $this->actingAs($admin);
    $heads = ['/expenses/approvals/export?month=2026-11' => 'expenses:field.spent_on', '/invoices/export?format=csv' => 'invoices:field.due_date', '/absences/overtime/export?from=2026-10-01&to=2026-10-31' => 'absences:pay.status_label'];
    foreach ($heads as $url => $head) {
        expect($this->get($url)->assertOk()->getContent())->toContain(__($head, [], $own))->not->toContain(__($head, [], 'fr'));
    }
});

it('reads the payments as they are now when an approved expense is given back (review of S-1844)', function () {
    $expense = approvedExpense(enterExpense());
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        $asked[] = str_replace('`', '"', $query->sql);
    });
    decideExpenses([$expense->id], 'reject', 'Wrong project')->assertSessionHasNoErrors()->assertRedirect();
    $payments = array_values(array_filter($asked, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "expense_payments"')));
    expect($expense->refresh()->status)->not->toBe('approved')->and($payments[0] ?? '')->toMatch('/(lock in share mode|for share)$/');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks.');
