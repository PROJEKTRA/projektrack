<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\SameCost;
use Modules\Expenses\Domain\Expense;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;

/*
 * S-1833: a purchase entered as an expense and received as an invoice of the supplier counts once, but only
 * after a person said that it is the same cost.
 */

beforeEach(function () {
    $this->travelTo('2026-11-15 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetScopedInstances();
    foreach (['invoices', 'expenses', 'einvoice_inbound'] as $module) {
        app(TenantModules::class)->enable($module);
        app()->forgetScopedInstances();
    }
    $this->controller = sameUser('controller');
    $this->employee = sameUser('employee');
    app(Settings::class)->save('invoices', ['legal_name' => 'Our Company GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], sameUser('admin'));
    app()->forgetScopedInstances();
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Muster GmbH', 'kind' => 'customer', 'document_locale' => 'de', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE'], 'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00012', 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->actingAs($this->controller);
});

afterEach(fn () => @unlink($this->file));

function sameUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, mixed> $more */
function sameExpense(array $more = []): Expense
{
    return Expense::query()->create(['user_id' => test()->employee->id, 'project_id' => test()->project->id, 'type' => 'other', 'spent_on' => '2026-11-03', 'description' => 'Paper', 'amount_minor' => 12_000, 'tax_minor' => 1_916, 'currency' => 'EUR', 'rebillable' => false, 'status' => 'approved', 'decided_by' => test()->controller->id, 'decided_at' => now(), 'approved_at' => now(), ...$more]);
}

/** @param array<string, mixed> $more */
function sameBill_(array $more = []): IncomingInvoice
{
    test()->actingAs(test()->controller)->post('/incoming-invoices/manual', ['supplier' => 'Papir d.o.o.', 'number' => 'R-17/2026', 'issue_date' => '2026-11-05', 'due_date' => '2026-11-18', 'currency' => 'EUR', 'net_minor' => 10_084, 'tax_minor' => 1_916, 'gross_minor' => 12_000, 'confirmed' => true, ...$more])->assertSessionHasNoErrors();

    return IncomingInvoice::query()->orderByDesc('id')->firstOrFail();
}

function sameAnswer(IncomingInvoice $invoice, Expense $expense, ?bool $same): TestResponse
{
    return test()->put("/incoming-invoices/{$invoice->id}/same-cost", ['expense_id' => $expense->id, 'same' => $same]);
}

/** @return list<array{0: string, 1: bool|null}> */
function sameAsked(IncomingInvoice $invoice): array
{
    app()->forgetScopedInstances();

    return array_map(fn (array $row): array => [$row['id'], $row['same']], test()->get("/incoming-invoices/{$invoice->id}")->assertOk()->inertiaProps('invoice.same_costs'));
}

function sameCosts(): int
{
    app()->forgetScopedInstances();

    return test()->get('/dashboard')->assertOk()->inertiaProps('result')['totals']['expense'];
}

it('asks whether an expense is the same cost, and counts only the invoice after a yes', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    // Nothing by itself.
    expect(sameCosts())->toBe(20_168)->and(sameAsked($invoice))->toBe([[$expense->id, null]]);
    $before = [$expense->fresh()?->getAttributes(), $invoice->fresh()?->getAttributes()];

    sameAnswer($invoice, $expense, true)->assertRedirect("/incoming-invoices/{$invoice->id}")->assertSessionHasNoErrors();
    expect(sameCosts())->toBe(10_084)->and(sameAsked($invoice))->toBe([[$expense->id, true]])
        ->and([$expense->fresh()?->getAttributes(), $invoice->fresh()?->getAttributes()])->toEqual($before)
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.same_cost')->sole()->contextData())->toEqual(['number' => 'R-17/2026', 'expense' => $expense->id, 'same' => true]);

    sameAnswer($invoice, $expense, null)->assertSessionHasNoErrors();
    expect(sameCosts())->toBe(20_168)->and(sameAsked($invoice))->toBe([[$expense->id, null]])->and(SameCost::query()->count())->toBe(0);
});

it('counts both after a no and does not ask again', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    sameAnswer($invoice, $expense, false)->assertSessionHasNoErrors();
    expect(sameCosts())->toBe(20_168)->and(sameAsked($invoice))->toBe([[$expense->id, false]]);
    // Answered twice, as in two windows: the first answer stands.
    sameAnswer($invoice, $expense, true)->assertSessionHasErrors('expense_id');
    expect(sameAsked($invoice))->toBe([[$expense->id, false]]);
});

it('asks only for an approved expense of the same amount and currency at most ten days away', function (array $expense, bool $asked) {
    sameExpense($expense);
    expect(sameAsked(sameBill_()))->toHaveCount($asked ? 1 : 0);
})->with([
    'ten days before' => [['spent_on' => '2026-10-26'], true],
    'eleven days before' => [['spent_on' => '2026-10-25'], false],
    'ten days after' => [['spent_on' => '2026-11-15'], true],
    'eleven days after' => [['spent_on' => '2026-11-16'], false],
    'a cent more' => [['amount_minor' => 12_001], false],
    'another currency' => [['currency' => 'BAM'], false],
    'not approved' => [['status' => 'submitted'], false],
]);

it('lets one invoice stand for one expense and one expense for one invoice', function () {
    $first = sameExpense();
    $second = sameExpense(['spent_on' => '2026-11-04']);
    $invoice = sameBill_();
    $other = sameBill_(['number' => 'R-18/2026']);
    expect(sameAsked($invoice))->toHaveCount(2);
    sameAnswer($invoice, $first, true)->assertSessionHasNoErrors();
    expect(sameAsked($invoice))->toBe([[$first->id, true]])->and(sameAsked($other))->toBe([[$second->id, null]]);
    sameAnswer($invoice, $second, true)->assertSessionHasErrors('expense_id');
    sameAnswer($other, $first, true)->assertSessionHasErrors('expense_id');
    expect(SameCost::query()->where('same', true)->count())->toBe(1);
});

it('counts the expense again when the invoice is rejected or the module is off', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    sameAnswer($invoice, $expense, true)->assertSessionHasNoErrors();
    app(TenantModules::class)->disable('einvoice_inbound');
    // The invoice does not count then, so the expense does.
    expect(sameCosts())->toBe(10_084);
    app()->forgetScopedInstances();
    app(TenantModules::class)->enable('einvoice_inbound');
    app()->forgetScopedInstances();
    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'Not ordered'])->assertSessionHasNoErrors();
    expect(sameCosts())->toBe(10_084)->and(sameAsked($invoice))->toBe([]);
    // Another copy of the bill may stand for it now.
    expect(sameAsked(sameBill_(['number' => 'R-17-2026'])))->toBe([[$expense->id, null]]);
});

it('counts an expense whose amount was changed after the answer', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    sameAnswer($invoice, $expense, true)->assertSessionHasNoErrors();
    DB::table('expenses')->where('id', $expense->id)->update(['amount_minor' => 15_000, 'tax_minor' => 0]);
    expect(sameCosts())->toBe(10_084 + 15_000)->and(sameAsked($invoice))->toBe([[$expense->id, true]]);
});

it('hides an expense given back and changed by its owner, and still lets the answer be taken back', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    sameAnswer($invoice, $expense, true)->assertSessionHasNoErrors();
    DB::table('expenses')->where('id', $expense->id)->update(['status' => 'draft', 'approved_at' => null, 'description' => 'Private note']);
    expect(sameAsked($invoice))->toBe([]);
    sameAnswer($invoice, $expense, null)->assertSessionHasNoErrors();
    expect(SameCost::query()->count())->toBe(0);
    $this->put('/incoming-invoices/'.Str::lower((string) Str::ulid()).'/same-cost', [])->assertNotFound();
});

it('does not ask for an invoice to another company or for a credit note', function () {
    sameExpense();
    $invoice = sameBill_();
    $credit = $invoice->replicate()->forceFill(['kind' => 'credit_note', 'number' => 'G-1']);
    $credit->save();
    $foreign = $invoice->replicate()->forceFill(['number' => 'F-1', 'problems' => ['buyer']]);
    $foreign->save();
    expect(sameAsked($credit))->toBe([])->and(sameAsked($foreign))->toBe([]);
});

it('shows the expense of a colleague only to who may read it, and takes no answer from others', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    $role = Role::query()->create(['key' => 'buyer', 'name' => 'Buyer', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($role, ['einvoice_inbound.view', 'einvoice_inbound.assign'], null);
    $buyer = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($buyer, $role);
    app()->forgetScopedInstances();
    $this->actingAs($buyer->fresh());
    expect(sameAsked($invoice))->toBe([]);
    sameAnswer($invoice, $expense, true)->assertForbidden();
    $this->actingAs(sameUser('tax_adviser'));
    expect(sameAsked($invoice))->toBe([]);
    sameAnswer($invoice, $expense, true)->assertForbidden();
    expect(SameCost::query()->count())->toBe(0);
});

it('answers over the API, for a token that may also read expenses', function () {
    $expense = sameExpense();
    $invoice = sameBill_();
    $admin = sameUser('admin');
    $token = function (array $scopes) use ($admin): void {
        $secret = app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();
        $this->withToken($secret);
    };
    $url = "/api/v1/incoming-invoices/{$invoice->id}";
    $token(['einvoice_inbound:read', 'einvoice_inbound:write']);
    $this->getJson($url)->assertOk()->assertJsonPath('same_costs', []);
    $this->putJson("{$url}/same-cost", ['expense_id' => $expense->id, 'same' => true])->assertForbidden();
    $token(['einvoice_inbound:read', 'einvoice_inbound:write', 'expenses:read']);
    $this->putJson("{$url}/same-cost", ['expense_id' => $expense->id])->assertUnprocessable();
    $this->putJson("{$url}/same-cost", ['expense_id' => $expense->id, 'same' => true])->assertOk()->assertExactJson(['same' => true]);
    $this->getJson($url)->assertOk()->assertJsonPath('same_costs.0.id', $expense->id)->assertJsonPath('same_costs.0.same', true);
    expect(SameCost::query()->sole()->same)->toBeTrue();
});

it('leaves the cost of a project alone until the invoice is assigned to one, and counts neither when the customer pays the expense', function () {
    app(Settings::class)->save('projects', ['expenses_in_cost_from' => '2026-01-01'], $this->controller, only: true);
    $expense = sameExpense();
    $invoice = sameBill_();
    $cost = function (): array {
        app()->forgetScopedInstances();
        $line = app(Figures::class)->lines([$this->project->refresh()], $this->controller->fresh())[$this->project->id];

        return [$line['purchased_minor'], $line['own_expenses_counted_minor'], $line['cost_total_minor']];
    };
    expect($cost())->toBe([0, 10_084, 10_084]);
    // Said to be the same, while the invoice is on no project yet: the expense still counts.
    sameAnswer($invoice, $expense, true)->assertSessionHasNoErrors();
    expect($cost())->toBe([0, 10_084, 10_084]);
    $package = WorkPackage::query()->create(['project_id' => $this->project->id, 'name' => 'Paper', 'wbs_code' => '1', 'path' => '1', 'sort_order' => 1, 'status' => 'open', 'billable' => true]);
    $supplier = Company::query()->create(['number' => 'C-09001', 'name' => 'Papir d.o.o.', 'kind' => 'supplier', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['supplier_company_id' => $supplier->id, 'allocations' => [['work_package_id' => $package->id, 'cost_category' => 'license', 'amount_minor' => 10_084]]])->assertSessionHasNoErrors();
    expect($cost())->toBe([10_084, 0, 10_084]);
    // Passed on to the customer it is in no income, so its invoice is in no cost.
    DB::table('expenses')->where('id', $expense->id)->update(['rebillable' => true]);
    expect($cost())->toBe([0, 0, 0]);
});
