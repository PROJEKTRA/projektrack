<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceDesignVersion;
use Modules\Invoices\Domain\InvoicePayment;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\SalesTaxes;
use Modules\Invoices\Domain\SalesTaxRate;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\Timesheets;

/*
 * The invoice life cycle of the screen over the API (BL-075): three scopes
 * (read, write, issue), the permissions of the web routes, the tenant of the
 * host. Helpers carry their own names, so this file runs next to the others.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('service_reports');
    app(TenantModules::class)->enable('invoices');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    $this->controller = iaUser('controller');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], iaUser('admin'));
    app()->forgetScopedInstances();
    $this->company = iaCompany();
});

function iaUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function iaCompany(): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Accounts', 'email' => 'billing@customer.test', 'invoice_recipient' => true]],
    ], test()->controller);
}

/** @return array<string, string> */
function iaLine(string $quantity, string $price): array
{
    return ['description' => 'Work', 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard'];
}

/** @param list<array<string, string>> $lines */
function iaDraft(array $lines): Invoice
{
    return app(Invoices::class)->draft(test()->company->id, '2026-10-01', '2026-10-31', $lines, test()->controller);
}

function iaIssue(Invoice $invoice): Invoice
{
    return app(Invoices::class)->finalizeUnseen($invoice, test()->controller);
}

/** @param list<string> $scopes */
function iaToken(User $user, array $scopes): string
{
    return app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
}

/** A client with this token only: the guard forgets the user of the call before. */
function iaApi(string $secret): mixed
{
    app('auth')->forgetGuards();

    return test()->withToken($secret);
}

function iaAudits(string $action): int
{
    return AuditEntry::query()->where('action', $action)->count();
}

it('lists, shows and previews invoices and gives the issued PDF with a read token', function () {
    // A PDF alone to a business in Germany has a warning of its own.
    $this->company->update(['einvoice_format' => 'zugferd']);
    $draft = iaDraft([iaLine('2', '100')]);
    $issued = iaIssue(iaDraft([iaLine('1', '50')]));
    $read = iaToken($this->controller, ['invoices:read']);

    iaApi($read)->getJson('/api/v1/invoices')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('page', 1)->assertJsonPath('pages', 1)
        ->assertJsonPath('data.0.id', $draft->id)->assertJsonPath('data.0.status', 'draft')->assertJsonPath('data.1.number', 'INV-2026-0001');
    $this->getJson('/api/v1/invoices?status=finalized')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $issued->id)->assertJsonPath('data.0.payment_status', 'open')->assertJsonPath('data.0.open_minor', 5950);
    $this->getJson('/api/v1/invoices?company_id='.Str::ulid())->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/invoices?company_id={$this->company->id}&status=draft")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/invoices?status=paid_somehow')->assertUnprocessable()->assertJsonValidationErrors('status');

    $shown = $this->getJson("/api/v1/invoices/{$draft->id}")->assertOk()
        ->assertJsonPath('status', 'draft')->assertJsonPath('number', null)->assertJsonPath('currency', 'EUR')
        ->assertJsonPath('net_minor', 20000)->assertJsonPath('tax_minor', 3800)->assertJsonPath('gross_minor', 23800)
        ->assertJsonPath('lines.0.unit_price', '100.0000')->assertJsonPath('lines.0.net_minor', 20000)
        ->assertJsonPath('replaces_id', null)->assertJsonPath('copied_from_id', null)->assertJsonPath('exchange_rate', null);
    expect(Str::isUlid((string) $shown->json('id')))->toBeTrue();
    $this->getJson("/api/v1/invoices/{$issued->id}")->assertOk()
        ->assertJsonPath('status', 'finalized')->assertJsonPath('number', 'INV-2026-0001')->assertJsonPath('gross_minor', 5950)
        ->assertJsonPath('lines.0.tax_case', 'DE_DOMESTIC_STANDARD')->assertJsonPath('due_date', '2026-11-19');

    $this->getJson("/api/v1/invoices/{$draft->id}/preview")->assertOk()
        ->assertJsonPath('problems', [])->assertJsonPath('warnings', [])
        ->assertJsonPath('totals.net_minor', 20000)->assertJsonPath('totals.tax_minor', 3800)->assertJsonPath('totals.gross_minor', 23800)->assertJsonPath('totals.currency', 'EUR')
        ->assertJsonPath('seen', app(Invoices::class)->preview($draft)['seen']);
    $this->getJson("/api/v1/invoices/{$issued->id}/preview")->assertNotFound();

    $this->get("/api/v1/invoices/{$issued->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->getJson("/api/v1/invoices/{$draft->id}/pdf")->assertNotFound();
    expect(AuditEntry::query()->where('action', 'invoices.downloaded')->sole()->contextData())->toMatchArray(['number' => 'INV-2026-0001']);
});

it('creates, changes, copies, converts and discards drafts with a write token', function () {
    $write = iaToken($this->controller, ['invoices:write']);
    $body = ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [iaLine('3', '33.33')]];

    $id = (string) iaApi($write)->postJson('/api/v1/invoices', $body)->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('net_minor', 9999)->assertJsonPath('company_id', $this->company->id)->json('id');
    expect(Str::isUlid($id))->toBeTrue();
    $this->postJson('/api/v1/invoices', [...$body, 'company_id' => (string) Str::ulid()])->assertNotFound();
    $this->postJson('/api/v1/invoices', [...$body, 'service_from' => null])->assertUnprocessable()->assertJsonValidationErrors('service_from');
    $this->postJson('/api/v1/invoices', [...$body, 'lines' => [iaLine('1', '1.23456')]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.unit_price');

    $this->putJson("/api/v1/invoices/{$id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [iaLine('1', '10')]])->assertOk()->assertJsonPath('net_minor', 1000);

    $copy = (string) $this->postJson("/api/v1/invoices/{$id}/copy")->assertCreated()->assertJsonPath('copied_from_id', $id)->assertJsonPath('net_minor', 1000)->json('id');
    // 10.00 x 1.95583 = 19.5583 -> 19.56.
    $this->putJson("/api/v1/invoices/{$copy}/currency", ['currency' => 'BAM'])->assertOk()
        ->assertJsonPath('currency', 'BAM')->assertJsonPath('net_minor', 1956)
        ->assertJsonPath('exchange_from', 'EUR')->assertJsonPath('exchange_to', 'BAM')->assertJsonPath('exchange_rate', '1.9558300000')->assertJsonPath('exchange_date', '2026-11-05');
    $this->putJson("/api/v1/invoices/{$copy}/currency", ['currency' => 'GBP'])->assertUnprocessable()->assertJsonValidationErrors('currency');

    $this->deleteJson("/api/v1/invoices/{$copy}")->assertNoContent();
    expect(Invoice::query()->find($copy))->toBeNull()->and(Invoice::query()->count())->toBe(1)
        ->and(iaAudits('invoices.drafted'))->toBe(2)->and(iaAudits('invoices.draft_changed'))->toBe(1)
        ->and(iaAudits('invoices.currency_changed'))->toBe(1)->and(iaAudits('invoices.discarded'))->toBe(1);
});

it('drafts from approved time with a write token, once', function () {
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $employee = iaUser('employee');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->controller);
    $entry = app(Timesheets::class)->book($employee, $package->id, '2026-10-05', 60, 'Analysis');
    app(Timesheets::class)->submitWeek($employee, '2026-10-05');
    app(Timesheets::class)->approve($this->controller, [$entry->id]);
    $body = ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'];

    iaApi(iaToken($this->controller, ['invoices:write']))->postJson('/api/v1/invoices/from-time', $body)->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('project_id', $project->id)->assertJsonPath('net_minor', 10000)->assertJsonPath('lines.0.minutes', 60);
    $this->postJson('/api/v1/invoices/from-time', $body)->assertUnprocessable();
    $this->postJson('/api/v1/invoices/from-time', [...$body, 'period_to' => '2026-09-30'])->assertUnprocessable()->assertJsonValidationErrors('period_to');
    expect(Invoice::query()->count())->toBe(1);
});

it('names the token and the address of an API action in the audit log, not of a screen action (security review M1)', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $created = app(ApiTokens::class)->create($this->controller, 'erp', ['invoices:read', 'invoices:issue'], 30);
    $client = iaApi($created['secret']);
    $seen = (string) $client->getJson("/api/v1/invoices/{$draft->id}/preview")->json('seen');
    $client->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => $seen])->assertOk();

    $entry = AuditEntry::query()->where('action', 'invoices.finalized')->sole();
    expect($entry->contextData()['api_token'] ?? null)->toBe($created['token']->id)
        ->and($entry->ip_address)->toBe('127.0.0.1')
        ->and(AuditEntry::query()->where('action', 'invoices.drafted')->sole()->contextData())->not->toHaveKey('api_token');
});

it('keeps a token that may issue invoices for 30 days at most (security review M2)', function () {
    $issue = app(ApiTokens::class)->create($this->controller, 'erp', ['invoices:read', 'invoices:issue'], 365)['token'];
    $write = app(ApiTokens::class)->create($this->controller, 'erp', ['invoices:write'], 365)['token'];

    expect((int) round(now()->diffInDays($issue->expires_at)))->toBe(30)
        ->and((int) round(now()->diffInDays($write->expires_at)))->toBe(365);
});

it('shows the lines of an issued invoice with the declared fields only, and limits reading a draft (security review L1, L2)', function () {
    $issued = iaIssue(iaDraft([iaLine('1', '50')]));
    $line = iaApi(iaToken($this->controller, ['invoices:read']))->getJson("/api/v1/invoices/{$issued->id}")->assertOk()->json('lines.0');

    expect($line)->not->toHaveKeys(['category', 'rate_ppm', 'rule'])->toHaveKeys(['description', 'unit_price', 'net_minor', 'tax_case']);
    foreach (['api.v1.invoices.show', 'api.v1.invoices.preview'] as $name) {
        expect(app('router')->getRoutes()->getByName($name)?->gatherMiddleware())->toContain('throttle:60,1');
    }
});

it('issues a draft only with the seen hash of its current preview', function () {
    $draft = iaDraft([iaLine('2', '100')]);
    $client = iaApi(iaToken($this->controller, ['invoices:read', 'invoices:issue']));
    $seen = (string) $client->getJson("/api/v1/invoices/{$draft->id}/preview")->assertOk()->json('seen');

    // Changed after the preview: what was seen is no longer what would be issued.
    app(Invoices::class)->change($draft, '2026-10-01', '2026-10-31', [iaLine('2', '101')], $this->controller);
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => $seen])->assertUnprocessable()->assertJsonValidationErrors('invoice');
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('seen');
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize")->assertUnprocessable()->assertJsonValidationErrors('seen');
    expect($draft->refresh()->status)->toBe('draft')->and($draft->number)->toBeNull()->and(iaAudits('invoices.finalized'))->toBe(0);

    $fresh = (string) $this->getJson("/api/v1/invoices/{$draft->id}/preview")->json('seen');
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => $fresh])->assertOk()
        ->assertJsonPath('status', 'finalized')->assertJsonPath('number', 'INV-2026-0001')->assertJsonPath('gross_minor', 24038);
    expect(AuditEntry::query()->where('action', 'invoices.finalized')->sole()->contextData())->toMatchArray(['number' => 'INV-2026-0001', 'gross_minor' => 24038]);
});

it('never changes or deletes an issued invoice over the API', function () {
    $issued = iaIssue(iaDraft([iaLine('1', '100')]));
    $client = iaApi(iaToken($this->controller, ['invoices:write']));

    $client->putJson("/api/v1/invoices/{$issued->id}", ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [iaLine('1', '1')]])->assertUnprocessable()->assertJsonValidationErrors('invoice');
    $this->deleteJson("/api/v1/invoices/{$issued->id}")->assertUnprocessable()->assertJsonValidationErrors('invoice');
    $this->putJson("/api/v1/invoices/{$issued->id}/currency", ['currency' => 'BAM'])->assertUnprocessable()->assertJsonValidationErrors('invoice');
    $this->putJson("/api/v1/invoices/{$issued->id}/tax-case", ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'Books are taxed at the reduced rate.'])->assertUnprocessable()->assertJsonValidationErrors('invoice');

    $issued->refresh();
    expect([$issued->status, $issued->net_minor, $issued->gross_minor, $issued->currency, $issued->override_case])->toBe(['finalized', 10000, 11900, 'EUR', null])
        ->and(iaAudits('invoices.draft_changed'))->toBe(0)->and(iaAudits('invoices.discarded'))->toBe(0);
});

it('records payments and chooses a tax case with a write token', function () {
    $issued = iaIssue(iaDraft([iaLine('1', '100')]));
    $draft = iaDraft([iaLine('1', '100')]);
    $client = iaApi(iaToken($this->controller, ['invoices:write']));

    $client->postJson("/api/v1/invoices/{$issued->id}/payments", ['amount' => '50,5', 'paid_on' => '2026-11-04', 'note' => 'Bank'])->assertCreated()
        ->assertJsonPath('paid_minor', 5050)->assertJsonPath('open_minor', 6850)->assertJsonPath('payment_status', 'partially_paid')
        ->assertJsonPath('payments.0.amount_minor', 5050)->assertJsonPath('payments.0.paid_on', '2026-11-04');
    $this->postJson("/api/v1/invoices/{$issued->id}/payments", ['amount' => '1', 'paid_on' => '2026-11-06'])->assertUnprocessable()->assertJsonValidationErrors('paid_on');
    $this->postJson("/api/v1/invoices/{$draft->id}/payments", ['amount' => '1', 'paid_on' => '2026-11-05'])->assertUnprocessable()->assertJsonValidationErrors('amount');

    $this->putJson("/api/v1/invoices/{$draft->id}/tax-case", ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->putJson("/api/v1/invoices/{$draft->id}/tax-case", ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'Books are taxed at the reduced rate.'])->assertOk()
        ->assertJsonPath('override_case', 'DE_DOMESTIC_REDUCED')->assertJsonPath('tax_minor', 700);
    expect(iaAudits('invoices.payment_recorded'))->toBe(1)->and(iaAudits('invoices.tax_overridden'))->toBe(1);
});

it('cancels, credits, corrects, sets the fiscal reference and sends with an issue token', function () {
    Queue::fake();
    $credited = iaIssue(iaDraft([iaLine('2', '100')]));
    $cancelled = iaIssue(iaDraft([iaLine('1', '100')]));
    $corrected = iaIssue(iaDraft([iaLine('1', '80')]));
    $client = iaApi(iaToken($this->controller, ['invoices:issue']));

    $client->postJson("/api/v1/invoices/{$credited->id}/credit", ['reason' => 'Discount agreed after the work.', 'lines' => ['1' => '50']])->assertCreated()
        ->assertJsonPath('kind', 'credit_note')->assertJsonPath('credits_id', $credited->id)->assertJsonPath('net_minor', -5000);
    $this->postJson("/api/v1/invoices/{$credited->id}/credit", ['lines' => ['1' => '50']])->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->postJson("/api/v1/invoices/{$cancelled->id}/cancel")->assertCreated()
        ->assertJsonPath('kind', 'cancellation')->assertJsonPath('cancels_id', $cancelled->id)->assertJsonPath('gross_minor', -11900);
    expect($cancelled->refresh()->status)->toBe('cancelled');

    $this->postJson("/api/v1/invoices/{$corrected->id}/correct")->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('replaces_id', $corrected->id)->assertJsonPath('copied_from_id', $corrected->id)->assertJsonPath('net_minor', 8000);
    expect($corrected->refresh()->status)->toBe('cancelled');

    $this->putJson("/api/v1/invoices/{$credited->id}/fiscal-reference", ['fiscal_reference' => 'FR-TEST-0001'])->assertOk()->assertJsonPath('fiscal_reference', 'FR-TEST-0001');
    $this->putJson("/api/v1/invoices/{$credited->id}/fiscal-reference", ['fiscal_reference' => 'FR-TEST-0002'])->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->postJson("/api/v1/invoices/{$credited->id}/send", ['recipients' => ['billing@customer.test'], 'confirmed_recipients' => ['billing@customer.test']])->assertStatus(202)->assertExactJson(['queued' => 1]);
    $this->postJson("/api/v1/invoices/{$credited->id}/send", ['recipients' => ['no-address']])->assertUnprocessable()->assertJsonValidationErrors('recipients.0');
    expect(InvoiceDelivery::query()->where('invoice_id', $credited->id)->sole()->recipient)->toBe('billing@customer.test')
        ->and(iaAudits('invoices.credited'))->toBe(1)->and(iaAudits('invoices.cancelled'))->toBe(2)
        ->and(iaAudits('invoices.fiscal_reference'))->toBe(1)->and(iaAudits('invoices.sent'))->toBe(1);
});

it('keeps every scope to its own operations', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $issued = iaIssue(iaDraft([iaLine('1', '100')]));
    $seen = (string) app(Invoices::class)->preview($draft)['seen'];
    $read = iaToken($this->controller, ['invoices:read']);
    $write = iaToken($this->controller, ['invoices:write']);
    $issue = iaToken($this->controller, ['invoices:issue']);
    $lines = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [iaLine('1', '1')]];

    // A read token does not write or issue.
    iaApi($read)->postJson('/api/v1/invoices', ['company_id' => $this->company->id, ...$lines])->assertForbidden();
    $this->putJson("/api/v1/invoices/{$draft->id}", $lines)->assertForbidden();
    $this->deleteJson("/api/v1/invoices/{$draft->id}")->assertForbidden();
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => $seen])->assertForbidden();

    // A write token does not read or issue.
    iaApi($write)->getJson('/api/v1/invoices')->assertForbidden();
    $this->getJson("/api/v1/invoices/{$draft->id}")->assertForbidden();
    $this->getJson("/api/v1/invoices/{$draft->id}/preview")->assertForbidden();
    $this->getJson("/api/v1/invoices/{$issued->id}/pdf")->assertForbidden();
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => $seen])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/cancel")->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/credit", ['reason' => 'x', 'lines' => ['1' => '1']])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/correct")->assertForbidden();
    $this->putJson("/api/v1/invoices/{$issued->id}/fiscal-reference", ['fiscal_reference' => 'FR-1'])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/send", ['recipients' => ['billing@customer.test']])->assertForbidden();

    // An issue token does not read or change drafts.
    iaApi($issue)->getJson("/api/v1/invoices/{$draft->id}")->assertForbidden();
    $this->putJson("/api/v1/invoices/{$draft->id}", $lines)->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/payments", ['amount' => '1', 'paid_on' => '2026-11-05'])->assertForbidden();

    expect($draft->refresh()->status)->toBe('draft')->and($issued->refresh()->status)->toBe('finalized')
        ->and(Invoice::query()->count())->toBe(2)->and(InvoicePayment::query()->count())->toBe(0);
});

it('holds the permissions of the web routes behind every scope', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $issued = iaIssue(iaDraft([iaLine('1', '100')]));
    $all = ['invoices:read', 'invoices:write', 'invoices:issue'];

    // An employee has no right to invoices at all.
    $employee = iaApi(iaToken(iaUser('employee'), $all));
    $employee->getJson('/api/v1/invoices')->assertForbidden();
    $this->getJson("/api/v1/invoices/{$draft->id}")->assertForbidden();
    $this->postJson('/api/v1/invoices', ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31'])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => str_repeat('0', 64)])->assertForbidden();

    // Without invoices.create a correction is refused, though it cancels too; without invoices.finalize nothing is issued.
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.create', 'invoices.finalize', 'invoices.payments.record']);
    app()->forgetScopedInstances();
    iaApi(iaToken($this->controller->refresh(), $all))->postJson("/api/v1/invoices/{$issued->id}/correct")->assertForbidden();
    $this->postJson("/api/v1/invoices/{$draft->id}/finalize", ['seen' => (string) app(Invoices::class)->preview($draft)['seen']])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/send", ['recipients' => ['billing@customer.test']])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$issued->id}/payments", ['amount' => '1', 'paid_on' => '2026-11-05'])->assertForbidden();
    $this->postJson("/api/v1/invoices/{$draft->id}/copy")->assertForbidden();
    // Reading stays.
    $this->getJson("/api/v1/invoices/{$issued->id}")->assertOk();

    expect([$draft->refresh()->status, $issued->refresh()->status, Invoice::query()->count()])->toBe(['draft', 'finalized', 2]);
});

it('finds no invoice of another tenant and changes nothing there', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $issued = iaIssue(iaDraft([iaLine('1', '100')]));
    $seen = (string) app(Invoices::class)->preview($draft)['seen'];

    $other = Tenant::factory()->withDomain('other.test')->create();
    $secret = app(TenantContext::class)->run($other, function (): string {
        app(TenantModules::class)->enable('invoices');
        app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
        app()->forgetScopedInstances();

        return iaToken(iaUser('controller'), ['invoices:read', 'invoices:write', 'invoices:issue']);
    });
    app()->forgetScopedInstances();
    $before = AuditEntry::query()->withoutGlobalScopes()->count();
    $at = fn (string $path): string => "http://other.test/api/v1/invoices{$path}";

    iaApi($secret)->getJson($at(''))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($at("/{$draft->id}"))->assertNotFound();
    $this->getJson($at("/{$draft->id}/preview"))->assertNotFound();
    $this->getJson($at("/{$issued->id}/pdf"))->assertNotFound();
    $this->getJson($at("/{$draft->id}/draft-preview"))->assertNotFound();
    $this->postJson($at("/{$draft->id}/check"))->assertNotFound();
    $this->postJson($at(''), ['company_id' => $this->company->id, 'service_from' => '2026-10-01', 'service_to' => '2026-10-31'])->assertNotFound();
    $this->putJson($at("/{$draft->id}"), ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []])->assertNotFound();
    $this->deleteJson($at("/{$draft->id}"))->assertNotFound();
    $this->postJson($at("/{$draft->id}/copy"))->assertNotFound();
    $this->putJson($at("/{$draft->id}/currency"), ['currency' => 'BAM'])->assertNotFound();
    $this->postJson($at("/{$draft->id}/finalize"), ['seen' => $seen])->assertNotFound();
    $this->postJson($at("/{$issued->id}/cancel"))->assertNotFound();
    $this->postJson($at("/{$issued->id}/correct"))->assertNotFound();
    $this->postJson($at("/{$issued->id}/credit"), ['reason' => 'x', 'lines' => ['1' => '1']])->assertNotFound();
    $this->postJson($at("/{$issued->id}/payments"), ['amount' => '1', 'paid_on' => '2026-11-05'])->assertNotFound();
    $this->putJson($at("/{$issued->id}/fiscal-reference"), ['fiscal_reference' => 'FR-1'])->assertNotFound();
    $this->postJson($at("/{$issued->id}/send"), ['recipients' => ['billing@customer.test']])->assertNotFound();

    app(TenantContext::class)->set($this->tenant);
    expect([$draft->refresh()->status, $draft->net_minor, $issued->refresh()->status, $issued->paid_minor, $issued->fiscal_reference])->toBe(['draft', 10000, 'finalized', 0, null])
        ->and(Invoice::query()->withoutGlobalScopes()->count())->toBe(2)
        ->and(AuditEntry::query()->withoutGlobalScopes()->count())->toBe($before);
});

// The draft as a PDF under a mark: only with the read scope and the right to create, only a draft, nothing stored.
it('gives a draft as a marked PDF over the API, to the right token only, and only a draft', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $issued = iaIssue(iaDraft([iaLine('1', '100')]));
    $rows = fn (): array => [Invoice::query()->count(), AuditEntry::query()->where('action', 'like', 'invoices.%')->count(), AuditEntry::query()->where('action', 'like', 'invoices.original%')->count()];
    $before = $rows();

    foreach (['invoices:write', 'invoices:issue'] as $scope) {
        iaApi(iaToken($this->controller, [$scope]))->getJson("/api/v1/invoices/{$draft->id}/draft-preview")->assertForbidden();
    }
    iaApi(iaToken(iaUser('employee'), ['invoices:read']))->getJson("/api/v1/invoices/{$draft->id}/draft-preview")->assertForbidden();

    $read = iaToken($this->controller, ['invoices:read']);
    $response = iaApi($read)->get("/api/v1/invoices/{$draft->id}/draft-preview")->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(str_contains((string) $response->getContent(), '/ca 0.12'))->toBeTrue();
    // An issued invoice has its original; an unknown id is not found.
    $this->getJson("/api/v1/invoices/{$issued->id}/draft-preview")->assertNotFound();
    $this->getJson('/api/v1/invoices/01JZZZZZZZZZZZZZZZZZZZZZZZ/draft-preview')->assertNotFound();
    expect([$rows(), $draft->fresh()->number])->toBe([$before, null]);

    // Without the right to create, the token alone is not enough.
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.create']);
    app()->forgetScopedInstances();
    iaApi(iaToken($this->controller->refresh(), ['invoices:read']))->getJson("/api/v1/invoices/{$draft->id}/draft-preview")->assertForbidden();
});

it('refuses a draft preview that cannot be rendered with 422, never with an error', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    // A customer whose status does not fit the country: the tax needs a review, so there are no totals.
    DB::table('company_tax_profiles')->where('company_id', $this->company->id)->update(['tax_status' => 'eu_business']);
    iaApi(iaToken($this->controller, ['invoices:read']))->getJson("/api/v1/invoices/{$draft->id}/draft-preview")->assertStatus(422);
});

it('gives the draft and the issued invoice the same content, but for what only an issue sets', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $content = app(Invoices::class)->draftContent($draft);
    $issued = iaIssue($draft)->content();
    foreach (['number', 'notices', 'payment'] as $only) {
        unset($content[$only], $issued[$only]);
    }

    // The word of the draft is never sealed into an invoice.
    expect(array_keys($issued['labels']))->not->toContain('invoices:draft.mark')
        ->and(array_keys($issued['labels']))->not->toContain('invoices:draft.notice')
        ->and($content)->toEqual($issued);
});

it('gives the discounts of a draft and of an issued invoice over the API (QA review)', function () {
    $draft = iaDraft([[...iaLine('1', '100'), 'discount_ppm' => 100_000]]);
    app(Invoices::class)->setDiscount($draft, 50_000, $this->controller);
    $client = iaApi(iaToken($this->controller, ['invoices:read']));

    $client->getJson("/api/v1/invoices/{$draft->id}")->assertOk()
        ->assertJsonPath('discount_ppm', 50_000)->assertJsonPath('discount_minor', 450)->assertJsonPath('lines.0.discount_ppm', 100_000);

    $issued = iaIssue($draft->refresh());
    iaApi(iaToken($this->controller, ['invoices:read']))->getJson("/api/v1/invoices/{$issued->id}")->assertOk()
        ->assertJsonPath('discount_minor', 450)->assertJsonPath('lines.0.allowance_minor', 1000)->assertJsonPath('lines.0.discount_share_minor', 450);
});

// BL-099: only what is sent is written, and under the lock of the draft.
it('keeps the reference or address that is not sent over the API, also when it changed in between', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $write = iaToken($this->controller, ['invoices:write']);
    $url = "/api/v1/invoices/{$draft->id}/references";
    $shipTo = ['line1' => 'Weg 9', 'city' => 'Ort', 'country_code' => 'DE'];

    iaApi($write)->putJson($url, [])->assertOk();
    expect(iaAudits('invoices.references_changed'))->toBe(0);
    iaApi($write)->putJson($url, ['po_number' => 'PO-1'])->assertOk();
    iaApi($write)->putJson($url, ['ship_to' => $shipTo])->assertOk();
    expect($draft->refresh()->po_number)->toBe('PO-1');
    iaApi($write)->putJson($url, ['ship_to' => []])->assertUnprocessable()->assertJsonValidationErrors('ship_to');

    // Someone else changes the number right after the request first read the draft.
    $done = false;
    Invoice::retrieved(function (Invoice $i) use (&$done): void {
        if (! $done) {
            $done = true;
            DB::table($i->getTable())->where('id', $i->id)->update(['po_number' => 'PO-OTHER']);
        }
    });
    iaApi($write)->putJson($url, ['ship_to' => [...$shipTo, 'line1' => 'Weg 10']])->assertOk();
    expect($draft->refresh()->po_number)->toBe('PO-OTHER')->and($draft->ship_to['line1'] ?? null)->toBe('Weg 10');
    $read = fn () => iaApi(iaToken($this->controller, ['invoices:read']))->getJson("/api/v1/invoices/{$draft->id}")->assertOk()
        ->assertJsonPath('po_number', 'PO-OTHER')->assertJsonPath('ship_to.line1', 'Weg 10');
    $read();

    iaIssue($draft->refresh());
    $read();
    iaApi($write)->putJson($url, ['po_number' => 'PO-2'])->assertUnprocessable();
    expect($draft->refresh()->po_number)->toBe('PO-OTHER');
});

// S-1703: the preview of unsaved changes over the API, for who may change the draft.
it('previews unsaved changes over the API with the write scope, storing nothing', function () {
    $draft = iaDraft([iaLine('1', '100')]);
    $body = ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => [iaLine('2', '100')]];

    iaApi(iaToken($this->controller, ['invoices:read']))->postJson("/api/v1/invoices/{$draft->id}/draft-preview", $body)->assertForbidden();
    iaApi(iaToken(iaUser('employee'), ['invoices:write']))->postJson("/api/v1/invoices/{$draft->id}/draft-preview", $body)->assertForbidden();
    $write = iaToken($this->controller, ['invoices:write']);
    $audits = AuditEntry::query()->count();
    $response = iaApi($write)->postJson("/api/v1/invoices/{$draft->id}/draft-preview", $body)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(AuditEntry::query()->count())->toBe($audits)
        ->and($draft->refresh()->net_minor)->toBe(10000);

    // S-1800: its total the same way.
    $this->postJson("/api/v1/invoices/{$draft->id}/draft-totals", $body)->assertOk()->assertJsonPath('line_nets', [20000])->assertJsonPath('net_minor', 20000)->assertJsonPath('gross_minor', 23800);
    iaApi(iaToken($this->controller, ['invoices:read']))->postJson("/api/v1/invoices/{$draft->id}/draft-totals", $body)->assertForbidden();
    iaApi($write);

    iaIssue($draft);
    $this->postJson("/api/v1/invoices/{$draft->id}/draft-preview", $body)->assertNotFound();
});

it('sets the payment term of a draft over the API', function () {
    $draft = iaDraft([iaLine('1', '1')]);
    $write = iaToken($this->controller, ['invoices:write']);

    iaApi($write)->putJson("/api/v1/invoices/{$draft->id}/references", ['payment_days' => 21])->assertOk()->assertJsonPath('payment_days', 21);
    $this->putJson("/api/v1/invoices/{$draft->id}/references", ['payment_days' => 366])->assertUnprocessable()->assertJsonValidationErrors('payment_days');
});

it('names the surcharges of a line in one order, whatever order the time stands in', function () {
    $line = fn (array $surcharges): string => (new ReflectionMethod(Invoices::class, 'withSurcharges'))->invoke(null, ['name' => 'Work', 'rate' => '125', 'minutes' => 180, 'surcharges' => $surcharges]);
    expect($line(['Sunday +25 %' => 60, 'Night +25 %' => 120]))->toBe($line(['Night +25 %' => 120, 'Sunday +25 %' => 60]))->toBe('Work (Night +25 %: 2:00 h, Sunday +25 %: 1:00 h)');
});

it('gives the XML of an e-invoice byte for byte, and 404 where there is none (S-1872)', function () {
    $plain = iaIssue(iaDraft([iaLine('1', '10')]));
    $this->company->update(['einvoice_format' => 'zugferd']);
    $draft = iaDraft([iaLine('2', '100')]);
    $issued = iaIssue(iaDraft([iaLine('1', '50')]));
    $token = iaToken($this->controller, ['invoices:read']);
    $answer = iaApi($token)->get("/api/v1/invoices/{$issued->id}/xml")->assertOk();
    expect($answer->getContent())->toBe($issued->refresh()->content()['xml'])->and($answer->headers->get('Content-Type'))->toContain('application/xml')->and(iaAudits('invoices.downloaded'))->toBe(1);
    iaApi($token)->getJson("/api/v1/invoices/{$draft->id}/xml")->assertNotFound();
    iaApi($token)->getJson("/api/v1/invoices/{$plain->id}/xml")->assertNotFound();
});

it('sets the fiscal reference of a draft with the scope of writing, never of an issued document (S-1872)', function () {
    $draft = iaDraft([iaLine('1', '50')]);
    $issued = iaIssue(iaDraft([iaLine('1', '50')]));
    iaApi(iaToken($this->controller, ['invoices:read']))->putJson("/api/v1/invoices/{$draft->id}/draft-fiscal", ['fiscal_reference' => 'F-1'])->assertForbidden();
    $token = iaToken($this->controller, ['invoices:write']);
    iaApi($token)->putJson("/api/v1/invoices/{$draft->id}/draft-fiscal", ['fiscal_reference' => 'F-1'])->assertOk();
    iaApi($token)->putJson("/api/v1/invoices/{$issued->id}/draft-fiscal", ['fiscal_reference' => 'F-2'])->assertUnprocessable();
    expect($draft->refresh()->fiscal_reference)->toBe('F-1')->and($issued->refresh()->fiscal_reference)->toBeNull();
});

it('gives the accounting as the same file as the page (S-1872)', function () {
    iaIssue(iaDraft([iaLine('1', '50')]));
    $token = iaToken($this->controller, ['invoices:read']);
    $query = 'from=2026-11-01&to=2026-11-30&format=csv';
    $page = $this->actingAs($this->controller)->get("/invoices/accounting/export?{$query}")->assertOk()->getContent();
    expect(iaApi($token)->get("/api/v1/invoices/accounting/export?{$query}")->assertOk()->getContent())->toBe($page)->and($page)->toContain('50')->and(iaAudits('invoices.accounting_exported'))->toBe(2);
    iaApi($token)->getJson('/api/v1/invoices/accounting/export?format=exe')->assertUnprocessable();
});

it('takes a rate of a sales tax out with the scope of writing (S-1872)', function () {
    $rate = app(SalesTaxes::class)->add(['state' => 'TX', 'level' => 'state', 'name' => 'Texas', 'postal_codes' => null, 'rate_ppm' => 62_500, 'taxes_services' => false, 'valid_from' => '2026-01-01'], $this->controller);
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.sales_tax.manage']);
    app()->forgetScopedInstances();
    iaApi(iaToken($this->controller, ['invoices:read']))->deleteJson("/api/v1/invoices/sales-tax/{$rate->id}")->assertForbidden();
    iaApi(iaToken($this->controller, ['invoices:write']))->deleteJson("/api/v1/invoices/sales-tax/{$rate->id}")->assertNoContent();
    expect(SalesTaxRate::query()->count())->toBe(0)->and(iaAudits('invoices.sales_tax.deleted'))->toBe(1);
});

it('writes payments and credits into the accounting file as numbers a program can read (finance review of 0.31, M1)', function () {
    $this->company->update(['einvoice_format' => 'pdf']);
    $paid = iaIssue(iaDraft([iaLine('1', '100')]));
    $this->actingAs($this->controller)->post("/invoices/{$paid->id}/payments", ['paid_on' => now()->toDateString(), 'amount' => '119.00', 'note' => null])->assertSessionHasNoErrors()->assertRedirect();
    app(Invoices::class)->cancel(iaIssue(iaDraft([iaLine('1', '50')])), $this->controller, 'Entered twice');
    $today = now()->toDateString();
    $csv = (string) iaApi(iaToken($this->controller, ['invoices:read']))->get("/api/v1/invoices/accounting/export?from={$today}&to={$today}&format=csv")->assertOk()->getContent();
    expect($csv)->toContain('"119.00"')->toContain('"-119.00"')->toContain('"-59.50"')->not->toContain("'");
});

it('refuses a period that begins in the future without an end (finance review of 0.31, L12)', function () {
    iaApi(iaToken($this->controller, ['invoices:read']))->getJson('/api/v1/invoices/accounting/export?format=csv&from='.now()->addMonth()->toDateString())->assertUnprocessable()->assertJsonValidationErrors('from');
});

it('keeps the look before when the settings are changed by API (review of 0.31, F-2)', function () {
    $admin = iaUser('admin');
    iaApi(iaToken($admin, ['core:admin']))->putJson('/api/v1/settings/invoices', ['design' => 'modern'])->assertOk();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDesignVersion::query()->count())->toBe(1);
});

it('does not let two changes of the settings at the same moment give invoices and credit notes the same number (finance review of 0.31, F3)', function () {
    $settings = app(Settings::class);
    $admin = iaUser('admin');
    expect($settings->get('invoices.cancellation_pattern'))->not->toBe('{year}-{number:4}');
    $other = false;
    // Allowed by itself, as long as the credit notes have their letters: another request takes them away meanwhile.
    Event::listen(TransactionBeginning::class, function () use (&$other): void {
        if (! $other) {
            $other = true;
            Setting::query()->updateOrCreate(['scope_type' => 'tenant', 'scope_id' => '', 'key' => 'invoices.cancellation_pattern'], ['value' => '{year}-{number:4}']);
        }
    });
    expect(fn () => $settings->save('invoices', ['number_pattern' => '{year}-{number:4}'], $admin, only: true))->toThrow(ValidationException::class)
        ->and($other)->toBeTrue()->and($settings->get('invoices.number_pattern'))->not->toBe('{year}-{number:4}');
});
