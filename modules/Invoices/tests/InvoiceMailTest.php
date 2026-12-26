<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\Invoices;

/*
 * S-1845: a second look at an address that is new for the customer, and an end for the texts and extra files of mails.
 */
beforeEach(function () {
    Queue::fake();
    $this->tenant->update(['country_code' => 'DE', 'currency' => 'EUR']);
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $this->admin = imUser('admin');
    $this->controller = imUser('controller');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->company = imCompany('Customer');
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Ana', 'last_name' => 'Demo', 'email' => 'Ana@customer.example', 'email_normalized' => 'ana@customer.example', 'invoice_recipient' => false]);
    $this->invoice = imInvoice($this->company);
    $this->actingAs($this->controller);
});

function imUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function imCompany(string $name): Company
{
    return app(Companies::class)->create(['company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE'], 'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10115', 'country_code' => 'DE']], test()->controller);
}

function imInvoice(Company $company): Invoice
{
    $draft = app(Invoices::class)->draft($company->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->controller);

    return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
}

/** @param array<string, mixed> $more */
function imSend(array $to, array $more = [])
{
    return test()->post('/invoices/'.test()->invoice->id.'/send', ['recipients' => $to, ...$more]);
}

function imCount(): int
{
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return InvoiceDelivery::query()->count();
}

function imMonths(?int $months): void
{
    app(Settings::class)->save('invoices', ['mail_months' => $months], test()->admin, only: true);
    app()->forgetScopedInstances();
}

it('names an address that is new for the customer and asks before the invoice goes there', function () {
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    imSend(['ana@customer.example', 'typo@custmer.example'], ['bcc' => ['other@else.example']])->assertSessionHasErrors('confirmed_recipients');
    expect(session('errors')->first('confirmed_recipients'))->toContain('typo@custmer.example')->toContain('other@else.example')->not->toContain('ana@customer.example')->and(imCount())->toBe(0);
    // Another address than the one that was looked at is asked for again.
    imSend(['typo@custmer.example'], ['confirmed_recipients' => ['other@else.example']])->assertSessionHasErrors('confirmed_recipients');
    imSend(['Typo@custmer.example'], ['confirmed_recipients' => ['typo@custmer.example']])->assertSessionHasNoErrors()->assertRedirect("/invoices/{$this->invoice->id}");
    expect(imCount())->toBe(1)->and(AuditEntry::query()->where('action', 'invoices.sent')->firstOrFail()->contextData())->toMatchArray(['recipients' => 1, 'new_recipients' => 1]);
});

it('asks for the password as well when it was not entered in the last minutes', function () {
    imSend(['new@customer.example'], ['confirmed_recipients' => ['new@customer.example']])->assertSessionHasErrors('confirmation');
    expect(imCount())->toBe(0);
    $this->withSession(['auth.password_confirmed_at' => now()->subHours(2)->getTimestamp()]);
    imSend(['new@customer.example'], ['confirmed_recipients' => ['new@customer.example']])->assertSessionHasErrors('confirmation');
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    imSend(['new@customer.example'], ['confirmed_recipients' => ['new@customer.example']])->assertSessionHasNoErrors();
    expect(imCount())->toBe(1);
});

it('asks nothing for a contact, whether it gets invoices or not, and for who got an invoice before', function () {
    imSend(['ANA@customer.example'])->assertSessionHasNoErrors();
    $sent = ['kind' => 'to', 'sent_by' => $this->controller->id, 'invoice_id' => imInvoice($this->company)->id];
    InvoiceDelivery::query()->create([...$sent, 'recipient' => 'before@customer.example', 'status' => 'sent']);
    InvoiceDelivery::query()->create([...$sent, 'recipient' => 'failed@customer.example', 'status' => 'failed']);
    InvoiceDelivery::query()->create([...$sent, 'recipient' => 'foreign@customer.example', 'status' => 'sent', 'invoice_id' => imInvoice(imCompany('Another'))->id]);
    imSend(['before@customer.example'])->assertSessionHasNoErrors();
    // A mail that did not arrive, or went out for another customer, makes nobody known.
    imSend(['failed@customer.example'])->assertSessionHasErrors('confirmed_recipients');
    imSend(['foreign@customer.example'])->assertSessionHasErrors('confirmed_recipients');
});

it('refuses a new address over the API unless it is named', function () {
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['invoices:issue'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret);
    $to = "/api/v1/invoices/{$this->invoice->id}/send";
    $this->postJson($to, ['recipients' => ['new@customer.example']])->assertUnprocessable()->assertJsonValidationErrors('confirmed_recipients');
    $this->postJson($to, ['recipients' => ['new@customer.example'], 'confirmed_recipients' => ['new@customer.example']])->assertStatus(202)->assertJsonPath('queued', 1);
    $this->postJson($to, ['recipients' => ['ana@customer.example']])->assertStatus(202);
});

it('deletes texts and extra files of mails after the time the company chose, and keeps that they were sent', function () {
    Storage::fake('local');
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    imSend(['ana@customer.example'], ['cc' => ['boss@customer.example'], 'confirmed_recipients' => ['boss@customer.example'], 'subject' => 'Yours', 'message' => 'Hello', 'attachment' => UploadedFile::fake()->createWithContent('hours.csv', "day;hours\n2026-10-01;8\n")])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    InvoiceDelivery::query()->update(['status' => 'sent']);
    $before = $this->invoice->refresh()->getAttributes();
    $file = StoredFile::query()->where('context', 'mail_attachments')->sole();

    // Nothing is deleted before somebody chose a time.
    $this->travel(3)->years();
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->whereNotNull('message')->count())->toBe(2);

    $this->travelBack();
    imMonths(12);
    $this->travel(364)->days();
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->whereNotNull('message')->count())->toBe(2);
    $this->travel(2)->days();
    foreach ([1, 2] as $again) {
        $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
        app(TenantContext::class)->set($this->tenant);
    }
    expect(InvoiceDelivery::query()->orderBy('kind', 'desc')->get()->map(fn (InvoiceDelivery $d): array => $d->only(['recipient', 'status', 'subject', 'message', 'attachment_file_id']))->all())->toBe([
        ['recipient' => 'ana@customer.example', 'status' => 'sent', 'subject' => null, 'message' => null, 'attachment_file_id' => null],
        ['recipient' => 'boss@customer.example', 'status' => 'sent', 'subject' => null, 'message' => null, 'attachment_file_id' => null],
    ])->and(StoredFile::query()->whereKey($file->id)->exists())->toBeFalse()
        ->and(Storage::disk($file->disk)->exists($file->storage_key))->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'invoices.mails_cleared')->sole()->contextData())->toEqual(['mails' => 2, 'files' => 1])
        ->and($this->invoice->refresh()->getAttributes())->toBe($before);
});

it('leaves a mail that still waits, and does not send a cleared one again', function () {
    imMonths(6);
    $row = ['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'message' => 'Hello'];
    $waiting = InvoiceDelivery::query()->create([...$row, 'recipient' => 'a@customer.example', 'status' => 'queued']);
    $failed = InvoiceDelivery::query()->create([...$row, 'recipient' => 'ana@customer.example', 'status' => 'failed']);
    $this->travel(7)->months();
    $this->flushSession();
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect($waiting->refresh()->message)->toBe('Hello')->and($failed->refresh()->message)->toBeNull();
    // Without its own words and file it would be another mail.
    $this->actingAs($this->controller)->post("/invoices/{$this->invoice->id}/deliveries/{$failed->id}/retry")->assertStatus(422);
    $shown = $this->get("/invoices/{$this->invoice->id}")->assertOk()->inertiaProps('deliveries');
    expect(array_column($shown, 'cleared', 'recipient'))->toBe(['a@customer.example' => false, 'ana@customer.example' => true]);
});

it('takes a time from six months to the years an invoice is kept', function (?int $months, bool $taken) {
    $save = fn () => imMonths($months);
    $taken ? expect($save)->not->toThrow(ValidationException::class) : expect($save)->toThrow(ValidationException::class);
})->with([[null, true], [5, false], [6, true], [96, true], [97, false]]);

it('reads and sets the time over the API', function () {
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $secret = $token($this->admin, ['invoices:read', 'core:admin']);
    $reader = $token($this->admin, ['invoices:read']);
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson('/api/v1/invoices/retention')->assertOk()->assertExactJson(['mail_months' => null, 'least' => 6, 'most' => 96]);
    $this->putJson('/api/v1/invoices/retention', ['mail_months' => 12])->assertOk()->assertJsonPath('mail_months', 12);
    $this->putJson('/api/v1/invoices/retention', ['mail_months' => 3])->assertUnprocessable()->assertJsonValidationErrors('mail_months');
    app(TenantContext::class)->set($this->tenant);
    expect(AuditEntry::query()->where('action', 'settings.changed')->latest('seq')->firstOrFail()->contextData())->toMatchArray(['keys' => ['mail_months']]);
    app('auth')->forgetGuards();
    $this->withToken($reader)->putJson('/api/v1/invoices/retention', ['mail_months' => null])->assertForbidden();
});
