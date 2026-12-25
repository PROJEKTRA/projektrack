<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\ContactInvoices;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceMail;
use Modules\Invoices\Domain\InvoiceOriginal;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Retention;
use Modules\Invoices\Domain\SendInvoice;

/*
 * S-0972 Archive originals with hash and retention. Helpers carry their own
 * names, so this file runs next to the other invoice tests in one process.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('service_reports');
    app(TenantModules::class)->enable('invoices');
    $this->controller = archiveUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], archiveUser('admin'));
    app()->forgetScopedInstances();
    $this->company = archiveCompany('pdf');
});

function archiveUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function archiveCompany(string $format): Company
{
    return app(Companies::class)->create([
        'company' => ['name' => "Customer {$format}", 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => $format],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], test()->controller);
}

function archiveIssue(?Company $company = null): Invoice
{
    $draft = app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->controller);

    return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
}

function archiveOriginal(Invoice $invoice, string $kind = 'pdf'): InvoiceOriginal
{
    return InvoiceOriginal::query()->where('invoice_id', $invoice->id)->where('kind', $kind)->sole();
}

it('stores the issued PDF unchanged with its SHA-256 hash, the retention end and an audit entry', function () {
    $invoice = archiveIssue();
    $original = archiveOriginal($invoice);
    $bytes = Storage::disk($original->disk)->get($original->path);

    expect($bytes)->toStartWith('%PDF-')
        ->and($original->sha256)->toBe(hash('sha256', (string) $bytes))
        ->and($original->size_bytes)->toBe(strlen((string) $bytes))
        ->and($original->retain_until->toDateString())->toBe('2034-12-31')
        ->and(InvoiceOriginal::query()->where('invoice_id', $invoice->id)->where('kind', 'xml')->exists())->toBeFalse();
    // Private, per tenant, and nothing in the path that can be guessed from the invoice.
    expect($original->disk)->toBe('local')
        ->and($original->path)->toStartWith("invoices/{$this->tenant->id}/")
        ->and($original->path)->not->toContain((string) $invoice->number)->not->toContain($invoice->id)
        ->and(strlen(basename($original->path)))->toBeGreaterThanOrEqual(40);
    $audit = AuditEntry::query()->where('action', 'invoices.archived')->sole();
    expect($audit->subject_id)->toBe($invoice->id)
        ->and($audit->contextData())->toMatchArray(['number' => $invoice->number, 'kind' => 'pdf', 'sha256' => $original->sha256, 'retain_until' => '2034-12-31']);
});

it('stores the XML as well when the customer takes an e-invoice, also for cancellations', function () {
    $invoice = archiveIssue(archiveCompany('zugferd'));
    $xml = archiveOriginal($invoice, 'xml');
    expect(Storage::disk('local')->get($xml->path))->toBe($invoice->content()['xml'])
        ->and($xml->sha256)->toBe(hash('sha256', $invoice->content()['xml']));
    expect($this->actingAs($this->controller)->get("/invoices/{$invoice->id}/xml")->assertOk()->getContent())->toBe(Storage::disk('local')->get($xml->path));

    $cancellation = app(Invoices::class)->cancel($invoice, $this->controller);
    expect(archiveOriginal($cancellation)->sha256)->toBe(hash('sha256', (string) Storage::disk('local')->get(archiveOriginal($cancellation)->path)))
        ->and(archiveOriginal($cancellation, 'xml')->sha256)->toBe(hash('sha256', $cancellation->content()['xml']));
});

it('serves exactly the stored bytes on every download, also after the template changed', function () {
    $invoice = archiveIssue();
    $stored = Storage::disk('local')->get(archiveOriginal($invoice)->path);

    $folder = storage_path('framework/testing/archive-'.(getenv('TEST_TOKEN') ?: '0'));
    File::ensureDirectoryExists($folder);
    File::put("{$folder}/invoice.blade.php", '<html><body>Another template</body></html>');
    View::replaceNamespace('invoices', [$folder]);
    $renders = 0;
    View::composer('invoices::invoice', function () use (&$renders): void {
        $renders++;
    });

    $first = $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    $second = $this->get("/invoices/{$invoice->id}/pdf")->assertOk()->getContent();
    File::deleteDirectory($folder);

    expect($first)->toBe($stored)->and($second)->toBe($stored)->and($renders)->toBe(0)
        ->and(AuditEntry::query()->where('action', 'invoices.downloaded')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'invoices.archived')->count())->toBe(1);
});

it('mails the stored original', function () {
    Notification::fake();
    $invoice = archiveIssue();
    $delivery = InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'recipient' => 'buyer@example.test', 'status' => 'queued', 'sent_by' => $this->controller->id]);
    expect(app(ContactInvoices::class)->export('buyer@example.test')['sent'])->toHaveCount(1)->and(app(ContactInvoices::class)->export('buyer@example.test')['sent'][0]['invoice'])->toBe($invoice->number);
    (new SendInvoice($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));

    $stored = Storage::disk('local')->get(archiveOriginal($invoice)->path);
    Notification::assertSentOnDemand(InvoiceMail::class, fn (InvoiceMail $mail): bool => $mail->toMail(new AnonymousNotifiable)->rawAttachments[0]['data'] === $stored);
});

it('keeps issued documents for 8 years in Germany, 10 in Bosnia and Herzegovina and 10 elsewhere, after the end of the year of issue', function (string $country, string $issued, string $end) {
    expect(Retention::end($country, $issued))->toBe($end);
})->with([
    ['DE', '2026-11-05', '2034-12-31'],
    ['DE', '2026-01-01', '2034-12-31'],
    ['DE', '2026-12-31', '2034-12-31'],
    ['DE', '2028-02-29', '2036-12-31'],
    ['BA', '2026-11-05', '2036-12-31'],
    ['BA', '2028-02-29', '2038-12-31'],
    ['AT', '2026-11-05', '2036-12-31'],
    ['US', '2028-02-29', '2038-12-31'],
]);

it('counts from the end of the business year in Bosnia and Herzegovina only', function (string $country, string $issued, int $start, string $end) {
    expect(Retention::end($country, $issued, $start))->toBe($end);
})->with([
    'starts in April, issued after the start' => ['BA', '2026-11-05', 4, '2037-03-31'],
    'starts in April, issued before the start' => ['BA', '2026-02-10', 4, '2036-03-31'],
    'ends on a leap day' => ['BA', '2027-03-01', 3, '2038-02-28'],
    'ends in February of a leap year' => ['BA', '2027-05-01', 3, '2038-02-28'],
    'calendar year' => ['BA', '2026-11-05', 1, '2036-12-31'],
    'Germany keeps the calendar year' => ['DE', '2026-11-05', 4, '2034-12-31'],
]);

it('stores the retention end of the country of the seller with the file, issued on a leap day', function () {
    $this->travelTo('2028-02-29 10:00:00');
    $invoice = archiveIssue();
    expect($invoice->issue_date?->toDateString())->toBe('2028-02-29')->and(archiveOriginal($invoice)->retain_until->toDateString())->toBe('2036-12-31');
});

it('reports a file whose hash does not match and a missing file, with an exit code', function () {
    $changed = archiveIssue();
    $gone = archiveIssue();
    $this->artisan('projektrack:archive:verify')->assertExitCode(0);

    Storage::disk('local')->put(archiveOriginal($changed)->path, '%PDF-1.4 changed');
    Storage::disk('local')->delete(archiveOriginal($gone)->path);

    $this->artisan('projektrack:archive:verify')
        ->expectsOutputToContain(__('invoices:archive.verify.mismatch', ['tenant' => $this->tenant->slug, 'number' => (string) $changed->number, 'kind' => 'pdf']))
        ->expectsOutputToContain(__('invoices:archive.verify.missing', ['tenant' => $this->tenant->slug, 'number' => (string) $gone->number, 'kind' => 'pdf']))
        ->assertExitCode(1);
    // A changed original is never served.
    $this->actingAs($this->controller)->get("/invoices/{$changed->id}/pdf")->assertServerError();
});

it('lists invoices issued before the archive as without original and stores it on the first download', function () {
    $invoice = archiveIssue();
    // As issued before this change: no original stored.
    DB::table('invoice_originals')->where('invoice_id', $invoice->id)->delete();

    $this->artisan('projektrack:archive:verify')
        ->expectsOutputToContain(__('invoices:archive.verify.no_original', ['tenant' => $this->tenant->slug, 'number' => (string) $invoice->number]))
        ->assertExitCode(0);

    $first = $this->actingAs($this->controller)->get("/invoices/{$invoice->id}/pdf")->assertOk()->getContent();
    $original = archiveOriginal($invoice);
    expect($first)->toBe(Storage::disk('local')->get($original->path))
        ->and($original->sha256)->toBe(hash('sha256', (string) $first))
        ->and($original->retain_until->toDateString())->toBe('2034-12-31')
        ->and($this->get("/invoices/{$invoice->id}/pdf")->assertOk()->getContent())->toBe($first)
        ->and(AuditEntry::query()->where('action', 'invoices.archived')->count())->toBe(2);

    $this->artisan('projektrack:archive:verify')
        ->doesntExpectOutputToContain(__('invoices:archive.verify.no_original', ['tenant' => $this->tenant->slug, 'number' => (string) $invoice->number]))
        ->assertExitCode(0);
});

it('keeps the originals of each tenant to itself', function () {
    $invoice = archiveIssue();
    Storage::disk('local')->put(archiveOriginal($invoice)->path, 'changed');
    $other = Tenant::factory()->create();

    app(TenantContext::class)->run($other, function () use ($invoice): void {
        expect(InvoiceOriginal::query()->count())->toBe(0)->and(InvoiceOriginal::query()->where('invoice_id', $invoice->id)->exists())->toBeFalse();
    });
    $this->artisan('projektrack:archive:verify', ['--tenant' => $other->slug])->assertExitCode(0);
    $this->artisan('projektrack:archive:verify', ['--tenant' => $this->tenant->slug])->assertExitCode(1);
    $this->artisan('projektrack:archive:verify', ['--tenant' => 'no-such-tenant'])->assertExitCode(1);
});

it('leaves no file behind when the issue is rolled back, so a retried issue stores each original once', function () {
    $draft = app(Invoices::class)->draft($this->company->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], $this->controller);
    $failed = false;
    // The first attempt fails after its file was written, as a deadlock would.
    InvoiceOriginal::created(function () use (&$failed): void {
        if (! $failed) {
            $failed = true;
            throw new RuntimeException('Deadlock found when trying to get lock');
        }
    });

    expect(fn () => app(Invoices::class)->finalizeUnseen($draft, $this->controller))->toThrow(RuntimeException::class)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($draft->refresh()->number)->toBeNull();

    $invoice = app(Invoices::class)->finalizeUnseen($draft, $this->controller);
    expect(Storage::disk('local')->allFiles())->toBe([archiveOriginal($invoice)->path]);
});

it('refuses to delete or change an original before the end of its retention, also with the tenant', function () {
    $invoice = archiveIssue();
    $original = archiveOriginal($invoice);

    $this->travelTo('2034-12-31 12:00:00');
    expect(fn () => $original->delete())->toThrow(LogicException::class)
        ->and(fn () => $original->update(['sha256' => str_repeat('0', 64)]))->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('tenants')->where('id', $this->tenant->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('invoices')->where('id', $invoice->id)->delete()))->toThrow(QueryException::class);
    expect(InvoiceOriginal::query()->whereKey($original->id)->exists())->toBeTrue()
        ->and(Storage::disk('local')->exists($original->path))->toBeTrue();
});
