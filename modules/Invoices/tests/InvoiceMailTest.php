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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceMails;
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
    imMonths(72);
    // Six whole years from the end of the year it was sent in.
    $last = now()->addYears(6)->endOfYear();
    $this->travelTo($last->subDay());
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->whereNotNull('message')->count())->toBe(2);
    $this->travelTo($last->addDays(2));
    foreach ([1, 2] as $again) {
        $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
        app(TenantContext::class)->set($this->tenant);
    }
    expect(InvoiceDelivery::query()->orderBy('kind', 'desc')->get()->map(fn (InvoiceDelivery $d): array => $d->only(['recipient', 'status', 'subject', 'message', 'attachment_file_id']))->all())->toBe([
        ['recipient' => 'ana@customer.example', 'status' => 'sent', 'subject' => null, 'message' => null, 'attachment_file_id' => null],
        ['recipient' => 'boss@customer.example', 'status' => 'sent', 'subject' => null, 'message' => null, 'attachment_file_id' => null],
    ])->and(StoredFile::query()->whereKey($file->id)->exists())->toBeFalse()
        ->and(Storage::disk($file->disk)->exists($file->storage_key))->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'invoices.mails_cleared')->sole()->contextData())->toEqual(['mails' => 2, 'files' => 1, 'sha256' => [$file->sha256]])
        ->and($this->invoice->refresh()->getAttributes())->toBe($before);
});

it('leaves a mail that still waits, and does not send a cleared one again', function () {
    imMonths(72);
    $row = ['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'message' => 'Hello'];
    $waiting = InvoiceDelivery::query()->create([...$row, 'recipient' => 'a@customer.example', 'status' => 'queued']);
    $failed = InvoiceDelivery::query()->create([...$row, 'recipient' => 'ana@customer.example', 'status' => 'failed']);
    $this->travel(7)->years();
    $waiting->forceFill(['updated_at' => now()->subYear()])->saveQuietly();
    $this->flushSession();
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect($waiting->refresh()->message)->toBe('Hello')->and($failed->refresh()->message)->toBeNull();
    // Without its own words and file it would be another mail.
    $this->actingAs($this->controller)->post("/invoices/{$this->invoice->id}/deliveries/{$failed->id}/retry")->assertStatus(422);
    $shown = $this->get("/invoices/{$this->invoice->id}")->assertOk()->inertiaProps('deliveries');
    expect(array_column($shown, 'cleared', 'recipient'))->toEqual(['a@customer.example' => false, 'ana@customer.example' => true]);
});

it('takes a time from what the law asks for letters to the years an invoice is kept (review H4)', function (string $country, ?int $months, bool $taken) {
    $this->tenant->update(['country_code' => $country]);
    app(TenantContext::class)->set($this->tenant);
    $save = fn () => imMonths($months);
    $taken ? expect($save)->not->toThrow(ValidationException::class) : expect($save)->toThrow(ValidationException::class);
})->with([['DE', null, true], ['DE', 71, false], ['DE', 72, true], ['DE', 96, true], ['DE', 97, false], ['BA', 72, false], ['BA', 119, false], ['BA', 120, true]]);

it('reads and sets the time over the API', function () {
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $secret = $token($this->admin, ['invoices:read', 'core:admin']);
    $reader = $token($this->admin, ['invoices:read']);
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson('/api/v1/invoices/retention')->assertOk()->assertExactJson(['mail_months' => null, 'least' => 72, 'most' => 96]);
    $this->putJson('/api/v1/invoices/retention', ['mail_months' => 84])->assertOk()->assertJsonPath('mail_months', 84);
    $this->putJson('/api/v1/invoices/retention', ['mail_months' => 12])->assertUnprocessable()->assertJsonValidationErrors('mail_months');
    app(TenantContext::class)->set($this->tenant);
    expect(AuditEntry::query()->where('action', 'settings.changed')->latest('seq')->firstOrFail()->contextData())->toMatchArray(['keys' => ['mail_months']]);
    app('auth')->forgetGuards();
    $this->withToken($reader)->putJson('/api/v1/invoices/retention', ['mail_months' => null])->assertForbidden();
});

it('counts from the day the mail went out, not from a first try that failed (review L4)', function () {
    imMonths(72);
    $this->travelTo('2027-12-30 10:00:00');
    $mail = InvoiceDelivery::query()->create(['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'message' => 'Hello', 'recipient' => 'ana@customer.example', 'status' => 'failed']);
    $this->travelTo('2028-01-10 10:00:00');
    $mail->update(['status' => 'sent']);
    $shown = $this->actingAs($this->controller)->get("/invoices/{$this->invoice->id}")->assertOk()->inertiaProps('deliveries.0.at');
    expect($shown)->toStartWith('2028-01-10');
    $clear = function (string $day): ?string {
        $this->travelTo($day);
        $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
        app(TenantContext::class)->set($this->tenant);

        return InvoiceDelivery::query()->sole()->message;
    };
    expect($clear('2034-12-31 09:00:00'))->toBe('Hello')->and($clear('2035-01-02 09:00:00'))->toBeNull()
        // The last trace of the day it went out stays.
        ->and($mail->refresh()->updated_at?->toDateString())->toBe('2028-01-10');
});

it('counts by the business year in Bosnia and Herzegovina', function () {
    $this->tenant->update(['country_code' => 'BA']);
    app(TenantContext::class)->set($this->tenant);
    app(Settings::class)->save('core', ['fiscal_year_start' => 4], $this->admin, only: true);
    imMonths(120);
    // MariaDB and MySQL keep no point in time after January 2038.
    $this->travelTo('2026-05-10 10:00:00');
    InvoiceDelivery::query()->create(['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'message' => 'Hello', 'recipient' => 'ana@customer.example', 'status' => 'sent']);
    foreach (['2037-03-30' => 'Hello', '2037-04-02' => null] as $day => $message) {
        $this->travelTo("{$day} 09:00:00");
        $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
        app(TenantContext::class)->set($this->tenant);
        expect(InvoiceDelivery::query()->sole()->message)->toBe($message);
    }
});

it('gives up a mail that hangs since then, so its words do not stay for ever', function () {
    imMonths(72);
    $mail = InvoiceDelivery::query()->create(['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'message' => 'Hello', 'recipient' => 'ana@customer.example', 'status' => 'queued']);
    $this->travel(8)->years();
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect($mail->refresh())->status->toBe('failed')->message->toBeNull();
});

it('leaves a mail alone that is sent again while old ones are cleared', function () {
    imMonths(72);
    $mail = InvoiceDelivery::query()->create(['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'message' => 'Hello', 'recipient' => 'ana@customer.example', 'status' => 'failed']);
    $this->travel(8)->years();
    // Between the look for old mails and the change somebody presses "Send again".
    $done = false;
    DB::listen(function ($query) use (&$done, $mail): void {
        if (! $done && str_contains($query->sql, 'cleared_at') && str_starts_with($query->sql, 'select')) {
            $done = true;
            DB::table('invoice_deliveries')->where('id', $mail->id)->update(['status' => 'queued', 'updated_at' => now()]);
        }
    });
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect($done)->toBeTrue()->and($mail->refresh())->status->toBe('queued')->message->toBe('Hello');
});

it('counts a contact as known only from the next day on, however it was added (review M-1)', function () {
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $ana = Contact::query()->sole();
    $save = fn (array $contacts) => app(Companies::class)->update($this->company->refresh(), ['company' => [], 'contacts' => $contacts], $this->controller);
    $row = ['id' => $ana->id, 'last_name' => 'Demo', 'email' => 'ana@customer.example'];
    // Saving the customer again makes nobody new, a changed or an added address is.
    $save([$row, ['last_name' => 'New', 'email' => 'evil@else.example', 'invoice_recipient' => true]]);
    imSend(['ana@customer.example'])->assertSessionHasNoErrors();
    imSend(['evil@else.example'])->assertSessionHasErrors('confirmed_recipients');
    app(TenantContext::class)->set($this->tenant);
    $save([[...$row, 'email' => 'other@else.example']]);
    imSend(['other@else.example'])->assertSessionHasErrors('confirmed_recipients');
    app(TenantContext::class)->set($this->tenant);
    app(CompanyDirectory::class)->rememberContact($this->company->id, 'quote@else.example', $this->controller);
    imSend(['quote@else.example'])->assertSessionHasErrors('confirmed_recipients');
    $this->travel(25)->hours();
    $this->flushSession();
    $this->actingAs($this->controller);
    imSend(['other@else.example', 'quote@else.example'])->assertSessionHasNoErrors();
});

it('asks who sends for the password before a failed mail goes to an unknown address again', function () {
    $row = ['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'status' => 'failed'];
    $known = InvoiceDelivery::query()->create([...$row, 'recipient' => 'ana@customer.example']);
    $unknown = InvoiceDelivery::query()->create([...$row, 'recipient' => 'new@else.example']);
    $retry = fn (InvoiceDelivery $d) => $this->post("/invoices/{$this->invoice->id}/deliveries/{$d->id}/retry");
    $retry($known)->assertSessionHasNoErrors();
    $retry($unknown)->assertSessionHasErrors('confirmation');
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $retry($unknown)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($unknown->refresh()->status)->toBe('queued');
});

it('asks over the API too before a failed mail goes to an unknown address again (security review of 0.28, L2)', function () {
    $failed = InvoiceDelivery::query()->create(['invoice_id' => $this->invoice->id, 'sent_by' => $this->controller->id, 'kind' => 'to', 'status' => 'failed', 'recipient' => 'new@else.example']);
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['invoices:issue'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret);
    $to = "/api/v1/invoices/{$this->invoice->id}/deliveries/{$failed->id}/retry";
    $this->postJson($to)->assertUnprocessable()->assertJsonValidationErrors('confirmed_recipients');
    $this->postJson($to, ['confirmed_recipients' => ['New@else.example']])->assertStatus(202);
});

it('marks an address with letters that only look like others', function () {
    imSend(["\u{0430}na@customer.example"])->assertSessionHasErrors('confirmed_recipients');
    expect(session('errors')->first('confirmed_recipients'))->toContain('unusual letters');
    imSend(['anna@customer.example'])->assertSessionHasErrors('confirmed_recipients');
    expect(session('errors')->first('confirmed_recipients'))->not->toContain('unusual letters');
});

it('counts the year a mail went out in as the company does', function () {
    $this->tenant->update(['country_code' => 'DE', 'timezone' => 'Europe/Berlin']);
    app(TenantContext::class)->set($this->tenant);
    imMonths(72);
    // Half past midnight on 1 January 2028 in Berlin: kept to the end of 2034.
    $mail = InvoiceDelivery::query()->create(['invoice_id' => $this->invoice->id, 'kind' => 'to', 'recipient' => 'ana@customer.example', 'status' => 'sent', 'sent_by' => $this->controller->id, 'subject' => 'Hello']);
    InvoiceDelivery::query()->whereKey($mail->id)->toBase()->update(['updated_at' => '2027-12-31 23:30:00']);
    foreach (['2034-12-31 22:59:00' => 'Hello', '2034-12-31 23:01:00' => null] as $at => $left) {
        $this->travelTo($at);
        app(InvoiceMails::class)->clear();
        expect($mail->refresh()->subject)->toBe($left);
    }
});

it('clears the mails of each company by its own time, and of none that chose nothing', function () {
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    imMonths(72);
    imSend(['ana@customer.example'], ['subject' => 'Yours', 'message' => 'Hello'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    InvoiceDelivery::query()->update(['status' => 'sent']);
    // The mail of another company, before and after this one in the order of the run.
    foreach (['aaa', 'zzz'] as $slug) {
        $other = Tenant::factory()->create(['slug' => $slug, 'country_code' => 'DE']);
        app(TenantContext::class)->run($other, function (): void {
            app(TenantModules::class)->enable('invoices');
            $user = User::factory()->create();
            $company = Company::query()->create(['number' => 'C-1', 'name' => 'Theirs', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
            $invoice = Invoice::query()->create(['company_id' => $company->id, 'locale' => 'en', 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'kind' => 'invoice', 'status' => 'issued', 'currency' => 'EUR', 'issue_date' => '2026-11-01', 'created_by' => $user->id]);
            InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'kind' => 'to', 'sent_by' => $user->id, 'recipient' => 'their@customer.example', 'status' => 'sent', 'subject' => 'Theirs', 'message' => 'Stays']);
        });
    }
    $this->travelTo(now()->addYears(8));
    $this->artisan('projektrack:invoices:clear-mails')->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect(InvoiceDelivery::query()->sole()->message)->toBeNull();
    foreach (['aaa', 'zzz'] as $slug) {
        expect(app(TenantContext::class)->run(Tenant::query()->where('slug', $slug)->sole(), fn (): ?string => InvoiceDelivery::query()->sole()->message))->toBe('Stays');
    }
});
