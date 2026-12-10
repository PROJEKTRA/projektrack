<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpenseRate;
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
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE00 0000', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], expUser('admin'));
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

it('does not hold an expense on a plain copy', function () {
    $expense = approvedExpense(enterExpense());
    $invoice = expDraft();
    billExpenses($invoice, [$expense->id])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post("/invoices/{$invoice->id}/copy")->assertSessionHasNoErrors();
    $copy = Invoice::query()->whereKeyNot($invoice->id)->firstOrFail();
    expect($copy->lines()->whereNotNull('expense_id')->count())->toBe(0)->and(InvoiceExpense::query()->count())->toBe(1);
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
