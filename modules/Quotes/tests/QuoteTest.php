<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Audit\CanonicalJson;
use App\Authorization\RoleManager;
use App\Branding\Brand;
use App\Documents\NumberSequence;
use App\Files\FileStore;
use App\I18n\Formats;
use App\I18n\Locales;
use App\I18n\TenantLanguages;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\AppNotice;
use App\Privacy\ContactData;
use App\Settings\CompanyBasics;
use App\Settings\CountryChanging;
use App\Settings\Settings;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\CompanyTaxProfile;
use Modules\Crm\Domain\Contact;
use Modules\Crm\Domain\ExemptionCertificate;
use Modules\Crm\Domain\ProspectNotice;
use Modules\Crm\Domain\Prospects;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDesign;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\TextBlock;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFieldValue;
use Modules\Projects\Domain\WorkPackage;
use Modules\Quotes\Domain\CheckCountry;
use Modules\Quotes\Domain\DeliveryNote;
use Modules\Quotes\Domain\OrderConfirmation;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteDelivery;
use Modules\Quotes\Domain\QuoteExpiring;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\QuoteMail;
use Modules\Quotes\Domain\QuoteNotice;
use Modules\Quotes\Domain\QuotePage;
use Modules\Quotes\Domain\QuotePdf;
use Modules\Quotes\Domain\Quotes;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\Quotes\Domain\SendQuote;
use Modules\Rates\Domain\ExchangeRate;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\TenantIsolation;

/*
 * Quotes (S-0995 to S-0997): versions, costing, export, the decision of the
 * customer and the project that follows.
 */
beforeEach(function () {
    // E-mails go out at once, also where the environment has a queue.
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = quoteUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->admin);
    $this->company->contacts()->create(['last_name' => 'Buyer', 'email' => 'buyer@customer.test', 'email_normalized' => 'buyer@customer.test']);
    $this->role = JobRole::query()->create(['name' => 'Consultant']);
    app(Rates::class)->add('job_role', $this->role->id, '100', 'EUR', '2026-01-01', $this->admin);
    app(Rates::class)->add('job_role', $this->role->id, '60', 'EUR', '2026-01-01', $this->admin, kind: 'cost');
    $this->actingAs($this->admin);
    // Erasing a prospect asks who it is (S-1712).
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function quoteUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function quoteLine(array $with = []): array
{
    return [...['id' => null, 'kind' => 'hours', 'job_role_id' => test()->role->id, 'description' => 'Consulting', 'quantity' => '40', 'unit' => 'hour', 'unit_price' => '100', 'unit_cost' => null, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included'], ...$with];
}

/**
 * @param  list<array<string, mixed>>|null  $lines
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function quoteData(?array $lines = null, array $with = []): array
{
    return [...['title' => 'Rollout', 'valid_until' => '2026-12-05', 'discount' => '0', 'intro' => '', 'closing' => '', 'lines' => $lines ?? [quoteLine()]], ...$with];
}

/**
 * @param  list<array<string, mixed>>|null  $lines
 * @param  array<string, mixed>  $with
 */
function quoteDraft(?array $lines = null, array $with = []): Quote
{
    test()->post('/quotes', ['company_id' => test()->company->id, 'title' => 'Rollout'])->assertSessionHasNoErrors();
    $quote = Quote::query()->orderByDesc('number')->firstOrFail();
    test()->put("/quotes/{$quote->id}", quoteData($lines, $with))->assertSessionHasNoErrors();

    return $quote->refresh();
}

/**
 * @param  list<array<string, mixed>>|null  $lines
 * @param  array<string, mixed>  $with
 */
function quoteSent(?array $lines = null, array $with = []): Quote
{
    $quote = quoteDraft($lines, $with);
    test()->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();

    return $quote->refresh();
}

/** @return array{seen: string} what the page of the quote shows now: a draft is sent only with it */
function quoteSeen(Quote|string $quote): array
{
    $quote = Quote::query()->findOrFail(is_string($quote) ? $quote : $quote->id);

    return ['seen' => app(Quotes::class)->seen($quote, $quote->latest())];
}

/** The path of a fresh link to the quote. */
function quoteLinkPath(Quote $quote): string
{
    test()->actingAs(test()->admin)->post("/quotes/{$quote->id}/link")->assertSessionHasNoErrors();
    $url = session('quote_link');
    auth()->logout();

    return (string) parse_url((string) $url, PHP_URL_PATH);
}

/** @param array<string, mixed> $with */
function quoteDecision(Quote $quote, array $with = [])
{
    return test()->post("/quotes/{$quote->id}/decision", [...['decision' => 'accept', 'decided_on' => '2026-11-05', 'name' => 'Buyer', 'note' => null], ...$with]);
}

/** @return array<string, mixed> */
function quoteProps(Quote $quote, string $query = ''): array
{
    return test()->get("/quotes/{$quote->id}{$query}")->assertOk()->inertiaProps();
}

it('costs 40 hours at 100 and 60 with a margin of 40 percent', function () {
    $quote = quoteDraft();
    $version = quoteProps($quote)['version'];

    expect($version['cost_minor'])->toBe(240_000)
        ->and($version['net_minor'])->toBe(400_000)
        ->and($version['margin_minor'])->toBe(160_000)
        ->and($version['gross_minor'])->toBe(476_000)
        // 40.0 % of the net.
        ->and(intdiv($version['margin_minor'] * 1000, $version['net_minor']))->toBe(400)
        ->and($version['cost_missing'])->toBeFalse()
        ->and($version['status'])->toBe('draft')
        ->and($quote->number)->toStartWith('Q');
});

it('hides costs and the margin from who may not see them, and keeps them when that person saves', function () {
    $quote = quoteDraft();
    $lead = quoteUser('project_lead');
    expect($lead->can('rates.view_cost'))->toBeFalse();
    $this->actingAs($lead);
    $props = quoteProps($quote);

    expect($props['version'])->not->toHaveKeys(['cost_minor', 'margin_minor'])
        ->and($props['version']['lines'][0])->not->toHaveKeys(['unit_cost', 'cost_minor'])
        ->and($props['roles'][0]['cost'])->toBeNull();
    $this->get("/quotes/{$quote->id}/costing")->assertForbidden();

    // A cost sent all the same is ignored.
    $line = $quote->latest()->lines()->sole();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['id' => $line->id, 'quantity' => '10', 'unit_cost' => '1'])]))->assertSessionHasNoErrors();
    $saved = $quote->latest()->lines()->sole();
    expect((string) $saved->unit_cost)->toStartWith('60')->and($saved->cost_minor)->toBe(60_000);
});

it('keeps a sent version and makes the next one from changes', function () {
    $quote = quoteSent();
    $first = $quote->latest();
    $before = $first->getAttributes();
    $lines = $first->lines()->get()->toJson();

    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['quantity' => '50'])]))->assertSessionHasNoErrors();

    expect($quote->latest()->version)->toBe(2)
        ->and($quote->latest()->status)->toBe('draft')
        ->and($quote->latest()->net_minor)->toBe(500_000)
        ->and($first->refresh()->getAttributes())->toBe($before)
        ->and($first->lines()->get()->toJson())->toBe($lines);
    expect(quoteProps($quote, '?version=1')['version']['net_minor'])->toBe(400_000);
});

it('refuses every change of a sent version, its lines and its removal', function () {
    $version = quoteSent()->latest();
    $line = $version->lines()->sole();

    expect(fn () => $version->update(['net_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $version->delete())->toThrow(LogicException::class)
        ->and(fn () => $line->update(['net_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $line->delete())->toThrow(LogicException::class);
    expect(hash('sha256', (string) $version->refresh()->snapshot))->toBe($version->content_hash);
});

it('shows a sent quote as expired the day after its last day and takes no acceptance then', function () {
    $quote = quoteSent();
    // Sessions end after twelve hours.
    $this->flushSession();
    $this->travelTo('2026-12-05 22:30:00');
    $this->actingAs($this->admin);
    expect(quoteProps($quote)['version']['status'])->toBe('sent');
    // Midnight in Berlin, still 5 December in UTC.
    $this->travelTo('2026-12-05 23:30:00');
    expect(quoteProps($quote)['version']['status'])->toBe('expired');

    quoteDecision($quote, ['decided_on' => '2026-12-06'])->assertSessionHasErrors('decided_on');
    // The customer said yes in time, it is entered later.
    quoteDecision($quote, ['decided_on' => '2026-12-04'])->assertSessionHasNoErrors();
    expect($quote->latest()->status)->toBe('accepted');
});

it('rounds the discounts once each and carries them into tax and costing', function () {
    $quote = quoteDraft([
        quoteLine(['quantity' => '3', 'unit_price' => '33.335', 'discount' => '12.5']),
        quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '10.01', 'unit_cost' => '7', 'rate_class' => 'reduced', 'description' => 'Book']),
    ], ['discount' => '3']);
    $version = quoteProps($quote)['version'];

    // 3 x 33.335 x 0.875 = 87.504, rounded 87.50; plus 10.01 = 97.51; 3 % = 2.9253, rounded 2.93.
    expect($version['subtotal_minor'])->toBe(9_751)
        ->and($version['discount_minor'])->toBe(293)
        ->and($version['net_minor'])->toBe(9_458)
        // 84.87 at 19 % is 16.13, 9.71 at 7 % is 0.68.
        ->and($version['gross_minor'])->toBe(9_458 + 1_613 + 68)
        ->and($version['cost_minor'])->toBe(18_700);
});

it('keeps optional and alternative lines out of the total until the customer takes them', function () {
    $quote = quoteSent([quoteLine(), quoteLine(['description' => 'Training', 'quantity' => '8', 'choice' => 'optional']), quoteLine(['description' => 'Bigger', 'quantity' => '60', 'choice' => 'alternative'])]);
    expect($quote->latest()->net_minor)->toBe(400_000);

    quoteDecision($quote, ['positions' => [1]])->assertSessionHasErrors('positions');
    expect($quote->latest()->status)->toBe('sent');
    quoteDecision($quote, ['positions' => [2]])->assertSessionHasNoErrors();

    expect($quote->latest()->net_minor)->toBe(480_000)
        ->and($quote->latest()->lines()->where('chosen', true)->pluck('position')->all())->toBe([2]);
});

it('exports the costing with formulas that give the totals of the quote', function () {
    $quote = quoteDraft([
        quoteLine(['quantity' => '3', 'unit_price' => '33.335', 'discount' => '12.5', 'description' => '=1+1']),
        quoteLine(['kind' => 'fixed', 'job_role_id' => null, 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '500', 'unit_cost' => '321.99', 'description' => 'Setup']),
        quoteLine(['choice' => 'optional']),
    ], ['discount' => '3']);
    $file = (string) tempnam(sys_get_temp_dir(), 'quote');
    file_put_contents($file, (string) $this->get("/quotes/{$quote->id}/costing")->assertOk()->getContent());
    try {
        $sheet = IOFactory::load($file)->getActiveSheet();
    } finally {
        @unlink($file);
    }
    $version = quoteProps($quote)['version'];
    foreach (['J', 'K', 'L', 'M'] as $column) {
        expect($sheet->getCell("{$column}2")->isFormula())->toBeTrue();
    }
    $minor = fn (string $cell): int => (int) round(100 * (float) $sheet->getCell($cell)->getCalculatedValue());

    expect($sheet->getCell('B2')->getValue())->toBe('=1+1')
        ->and($sheet->getCell('B2')->isFormula())->toBeFalse()
        ->and($sheet->getCell('K8')->isFormula())->toBeTrue()
        ->and($minor('K6'))->toBe($version['subtotal_minor'])
        ->and($minor('K7'))->toBe(-$version['discount_minor'])
        ->and($minor('K8'))->toBe($version['net_minor'])
        ->and($minor('J8'))->toBe($version['cost_minor'])
        ->and($minor('L8'))->toBe($version['margin_minor']);
});

it('writes the list of quotes and the costing in a language somebody has read (S-1773, review)', function () {
    $quote = quoteDraft([quoteLine()]);
    app(TenantLanguages::class)->setActive('fr', true, $this->admin);
    $own = app(TenantLanguages::class)->official();
    $this->admin->update(['locale' => 'fr']);
    app()->forgetScopedInstances();
    expect($this->get('/quotes/export?format=csv')->assertOk()->getContent())->toContain(__('quotes:field.valid_until', [], $own))->not->toContain(__('quotes:field.valid_until', [], 'fr'));

    $file = (string) tempnam(sys_get_temp_dir(), 'quote');
    file_put_contents($file, (string) $this->get("/quotes/{$quote->id}/costing")->assertOk()->getContent());
    try {
        $head = IOFactory::load($file)->getActiveSheet()->rangeToArray('A1:M1')[0];
    } finally {
        @unlink($file);
    }
    app()->setLocale($own);
    expect($head)->toContain(__('quotes:field.quantity'))->not->toContain(__('quotes:field.quantity', [], 'fr'));
});

it('writes PDF and Word in the language of the customer and never shows a cost', function () {
    $quote = quoteDraft([quoteLine(['unit_cost' => '61.37'])]);
    $this->get("/quotes/{$quote->id}/docx")->assertNotFound();
    expect($this->get("/quotes/{$quote->id}/pdf")->assertOk()->getContent())->toStartWith('%PDF');
    $this->admin->update(['locale' => 'bs']);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();

    expect($this->get("/quotes/{$quote->id}/pdf")->assertOk()->getContent())->toStartWith('%PDF');
    $file = (string) tempnam(sys_get_temp_dir(), 'quote');
    file_put_contents($file, (string) $this->get("/quotes/{$quote->id}/docx")->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($file);

    expect($xml)->toContain('Quote')->toContain('Consulting')->toContain('Customer One')->not->toContain('Ponuda')->not->toContain('61.37')
        ->and((string) $quote->latest()->snapshot)->not->toContain('61.37')->not->toContain('cost');
});

it('names what is missing and sends nothing until it is there', function () {
    Address::query()->delete();
    $quote = quoteDraft([quoteLine(['choice' => 'optional'])], ['valid_until' => '2026-11-04']);

    expect(quoteProps($quote)['version']['problems'])->toHaveCount(3);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasErrors('quote');
    expect($quote->latest()->status)->toBe('draft');
});

it('mails the PDF with a link to a valid address only', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['not-an-address']])->assertSessionHasErrors('recipients.0');
    expect($quote->latest()->status)->toBe('draft');

    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['buyer@customer.test']])->assertSessionHasNoErrors();
    Notification::assertSentOnDemand(QuoteMail::class, function (QuoteMail $mail, array $channels, AnonymousNotifiable $to): bool {
        $message = $mail->toMail($to);

        return $to->routes['mail'] === 'buyer@customer.test' && str_starts_with($message->rawAttachments[0]['data'], '%PDF') && preg_match('~/s/shl_[A-Za-z0-9_-]{43}$~', (string) $message->actionUrl) === 1;
    });
    // The sync queue ends the tenant context of the test.
    app(TenantContext::class)->set($this->tenant);
    expect(QuoteDelivery::query()->sole()->status)->toBe('sent')
        ->and(SharedLink::query()->sole()->target_id)->toBe($quote->latest()->id)
        // Neither the address nor the link is in the audit log.
        ->and(AuditEntry::query()->get()->toJson())->not->toContain('buyer@customer.test')->not->toContain('shl_');
});

it('shows the customer the quote behind the link without costs, and takes the decision once', function () {
    Notification::fake();
    $quote = quoteSent([quoteLine(['unit_cost' => '61.37']), quoteLine(['description' => 'Training', 'quantity' => '8', 'choice' => 'optional'])]);
    $path = quoteLinkPath($quote);

    $page = $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Quotes::Shared', false)->where('open', true)->where('seller', 'Synthetic Seller GmbH')->has('lines', 2));
    expect($page->getContent())->not->toContain('61.37')->not->toContain('cost');
    expect($this->get("{$path}/pdf")->assertOk()->getContent())->toStartWith('%PDF');

    $this->post("{$path}/accept", ['positions' => [2]])->assertSessionHasErrors('name');
    expect($quote->latest()->status)->toBe('sent');
    $this->post("{$path}/accept", ['name' => 'Bea Buyer', 'note' => 'Please start soon', 'positions' => [2]])->assertSessionHasNoErrors()->assertRedirect($path);

    $version = $quote->latest();
    expect($version->status)->toBe('accepted')->and($version->net_minor)->toBe(480_000)->and($version->decided_name)->toBe('Bea Buyer')->and($version->decided_by)->toBeNull();
    Notification::assertSentTo($this->admin, QuoteNotice::class);
    // A second click, and a change of mind, change nothing.
    $this->post("{$path}/decline", ['name' => 'Bea Buyer'])->assertSessionHasErrors('quote');
    expect($quote->latest()->status)->toBe('accepted');
    $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('open', false));
});

it('gives the guest page every word it shows', function () {
    $quote = quoteSent();
    $props = app(QuotePage::class)->props($quote->latest(), 'https://example.test/s/x');
    expect($props['words'])->not->toBeEmpty();
    foreach ($props['words'] as $key => $word) {
        expect($word)->toBeString()->not->toBe('', (string) $key)->not->toContain('quotes:');
    }
});

it('ends the link of a version that a newer one replaces', function () {
    $quote = quoteSent();
    $path = quoteLinkPath($quote);
    $this->get($path)->assertOk();
    $this->actingAs($this->admin)->put("/quotes/{$quote->id}", quoteData([quoteLine(['quantity' => '50'])]));
    auth()->logout();
    // The old one still counts while the new one is only a draft.
    $this->get($path)->assertOk();
    $this->actingAs($this->admin)->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    auth()->logout();

    $this->get($path)->assertNotFound();
    $this->post("{$path}/accept", ['name' => 'Bea'])->assertNotFound();
    $this->actingAs($this->admin);
    expect($quote->latest()->status)->toBe('sent');
});

it('asks the required own fields of projects when a project is made from a quote, and makes nothing without them', function () {
    $field = ProjectField::query()->create(['name' => 'Cost centre', 'type' => 'text', 'required' => true, 'sort_order' => 0]);
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->get("/quotes/{$quote->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('projectFields.0.name', 'Cost centre')->where('projectFields.0.required', true));

    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01'])->assertSessionHasErrors("fields.{$field->id}");
    expect(session('errors')->first("fields.{$field->id}"))->toContain('Cost centre')
        ->and(Project::query()->count())->toBe(0)->and(Contract::query()->count())->toBe(0)->and($quote->refresh()->project_id)->toBeNull();

    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01', 'fields' => [$field->id => 'K-9']])->assertSessionHasNoErrors();
    expect(ProjectFieldValue::query()->where('project_id', $quote->refresh()->project_id)->sole()->value)->toBe('K-9');
});

it('refuses a project from a quote where a required own field is restricted and the user may not see it', function () {
    ProjectField::query()->create(['name' => 'Internal rate', 'type' => 'number', 'required' => true, 'restricted' => true, 'sort_order' => 0]);
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    // Somebody who converts quotes and starts projects but holds no budget rights.
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['quotes.convert']);
    $lead = quoteUser('project_lead');

    $this->actingAs($lead)->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01'])->assertSessionHasErrors('fields');
    expect(session('errors')->first('fields'))->not->toContain('Internal rate')->and(Project::query()->count())->toBe(0)->and($quote->refresh()->project_id)->toBeNull();
});

it('makes a project with contract, budget, packages and the agreed rates, once', function () {
    $quote = quoteSent([
        quoteLine(['discount' => '10']),
        quoteLine(['kind' => 'fixed', 'job_role_id' => null, 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '500', 'unit_cost' => '100', 'description' => 'Setup']),
        quoteLine(['kind' => 'license', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '2', 'unit_price' => '50', 'description' => 'License']),
        quoteLine(['description' => 'Not taken', 'choice' => 'optional']),
    ], ['discount' => '5']);
    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01'])->assertSessionHasErrors('quote');
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01'])->assertSessionHasNoErrors();

    $project = Project::query()->findOrFail($quote->refresh()->project_id);
    $packages = WorkPackage::query()->where('project_id', $project->id)->orderBy('id')->get();
    $rule = RateRule::query()->where('scope', 'work_package')->sole();
    // (40 x 90 + 500 + 100) less 5 % = 3,990.00; 100 less 10 % less 5 % = 85.50.
    expect($project->budget_minor)->toBe(399_000)
        ->and($project->budget_minutes)->toBe(2_400)
        ->and($project->billing_model)->toBe('mixed')
        ->and(Contract::query()->where('project_id', $project->id)->sole()->number)->toBe($quote->number)
        ->and($packages->pluck('name')->all())->toBe(['Consulting', 'Setup'])
        ->and($packages->pluck('billable')->all())->toBe([true, false])
        ->and($rule->scope_id)->toBe($packages[0]->id)
        ->and((float) $rule->rate)->toBe(85.5);
    $this->post("/quotes/{$quote->id}/project", ['name' => 'Again', 'start_date' => '2026-12-01'])->assertSessionHasErrors('quote');
    expect(Project::query()->count())->toBe(1);
    $this->get("/projects/{$project->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('origin.label', $quote->number));
});

it('leaves the budget, the hours and the agreed rate as they were when required own fields are answered on the way', function () {
    $text = ProjectField::query()->create(['name' => 'Cost centre', 'type' => 'text', 'required' => true, 'sort_order' => 0]);
    $number = ProjectField::query()->create(['name' => 'Seats', 'type' => 'number', 'required' => true, 'sort_order' => 1]);
    $quote = quoteSent([
        quoteLine(['discount' => '10']),
        quoteLine(['kind' => 'fixed', 'job_role_id' => null, 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '500', 'unit_cost' => '100', 'description' => 'Setup']),
        quoteLine(['kind' => 'license', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '2', 'unit_price' => '50', 'description' => 'License']),
    ], ['discount' => '5']);
    quoteDecision($quote)->assertSessionHasNoErrors();

    // The values of the fields look like money and hours on purpose: they are stored as they are and change nothing else.
    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01', 'fields' => [$text->id => '399000', $number->id => '2400']])->assertSessionHasNoErrors();

    $project = Project::query()->findOrFail($quote->refresh()->project_id);
    $rule = RateRule::query()->where('scope', 'work_package')->sole();
    expect($project->budget_minor)->toBe(399_000)->and($project->budget_minutes)->toBe(2_400)->and($project->currency)->toBe('EUR')
        ->and(BigDecimal::of($rule->rate)->isEqualTo('85.5'))->toBeTrue()
        ->and(ProjectFieldValue::query()->where('project_id', $project->id)->orderBy('project_field_id')->pluck('value', 'project_field_id')->all())->toEqual([$text->id => '399000', $number->id => '2400']);
});

it('changes nothing after the acceptance', function () {
    $quote = quoteSent();
    $this->put("/quotes/{$quote->id}", quoteData());
    quoteDecision($quote)->assertSessionHasNoErrors();

    // The newer draft is gone with the acceptance.
    expect($quote->versions()->count())->toBe(1);
    $this->put("/quotes/{$quote->id}", quoteData())->assertSessionHasErrors('quote');
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasErrors('quote');
    quoteDecision($quote, ['decision' => 'decline'])->assertSessionHasErrors('quote');
    $this->delete("/quotes/{$quote->id}")->assertSessionHasErrors('quote');
});

it('discards only what nobody got and never uses its number again', function () {
    $quote = quoteDraft();
    $number = $quote->number;
    $this->delete("/quotes/{$quote->id}")->assertRedirect('/quotes');
    expect(Quote::query()->count())->toBe(0)->and(QuoteLine::query()->count())->toBe(0);
    expect(quoteDraft()->number)->not->toBe($number);
    $sent = quoteSent();
    $this->delete("/quotes/{$sent->id}")->assertSessionHasErrors('quote');
    expect(QuoteVersion::query()->where('quote_id', $sent->id)->exists())->toBeTrue();
});

it('refuses decisions before the day of sending and after today', function (string $day) {
    quoteDecision(quoteSent(), ['decided_on' => $day])->assertSessionHasErrors('decided_on');
})->with(['2026-11-04', '2026-11-06']);

it('refuses bad figures', function (array $line) {
    $quote = quoteDraft();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine($line)]))->assertSessionHasErrors();
    expect($quote->latest()->net_minor)->toBe(400_000);
})->with([
    'negative' => [['quantity' => '-1']],
    'text' => [['unit_price' => 'abc']],
    'too much discount' => [['discount' => '101']],
    'too large' => [['quantity' => '9999999999', 'unit_price' => '9999999999']],
    'role that does not exist' => [['job_role_id' => '01jzzzzzzzzzzzzzzzzzzzzzzz']],
    'unknown field' => [['net_minor' => 1]],
]);

it('lets an employee see nothing and a project lead without conversion rights to projects convert nothing', function () {
    $quote = quoteSent();
    $this->actingAs(quoteUser('employee'));
    foreach ([['get', '/quotes'], ['get', "/quotes/{$quote->id}"], ['post', '/quotes'], ['put', "/quotes/{$quote->id}"], ['delete', "/quotes/{$quote->id}"], ['get', "/quotes/{$quote->id}/pdf"], ['post', "/quotes/{$quote->id}/send"], ['post', "/quotes/{$quote->id}/link"], ['post', "/quotes/{$quote->id}/decision"], ['post', "/quotes/{$quote->id}/project"]] as [$method, $path]) {
        $this->{$method}($path)->assertForbidden();
    }
});

it('reads the list with the same number of queries for many quotes', function () {
    quoteDraft();
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get('/quotes')->assertOk();

        return count(DB::getQueryLog());
    };
    $count();
    $one = $count();
    quoteSent();
    quoteSent();
    // Fewer is fine: a cache in the database is warm by then.
    expect($count())->toBeLessThanOrEqual($one);
});

it('works over the API with the scopes it needs', function () {
    $all = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write'], 30)['secret'];
    $read = app(ApiTokens::class)->create($this->admin, 'r', ['quotes:read'], 30)['secret'];
    auth()->logout();
    $this->withToken($read)->postJson('/api/v1/quotes', ['company_id' => $this->company->id, 'title' => 'API'])->assertForbidden();
    auth()->forgetGuards();
    $id = $this->withToken($all)->postJson('/api/v1/quotes', ['company_id' => $this->company->id, 'title' => 'API'])->assertOk()->json('id');
    $this->putJson("/api/v1/quotes/{$id}", quoteData())->assertOk()->assertJsonPath('net_minor', 400_000);
    // The costing needs the scope of the rates as well.
    $this->getJson("/api/v1/quotes/{$id}/costing")->assertForbidden();
    $this->postJson("/api/v1/quotes/{$id}/send", quoteSeen($id))->assertSuccessful();
    $this->postJson("/api/v1/quotes/{$id}/decision", ['decision' => 'decline', 'decided_on' => '2026-11-05'])->assertSuccessful();
    expect(Quote::query()->findOrFail($id)->latest()->status)->toBe('declined');
    // A declined quote can be offered again as a new version.
    $this->putJson("/api/v1/quotes/{$id}", quoteData())->assertOk()->assertJsonPath('version', 2);
});

/*
 * Findings of the reviews before 0.13.
 */
it('puts an alternative in the place of the item above it, only one per item', function () {
    $quote = quoteSent([quoteLine(), quoteLine(['description' => 'Bigger', 'quantity' => '60', 'choice' => 'alternative']), quoteLine(['description' => 'Smaller', 'quantity' => '20', 'choice' => 'alternative']), quoteLine(['description' => 'Training', 'quantity' => '8', 'choice' => 'optional'])]);
    expect(array_column($quote->latest()->content()['lines'], 'replaces'))->toBe([null, 1, 1, null]);

    quoteDecision($quote, ['positions' => [2, 3]])->assertSessionHasErrors('positions');
    quoteDecision($quote, ['positions' => [2, 4]])->assertSessionHasNoErrors();
    // 60 h and 8 h, not 40 + 60 + 8.
    expect($quote->latest()->net_minor)->toBe(680_000);

    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01'])->assertSessionHasNoErrors();
    $project = Project::query()->sole();
    expect($project->budget_minor)->toBe(680_000)->and($project->budget_minutes)->toBe(68 * 60)
        ->and(WorkPackage::query()->orderBy('id')->pluck('name')->all())->toBe(['Bigger', 'Training']);
});

it('does not send an alternative that replaces nothing', function () {
    $quote = quoteDraft([quoteLine(['choice' => 'alternative']), quoteLine()]);
    expect(quoteProps($quote)['version']['problems'])->toHaveCount(1);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasErrors('quote');
});

it('shows the customer the total of what is ticked, with tax, and of the order afterwards', function () {
    $quote = quoteSent([quoteLine(), quoteLine(['description' => 'Bigger', 'quantity' => '60', 'choice' => 'alternative'])]);
    $path = quoteLinkPath($quote);
    $total = fn (string $url): string => preg_replace('/[^0-9]/', '', (string) last($this->get($url)->assertOk()->inertiaProps('totals'))['value']);

    expect($total($path))->toBe('476000')->and($total("{$path}?positions[]=2"))->toBe('714000')
        // Nonsense in the address changes nothing.
        ->and($total("{$path}?positions[]=99999999999&positions[]=x"))->toBe('476000');
    $this->post("{$path}/accept", ['name' => '', 'positions' => [2]])->assertRedirect("{$path}?positions%5B0%5D=2");
    $this->post("{$path}/accept", ['name' => 'Bea', 'positions' => [2]])->assertSessionHasNoErrors();
    expect($total($path))->toBe('714000');
});

it('refuses reduced tax on hours, because their invoice uses the standard rate', function () {
    $quote = quoteDraft();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['rate_class' => 'reduced'])]))->assertSessionHasErrors('lines.0.rate_class');
});

it('offers a private customer no extras without their price with tax', function () {
    CompanyTaxProfile::query()->update(['tax_status' => 'private']);
    $quote = quoteDraft([quoteLine(), quoteLine(['choice' => 'optional'])]);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasErrors('quote');
    $this->put("/quotes/{$quote->id}", quoteData())->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
});

it('does not offer with tax in a currency the invoice could not be in', function () {
    $this->company->update(['currency' => 'USD']);
    $quote = quoteDraft([quoteLine(['job_role_id' => null])]);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasErrors('quote');
});

it('saves and sends nothing over a change nobody saw', function () {
    $quote = quoteDraft();
    $seen = quoteProps($quote)['version']['seen'];
    // Somebody else saves meanwhile, even without a difference in the figures.
    $this->put("/quotes/{$quote->id}", quoteData())->assertSessionHasNoErrors();

    $this->put("/quotes/{$quote->id}", [...quoteData([quoteLine(['unit_price' => '1'])]), 'seen' => $seen])->assertSessionHasErrors('quote');
    $this->post("/quotes/{$quote->id}/send", ['seen' => $seen])->assertSessionHasErrors('quote');
    expect($quote->latest()->net_minor)->toBe(400_000)->and($quote->latest()->status)->toBe('draft');

    $seen = quoteProps($quote)['version']['seen'];
    $this->post("/quotes/{$quote->id}/send", ['seen' => $seen])->assertSessionHasNoErrors();
    // A form from before the sending does not start version 2.
    $this->put("/quotes/{$quote->id}", [...quoteData(), 'seen' => $seen])->assertSessionHasErrors('quote');
    expect($quote->latest()->version)->toBe(1);
});

it('sends a draft only with what the person saw of it, on the page and over the API (retest of 0.29, S1)', function () {
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send")->assertSessionHasErrors('seen');
    $this->post("/quotes/{$quote->id}/send", ['seen' => null, 'recipients' => ['buyer@customer.test']])->assertSessionHasErrors('seen');
    expect($quote->latest()->status)->toBe('draft')->and(QuoteDelivery::query()->count())->toBe(0);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    // What was sent goes out again as it is; the draft of its next version does not.
    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['buyer@customer.test']])->assertSessionHasNoErrors();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['unit_price' => '1'])]))->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/send")->assertSessionHasErrors('seen');

    $this->withToken(app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write'], 30)['secret']);
    auth()->logout();
    auth()->forgetGuards();
    $this->postJson("/api/v1/quotes/{$quote->id}/send", [])->assertUnprocessable()->assertJsonValidationErrors('seen');
    expect([$quote->latest()->version, $quote->latest()->status])->toBe([2, 'draft']);
    $this->postJson("/api/v1/quotes/{$quote->id}/send", quoteSeen($quote))->assertSuccessful();
    expect($quote->latest()->status)->toBe('sent');
});

it('sends as before when nothing changed, also a day later (S-1946)', function () {
    $quote = quoteDraft();
    $seen = quoteProps($quote)['version']['seen'];
    $this->travelTo('2026-11-06 09:00:00');
    // Signed in anew: the session of the day before is over.
    $this->flushSession()->actingAs($this->admin);
    $this->post("/quotes/{$quote->id}/send", ['seen' => $seen])->assertSessionHasNoErrors();
    expect($quote->latest()->status)->toBe('sent');
});

it('does not send a quote when what it seals changed meanwhile, says what and shows it (S-1946)', function (Closure $change, string $said, array $parts, Closure $shown) {
    $quote = quoteDraft();
    $page = quoteProps($quote)['version'];
    expect($page['buyer'])->toBe(['name' => 'Customer One', 'address' => 'Weg 2, 1000 Ort, DE'])->and($page['gross_minor'])->toBe(476_000);
    $change();
    app()->forgetScopedInstances();

    $said = "Not sent: since you opened the quote, this changed: {$said}. Look at it as it is now, then send it.";
    $this->post("/quotes/{$quote->id}/send", ['seen' => $page['seen'], 'recipients' => ['buyer@customer.test']])->assertSessionHasErrors(['quote' => $said]);
    Sanctum::actingAs($this->admin, ['*']);
    $this->postJson("/api/v1/quotes/{$quote->id}/send", ['seen' => $page['seen']])->assertStatus(409)->assertExactJson(['message' => $said, 'changed' => $parts]);
    expect($quote->latest()->status)->toBe('draft')->and(QuoteDelivery::query()->count())->toBe(0);

    // What was typed is not lost over it, and after a look it goes out as shown.
    $this->actingAs($this->admin)->put("/quotes/{$quote->id}", [...quoteData(), 'seen' => $page['seen']])->assertSessionHasNoErrors();
    $now = quoteProps($quote)['version'];
    $shown($now);
    $this->post("/quotes/{$quote->id}/send", ['seen' => $now['seen']])->assertSessionHasNoErrors();
    expect($quote->latest()->content()['gross_minor'])->toBe($now['gross_minor'])->and($quote->latest()->content()['buyer']['name'])->toBe($now['buyer']['name']);
})->with([
    'the address of the customer' => [fn () => Address::query()->update(['line1' => 'Weg 9', 'city' => 'Neuort']), 'the customer', ['customer'], fn (array $v) => expect($v['buyer']['address'])->toBe('Weg 9, 1000 Neuort, DE')],
    'the tax case' => [function (): void {
        CompanyTaxProfile::query()->update(['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345678']);
        Address::query()->update(['country_code' => 'AT']);
    }, 'the customer, the tax, the total', ['customer', 'tax', 'total'], fn (array $v) => expect($v['gross_minor'])->toBe(400_000)],
    'the own company' => [fn () => app(Settings::class)->save('invoices', ['street' => 'Teststr. 8'], test()->admin, true), 'your company data', ['seller'], fn (array $v) => expect($v['gross_minor'])->toBe(476_000)],
    'the language of the document' => [fn () => Company::query()->update(['document_locale' => 'de']), 'language or look of the document', ['document'], fn (array $v) => expect($v['gross_minor'])->toBe(476_000)],
]);

it('names the quote itself when a colleague saved it, and refuses a mark from before the update (S-1946)', function () {
    $quote = quoteDraft();
    $seen = quoteProps($quote)['version']['seen'];
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['unit_price' => '50'])]))->assertSessionHasNoErrors();
    Sanctum::actingAs($this->admin, ['*']);
    $this->postJson("/api/v1/quotes/{$quote->id}/send", ['seen' => $seen])->assertStatus(409)->assertJsonPath('changed', ['quote', 'tax', 'total']);
    $this->postJson("/api/v1/quotes/{$quote->id}/send", ['seen' => substr(quoteSeen($quote)['seen'], 0, 64)])->assertStatus(409)->assertJsonPath('changed', []);
    expect($quote->latest()->status)->toBe('draft');
});

it('leaves a sent quote as it was sealed when the customer moves (S-1946)', function () {
    $quote = quoteSent();
    $sealed = $quote->latest()->snapshot;
    $seen = quoteProps($quote)['version']['seen'];
    Address::query()->update(['line1' => 'Weg 9']);
    app()->forgetScopedInstances();
    expect(quoteProps($quote)['version'])->toMatchArray(['seen' => $seen, 'buyer' => ['name' => 'Customer One', 'address' => 'Weg 2, 1000 Ort, DE']]);
    // It may go out again as it is.
    $this->post("/quotes/{$quote->id}/send", ['seen' => $seen, 'recipients' => ['buyer@customer.test']])->assertSessionHasNoErrors();
    expect($quote->latest()->snapshot)->toBe($sealed);
});

it('answers 404 for sending a quote of another company (S-1946)', function () {
    $quote = TenantIsolation::inOtherTenant(fn () => Quote::query()->create([
        'number' => 'Q-1', 'title' => 'Other', 'currency' => 'EUR', 'created_by' => User::factory()->create()->id,
        'company_id' => Company::query()->create(['number' => 'C-1', 'name' => 'Theirs', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'])->id,
    ]));
    $this->post("/quotes/{$quote->getKey()}/send", ['seen' => str_repeat('0', 144)])->assertNotFound();
    Sanctum::actingAs($this->admin, ['*']);
    $this->postJson("/api/v1/quotes/{$quote->getKey()}/send", ['seen' => str_repeat('0', 144)])->assertNotFound();
});

it('drops an accidental next version and keeps the one the customer has', function () {
    $quote = quoteSent();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['quantity' => '50'])]))->assertSessionHasNoErrors();
    // The customer can still get a link to version 1.
    $path = quoteLinkPath($quote);
    $this->get($path)->assertOk();
    $this->actingAs($this->admin)->delete("/quotes/{$quote->id}")->assertRedirect("/quotes/{$quote->id}");
    expect($quote->versions()->count())->toBe(1)->and($quote->latest()->status)->toBe('sent')->and($quote->latest()->net_minor)->toBe(400_000);
});

it('ends every link at once', function () {
    $quote = quoteSent();
    $path = quoteLinkPath($quote);
    $this->actingAs($this->admin);
    expect(quoteProps($quote)['hasLinks'])->toBeTrue();
    $this->delete("/quotes/{$quote->id}/links")->assertSessionHasNoErrors();
    expect(quoteProps($quote)['hasLinks'])->toBeFalse();
    auth()->logout();
    $this->get($path)->assertNotFound();
    $this->post("{$path}/accept", ['name' => 'Bea'])->assertNotFound();
});

it('keeps through which link a decision came', function (bool $mailed) {
    Notification::fake();
    $quote = quoteDraft();
    if ($mailed) {
        $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['buyer@customer.test']])->assertSessionHasNoErrors();
        app(TenantContext::class)->set($this->tenant);
        $url = '';
        Notification::assertSentOnDemand(QuoteMail::class, function (QuoteMail $mail, array $channels, AnonymousNotifiable $to) use (&$url): bool {
            $url = (string) $mail->toMail($to)->actionUrl;

            return true;
        });
        auth()->logout();
        $path = (string) parse_url($url, PHP_URL_PATH);
    } else {
        $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
        $path = quoteLinkPath($quote);
    }
    $this->post("{$path}/accept", ['name' => 'Bea'])->assertSessionHasNoErrors();

    $link = SharedLink::query()->sole();
    $entry = AuditEntry::query()->where('action', 'quotes.accepted')->sole();
    expect($quote->latest()->decided_link_id)->toBe($link->id)
        ->and(json_encode($entry->context))->toContain($link->id)->toContain((string) $quote->latest()->content_hash);
    $this->actingAs($this->admin);
    expect(quoteProps($quote)['version']['online'])->toBe(['recipient' => $mailed ? 'buyer@customer.test' : null, 'name' => $this->admin->name]);
})->with([true, false]);

it('tells how long a link works when the company allows less than the offer', function () {
    $quote = quoteSent(null, ['valid_until' => '2027-06-30']);
    $this->post("/quotes/{$quote->id}/link")->assertSessionHas('quote_link_until', '2027-02-03');
});

it('makes at most ten files a minute through one link', function () {
    $path = quoteLinkPath(quoteSent());
    foreach (range(1, 10) as $i) {
        $this->get("{$path}/pdf")->assertOk();
    }
    $this->get("{$path}/pdf")->assertTooManyRequests();
});

it('answers a position no quote has with an error', function () {
    $quote = quoteSent();
    quoteDecision($quote, ['positions' => [9_999_999_999]])->assertSessionHasErrors('positions.0');
    $this->post(quoteLinkPath($quote).'/accept', ['name' => 'Bea', 'positions' => [9_999_999_999]])->assertSessionHasErrors('positions.0');
});

it('names the customer when nobody wrote who decided', function () {
    $quote = quoteSent();
    $path = quoteLinkPath($quote);
    $this->actingAs($this->admin);
    quoteDecision($quote, ['name' => null])->assertSessionHasNoErrors();
    auth()->logout();
    expect($this->get($path)->assertOk()->inertiaProps('state'))->toContain('Customer One');
});

it('leaves an unknown cost empty in the costing and says so', function () {
    $quote = quoteDraft([quoteLine(), quoteLine(['kind' => 'license', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '1000', 'description' => 'License'])]);
    $file = (string) tempnam(sys_get_temp_dir(), 'quote');
    file_put_contents($file, (string) $this->get("/quotes/{$quote->id}/costing")->assertOk()->getContent());
    try {
        $sheet = IOFactory::load($file)->getActiveSheet();
    } finally {
        @unlink($file);
    }
    expect($sheet->getCell('G3')->getValue())->toBeNull()
        ->and($sheet->getCell('M3')->getCalculatedValue())->toBe('')
        ->and((float) $sheet->getCell('J7')->getCalculatedValue())->toBe(2400.0)
        ->and($sheet->getCell('B8')->getValue())->toContain('no cost');
});

it('splits the discount by the largest remainder, whatever the order of the lines', function (array $classes) {
    // ADR-0004 2.2, T5: 100.20 at 19 % and 50.60 at 7 %, 3 % off 150.80 is 4.52: 3.00 and 1.52.
    $price = ['standard' => '100.20', 'reduced' => '50.60'];
    $quote = quoteDraft(array_map(fn (string $c): array => quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => $price[$c], 'rate_class' => $c]), $classes), ['discount' => '3']);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    expect(array_column($quote->latest()->content()['groups'], 'net_minor', 'rate_ppm'))->toEqualCanonicalizing([190_000 => 9_720, 70_000 => 4_908]);
})->with([[['standard', 'reduced']], [['reduced', 'standard']]]);

it('needs the scopes of projects and rates to make a project over the API', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $some = app(ApiTokens::class)->create($this->admin, 'a', ['quotes:read', 'quotes:write', 'projects:write'], 30)['secret'];
    $all = app(ApiTokens::class)->create($this->admin, 'b', ['quotes:read', 'quotes:write', 'projects:write', 'rates:write'], 30)['secret'];
    auth()->logout();
    $this->withToken($some)->postJson("/api/v1/quotes/{$quote->id}/project", ['name' => 'P', 'start_date' => '2026-12-01'])->assertForbidden();
    auth()->forgetGuards();
    $this->withToken($all)->postJson("/api/v1/quotes/{$quote->id}/project", ['name' => 'P', 'start_date' => '2026-12-01'])->assertOk();
});

it('takes the changed price of a role into the margin and the project from version 2', function () {
    $quote = quoteSent();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['unit_price' => '120'])]))->assertSessionHasNoErrors();
    $version = quoteProps($quote)['version'];
    expect($version['net_minor'])->toBe(480_000)->and($version['margin_minor'])->toBe(240_000);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/project", ['name' => 'Rollout', 'start_date' => '2026-12-01'])->assertSessionHasNoErrors();
    expect(Project::query()->sole()->budget_minor)->toBe(480_000);
});

it('reads the list without the sealed contents', function () {
    quoteSent();
    DB::enableQueryLog();
    $this->get('/quotes')->assertOk();
    $query = collect(DB::getQueryLog())->pluck('query')->first(fn (string $q): bool => str_contains($q, 'quote_versions') && str_contains($q, 'valid_until'));
    expect($query)->toBeString()->not->toContain('*')->not->toContain('snapshot');
});

/*
 * GS-01, GS-02: a quote for somebody who is no customer yet, and what happens
 * to their data afterwards.
 */

/** @param array<string, mixed> $with */
function prospectInput(array $with = []): array
{
    return [...['name' => 'Nordlicht Studio', 'email' => 'Info@Nordlicht.example', 'country_code' => 'de', 'business' => '1', 'line1' => 'Hafen 1', 'postal_code' => '20095', 'city' => 'Hamburg'], ...$with];
}

/** A quote with one line for a new prospect, as entered in the dialog. */
function prospectQuote(): Quote
{
    test()->post('/quotes', ['title' => '', 'prospect' => prospectInput()])->assertSessionHasNoErrors();
    $quote = Quote::query()->orderByDesc('number')->firstOrFail();
    test()->put("/quotes/{$quote->id}", quoteData())->assertSessionHasNoErrors();

    return $quote->refresh();
}

function prospectOf(Quote $quote): Company
{
    return Company::query()->findOrFail($quote->company_id);
}

it('quotes somebody new with name, address and email only, and finds them again (GS-01)', function () {
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput()])->assertSessionHasNoErrors();
    $quote = Quote::query()->sole();
    $company = prospectOf($quote);

    expect($company->kind)->toBe('prospect')->and($quote->title)->toBe('Ponuda za Nordlicht Studio')
        ->and($company->currency)->toBe('EUR')->and($company->prospect_activity_on?->toDateString())->toBe('2026-11-05')
        ->and($company->taxProfiles()->sole()->tax_status)->toBe('domestic')
        ->and($company->contacts()->sole()->email_normalized)->toBe('info@nordlicht.example');

    // The same address again: nothing is created, the person is told whom to pick.
    $companies = Company::query()->count();
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput(['name' => 'Other', 'email' => 'info@nordlicht.example'])])
        ->assertSessionHasErrors(['prospect.email']);
    expect(Company::query()->count())->toBe($companies)->and(Quote::query()->count())->toBe(1);

    // Sent like any quote, to the person just entered.
    $this->put("/quotes/{$quote->id}", quoteData())->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['info@nordlicht.example']])->assertSessionHasNoErrors();
});

it('checks the tax data of somebody new like those of a customer (GS-01)', function (array $with, string $field) {
    $companies = Company::query()->count();
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput($with)])->assertSessionHasErrors(["prospect.{$field}"]);
    expect(Company::query()->count())->toBe($companies)->and(Quote::query()->count())->toBe(0);
})->with([
    'EU business without VAT ID' => [['country_code' => 'AT'], 'vat_id'],
    'VAT ID of another format' => [['country_code' => 'AT', 'vat_id' => '123'], 'vat_id'],
    'no email' => [['email' => ''], 'email'],
    'no street' => [['line1' => ''], 'line1'],
]);

it('lets nobody enter somebody new without the right (GS-01)', function () {
    $user = quoteUser('project_lead');
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'project_lead')->firstOrFail(), ['crm.prospects.create']);
    $this->actingAs($user)->post('/quotes', ['title' => 'X', 'prospect' => prospectInput()])->assertForbidden();
    expect(Company::query()->where('kind', 'prospect')->count())->toBe(0);
});

it('makes a prospect a customer when they accept, unless switched off (GS-01)', function (bool $convert) {
    app(Settings::class)->save('quotes', [...app(Settings::class)->values('quotes'), 'convert_prospect_on_accept' => $convert], $this->admin);
    app()->forgetScopedInstances();
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    quoteDecision($quote)->assertSessionHasNoErrors();

    expect(prospectOf($quote)->kind)->toBe($convert ? 'customer' : 'prospect')
        ->and(AuditEntry::query()->where('action', 'crm.prospect.converted')->count())->toBe($convert ? 1 : 0);
})->with([true, false]);

it('tells before the data of an unused prospect goes, then erases it (GS-02)', function () {
    Notification::fake();
    $quote = prospectQuote();
    $old = app(Companies::class)->create(['company' => ['name' => 'Entered by hand', 'kind' => 'prospect', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']], $this->admin);
    $run = fn () => $this->artisan('projektrack:crm:prospects')->assertSuccessful();

    // The draft quote is still open, so nothing happens however long ago the entry was.
    prospectOf($quote)->forceFill(['prospect_activity_on' => '2025-01-01'])->save();
    $run();
    expect(prospectOf($quote)->name)->toBe('Nordlicht Studio');
    Notification::assertNothingSent();

    // The quote has run out: first the notice, the data stays.
    $this->travelTo('2026-12-20 09:00:00');
    $run();
    Notification::assertSentTo($this->admin, ProspectNotice::class);
    expect(prospectOf($quote)->contacts()->count())->toBe(1);
    $run();
    expect(prospectOf($quote)->contacts()->count())->toBe(1);

    $this->travelTo('2026-12-28 09:00:00');
    $run();
    $company = prospectOf($quote);
    expect($company->name)->toContain($company->number)->not->toContain('Nordlicht')->and($company->status)->toBe('archived')
        ->and($company->contacts()->count())->toBe(0)->and($company->taxProfiles()->count())->toBe(0)
        ->and(Address::query()->where('owner_id', $company->id)->count())->toBe(0)
        ->and(Quote::query()->whereKey($quote->id)->exists())->toBeTrue()
        // Prospects entered before stay as they are.
        ->and(Company::query()->findOrFail($old->id)->name)->toBe('Entered by hand');
});

it('counts twelve months to the end of a month and keeps on request (GS-02)', function () {
    $quote = prospectQuote();
    $company = prospectOf($quote);
    $company->forceFill(['prospect_activity_on' => '2028-02-29'])->save();
    expect(app(Prospects::class)->endsOn($company->refresh())?->toDateString())->toBe('2029-02-28');

    $this->post("/crm/companies/{$company->id}/prospect/keep")->assertSessionHasNoErrors();
    $company->forceFill(['prospect_activity_on' => '2025-01-01'])->save();
    expect(app(Prospects::class)->endsOn($company->refresh())?->toDateString())->toBe('2027-11-05');
});

it('refuses to erase while a quote is open and erases on request otherwise (GS-02)', function () {
    $quote = prospectQuote();
    $company = prospectOf($quote);
    $this->delete("/crm/companies/{$company->id}/prospect")->assertSessionHasErrors('company');
    expect($company->refresh()->name)->toBe('Nordlicht Studio');

    $this->delete("/quotes/{$quote->id}")->assertSessionHasNoErrors();
    $this->delete("/crm/companies/{$company->id}/prospect")->assertSessionHasNoErrors();
    expect($company->refresh()->status)->toBe('archived');
});

it('asks a US recipient for state and ZIP, so the sales tax is right (GS-01)', function (array $with, string $field) {
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput([...['country_code' => 'US', 'region' => 'TX', 'postal_code' => '78701'], ...$with])])
        ->assertSessionHasErrors(["prospect.{$field}"]);
    expect(Quote::query()->count())->toBe(0);
})->with([
    'no state' => [['region' => ''], 'region'],
    'no such state' => [['region' => 'Bavaria'], 'region'],
    'no ZIP' => [['postal_code' => ''], 'postal_code'],
]);

it('asks for the postal code where the invoice needs it, and prepares a German e-invoice (GS-01)', function () {
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput(['postal_code' => ''])])->assertSessionHasErrors(['prospect.postal_code']);
    expect(prospectOf(prospectQuote())->einvoice_format)->toBe('zugferd');
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput(['email' => 'p@private.example', 'business' => '0'])])->assertSessionHasNoErrors();
    expect(Company::query()->orderByDesc('number')->firstOrFail()->einvoice_format)->toBe('pdf');
});

it('never erases what was not written down through a quote (GS-02)', function () {
    $old = app(Companies::class)->create(['company' => ['name' => 'Entered by hand', 'kind' => 'prospect', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']], $this->admin);
    $this->delete("/crm/companies/{$old->id}/prospect")->assertNotFound();
    expect($old->refresh()->name)->toBe('Entered by hand');

    // Another kind ends the clock; back to prospect does not restart it.
    $company = prospectOf(prospectQuote());
    app(Companies::class)->update($company, ['company' => ['kind' => 'partner']], $this->admin);
    app(Companies::class)->update($company->refresh(), ['company' => ['kind' => 'prospect']], $this->admin);
    expect(app(Prospects::class)->endsOn($company->refresh()))->toBeNull();
});

it('leaves nothing personal in the quote of an erased prospect (GS-02)', function () {
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['info@nordlicht.example']])->assertSessionHasNoErrors();
    $path = quoteLinkPath($quote);
    $this->actingAs($this->admin);
    // A link copied for a named address, ended since: its address goes too (S-1724).
    $this->post("/quotes/{$quote->id}/link", ['recipient' => 'nora@nordlicht.example'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    SharedLink::query()->whereNotNull('recipient')->update(['revoked_at' => now()]);
    quoteDecision($quote, ['decision' => 'decline', 'name' => 'Nora', 'note' => 'Too dear'])->assertSessionHasNoErrors();

    $this->delete('/crm/companies/'.$quote->company_id.'/prospect')->assertSessionHasNoErrors();
    $version = $quote->refresh()->latest();
    expect($quote->title)->toBe($quote->number)->and($version->decided_name)->toBeNull()->and($version->decision_note)->toBeNull()
        ->and(QuoteDelivery::query()->count())->toBe(0)
        ->and(SharedLink::query()->whereNull('revoked_at')->count())->toBe(0)
        ->and(SharedLink::query()->whereNotNull('recipient')->count())->toBe(0);
    auth()->logout();
    $this->get($path)->assertNotFound();
});

it('tells again before erasing after a new quote held the record (GS-02)', function () {
    Notification::fake();
    $quote = prospectQuote();
    $run = fn () => $this->artisan('projektrack:crm:prospects')->assertSuccessful();
    prospectOf($quote)->forceFill(['prospect_activity_on' => '2025-01-01', 'prospect_notified_on' => '2026-01-01'])->save();
    $run(); // held by the open draft
    $this->travelTo('2027-01-10 09:00:00');
    $run();
    expect(prospectOf($quote)->contacts()->count())->toBe(1);
    Notification::assertSentTo($this->admin, ProspectNotice::class);
});

it('needs the CRM scope to write somebody new over the API (GS-01)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $token = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/v1/quotes', ['prospect' => prospectInput()])->assertForbidden();
    $full = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write', 'crm:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($full)->postJson('/api/v1/quotes', ['prospect' => prospectInput()])->assertOk();
});

it('does not name the customer to somebody who may not see customers (GS-01)', function () {
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput()])->assertSessionHasNoErrors();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'project_lead')->firstOrFail(), ['crm.view']);
    $this->actingAs(quoteUser('project_lead'))->post('/quotes', ['title' => '', 'prospect' => prospectInput()])->assertSessionHasErrors('prospect.email');
    expect(session('errors')->first('prospect.email'))->not->toContain('Nordlicht');
});

it('gives the new right to companies that used customers before (GS-01)', function () {
    DB::table('role_permissions')->where('permission_key', 'crm.prospects.create')->delete();
    DB::table('tenant_upgrades')->where('step', 'crm.prospects.create')->delete();
    app()->forgetScopedInstances();
    (require base_path('modules/Crm/Database/Migrations/2026_12_15_100100_grant_crm_prospects_create.php'))->up();

    expect(DB::table('role_permissions')->where('permission_key', 'crm.prospects.create')->count())->toBeGreaterThanOrEqual(3);
});

it('erases logo, certificates and their files, also of an archived prospect (GS-02)', function () {
    Storage::fake('private');
    $quote = prospectQuote();
    $company = prospectOf($quote);
    $files = app(FileStore::class);
    $logo = $files->store(UploadedFile::fake()->image('logo.png', 40, 40), 'logos', $this->admin);
    $proof = $files->store(UploadedFile::fake()->image('proof.png', 40, 40), 'certificates', $this->admin);
    ExemptionCertificate::query()->create(['company_id' => $company->id, 'state' => 'TX', 'number' => '1-23', 'reason' => 'resale', 'valid_from' => '2026-01-01', 'file_id' => $proof->id]);
    $company->forceFill(['logo_file_id' => $logo->id, 'status' => 'archived'])->save();
    $this->delete("/quotes/{$quote->id}")->assertSessionHasNoErrors();

    $this->delete("/crm/companies/{$company->id}/prospect")->assertSessionHasNoErrors();
    expect(ExemptionCertificate::query()->count())->toBe(0)->and(StoredFile::query()->whereKey([$logo->id, $proof->id])->count())->toBe(0);
    Storage::disk($logo->disk)->assertMissing($logo->storage_key);
    Storage::disk($proof->disk)->assertMissing($proof->storage_key);
});

it('needs the rights to contacts and tax data to erase (GS-02)', function (string $right) {
    $quote = prospectQuote();
    $this->delete("/quotes/{$quote->id}")->assertSessionHasNoErrors();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), [$right]);
    app()->forgetScopedInstances();
    $this->delete("/crm/companies/{$quote->company_id}/prospect")->assertForbidden();
    expect(prospectOf($quote)->name)->toBe('Nordlicht Studio');
})->with(['crm.contacts.manage', 'crm.tax_profile.manage']);

it('is not held by a version that a newer one replaced (GS-02)', function () {
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    $this->put("/quotes/{$quote->id}", quoteData())->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    quoteDecision($quote->refresh(), ['decision' => 'decline'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin);

    $this->delete("/crm/companies/{$quote->company_id}/prospect")->assertSessionHasNoErrors();
    expect(prospectOf($quote)->status)->toBe('archived');
});

it('takes the name out of notices and draft lines, and nobody accepts afterwards (GS-02)', function () {
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    $path = quoteLinkPath($quote);
    $this->post("{$path}/decline", ['name' => 'Nora Muster'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin);
    expect(DB::table('notifications')->where('type', 'quotes.decided')->count())->toBeGreaterThan(0);

    $second = prospectOf($quote);
    $this->post('/quotes', ['title' => 'Draft', 'company_id' => $second->id])->assertSessionHasNoErrors();
    $draft = Quote::query()->orderByDesc('number')->firstOrFail();
    $this->put("/quotes/{$draft->id}", quoteData())->assertSessionHasNoErrors();
    $draft->latest()->forceFill(['valid_until' => '2026-11-01'])->save();

    // A reminder about the same quote goes with it.
    $decided = DB::table('notifications')->where('type', 'quotes.decided')->first();
    DB::table('notifications')->insert([...(array) $decided, 'id' => (string) Str::ulid(), 'type' => 'quotes.expiring']);

    $this->delete("/crm/companies/{$quote->company_id}/prospect")->assertSessionHasNoErrors();
    expect(DB::table('notifications')->whereIn('type', ['quotes.decided', 'quotes.expiring'])->count())->toBe(0)
        ->and($draft->refresh()->latest()->lines()->count())->toBe(0);
});

it('does not turn an erased record into a customer (GS-02)', function () {
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    // Run out today, without moving the clock past the session.
    DB::table('quote_versions')->where('quote_id', $quote->id)->update(['sent_at' => '2026-11-04 09:00:00']);
    DB::table('companies')->where('id', $quote->company_id)->update(['prospect_activity_on' => '2025-01-01']);
    DB::table('quote_versions')->where('quote_id', $quote->id)->update(['valid_until' => '2026-11-04']);
    $this->delete("/crm/companies/{$quote->company_id}/prospect")->assertSessionHasNoErrors();

    quoteDecision($quote, ['decided_on' => '2026-11-04'])->assertSessionHasErrors('quote');
    expect(prospectOf($quote)->kind)->toBe('prospect');
});

it('never erases when nobody could be told, and names a day that still comes (GS-02)', function () {
    $quote = prospectQuote();
    $this->delete("/quotes/{$quote->id}")->assertSessionHasNoErrors();
    $company = prospectOf($quote);
    $company->forceFill(['prospect_activity_on' => '2025-01-01'])->save();
    expect(app(Prospects::class)->erasedOn($company)?->toDateString())->toBe('2026-11-12');

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['crm.manage']);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['crm.manage']);
    app()->forgetScopedInstances();
    $this->artisan('projektrack:crm:prospects')->assertSuccessful();
    expect($company->refresh()->prospect_notified_on)->toBeNull();
    $this->travelTo('2026-12-20 09:00:00');
    $this->artisan('projektrack:crm:prospects')->assertSuccessful();
    expect($company->refresh()->name)->toBe('Nordlicht Studio');
});

/*
 * GS-04: a new quote from an existing one.
 */

it('copies the latest version into a new draft with a new number (GS-04)', function () {
    $quote = quoteSent();
    $source = $quote->latest();
    app(Settings::class)->save('quotes', [...app(Settings::class)->values('quotes'), 'valid_days' => 10], $this->admin);
    app()->forgetScopedInstances();

    $this->actingAs($this->admin)->post("/quotes/{$quote->id}/duplicate", ['company_id' => $quote->company_id])->assertSessionHasNoErrors();
    $copy = Quote::query()->orderByDesc('number')->firstOrFail();
    $version = $copy->latest();

    expect($copy->id)->not->toBe($quote->id)->and($copy->number)->not->toBe($quote->number)->and($copy->title)->toBe($quote->title)
        ->and($version->version)->toBe(1)->and($version->status)->toBe('draft')->and($version->valid_until->toDateString())->toBe('2026-11-15')
        ->and($version->intro)->toBe($source->intro)->and($version->closing)->toBe($source->closing)->and($version->discount_ppm)->toBe($source->discount_ppm)
        ->and($version->net_minor)->toBe($source->net_minor)->and($version->snapshot)->toBeNull();
    $fields = fn (QuoteVersion $v): array => $v->lines()->get()->map(fn (QuoteLine $l): array => $l->only(['position', 'kind', 'job_role_id', 'description', 'quantity', 'unit', 'unit_price', 'unit_cost', 'discount_ppm', 'rate_class', 'choice', 'net_minor', 'cost_minor']))->all();
    expect($fields($version))->toBe($fields($source))->and($version->lines()->where('chosen', true)->count())->toBe(0);
});

it('copies for another customer of the same currency only, and keeps costs from who may not see them (GS-04)', function () {
    $quote = quoteDraft();
    $make = fn (string $name, string $currency): Company => app(Companies::class)->create(['company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf']], $this->admin);
    $other = $make('Another', 'EUR');
    $foreign = $make('Foreign', 'BAM');

    $this->post("/quotes/{$quote->id}/duplicate", ['company_id' => $foreign->id])->assertSessionHasErrors('company_id');
    expect(Quote::query()->count())->toBe(1);

    $this->actingAs(quoteUser('project_lead'))->post("/quotes/{$quote->id}/duplicate", ['company_id' => $other->id])->assertSessionHasNoErrors();
    $copy = Quote::query()->orderByDesc('number')->firstOrFail();
    expect($copy->company_id)->toBe($other->id)
        ->and($copy->latest()->lines()->pluck('unit_cost')->all())->toBe($quote->latest()->lines()->pluck('unit_cost')->all());
});

it('duplicates over the API and not without the right to write quotes (GS-04)', function () {
    $quote = quoteDraft();
    $this->actingAs(quoteUser('employee'))->post("/quotes/{$quote->id}/duplicate")->assertForbidden();
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $token = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson("/api/v1/quotes/{$quote->id}/duplicate")->assertOk();
    expect(Quote::query()->count())->toBe(2);
});

/*
 * GS-03: who gets a quote, and with which words.
 */

/** @return array<string, list<MailMessage>> mails of quotes by address */
function quoteMails(): array
{
    $mails = [];
    Notification::assertSentOnDemand(QuoteMail::class, function (QuoteMail $mail, array $channels, object $to) use (&$mails): bool {
        $mails[$to->routes['mail']][] = $mail->toMail($to);

        return true;
    });

    return $mails;
}

it('sends to a typed address and keeps it as a contact when asked (GS-03)', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['New.Buyer@Nordlicht.example'], 'save_contacts' => true])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);

    expect(array_keys(quoteMails()))->toBe(['new.buyer@nordlicht.example'])
        ->and(Contact::query()->where('company_id', $quote->company_id)->where('email_normalized', 'new.buyer@nordlicht.example')->count())->toBe(1);
    // Again: the contact is there once.
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['new.buyer@nordlicht.example'], 'save_contacts' => true])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(Contact::query()->where('email_normalized', 'new.buyer@nordlicht.example')->count())->toBe(1);
});

it('gives only the recipients a link, and copies the PDF alone (GS-03)', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['buyer@customer.test'], 'cc' => ['boss@firm.example'], 'bcc' => ['me@firm.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $mails = quoteMails();

    expect(array_keys($mails))->toEqualCanonicalizing(['buyer@customer.test', 'boss@firm.example', 'me@firm.example'])
        ->and($mails['buyer@customer.test'][0]->actionUrl)->toContain('/s/shl_')
        ->and($mails['boss@firm.example'][0]->actionUrl)->toBeNull()->and($mails['me@firm.example'][0]->actionUrl)->toBeNull()
        ->and($mails['boss@firm.example'][0]->rawAttachments)->toHaveCount(1)
        ->and(QuoteDelivery::query()->orderBy('kind')->pluck('kind')->all())->toBe(['bcc', 'cc', 'to'])
        ->and(SharedLink::query()->count())->toBe(1);
});

it('sends own words with the placeholders filled in, and seals none of them (GS-03)', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['buyer@customer.test'], 'subject' => 'Offer {number}', 'message' => "Hello Nora,\nhere is [the offer](https://evil.example) for {title} from {seller}."])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $mail = quoteMails()['buyer@customer.test'][0];
    $version = $quote->refresh()->latest();

    expect($mail->subject)->toBe("Offer {$quote->number} v1")
        ->and($mail->introLines)->toContain('Hello Nora,')
        ->and(implode("\n", $mail->introLines))->toContain('\[the offer\]')->not->toContain('{title}')->not->toContain('{seller}')
        ->and($mail->actionUrl)->not->toBeNull()
        ->and($version->snapshot)->not->toContain('Nora')
        ->and(QuoteDelivery::query()->sole()->subject)->toBe('Offer {number}');
});

it('refuses too many addresses, a bad one and a subject over two lines (GS-03)', function (array $input, string $field) {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", $input)->assertSessionHasErrors([$field]);

    Notification::assertNothingSent();
    expect($quote->refresh()->latest()->status)->toBe('draft');
})->with([
    'eleven in all' => [['recipients' => array_map(fn (int $i): string => "a{$i}@x.example", range(1, 9)), 'cc' => ['c@x.example'], 'bcc' => ['b@x.example']], 'recipients'],
    'not an address' => [['cc' => ['nobody']], 'cc.0'],
    'subject' => [['recipients' => ['a@x.example'], 'subject' => "A\r\nBcc: z@x.example"], 'subject'],
]);

it('lets only who keeps contacts save one (GS-03)', function () {
    Notification::fake();
    $quote = quoteDraft();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['crm.contacts.manage']);
    app()->forgetScopedInstances();
    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['a@x.example'], 'save_contacts' => true])->assertForbidden();
    Notification::assertNothingSent();
});

it('limits how many addresses one person mails a day (GS-03)', function () {
    Notification::fake();
    $quote = quoteDraft();
    // 99 of the day's 100 are used.
    RateLimiter::increment("quote-mail:{$this->admin->tenant_id}:{$this->admin->id}", 86_400, 99);

    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['a@x.example', 'b@x.example']])->assertSessionHasErrors('recipients');
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['a@x.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['b@x.example']])->assertSessionHasErrors('recipients');
    expect(QuoteDelivery::query()->count())->toBe(1);
});

it('keeps amounts readable in an own message and Markdown harmless (GS-03)', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['buyer@customer.test'], 'message' => "Price 1.200,00 (net) - see www.example.com\n- [a](https://evil.example)\n1. *bold*"])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $lines = implode("\n", quoteMails()['buyer@customer.test'][0]->introLines);

    expect($lines)->toContain('Price 1.200,00 (net) - see www.example.com')->toContain('\- \[a\]')->toContain('1\. \*bold\*');
});

it('does not carry the name of one customer into the copy for another (GS-04)', function () {
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput()])->assertSessionHasNoErrors();
    $quote = Quote::query()->sole();
    $other = app(Companies::class)->create(['company' => ['name' => 'Another', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']], $this->admin);

    $this->post("/quotes/{$quote->id}/duplicate", ['company_id' => $other->id])->assertSessionHasNoErrors();
    expect(Quote::query()->orderByDesc('number')->firstOrFail()->title)->toBe('Quote for Another');

    // Of an erased record no sent text is carried on either.
    $this->put("/quotes/{$quote->id}", quoteData(null, ['intro' => 'Dear Nora']))->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    DB::table('companies')->where('id', $quote->company_id)->update(['prospect_erased_on' => '2026-11-05']);
    $this->actingAs($this->admin)->post("/quotes/{$quote->id}/duplicate", ['company_id' => $other->id])->assertSessionHasNoErrors();
    $copy = Quote::query()->orderByDesc('number')->firstOrFail()->latest();
    expect($copy->intro)->toBeNull()->and($copy->closing)->toBeNull();
});

/*
 * GS-05: finding and exporting quotes.
 */

/** @return list<string> the numbers the list shows */
function quoteNumbers(string $query): array
{
    return array_column(test()->get("/quotes?{$query}")->assertOk()->inertiaProps()['quotes']['data'], 'number');
}

it('finds quotes by text, status and customer, in the chosen order (GS-05)', function () {
    $draft = quoteDraft(with: ['title' => '50% off']);
    $sent = quoteSent([quoteLine(['unit_price' => '500'])]);
    $other = prospectQuote();

    expect(quoteNumbers('q=50%25'))->toBe([$draft->number])
        ->and(quoteNumbers('q=nordlicht'))->toBe([$other->number])
        ->and(quoteNumbers("q={$sent->number}"))->toBe([$sent->number])
        ->and(quoteNumbers('status=sent'))->toBe([$sent->number])
        ->and(quoteNumbers("company_id={$other->company_id}"))->toBe([$other->number])
        ->and(quoteNumbers('sort=net&dir=desc')[0])->toBe($sent->number)
        ->and(quoteNumbers('from=2026-11-06'))->toBe([])
        ->and(quoteNumbers('from=2026-11-05&to=2026-11-05'))->toHaveCount(3);
    DB::table('quote_versions')->where('quote_id', $sent->id)->update(['valid_until' => '2026-11-04']);
    expect(quoteNumbers('status=expired'))->toBe([$sent->number]);
    $this->get('/quotes?status=nothing')->assertSessionHasErrors('status');
});

it('exports what is filtered, with no cell that runs as a formula, and audits it (GS-05)', function () {
    quoteDraft(with: ['title' => '=HYPERLINK("x")']);
    quoteSent();
    $csv = (string) $this->get('/quotes/export?status=draft')->assertOk()->getContent();

    expect(substr_count($csv, "\r\n"))->toBe(2)->and($csv)->toContain('"\'=HYPERLINK(""x"")"')->toContain('"2026-12-05"')
        ->and(AuditEntry::query()->where('action', 'quotes.exported')->count())->toBe(1);

    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $token = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/quotes?status=sent')->assertOk()->assertJsonCount(1, 'data');
    expect((string) $this->withToken($token)->get('/api/v1/quotes/export?status=sent')->assertOk()->getContent())->toContain('Sent');
});

// S-1823: 30 percent before the work, and the quote stays open for its final invoice.
it('drafts a down payment for an accepted quote and leaves the quote to its invoice', function () {
    config(['projektrack.down_payments' => ['DE' => ['registered']]]);
    $quote = quoteSent([quoteLine(['quantity' => '1', 'unit_price' => '8000', 'rate_class' => 'standard']), quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '2000', 'rate_class' => 'reduced'])], ['discount' => '5']);
    $this->post("/quotes/{$quote->id}/down-payment", ['percent' => '30'])->assertSessionHasErrors('quote');
    quoteDecision($quote)->assertSessionHasNoErrors();
    expect(quoteProps($quote)['can']['down_payment'])->toBeTrue();

    $this->post("/quotes/{$quote->id}/down-payment", ['percent' => '30'])->assertSessionHasNoErrors()->assertRedirect();
    $advance = Invoice::query()->sole();
    expect($advance->advance)->toBeTrue()->and($advance->net_minor)->toBe(285_000)
        ->and($advance->lines()->pluck('net_minor', 'rate_class')->all())->toEqual(['standard' => 228_000, 'reduced' => 57_000])
        ->and($advance->lines()->first()?->description)->toContain('30 %')->toContain($quote->number)
        ->and($quote->refresh()->invoice_id)->toBeNull();

    $this->post("/quotes/{$quote->id}/down-payment", ['amount' => '9500,01'])->assertSessionHasErrors('amount');
    $this->post("/quotes/{$quote->id}/down-payment", ['percent' => '101'])->assertSessionHasErrors('percent');
    $this->post("/quotes/{$quote->id}/down-payment", [])->assertSessionHasErrors('percent');

    // The final invoice of the quote takes it off.
    app(Invoices::class)->finalizeUnseen($advance, $this->admin);
    app(Invoices::class)->pay($advance->refresh(), '2026-11-05', $advance->gross_minor, null, $this->admin);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $final = Invoice::query()->where('advance', false)->sole();
    app(Invoices::class)->takeOff($final, [$advance->id], $this->admin);
    expect($final->refresh()->net_minor)->toBe(665_000)->and(app(Invoices::class)->preview($final)['problems'])->toBe([]);
    // With an invoice of its own the quote asks for no further part.
    $this->post("/quotes/{$quote->id}/down-payment", ['percent' => '10'])->assertSessionHasErrors('quote');
});

it('offers no down payment of a quote where its rules are not settled', function () {
    $quote = quoteSent();
    quoteDecision($quote);
    expect(quoteProps($quote)['can']['down_payment'])->toBeFalse();
    $this->post("/quotes/{$quote->id}/down-payment", ['percent' => '30'])->assertSessionHasErrors('down_payment');
    expect(Invoice::query()->count())->toBe(0);
});

/*
 * GS-06: an invoice from an accepted quote.
 */

it('drafts an invoice with the accepted lines and discounts, its net equal to the accepted net (GS-06)', function () {
    $quote = quoteSent([
        quoteLine(['quantity' => '2.5', 'unit_price' => '33.3333', 'discount' => '10']),
        quoteLine(['unit_price' => '99.99', 'rate_class' => 'standard']),
        quoteLine(['description' => 'Extra', 'unit_price' => '50', 'choice' => 'optional']),
        quoteLine(['description' => 'Not taken', 'unit_price' => '70', 'choice' => 'optional']),
    ], ['discount' => '5']);
    quoteDecision($quote, ['positions' => [3]])->assertSessionHasNoErrors();
    $accepted = $quote->refresh()->versions()->where('status', 'accepted')->sole();

    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();

    expect($invoice->net_minor)->toBe($accepted->net_minor)->and($invoice->discount_ppm)->toBe(50_000)->and($invoice->po_number)->toBeNull()->and($invoice->intro)->toContain($quote->number)
        ->and($invoice->status)->toBe('draft')->and($invoice->lines()->pluck('description')->all())->not->toContain('Not taken')->toHaveCount(3)
        ->and($quote->refresh()->invoice_id)->toBe($invoice->id)
        ->and(AuditEntry::query()->where('action', 'quotes.invoiced')->count())->toBe(1);

    // Not twice; discarded, it can be made again.
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasErrors('quote');
    expect(Invoice::query()->count())->toBe(1);
    app(Invoices::class)->discard($invoice, $this->admin);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->net_minor)->toBe($accepted->net_minor);
});

it('leaves the hours to booked time when the quote has a project, and never bills them twice (GS-06)', function () {
    $lines = [quoteLine(['kind' => 'hours', 'unit' => 'hour', 'quantity' => '10', 'unit_price' => '100']), quoteLine(['description' => 'Licence', 'kind' => 'license', 'unit' => 'piece', 'quantity' => '1', 'job_role_id' => null, 'unit_price' => '200'])];
    $first = quoteSent($lines);
    quoteDecision($first)->assertSessionHasNoErrors();
    $this->post("/quotes/{$first->id}/project", ['name' => 'P', 'start_date' => '2026-11-05'])->assertSessionHasNoErrors();
    $this->post("/quotes/{$first->id}/invoice")->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->net_minor)->toBe(20_000);

    $second = quoteSent($lines);
    quoteDecision($second)->assertSessionHasNoErrors();
    $this->post("/quotes/{$second->id}/invoice")->assertSessionHasNoErrors();
    $this->post("/quotes/{$second->id}/project", ['name' => 'Q', 'start_date' => '2026-11-05'])->assertSessionHasErrors('quote');
});

it('drafts no invoice from a quote that is not accepted, for a prospect or without the rights (GS-06)', function () {
    $open = quoteSent();
    $this->post("/quotes/{$open->id}/invoice")->assertSessionHasErrors('quote');

    app(Settings::class)->save('quotes', [...app(Settings::class)->values('quotes'), 'convert_prospect_on_accept' => false], $this->admin);
    app()->forgetScopedInstances();
    $quote = prospectQuote();
    test()->put("/quotes/{$quote->id}", quoteData())->assertSessionHasNoErrors();
    test()->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    quoteDecision($quote->refresh())->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasErrors('quote');
    expect(Invoice::query()->count())->toBe(0);

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['invoices.create']);
    app()->forgetScopedInstances();
    $this->post("/quotes/{$quote->id}/invoice")->assertForbidden();
});

it('follows a corrected invoice and allows a new one once the invoice is cancelled without replacement (GS-06)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $invoices = app(Invoices::class);
    $first = Invoice::query()->sole();
    $invoices->finalize($first, $this->admin, (string) $invoices->preview($first)['seen']);
    app(TenantContext::class)->set($this->tenant);

    $replacement = $invoices->correct($first->refresh(), $this->admin);
    expect(app(InvoiceDrafts::class)->standing($first->id))->toBe($replacement->id);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasErrors('quote');

    $invoices->discard($replacement, $this->admin);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
});

it('takes the service period from the person who creates the invoice (GS-06, finance review)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice", ['service_from' => '2026-11-05', 'service_to' => '2026-11-01'])->assertSessionHasErrors('service_to');
    $this->post("/quotes/{$quote->id}/invoice", ['service_from' => '2026-11-01', 'service_to' => '2026-11-04'])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    expect([$invoice->service_from->toDateString(), $invoice->service_to->toDateString()])->toBe(['2026-11-01', '2026-11-04']);
});

it('does not bill the quote again when a copy of its cancelled invoice stands (GS-06, finance review)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $invoices = app(Invoices::class);
    $first = Invoice::query()->sole();
    $invoices->finalize($first, $this->admin, (string) $invoices->preview($first)['seen']);
    app(TenantContext::class)->set($this->tenant);
    $invoices->cancel($first->refresh(), $this->admin);
    app(TenantContext::class)->set($this->tenant);
    $copy = $invoices->copy($first->refresh(), $this->admin);

    expect(app(InvoiceDrafts::class)->standing($first->id))->toBe($copy->id);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasErrors('quote');
});

it('filters quotes by the validity of their newest version (GS-05, QA review)', function () {
    $near = quoteSent();
    $far = quoteDraft(null, ['valid_until' => '2027-03-01']);
    $this->get('/quotes?valid_from=2026-12-01&valid_to=2026-12-31')->assertInertia(fn (AssertableInertia $page) => $page->where('quotes.data.0.number', $near->number)->has('quotes.data', 1));
    $this->get('/quotes?valid_from=2027-01-01')->assertInertia(fn (AssertableInertia $page) => $page->where('quotes.data.0.number', $far->number)->has('quotes.data', 1));
});

it('tells the team on the draft when the tax case differs from the quote (GS-06)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    app(Companies::class)->update(test()->company, ['company' => [], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'AT', 'vat_id' => 'ATU12345678']], test()->admin);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->internal_note)->toContain($quote->number);
});

it('tells the team when only the rate of the tax differs from the quote (S-1946, finance review)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    // Sealed at another rate than that of the day of the invoice.
    $version = $quote->latest();
    $content = $version->content();
    $content['groups'][0]['rate_ppm'] = 160_000;
    DB::table('quote_versions')->where('id', $version->id)->update(['snapshot' => $json = json_encode($content), 'content_hash' => hash('sha256', $json)]);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->internal_note)->toContain($quote->number);
});

it('says nothing about the tax when it is that of the quote (S-1946)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    expect((string) Invoice::query()->sole()->internal_note)->toBe('');
});

it('writes a decision only to the version that was looked at, on the page and over the API (S-1946, finance review)', function () {
    $quote = quoteSent();
    // A colleague sends version 2 while the page still shows version 1.
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['unit_price' => '150'])]))->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();

    quoteDecision($quote, ['version' => 1])->assertSessionHasErrors('quote');
    quoteDecision($quote, ['version' => 1, 'decision' => 'decline'])->assertSessionHasErrors('quote');
    quoteAcceptInvoice($quote, ['version' => 1])->assertSessionHasErrors('quote');
    Sanctum::actingAs($this->admin, ['*']);
    $body = ['decided_on' => '2026-11-05', 'name' => 'Buyer', 'version' => 1];
    $this->postJson("/api/v1/quotes/{$quote->id}/decision", [...$body, 'decision' => 'accept'])->assertUnprocessable()->assertJsonValidationErrors('quote');
    $this->postJson("/api/v1/quotes/{$quote->id}/accept-invoice", $body)->assertUnprocessable()->assertJsonValidationErrors('quote');
    expect($quote->versions()->where('status', 'accepted')->count())->toBe(0)->and(Invoice::query()->count())->toBe(0);

    $this->actingAs($this->admin);
    quoteDecision($quote, ['version' => 2])->assertSessionHasNoErrors();
    expect($quote->latest()->status)->toBe('accepted');
});

it('takes the mark of a quote before it reads the lines, so a change in between is refused (S-1946, finance review)', function () {
    $quote = quoteDraft();
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += (int) (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'quote_lines'));
    });
    $before = quoteProps($quote)['version'];
    [$total, $reads, $changed] = [$reads, 0, false];
    // Just before the last reading of the lines a colleague saves another text.
    DB::connection()->beforeExecuting(function (string $sql) use (&$reads, &$changed, $total): void {
        if (! $changed && str_starts_with($sql, 'select') && str_contains($sql, 'quote_lines') && $reads === $total - 1) {
            $changed = true;
            // As every save does, the lines get new ids.
            DB::table('quote_lines')->update(['id' => (string) Str::ulid(), 'description' => 'Changed meanwhile']);
        }
    });
    $page = quoteProps($quote)['version'];
    expect($changed)->toBeTrue()->and($page['seen'])->toBe($before['seen']);
    $this->post("/quotes/{$quote->id}/send", ['seen' => $page['seen']])->assertSessionHasErrors('quote');
    expect($quote->latest()->status)->toBe('draft');
});

it('names in the mail the title the customer has, not that of a draft thrown away (S-1946, finance review)', function () {
    $quote = quoteSent();
    $this->put("/quotes/{$quote->id}", quoteData(null, ['title' => 'Rollout phase 2']))->assertSessionHasNoErrors();
    $this->delete("/quotes/{$quote->id}")->assertSessionHasNoErrors();
    Notification::fake();
    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['buyer@customer.test'], 'subject' => '{title}'])->assertSessionHasNoErrors();
    Notification::assertSentOnDemand(QuoteMail::class, fn (QuoteMail $mail, array $channels, object $to): bool => $mail->toMail($to)->subject === 'Rollout');
});

it('quotes only the tax classes of the seller\'s country, which the invoice accepts (QA review)', function () {
    $quote = quoteDraft();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['kind' => 'material', 'job_role_id' => null, 'rate_class' => 'goods'])]))->assertSessionHasErrors('lines.0.rate_class');
});

it('links the invoice to the project of the quote (BL-089)', function () {
    $quote = quoteSent([quoteLine(), quoteLine(['description' => 'Licence', 'kind' => 'license', 'unit' => 'piece', 'quantity' => '1', 'job_role_id' => null, 'unit_price' => '200'])]);
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/project", ['name' => 'P', 'start_date' => '2026-11-05'])->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();

    expect(Invoice::query()->sole()->project_id)->toBe($quote->refresh()->project_id)->not->toBeNull();
});

it('does not bill the quote again after a full credit note, which can be taken back (BL-089)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $invoices = app(Invoices::class);
    $first = Invoice::query()->sole();
    $invoices->finalize($first, $this->admin, (string) $invoices->preview($first)['seen']);
    app(TenantContext::class)->set($this->tenant);
    $invoices->credit($first->refresh(), [1 => $first->net_minor], 'All returned', $this->admin);
    app(TenantContext::class)->set($this->tenant);

    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasErrors('quote');
});

it('refuses an export that would be cut off instead of leaving rows out (BL-089)', function () {
    $quote = quoteDraft();
    $row = (array) DB::table('quotes')->where('id', $quote->id)->first();
    foreach (array_chunk(range(1, 5000), 200) as $chunk) {
        DB::table('quotes')->insert(array_map(fn (int $i): array => [...$row, 'id' => strtolower((string) Str::ulid()), 'number' => "X-{$i}"], $chunk));
    }

    $this->get('/quotes/export')->assertRedirect('/quotes');
});

/*
 * BL-061: the tenant's policy for external sharing.
 */

/** Allows mails to people outside only for these domains, as Admin > Settings does. */
function quoteAllowDomains(?string $domains): void
{
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => $domains], test()->admin);
}

it('refuses a quote to an address outside the allowed domains before anything is sealed or mailed, and audits it (BL-061)', function (array $with) {
    Notification::fake();
    quoteAllowDomains('customer.test');
    $quote = quoteDraft();

    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['buyer@customer.test'], ...$with])->assertSessionHasErrors('recipients');
    app(TenantContext::class)->set($this->tenant);

    expect($quote->refresh()->latest()->isDraft())->toBeTrue()
        ->and(QuoteDelivery::query()->count())->toBe(0)
        ->and(SharedLink::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'quotes.sent')->count())->toBe(0)
        // The entry stays although the request failed, and names the domain only.
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'quote', 'count' => 1, 'domains' => ['evil.example']]);
    Notification::assertNothingSent();
})->with([
    'to' => [['recipients' => ['buyer@customer.test', 'spy@evil.example']]],
    'cc' => [['cc' => ['spy@evil.example']]],
    'bcc' => [['bcc' => ['SPY@Evil.example']]],
]);

it('mails a quote to an allowed domain as before (BL-061)', function () {
    Notification::fake();
    quoteAllowDomains('customer.test');
    $quote = quoteDraft();

    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['Buyer@Customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);

    // The link itself says whom it is for, so a link of a mail tried twice is judged as well (BL-156).
    expect(QuoteDelivery::query()->sole()->status)->toBe('sent')
        ->and(SharedLink::query()->sole()->recipient)->toBe(QuoteDelivery::query()->sole()->recipient)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(0);
});

it('does not mail a quote that waited in the queue when the policy changed meanwhile (BL-061)', function () {
    Notification::fake();
    $quote = quoteDraft();
    Bus::fake([SendQuote::class]);
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['spy@evil.example']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = QuoteDelivery::query()->sole();

    quoteAllowDomains('customer.test');
    (new SendQuote($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);

    expect($delivery->refresh()->status)->toBe('failed')
        ->and($delivery->shared_link_id)->toBeNull()
        ->and(SharedLink::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toMatchArray(['context' => 'quote_mail', 'domains' => ['evil.example']]);
    Notification::assertNothingSent();
});

it('lists the link of a quote mailed outside a later policy and revokes it (BL-061)', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['spy@evil.example', 'buyer@customer.test']])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $link = SharedLink::query()->where('id', QuoteDelivery::query()->where('recipient', 'spy@evil.example')->value('shared_link_id'))->sole();
    // A copied link has no address and is not judged.
    $this->post("/quotes/{$quote->id}/link")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    quoteAllowDomains('customer.test');

    $report = app(ExternalSharing::class)->report();
    expect(array_column($report['links'], 'id'))->toBe([$link->id])
        ->and($report['links'][0])->toMatchArray(['type' => 'quote', 'recipient' => 'spy@evil.example']);

    $this->post("/admin/external-sharing/{$link->id}/revoke")->assertRedirect();
    app(TenantContext::class)->set($this->tenant);
    expect($link->refresh()->revoked_at)->not->toBeNull()
        ->and(SharedLink::query()->whereNull('revoked_at')->count())->toBe(2);
});

it('tells once about an offer that runs out soon without a decision (BL-079)', function () {
    Notification::fake();
    $quote = quoteSent();
    $run = fn () => $this->artisan('projektrack:quotes:reminders')->assertSuccessful();
    $today = app(Quotes::class)->today();
    $until = fn (int $days) => DB::table('quote_versions')->update(['valid_until' => CarbonImmutable::parse($today, 'UTC')->addDays($days)->toDateString()]);

    $until(6);
    $run();
    Notification::assertNothingSent();

    $until(5);
    $run();
    $run();
    Notification::assertSentToTimes($this->admin, QuoteExpiring::class, 1);
    expect($quote->latest()->reminded_on)->not->toBeNull();
});

it('reminds of no offer that is decided, run out, replaced or of a switched-off module (BL-079)', function () {
    Notification::fake();
    $quote = quoteSent();
    $today = app(Quotes::class)->today();
    $run = fn () => $this->artisan('projektrack:quotes:reminders')->assertSuccessful();
    $version = fn (array $values) => DB::table('quote_versions')->where('quote_id', $quote->id)->update($values);

    $version(['valid_until' => CarbonImmutable::parse($today, 'UTC')->subDay()->toDateString()]);
    $run();
    $version(['valid_until' => $today, 'status' => 'accepted']);
    $run();
    $version(['status' => 'sent']);
    // A newer version that was sent replaces it.
    $old = DB::table('quote_versions')->where('quote_id', $quote->id)->first();
    DB::table('quote_versions')->insert([...(array) $old, 'id' => (string) Str::ulid(), 'version' => 2, 'valid_until' => CarbonImmutable::parse($today, 'UTC')->addDays(30)->toDateString()]);
    $run();
    app(TenantModules::class)->disable('quotes');
    DB::table('quote_versions')->where('version', 2)->delete();
    $run();
    Notification::assertNothingSent();

    // A newer draft replaces nothing yet; the sender hears of it beside the creator.
    app(TenantModules::class)->enable('quotes');
    DB::table('quote_versions')->insert([...(array) $old, 'id' => (string) Str::ulid(), 'version' => 2, 'status' => 'draft']);
    $sender = quoteUser('project_lead');
    DB::table('quote_versions')->where('version', 1)->update(['sent_by' => $sender->id]);
    $run();
    Notification::assertSentToTimes($this->admin, QuoteExpiring::class, 1);
    Notification::assertSentToTimes($sender, QuoteExpiring::class, 1);

    // Who may not see quotes any more hears nothing about them.
    DB::table('quote_versions')->where('version', 1)->update(['reminded_on' => null, 'sent_by' => quoteUser('employee')->id]);
    $run();
    Notification::assertSentToTimes($this->admin, QuoteExpiring::class, 2);
    Notification::assertCount(3);
});

it('reminds only within the company whose offer it is (BL-079)', function () {
    Notification::fake();
    quoteSent();
    DB::table('quote_versions')->update(['valid_until' => app(Quotes::class)->today()]);
    $other = Tenant::factory()->create();

    expect(app(TenantContext::class)->run($other, fn (): int => app(Quotes::class)->remind()))->toBe(0)
        ->and(app(Quotes::class)->remind())->toBe(1);
});

it('writes the day in a notice the way its reader writes dates (BL-081)', function () {
    quoteSent();
    $until = CarbonImmutable::parse(app(Quotes::class)->today(), 'UTC')->addDays(3)->toDateString();
    DB::table('quote_versions')->update(['valid_until' => $until]);
    $this->artisan('projektrack:quotes:reminders')->assertSuccessful();
    $written = app(Formats::class)->for($this->admin)->day($until);

    $this->actingAs($this->admin)->get('/notifications')->assertOk()
        ->assertSee(trim((string) json_encode($written), '"'), false)->assertDontSee($until);
    // The same on the dashboard, in the mail and over the API.
    $this->get('/dashboard')->assertOk()->assertSee(trim((string) json_encode($written), '"'), false)->assertDontSee($until);
    $mail = (new QuoteExpiring('1', 'Q-1', $until))->toMail($this->admin);
    expect(implode(' ', $mail->introLines))->toContain(AppNotice::escapeMarkdown(['date' => $written])['date']);

    $token = app(ApiTokens::class)->create($this->admin, 't', ['core:read'], 30)['secret'];
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    $this->withToken($token)->getJson('/api/v1/notifications')->assertOk()->assertSee(trim((string) json_encode($written), '"'), false)->assertDontSee($until);
});

/** The quotes the invoices window offers, or an empty list where it offers none (S-1718). */
function quotesToInvoice(): array
{
    app()->forgetScopedInstances();
    $page = test()->get('/invoices')->assertOk()->inertiaPage();
    expect($page['props'])->not->toHaveKey('quotes');
    $rows = test()->get('/invoices', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $page['version'], 'X-Inertia-Partial-Component' => 'Invoices::Invoices', 'X-Inertia-Partial-Data' => 'quotes'])->assertOk()->json('props.quotes');
    test()->flushHeaders();

    return $rows;
}

it('offers in the invoices window the accepted quotes that have no invoice (S-1718)', function () {
    $waiting = quoteSent();
    quoteDecision($waiting)->assertSessionHasNoErrors();
    $sent = quoteSent();
    $declined = quoteSent();
    quoteDecision($declined, ['decision' => 'decline'])->assertSessionHasNoErrors();
    $invoiced = quoteSent();
    quoteDecision($invoiced)->assertSessionHasNoErrors();
    $this->post("/quotes/{$invoiced->id}/invoice")->assertSessionHasNoErrors();

    $rows = quotesToInvoice();
    expect(array_column($rows, 'number'))->toBe([$waiting->number])
        ->and($rows[0]['company'])->toBe('Customer One')
        ->and($rows[0]['net_minor'])->toBe($waiting->refresh()->versions()->where('status', 'accepted')->sole()->net_minor)
        ->and($rows[0]['url'])->toBe("/quotes/{$waiting->id}/invoice");

    // The list posts to the route of the quote, so both ways make the same draft.
    $this->post($rows[0]['url'])->assertSessionHasNoErrors();
    expect(quotesToInvoice())->toBe([])->and($waiting->refresh()->invoice_id)->not->toBeNull();
});

it('gives the quote back to the invoices window when its invoice is discarded or cancelled (S-1718)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $invoices = app(Invoices::class);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $invoices->discard(Invoice::query()->sole(), $this->admin);
    expect(array_column(quotesToInvoice(), 'number'))->toBe([$quote->number]);

    app(TenantContext::class)->set($this->tenant);
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    $invoices = app(Invoices::class);
    $invoices->finalize($invoice, $this->admin, (string) $invoices->preview($invoice)['seen']);
    app(TenantContext::class)->set($this->tenant);
    expect(quotesToInvoice())->toBe([]);

    app(TenantContext::class)->set($this->tenant);
    $invoices->cancel($invoice->refresh(), $this->admin);
    expect(array_column(quotesToInvoice(), 'number'))->toBe([$quote->number]);
});

it('offers no quotes without the right, the module or in another company (S-1718)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $offered = function (): bool {
        app()->forgetScopedInstances();

        return (bool) test()->get('/invoices')->assertOk()->inertiaProps()['fromQuotes'];
    };
    expect($offered())->toBeTrue();

    $role = Role::query()->where('key', 'admin')->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['quotes.convert']);
    expect($offered())->toBeFalse()->and(quotesToInvoice())->toBe([]);
    app(RoleManager::class)->grant($role, ['quotes.convert']);

    app(TenantModules::class)->disable('quotes');
    expect($offered())->toBeFalse()->and(quotesToInvoice())->toBe([]);
    app(TenantModules::class)->enable('quotes');

    // Another company with the module and the right sees none of them.
    $other = Tenant::factory()->create();
    app()->forgetScopedInstances();
    app(TenantContext::class)->run($other, function (): void {
        app(TenantModules::class)->enable('quotes');
        $stranger = quoteUser('admin');
        // The route of the quote looks it up the same way, and finds nothing here.
        expect(Quote::query()->count())->toBe(0);
        $quotes = app(BillableQuotes::class);
        expect($quotes->offered($stranger))->toBeTrue()->and($quotes->waiting($stranger))->toBe([]);
    });
});

it('shows what the draft will hold when the hours are billed from the project (S-1718)', function () {
    $hours = quoteLine(['kind' => 'hours', 'unit' => 'hour', 'quantity' => '10', 'unit_price' => '100']);
    $licence = quoteLine(['description' => 'Licence', 'kind' => 'license', 'unit' => 'piece', 'quantity' => '1', 'job_role_id' => null, 'unit_price' => '500']);
    $mixed = quoteSent([$hours, $licence], ['discount' => '10']);
    quoteDecision($mixed)->assertSessionHasNoErrors();
    $onlyHours = quoteSent([$hours]);
    quoteDecision($onlyHours)->assertSessionHasNoErrors();
    foreach ([$mixed, $onlyHours] as $i => $quote) {
        $this->post("/quotes/{$quote->id}/project", ['name' => "P{$i}", 'start_date' => '2026-11-05'])->assertSessionHasNoErrors();
    }

    // A quote of hours only has nothing left to invoice here, so it does not wait.
    $rows = quotesToInvoice();
    expect(array_column($rows, 'number'))->toBe([$mixed->number])->and($rows[0]['net_minor'])->toBe(45_000);
    $this->post($rows[0]['url'])->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->net_minor)->toBe(45_000);
});

it('copies no link without a named address of an allowed domain while the policy is on (S-1724)', function () {
    Notification::fake();
    $quote = quoteSent();
    // The policy is off: no address is asked for.
    $this->post("/quotes/{$quote->id}/link")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($this->get("/quotes/{$quote->id}")->inertiaProps()['linkNeedsRecipient'])->toBeFalse();
    quoteAllowDomains('customer.test');
    $before = SharedLink::query()->count();
    expect($this->get("/quotes/{$quote->id}")->inertiaProps()['linkNeedsRecipient'])->toBeTrue();

    $this->post("/quotes/{$quote->id}/link")->assertSessionHasErrors('recipient');
    // Judged in the form it is kept in: lower case can be longer than what was typed.
    $this->post("/quotes/{$quote->id}/link", ['recipient' => str_repeat('İ', 100).'@customer.test'])->assertSessionHasErrors('recipient');
    $this->post("/quotes/{$quote->id}/link", ['recipient' => 'spy@evil.example'])->assertSessionHasErrors('recipient');
    app(TenantContext::class)->set($this->tenant);
    expect(SharedLink::query()->count())->toBe($before)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'quote_copy', 'count' => 1, 'domains' => ['evil.example']]);

    $this->post("/quotes/{$quote->id}/link", ['recipient' => ' Buyer@Customer.test '])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $link = SharedLink::query()->whereNotNull('recipient')->sole();
    expect($link->recipient)->toBe('buyer@customer.test')
        ->and($link->created_by)->toBe($this->admin->id)
        ->and(AuditEntry::query()->where('action', 'shared_links.created')->where('subject_id', $link->id)->sole()->contextData())->toMatchArray(['recipient_domain' => 'customer.test']);

    quoteAllowDomains('other.test');
    expect(array_column(app(ExternalSharing::class)->report()['links'], 'recipient', 'id'))->toHaveKey($link->id, 'buyer@customer.test');
});

it('asks for the address over the API as well while the policy is on (S-1724)', function () {
    Notification::fake();
    $quote = quoteSent();
    quoteAllowDomains('customer.test');
    $token = app(ApiTokens::class)->create($this->admin, 't', ['quotes:write'], 30)['secret'];
    auth()->logout();

    $this->withToken($token)->postJson("/api/v1/quotes/{$quote->id}/link")->assertUnprocessable()->assertJsonValidationErrors('recipient');
    $this->withToken($token)->postJson("/api/v1/quotes/{$quote->id}/link", ['recipient' => 'buyer@customer.test'])->assertSuccessful()->assertJsonStructure(['url', 'until']);
});

it('numbers quotes as before without a chosen format (S-1711)', function () {
    expect([quoteDraft()->number, quoteDraft()->number])->toBe(['Q-2026-0001', 'Q-2026-0002']);
});

it('numbers quotes in their own series and format (S-1711)', function () {
    app(Settings::class)->save('quotes', ['valid_days' => 30, 'convert_prospect_on_accept' => true, 'number_prefix' => 'OF', 'number_pattern' => '{number:3}/{yy}', 'number_start' => 7, 'number_start_year' => 2026], $this->admin);
    app()->forgetScopedInstances();

    $first = quoteDraft();
    expect([$first->number, quoteDraft()->number])->toBe(['007/26', '008/26']);

    expect(fn () => app(Settings::class)->save('quotes', ['valid_days' => 30, 'convert_prospect_on_accept' => true, 'number_start' => 2, 'number_start_year' => 2026], $this->admin))
        ->toThrow(ValidationException::class, __('quotes:errors.number_start_taken', ['year' => 2026]));

    $disposition = $this->actingAs($this->admin)->get("/quotes/{$first->id}/pdf")->assertOk()->headers->get('Content-Disposition');
    expect($disposition)->toContain('filename="007-26-v1.pdf"');

    // Without a year of its own a new first number would do nothing: refused, as is a year that never comes.
    foreach ([['number_start' => 2, 'number_start_year' => null, 'key' => 'number_start', 'text' => 'quotes:errors.number_start_issued'], ['number_start' => 2, 'number_start_year' => 2030, 'key' => 'number_start_year', 'text' => 'quotes:errors.number_start_year']] as $case) {
        $thrown = null;
        try {
            app(Settings::class)->save('quotes', ['valid_days' => 30, 'convert_prospect_on_accept' => true, 'number_start' => $case['number_start'], 'number_start_year' => $case['number_start_year']], $this->admin);
        } catch (ValidationException $e) {
            $thrown = $e;
        }
        expect($thrown?->errors()[$case['key']][0] ?? '')->toBe(__($case['text']));
    }

    // The sheet of the costing is named after the quote; a slash cannot stand in a sheet name.
    $this->get("/quotes/{$first->id}/costing")->assertOk();

    // A discarded quote keeps its number gone: the counter goes on.
    $draft = quoteDraft();
    $this->delete("/quotes/{$draft->id}")->assertRedirect('/quotes');
    expect(quoteDraft()->number)->toBe('010/26');

    // The same for the customer's download behind the link.
    $this->post("/quotes/{$first->id}/send", quoteSeen($first))->assertSessionHasNoErrors();
    $shared = $this->get(quoteLinkPath($first->refresh()).'/pdf')->assertOk()->headers->get('Content-Disposition');
    expect($shared)->toContain('filename="007-26-v1.pdf"');
});

it('shows the register data and the managing directors of the seller on the quote when they are filled in (S-1709)', function () {
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true, 'register_number' => 'HRB 000000', 'register_court' => 'Synthetic District Court', 'directors' => 'Alex Example'], $this->admin);
    app()->forgetScopedInstances();
    $quote = quoteSent();

    $file = (string) tempnam(sys_get_temp_dir(), 'quote');
    file_put_contents($file, (string) $this->get("/quotes/{$quote->id}/docx")->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($file);
    $xml = html_entity_decode(strip_tags((string) $zip->getFromName('word/document.xml')));
    $zip->close();
    @unlink($file);

    expect($xml)->toContain('Register number: HRB 000000')->toContain('Register court: Synthetic District Court')->toContain('Managing directors: Alex Example');
    expect($this->get("/quotes/{$quote->id}/pdf")->assertOk()->getContent())->toStartWith('%PDF');
});

it('offers the saved texts of the invoice module in the language of the customer, to who may keep them', function () {
    app(TenantModules::class)->enable('invoices');
    TextBlock::query()->create(['kind' => 'closing', 'locale' => 'en', 'name' => 'English closing', 'body' => 'Thanks.', 'created_by' => $this->admin->id]);
    TextBlock::query()->create(['kind' => 'closing', 'locale' => 'bs', 'name' => 'Bosnian closing', 'body' => 'Hvala.', 'created_by' => $this->admin->id]);
    $quote = quoteDraft();

    $props = quoteProps($quote);
    expect($props['textLocale'])->toBe('en')->and(array_column($props['textBlocks'], 'name'))->toBe(['English closing']);

    // Somebody who writes quotes but may not keep invoice texts sees none.
    $seller = quoteUser('project_lead');
    expect($seller->can('quotes.create'))->toBeTrue()->and($seller->can('invoices.create'))->toBeFalse();
    $this->actingAs($seller);
    $props = quoteProps($quote);
    expect($props['textBlocks'])->toBe([])->and($props['textLocale'])->toBeNull();
});

/** @param array<string, mixed> $with */
function quoteAcceptInvoice(Quote $quote, array $with = [])
{
    return test()->post("/quotes/{$quote->id}/accept-invoice", [...['decided_on' => '2026-11-05', 'name' => 'Buyer', 'note' => null, 'service_from' => '2026-11-01', 'service_to' => '2026-11-04'], ...$with]);
}

it('records the acceptance and makes the invoice draft in one step, and a prospect becomes a client (S-1720)', function () {
    app(Settings::class)->save('quotes', [...app(Settings::class)->values('quotes'), 'convert_prospect_on_accept' => false], $this->admin);
    app()->forgetScopedInstances();
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    expect(prospectOf($quote)->kind)->toBe('prospect');

    quoteAcceptInvoice($quote->refresh())->assertSessionHasNoErrors()->assertRedirect();

    $quote->refresh();
    $version = $quote->versions()->sole();
    $invoice = Invoice::query()->sole();
    expect($version->status)->toBe('accepted')->and($version->decided_name)->toBe('Buyer')->and($version->decided_on?->toDateString())->toBe('2026-11-05')
        ->and($quote->invoice_id)->toBe($invoice->id)->and($invoice->status)->toBe('draft')->and(prospectOf($quote)->kind)->toBe('customer');
    expect(AuditEntry::query()->whereIn('action', ['quotes.accepted', 'quotes.invoiced'])->count())->toBe(2);
});

it('takes the chosen optional lines into the draft and its net is the accepted net (S-1720)', function () {
    $quote = quoteSent([quoteLine(['kind' => 'fixed', 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '1000']), quoteLine(['kind' => 'fixed', 'description' => 'Training', 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '300', 'choice' => 'optional']), quoteLine(['kind' => 'fixed', 'description' => 'Extra', 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '200', 'choice' => 'optional'])]);

    quoteAcceptInvoice($quote, ['positions' => [2]])->assertSessionHasNoErrors();

    $version = $quote->refresh()->versions()->sole();
    $invoice = Invoice::query()->sole();
    expect($version->net_minor)->toBe(130_000)->and($invoice->lines()->count())->toBe(2)->and((int) $invoice->lines()->sum('net_minor'))->toBe(130_000)
        ->and($invoice->lines()->pluck('description')->all())->toContain('Training')->not->toContain('Extra');
});

it('saves nothing when the draft cannot be made, and says the reason (S-1720)', function () {
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    $this->mock(InvoiceDrafts::class, fn ($mock) => $mock->shouldReceive('agreed')->andThrow(ValidationException::withMessages(['quote' => 'No draft today.'])));
    app()->forgetScopedInstances();

    quoteAcceptInvoice($quote->refresh())->assertSessionHasErrors('quote');

    expect($quote->refresh()->versions()->sole()->status)->toBe('sent')->and(prospectOf($quote)->kind)->toBe('prospect')->and(Invoice::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'quotes.accepted')->count())->toBe(0);
});

it('asks who accepted, refuses a quote that was not offered or no longer holds, and needs the rights (S-1720)', function () {
    $draft = quoteDraft();
    quoteAcceptInvoice($draft)->assertSessionHasErrors('quote');

    $sent = quoteSent();
    quoteAcceptInvoice($sent, ['name' => ''])->assertSessionHasErrors('name');
    quoteAcceptInvoice($sent, ['decided_on' => '2026-12-06'])->assertSessionHasErrors('decided_on');
    expect($sent->refresh()->versions()->sole()->status)->toBe('sent');

    $declined = quoteSent();
    quoteDecision($declined, ['decision' => 'decline'])->assertSessionHasNoErrors();
    quoteAcceptInvoice($declined->refresh())->assertSessionHasErrors('quote');
    expect(Invoice::query()->count())->toBe(0);

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['invoices.create']);
    app()->forgetScopedInstances();
    quoteAcceptInvoice($sent)->assertForbidden();
    expect($sent->refresh()->versions()->sole()->status)->toBe('sent');
});

it('accepts and invoices a quote for a prospect without tax data, and the draft says what is missing (S-1720)', function () {
    $quote = prospectQuote();
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    // A quote is not sent without tax data; they are gone by the time the yes arrives.
    $company = prospectOf($quote);
    $company->taxProfiles()->delete();

    quoteAcceptInvoice($quote->refresh())->assertSessionHasNoErrors()->assertRedirect();

    $invoice = Invoice::query()->sole();
    expect($company->refresh()->kind)->toBe('customer')->and($invoice->status)->toBe('draft')
        ->and($quote->refresh()->invoice_id)->toBe($invoice->id);
    $props = $this->get("/invoices/{$invoice->id}")->assertOk()->inertiaProps();
    expect($props['invoice']['problems'])->not->toBe([])->and($props['invoice']['gross_minor'])->toBeNull();
});

it('does the same over the API with the scopes of quotes and invoices (S-1720)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $quote = quoteSent();
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $body = ['decided_on' => '2026-11-05', 'name' => 'Buyer'];

    $call(['quotes:write'])->postJson("/api/v1/quotes/{$quote->id}/accept-invoice", $body)->assertForbidden();
    expect(Invoice::query()->count())->toBe(0);
    $call(['quotes:write', 'invoices:write'])->postJson("/api/v1/quotes/{$quote->id}/accept-invoice", $body)->assertCreated()->assertJsonStructure(['invoice_id']);
    expect(Invoice::query()->sole()->id)->toBe($quote->refresh()->invoice_id);
});

it('puts the service period entered in the same step on the draft, and refuses an end without a start (S-1720, finance review)', function () {
    $quote = quoteSent();
    quoteAcceptInvoice($quote, ['service_from' => null, 'service_to' => '2026-11-04'])->assertSessionHasErrors('service_from');
    expect($quote->refresh()->versions()->sole()->status)->toBe('sent');

    quoteAcceptInvoice($quote, ['service_from' => '2026-10-01', 'service_to' => '2026-10-31'])->assertSessionHasNoErrors();
    $invoice = Invoice::query()->sole();
    expect($invoice->service_from?->toDateString())->toBe('2026-10-01')->and($invoice->service_to?->toDateString())->toBe('2026-10-31');
});

it('refuses the acceptance on a day after the quote is valid, nothing saved, and keeps the net with a discount (S-1720, finance review)', function () {
    $late = quoteSent();
    DB::table('quote_versions')->where('quote_id', $late->id)->update(['sent_at' => '2026-11-04 08:00:00', 'valid_until' => '2026-11-04']);
    quoteAcceptInvoice($late, ['decided_on' => '2026-11-05'])->assertSessionHasErrors('decided_on');
    expect(Invoice::query()->count())->toBe(0)->and($late->refresh()->versions()->sole()->status)->toBe('sent');

    $quote = quoteSent([quoteLine(['kind' => 'fixed', 'unit' => 'flat', 'quantity' => '1', 'unit_price' => '999.99', 'rate_class' => 'standard']), quoteLine(['kind' => 'fixed', 'description' => 'Reduced', 'unit' => 'flat', 'quantity' => '3', 'unit_price' => '33.33', 'rate_class' => 'reduced'])], ['discount' => '7.5']);
    quoteAcceptInvoice($quote)->assertSessionHasNoErrors();
    $draft = Invoice::query()->sole();
    // The lines add up to 1,099.98; the discount of 7.5 % is taken once on the total, as the quote did.
    expect((int) $draft->lines()->sum('net_minor'))->toBe(109_998)->and($draft->discount_ppm)->toBe(75_000)->and($quote->refresh()->versions()->sole()->net_minor)->toBe(101_748)
        ->and($draft->net_minor)->toBe(101_748);
});

it('needs the right to convert as well as to decide, and refuses a second call and an invoiced quote (S-1720, qa review)', function () {
    $quote = quoteSent();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.convert']);
    app()->forgetScopedInstances();
    quoteAcceptInvoice($quote)->assertForbidden();
    expect($quote->refresh()->versions()->sole()->status)->toBe('sent');

    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.convert']);
    app()->forgetScopedInstances();
    quoteAcceptInvoice($quote)->assertSessionHasNoErrors();
    // A repeat, also with the same entries, makes no second invoice.
    quoteAcceptInvoice($quote)->assertSessionHasErrors('quote');
    expect(Invoice::query()->count())->toBe(1)->and(AuditEntry::query()->where('action', 'quotes.accepted')->count())->toBe(1);
});

it('does not take a retired work role on a new hours line, and keeps it on a line that already has it (S-1721, review)', function () {
    $quote = quoteDraft();
    $this->role->forceFill(['retired_at' => now()])->save();
    $other = JobRole::query()->create(['name' => 'Second']);
    $other->forceFill(['retired_at' => now()])->save();

    // The line that held the role keeps it; a new line with a retired role is refused.
    $old = $quote->versions()->firstOrFail()->lines()->firstOrFail();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['id' => $old->id])]))->assertSessionHasNoErrors();
    $this->put("/quotes/{$quote->id}", quoteData([quoteLine(['job_role_id' => $other->id])]))->assertSessionHasErrors('lines.0.job_role_id');

    // The editor still names the role of its line; the flag lets it hide the role elsewhere.
    $this->get("/quotes/{$quote->id}")->assertInertia(fn ($p) => $p->where('roles', fn ($r) => collect($r->toArray())->firstWhere('id', $this->role->id)['retired'] === true));
});

it('makes one order confirmation from an accepted quote, with its own number and the accepted lines (S-1731)', function () {
    $quote = quoteSent([quoteLine(), quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '50', 'description' => 'Extra cable', 'choice' => 'optional'])]);
    $this->post("/quotes/{$quote->id}/confirmation")->assertSessionHasErrors('quote');
    quoteDecision($quote, ['positions' => []])->assertSessionHasNoErrors();

    $this->post("/quotes/{$quote->id}/confirmation")->assertSessionHasNoErrors();
    $confirmation = OrderConfirmation::query()->sole();
    $content = $confirmation->content();
    $accepted = $quote->refresh()->versions()->sole();

    expect($confirmation->number)->toBe('OC-2026-0001')->and($content['number'])->toBe('OC-2026-0001')
        ->and($content['quote_number'])->toBe($quote->number)->and($content['accepted_on'])->toBe('2026-11-05')
        // Only what counts: the option not taken is not on it, and the total is the accepted one.
        ->and(array_column($content['lines'], 'description'))->toBe(['Consulting'])->and($content['net_minor'])->toBe($accepted->net_minor)
        ->and($content)->not->toHaveKey('accepted_by')
        ->and(AuditEntry::query()->where('action', 'quotes.confirmed')->count())->toBe(1);
    // Once only, and it never changes.
    $this->post("/quotes/{$quote->id}/confirmation")->assertSessionHasErrors('quote');
    expect(fn () => $confirmation->update(['number' => 'X']))->toThrow(LogicException::class)->and(fn () => $confirmation->delete())->toThrow(LogicException::class);

    $this->get("/quotes/{$quote->id}")->assertInertia(fn ($p) => $p->where('confirmation.number', 'OC-2026-0001'));
    $this->get("/quotes/{$quote->id}/confirmation/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('gives the confirmation only to who may convert, and no confirmation before the acceptance (S-1731)', function () {
    $quote = quoteSent();
    $this->get("/quotes/{$quote->id}/confirmation/pdf")->assertNotFound();
    quoteDecision($quote)->assertSessionHasNoErrors();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.convert']);
    app()->forgetScopedInstances();

    $this->post("/quotes/{$quote->id}/confirmation")->assertForbidden();
    expect(OrderConfirmation::query()->count())->toBe(0);
});

it('confirms a taken option and alternative with the discount, with the tax of the selection, and no quote number as its own (S-1731, review)', function () {
    $quote = quoteSent([
        quoteLine(),
        quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '50', 'description' => 'Extra cable', 'choice' => 'optional']),
        quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '300', 'description' => 'Box']),
        quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '1', 'unit_price' => '400', 'description' => 'Better box', 'choice' => 'alternative']),
    ], ['discount' => '10', 'closing' => 'This offer is valid for 30 days.']);
    quoteDecision($quote, ['positions' => [2, 4]])->assertSessionHasNoErrors();

    $preview = app(Quotes::class)->confirmationContent($quote->refresh(), $quote->versions()->sole());
    expect($preview['number'])->toBe('')->and($preview)->not->toHaveKey('closing');

    $this->post("/quotes/{$quote->id}/confirmation")->assertSessionHasNoErrors();
    $content = OrderConfirmation::query()->sole()->content();
    $accepted = $quote->versions()->sole();

    // 4000 + 50 + 400, the box replaced, less ten percent.
    expect(array_column($content['lines'], 'description'))->toBe(['Consulting', 'Extra cable', 'Better box'])
        ->and($content['net_minor'])->toBe(400_500)->and($content['net_minor'])->toBe($accepted->net_minor)
        ->and($content['gross_minor'])->toBe($content['net_minor'] + array_sum(array_column($content['groups'], 'tax_minor')));
});

it('names the order confirmation on the invoice draft of the quote, beside the quote (S-1731)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/confirmation")->assertSessionHasNoErrors();

    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();

    expect(Invoice::query()->sole()->intro)->toContain($quote->number)->toContain('OC-2026-0001');
});

it('delivers the lines of an accepted quote in parts, on delivery notes without prices (S-1731)', function () {
    $quote = quoteSent([quoteLine(['quantity' => '10']), quoteLine(['kind' => 'material', 'job_role_id' => null, 'unit' => 'piece', 'quantity' => '3', 'unit_price' => '50', 'description' => 'Cable'])]);
    $deliver = fn (array $quantities) => $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => $quantities]);

    $deliver([1 => '1'])->assertSessionHasErrors('quote');
    quoteDecision($quote)->assertSessionHasNoErrors();
    $deliver([])->assertSessionHasErrors('quantities');
    $deliver([1 => '11'])->assertSessionHasErrors('quantities.1');
    $deliver([9 => '1'])->assertSessionHasErrors('quantities.9');

    $deliver([1 => '4', 2 => '0'])->assertSessionHasNoErrors();
    $first = DeliveryNote::query()->sole();
    $content = $first->content();
    expect($first->number)->toBe('DN-2026-0001')->and($content['lines'])->toBe([['position' => 1, 'description' => 'Consulting', 'quantity' => '4', 'unit' => 'hour']])
        // No money anywhere: the lines are exactly those four fields, and there are no totals.
        ->and($content)->not->toHaveKey('net_minor')->not->toHaveKey('gross_minor')->not->toHaveKey('groups');

    // Only what is left can be delivered.
    $deliver([1 => '7'])->assertSessionHasErrors('quantities.1');
    $deliver([1 => '6', 2 => '3'])->assertSessionHasNoErrors();
    $deliver([2 => '1'])->assertSessionHasErrors('quantities.2');
    expect(DeliveryNote::query()->count())->toBe(2)->and(AuditEntry::query()->where('action', 'quotes.delivered')->count())->toBe(2);
    expect(fn () => $first->delete())->toThrow(LogicException::class);

    $this->get("/quotes/{$quote->id}")->assertInertia(fn ($p) => $p->has('deliveryNotes', 2)->where('toDeliver', []));
    $this->get("/quotes/{$quote->id}/delivery-notes/{$first->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->intro)->toContain('DN-2026-0001')->toContain('DN-2026-0002');
});

it('makes delivery notes only for who may convert, and answers another quote as missing (S-1731)', function () {
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => [1 => '1']])->assertSessionHasNoErrors();
    $note = DeliveryNote::query()->sole();
    $other = quoteSent();
    $this->get("/quotes/{$other->id}/delivery-notes/{$note->id}/pdf")->assertNotFound();

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.convert']);
    app()->forgetScopedInstances();
    $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => [1 => '1']])->assertForbidden();
});

it('takes back a wrong delivery note with a reason: its quantities are open again and the invoice leaves it out (S-1731, review)', function () {
    $quote = quoteSent([quoteLine(['quantity' => '10'])]);
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => [1 => '10']])->assertSessionHasNoErrors();
    $wrong = DeliveryNote::query()->sole();
    $cancel = fn (array $data) => $this->post("/quotes/{$quote->id}/delivery-notes/{$wrong->id}/cancel", $data);

    $cancel([])->assertSessionHasErrors('reason');
    $cancel(['reason' => 'Typed 10 instead of 1'])->assertSessionHasNoErrors();
    $cancel(['reason' => 'again'])->assertSessionHasErrors('quote');
    expect($wrong->refresh()->cancelled_at)->not->toBeNull()->and($wrong->content()['number'])->toBe($wrong->number)
        ->and(AuditEntry::query()->where('action', 'quotes.delivery_cancelled')->count())->toBe(1);

    $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => [1 => '1,5']])->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->intro)->toContain('DN-2026-0002')->not->toContain($wrong->number);
});

it('takes only line positions as keys and no negative quantity, and lists the notes over the API (S-1731, review)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    $quote = quoteSent([quoteLine(['quantity' => '2.5'])]);
    quoteDecision($quote)->assertSessionHasNoErrors();
    $post = fn (array $quantities) => $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => $quantities]);

    $post(['1abc' => '1'])->assertSessionHasErrors('quantities');
    $post(['01' => '1'])->assertSessionHasErrors('quantities');
    $post([1 => '-1'])->assertSessionHasErrors('quantities.1');
    $post([1 => '1'])->assertSessionHasNoErrors();

    $token = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson("/api/v1/quotes/{$quote->id}/delivery-notes")->assertOk()
        ->assertJsonPath('data.0.number', 'DN-2026-0001')->assertJsonPath('open.0.remaining', '1.5');
});

it('takes no delivery note back once an invoice draft of the quote names it (S-1731, review)', function () {
    $quote = quoteSent([quoteLine(['quantity' => '10'])]);
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => [1 => '1']])->assertSessionHasNoErrors();
    $note = DeliveryNote::query()->sole();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();

    $this->post("/quotes/{$quote->id}/delivery-notes/{$note->id}/cancel", ['reason' => 'wrong'])->assertSessionHasErrors('quote');
    expect($note->refresh()->cancelled_at)->toBeNull();

    // With the draft discarded it can be taken back.
    $this->delete('/invoices/'.Invoice::query()->sole()->id)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/delivery-notes/{$note->id}/cancel", ['reason' => 'wrong'])->assertSessionHasNoErrors();
});

// S-1703 The preview of the editor shows what is typed, and nothing of it is saved.
it('previews the unsaved changes of a quote draft and keeps none of them (S-1703)', function () {
    Queue::fake();
    Mail::fake();
    $quote = quoteDraft();
    $seen = [];
    View::composer('quotes::quote', function ($view) use (&$seen): void {
        $seen[] = $view->getData();
    });
    $rows = fn (): array => [
        $quote->fresh()->getAttributes(), $quote->versions()->get()->map->getAttributes()->all(), $quote->latest()->lines()->get()->map->getAttributes()->all(),
        AuditEntry::query()->count(), NumberSequence::query()->get()->map->getAttributes()->all(),
    ];
    $before = $rows();

    $response = $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData([quoteLine(['quantity' => '10', 'description' => 'Changed line'])], ['title' => 'New title', 'intro' => 'New opening', 'discount' => '10']))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and((string) $response->getContent())->toStartWith('%PDF')
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]['draft'])->toBeTrue()
        ->and($seen[0]['q']['title'])->toBe('New title')
        ->and($seen[0]['q']['intro'])->toBe('New opening')
        ->and($seen[0]['q']['lines'][0]['description'])->toBe('Changed line')
        ->and($seen[0]['q']['net_minor'])->toBe(90_000)
        ->and($rows())->toEqual($before);
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
});

it('previews a quote only for who may edit, only for a draft, and refuses what a save would refuse (S-1703)', function () {
    $quote = quoteDraft();
    $this->actingAs(quoteUser('employee'))->postJson("/quotes/{$quote->id}/draft-preview", quoteData())->assertForbidden();

    $this->actingAs($this->admin)->postJson("/quotes/{$quote->id}/draft-preview", quoteData([quoteLine(['description' => ''])]))
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.description');
    // Refused only while the lines are written: what was written before is taken back.
    $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData([quoteLine(['quantity' => '1']), quoteLine(['quantity' => '9999999999', 'unit_price' => '9999999999'])]))
        ->assertUnprocessable()->assertJsonValidationErrors('lines');
    $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData(with: ['seen' => str_repeat('0', 64)]))
        ->assertUnprocessable()->assertJsonValidationErrors('quote');
    expect($quote->latest()->net_minor)->toBe(400_000)->and($quote->latest()->lines()->count())->toBe(1);

    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData())->assertNotFound();
    expect($quote->versions()->count())->toBe(1);

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['quotes.create']);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin->fresh())->postJson("/quotes/{$quote->id}/draft-preview", quoteData())->assertForbidden();
});

// A preview must not hold up the rest of the company: no audit lock, and one of a person at a time.
it('previews a quote without touching the audit chain, one preview of a person at a time (S-1703)', function () {
    $quote = quoteDraft();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData())->assertOk();
    expect(implode(' ', $queries))->not->toContain('audit_');

    $busy = Cache::lock("quote-preview:{$this->admin->id}", 30);
    expect($busy->get())->toBeTrue();
    $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData())->assertTooManyRequests()->assertHeader('Retry-After');
    $busy->release();
    $this->postJson("/quotes/{$quote->id}/draft-preview", quoteData())->assertOk();
});

it('previews unsaved quote changes over the API with the write scope, storing nothing (S-1703)', function () {
    $quote = quoteDraft();
    $read = app(ApiTokens::class)->create($this->admin, 'r', ['quotes:read'], 30)['secret'];
    $write = app(ApiTokens::class)->create($this->admin, 'w', ['quotes:write'], 30)['secret'];
    auth()->logout();
    $body = quoteData([quoteLine(['quantity' => '1'])]);

    $this->withToken($read)->postJson("/api/v1/quotes/{$quote->id}/draft-preview", $body)->assertForbidden();
    auth()->forgetGuards();
    $audits = AuditEntry::query()->count();
    $response = $this->withToken($write)->postJson("/api/v1/quotes/{$quote->id}/draft-preview", $body)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(AuditEntry::query()->count())->toBe($audits)
        ->and($quote->latest()->net_minor)->toBe(400_000);
});

// S-1704 The quote PDF follows the design of the company.

/** @param  array<string, string>  $options */
function companyDesign(array $options, string $layout = 'custom'): void
{
    app(Settings::class)->save('invoices', array_replace(app(Settings::class)->values('invoices'), ['design' => $layout]), test()->admin);
    InvoiceDesign::query()->updateOrCreate([], ['options' => $options, 'fields' => []]);
    app()->forgetScopedInstances();
}

/**
 * The rendered view of a quote content and the PDF made of it.
 *
 * @param  array<array-key, mixed>  $content
 * @return array{0: string, 1: string}
 */
function quoteLook(array $content): array
{
    $data = null;
    View::composer('quotes::quote', function ($view) use (&$data): void {
        $data = $view->getData();
    });
    $pdf = app(QuotePdf::class)->render($content);

    return [view('quotes::quote', $data)->render(), $pdf];
}

function quoteLogo(): void
{
    Storage::fake('local');
    $logo = app(FileStore::class)->store(UploadedFile::fake()->image('logo.png', 120, 40), 'logos', test()->admin, 'logo');
    app(Brand::class)->save(['logo_file_id' => $logo->id], test()->admin);
}

it('prints a quote in the design of the company, with its footer on every page, and seals it with the sent version (S-1704)', function () {
    quoteLogo();
    companyDesign(['font' => 'serif', 'size' => 'large', 'logo_position' => 'center', 'logo_size' => 'large', 'color' => '#aa3300']);
    $quote = quoteSent();
    $sealed = $quote->versions()->sole()->content();

    expect($sealed['design'])->toEqual(['font' => 'dejavuserif', 'size' => 10, 'logo_position' => 'center', 'logo_height' => 24])
        ->and($sealed['colors']['accent'])->toBe('#aa3300')
        ->and($sealed['labels'])->toHaveKeys(['invoices:document.iban', 'invoices:document.bank', 'invoices:document.tax_number']);

    // A later change of the design leaves the sent quote as it was.
    companyDesign(['font' => 'condensed', 'size' => 'small', 'color' => '#112233'], 'modern');
    [$html, $pdf] = quoteLook($quote->versions()->sole()->content());

    expect($html)->toContain('font-size: 10pt')->toContain('height: 24mm')->toContain('text-align: center')->toContain('#aa3300')->not->toContain('#112233')
        ->toContain('<htmlpagefooter name="company">')->toContain('IBAN: DE89 3704 0044 0532 0130 00')->toContain('BIC: TESTDEXX')
        // The company data stand once, in the footer, not a second time below the text.
        ->and(substr_count($html, 'DE999999999'))->toBe(1)
        ->and(substr_count($html, 'billing@example.test'))->toBe(1)
        ->and($pdf)->toContain('DejaVuSerif');
});

it('prints the header and footer line on a quote and seals them with the sent version (S-1704)', function () {
    companyDesign(['header_line' => 'Family <b>firm</b>', 'footer_line' => 'Member of the chamber']);
    $quote = quoteSent();
    companyDesign(['header_line' => 'New header', 'footer_line' => 'New footer']);
    $content = $quote->versions()->sole()->content();
    expect($content['design'])->toEqual(['header_line' => 'Family <b>firm</b>', 'footer_line' => 'Member of the chamber']);

    [$html] = quoteLook($content);
    preg_match('/<htmlpagefooter name="company">(.*?)<\/htmlpagefooter>/s', $html, $footer);
    expect($html)->toContain('Family &lt;b&gt;firm&lt;/b&gt;')->not->toContain('<b>firm')->not->toContain('New header')->not->toContain('New footer')
        ->and($footer[1])->toContain('Member of the chamber')->not->toContain('Family')
        ->and(strpos($html, 'Family'))->toBeLessThan(strpos($html, '<h1'));
});

it('keeps a quote sealed before the design exactly as it looked (S-1704)', function () {
    quoteLogo();
    $quote = quoteSent();
    $content = $quote->versions()->sole()->content();
    unset($content['design']);
    $snapshot = CanonicalJson::encode($content);
    QuoteVersion::query()->where('quote_id', $quote->id)->toBase()->update(['snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot)]);
    companyDesign(['font' => 'serif', 'size' => 'large', 'logo_position' => 'end', 'logo_size' => 'small']);

    [$html, $pdf] = quoteLook($quote->versions()->sole()->content());

    expect($html)->toContain('height: 14mm; margin-bottom: 4mm')->not->toContain('htmlpagefooter')->not->toContain('IBAN')
        ->not->toContain('font-size: 10pt')->toContain('billing@example.test | ')
        ->and($pdf)->not->toContain('DejaVuSerif');
});

it('shows a draft in the design of today, and places the logo only where the design offers it (S-1704)', function () {
    quoteLogo();
    companyDesign(['logo_position' => 'end', 'size' => 'small'], 'modern');
    $quote = quoteDraft();
    $content = app(Quotes::class)->preview($quote, $quote->latest())['content'];

    // The position belongs to the custom layout; invoices ignore it elsewhere too.
    expect($content['design'])->toEqual(['size' => 8]);
    [$html] = quoteLook($content);
    expect($html)->toContain('font-size: 8pt')->toContain('height: 14mm')->toContain('<htmlpagefooter name="company">');

    companyDesign(['logo_position' => 'end']);
    [$html] = quoteLook(app(Quotes::class)->preview($quote, $quote->latest())['content']);
    expect($html)->toContain('<div style="text-align: right"><img');
});

it('gives the order confirmation the design sealed with the accepted quote (S-1704)', function () {
    companyDesign(['font' => 'serif']);
    $quote = quoteSent();
    quoteDecision($quote)->assertSessionHasNoErrors();
    companyDesign(['font' => 'condensed']);
    $this->post("/quotes/{$quote->id}/confirmation")->assertSessionHasNoErrors();

    $content = OrderConfirmation::query()->sole()->content();
    expect($content['design'])->toEqual(['font' => 'dejavuserif']);
    [$html, $pdf] = quoteLook($content);
    expect($html)->toContain('<htmlpagefooter name="company">')->and($pdf)->toContain('DejaVuSerif');
});

it('seals the own look of quotes when one is chosen, not the one of invoices (S-1704)', function () {
    companyDesign(['font' => 'serif', 'color' => '#aa3300', 'footer_line' => 'Member of the chamber'], 'modern');
    InvoiceDesign::query()->sole()->forceFill(['documents' => ['quotes' => ['font' => 'condensed', 'color' => '#112233', 'logo_position' => 'center']]])->save();
    app()->forgetScopedInstances();
    $sealed = quoteSent()->versions()->sole()->content();

    expect($sealed['design'])->toEqual(['font' => 'dejavusanscondensed', 'logo_position' => 'center', 'footer_line' => 'Member of the chamber'])
        ->and($sealed['colors']['accent'])->toBe('#112233');
});

it('words the footer of a quote as the invoice does for a company in the United States (S-1704)', function () {
    $this->tenant->update(['country_code' => 'US']);
    app()->forgetScopedInstances();

    expect(app(DocumentBasis::class)->footerLabels('en')['invoices:document.tax_number'])->toBe('EIN');
});

/** A draft for another customer. */
function quoteForOther(): Quote
{
    $other = app(Companies::class)->create([
        'company' => ['name' => 'Customer Two', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
    ], test()->admin);
    test()->post('/quotes', ['company_id' => $other->id, 'title' => 'Other'])->assertSessionHasNoErrors();

    return Quote::query()->where('company_id', $other->id)->sole();
}

it('offers the own rate of the client for a role, and the general one to others (S-1751)', function () {
    $rates = app(Rates::class);
    $rates->add('company', $this->company->id, '90', 'EUR', '2026-01-01', $this->admin, jobRoleId: $this->role->id);
    $rates->add('company', $this->company->id, '55', 'EUR', '2026-01-01', $this->admin, kind: 'cost', jobRoleId: $this->role->id);
    $rates->add('tenant', null, '70', 'EUR', '2026-01-01', $this->admin);
    $tester = JobRole::query()->create(['name' => 'Tester']);
    $offered = fn (Quote $quote): array => array_column(array_map(fn (array $r): array => [$r['name'], $r['sales'], $r['cost']], quoteProps($quote)['roles']), null, 0);
    $mine = quoteDraft();
    $theirs = quoteForOther();

    expect($offered($mine))->toEqual(['Consultant' => ['Consultant', '90.0000', '55.0000'], 'Tester' => ['Tester', '70.0000', null]])
        ->and($offered($theirs))->toEqual(['Consultant' => ['Consultant', '100.0000', '60.0000'], 'Tester' => ['Tester', '70.0000', null]]);

    // As time is priced: a rate of the client for everybody stands above the general rate of a role, and below its own rate of one.
    $rates->add('company', $this->company->id, '80', 'EUR', '2026-01-01', $this->admin);
    $rates->add('job_role', $tester->id, '65', 'EUR', '2026-01-01', $this->admin);
    expect(array_column(quoteProps($mine)['roles'], 'sales', 'name'))->toBe(['Consultant' => '90.0000', 'Tester' => '80.0000'])
        ->and(array_column(quoteProps($theirs)['roles'], 'sales', 'name'))->toBe(['Consultant' => '100.0000', 'Tester' => '65.0000']);
});

it('offers only the rate of the client that holds today, in the currency of the quote (S-1751)', function () {
    ExchangeRate::query()->create(['from_currency' => 'USD', 'to_currency' => 'EUR', 'rate' => '0.8', 'rate_date' => '2026-11-01', 'created_by' => $this->admin->id]);
    $rates = app(Rates::class);
    $rates->add('company', $this->company->id, '110', 'USD', '2026-01-01', $this->admin, jobRoleId: $this->role->id);
    $rates->add('company', $this->company->id, '300', 'EUR', '2026-12-01', $this->admin, jobRoleId: $this->role->id);

    expect(quoteProps(quoteDraft())['roles'][0]['sales'])->toBe('88.0000');
});

it('keeps the prices of a draft and of a sent quote when the rate of the client changes (S-1751)', function () {
    $draft = quoteDraft([quoteLine(['unit_price' => '95'])]);
    $sent = quoteSent([quoteLine(['unit_price' => '95'])]);
    app(Rates::class)->add('company', $this->company->id, '80', 'EUR', '2026-11-05', $this->admin, jobRoleId: $this->role->id);

    $line = quoteProps($draft)['version']['lines'][0];
    expect($line['unit_price'])->toBe('95.0000')->and($line['unit_cost'])->toBe('60.0000')
        ->and(quoteProps($sent)['version']['lines'][0]['unit_price'])->toBe('95.0000');
    // Also when the draft is saved again.
    $this->put("/quotes/{$draft->id}", quoteData([quoteLine(['id' => $line['id'], 'unit_price' => '95', 'unit_cost' => '60'])]))->assertSessionHasNoErrors();
    expect(quoteProps($draft)['version']['lines'][0]['unit_price'])->toBe('95.0000')->and(quoteProps($draft)['version']['net_minor'])->toBe(380_000);
});

it('names a quote in the language of the customer, not of who writes it (S-1773, review)', function () {
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput(['document_locale' => 'bs'])])->assertSessionHasNoErrors();
    $quote = Quote::query()->sole();
    expect($quote->title)->toBe(__('quotes:new_for', ['name' => 'Nordlicht Studio'], 'bs'))->not->toBe('Quote for Nordlicht Studio');

    // A title made before in the language of the person still changes with the customer.
    $quote->update(['title' => 'Quote for Nordlicht Studio']);
    $other = app(Companies::class)->create(['company' => ['name' => 'Another', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']], $this->admin);
    $this->post("/quotes/{$quote->id}/duplicate", ['company_id' => $other->id])->assertSessionHasNoErrors();
    expect(Quote::query()->orderByDesc('number')->firstOrFail()->title)->toBe('Quote for Another');

    // Also one made by somebody else in a third language.
    config(['i18n.locales' => ['bs', 'en', 'de']]);
    app()->forgetInstance(Locales::class);
    app()->forgetScopedInstances();
    expect(__('quotes:new_for', ['name' => 'X'], 'de'))->toBe('Angebot für X');
    $quote->update(['title' => __('quotes:new_for', ['name' => 'Nordlicht Studio'], 'de')]);
    $this->post("/quotes/{$quote->id}/duplicate", ['company_id' => $other->id])->assertSessionHasNoErrors();
    expect(Quote::query()->orderByDesc('number')->firstOrFail()->title)->toBe('Quote for Another');
});

it('offers no language for documents that nobody has read, also where the operator offers it to people (S-1773, review)', function () {
    config(['i18n.locales' => ['bs', 'en', 'de', 'ar']]);
    app()->forgetInstance(Locales::class);
    app()->forgetScopedInstances();
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput(['document_locale' => 'ar'])])->assertSessionHasErrors('prospect.document_locale');
    app(TenantLanguages::class)->copy('fr', 'fr-FR', 'Copy', 'ltr', $this->admin);
    $this->tenant->update(['default_locale' => 'fr-FR']);
    $this->post('/quotes', ['title' => '', 'prospect' => prospectInput()])->assertSessionHasNoErrors();
    expect(prospectOf(Quote::query()->sole())->document_locale)->toBe('bs');
});

it('gives and removes the data of an outside person by address (S-1783, BL-176)', function () {
    Notification::fake();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Nora', 'last_name' => 'Neu', 'email_normalized' => 'nora@customer.test', 'phone' => '+387 33 000 000', 'invoice_recipient' => false]);
    $quotes = [];
    foreach (['open', 'declined', 'accepted'] as $state) {
        $quote = $quotes[$state] = quoteDraft(null, ['title' => $state]);
        $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['Nora@Customer.test'], 'message' => "About {$state}"])->assertSessionHasNoErrors();
        app(TenantContext::class)->set($this->tenant);
        if ($state !== 'open') {
            $link = QuoteDelivery::query()->latest('id')->firstOrFail()->shared_link_id;
            quoteDecision($quote, ['decision' => $state === 'declined' ? 'decline' : 'accept', 'name' => 'Nora Neu', 'note' => 'As agreed'])->assertSessionHasNoErrors();
            DB::table('quote_versions')->where('quote_id', $quote->id)->update(['decided_link_id' => $link]);
        }
    }
    $this->post("/quotes/{$quotes['open']->id}/link", ['recipient' => 'nora@customer.test'])->assertSessionHasNoErrors();
    $other = QuoteDelivery::query()->create([...QuoteDelivery::query()->firstOrFail()->only(['quote_version_id', 'status', 'sent_by']), 'recipient' => 'other@customer.test', 'kind' => 'cc']);
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, fn () => expect(app(ContactData::class)->found('nora@customer.test'))->toBe([]));

    $this->actingAs(quoteUser('controller'))->get('/admin/outside-people')->assertForbidden();
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->get('/admin/outside-people')->assertOk();
    $this->postJson('/admin/outside-people/find', ['email' => 'nobody'])->assertUnprocessable();
    expect(array_sum(array_column($this->postJson('/admin/outside-people/find', ['email' => ' NORA@customer.test '])->assertOk()->json('found'), 'count')))->toBe(10);

    $path = (string) tempnam(sys_get_temp_dir(), 'contact');
    file_put_contents($path, (string) $this->post('/admin/outside-people/data', ['email' => 'nora@customer.test'])->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($path);
    $contacts = json_decode((string) $zip->getFromName('contacts.json'), true);
    ['sent' => $sent, 'answers' => $answers] = json_decode((string) $zip->getFromName('quotes.json'), true);
    $zip->close();
    unlink($path);
    expect($contacts['contacts'][0])->toMatchArray(['last_name' => 'Neu', 'phone' => '+387 33 000 000'])
        ->and(array_column($sent, 'message'))->toBe(['About open', 'About declined', 'About accepted'])
        ->and(array_column($answers, 'answer'))->toBe(['declined', 'accepted'])->and($answers[0])->toMatchArray(['name' => 'Nora Neu', 'note' => 'As agreed']);

    $this->post('/admin/outside-people/remove', ['email' => 'nora@customer.test'])->assertSessionHasNoErrors()->assertRedirect('/admin/outside-people');
    // Open and accepted quotes stay as proof with their links, everything else is gone; nobody else is touched.
    expect(app(ContactData::class)->found('nora@customer.test'))->toBe([['label' => 'Quotes', 'count' => 3], ['label' => 'Shared links', 'count' => 3]])
        ->and(Contact::query()->where('last_name', 'Neu')->count())->toBe(0)->and(SharedLink::query()->whereNotNull('recipient')->count())->toBe(3)
        ->and(SharedLink::query()->whereNull('recipient')->sole()->revoked_at)->not->toBeNull()
        ->and($other->fresh())->not->toBeNull()
        ->and($quotes['declined']->latest()->fresh()->decided_name)->toBeNull()->and($quotes['accepted']->latest()->fresh()->decided_name)->toBe('Nora Neu');
    $audit = AuditEntry::query()->whereIn('action', ['privacy.contact_exported', 'privacy.contact_removed'])->get();
    expect($audit)->toHaveCount(2)->and($audit->toJson())->not->toContain('nora')->and($audit[1]->contextData())->toEqual(['removed' => 4, 'stays' => 6, 'areas' => ['contacts' => 1, 'quotes' => 2, 'links' => 1]])
        ->and(AuditEntry::query()->where('action', 'crm.contacts.erased')->sole()->contextData())->toEqual(['companies' => [$this->company->number]]);
});

it('keeps a quote that led to something whole, and finds answers through a copied link (S-1783, review)', function () {
    Notification::fake();
    $quote = quoteDraft(null, ['title' => 'Two versions']);
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['other@customer.test'], 'message' => 'Hello'])->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/link", ['recipient' => 'nora@customer.test'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $link = SharedLink::query()->where('recipient', 'nora@customer.test')->sole();
    quoteDecision($quote, ['decision' => 'decline', 'name' => 'Nora Neu', 'note' => '10 % less and we sign'])->assertSessionHasNoErrors();
    DB::table('quote_versions')->where('quote_id', $quote->id)->update(['decided_link_id' => $link->id]);
    $old = $quote->latest();
    $new = QuoteVersion::query()->create([...$old->replicate()->only($old->getFillable()), 'version' => 2, 'status' => 'accepted', 'decided_link_id' => null]);
    app()->setLocale('en');
    $data = app(ContactData::class);
    expect($data->found('nora@customer.test'))->toBe([['label' => 'Quotes', 'count' => 1], ['label' => 'Shared links', 'count' => 1]]);
    // A version that was declined on the way to a contract is part of its story.
    $data->forget('nora@customer.test', $this->admin);
    expect($old->fresh()->decision_note)->toBe('10 % less and we sign')->and($link->fresh()->recipient)->toBe('nora@customer.test')->and($link->fresh()->revoked_at)->toBeNull();
    // Without the second version it led to nothing.
    DB::table('quote_versions')->where('id', $new->id)->update(['status' => 'declined']);
    $data->forget('nora@customer.test', $this->admin);
    expect($old->fresh()->decision_note)->toBeNull()->and($old->fresh()->decided_name)->toBeNull()->and($link->fresh()->recipient)->toBeNull()->and($link->fresh()->revoked_at)->not->toBeNull()
        ->and($data->found('nora@customer.test'))->toBe([]);
});

it('keeps an unanswered quote for some time after its last day, as an acceptance may still be entered (S-1783, review)', function () {
    Notification::fake();
    $quote = quoteDraft(null, ['title' => 'Late']);
    $this->post("/quotes/{$quote->id}/send", [...quoteSeen($quote), 'recipients' => ['nora@customer.test'], 'message' => 'Hello'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $data = app(ContactData::class);
    DB::table('quote_versions')->where('quote_id', $quote->id)->update(['valid_until' => now()->subDays(80)->toDateString()]);
    $data->forget('nora@customer.test', $this->admin);
    expect(QuoteDelivery::query()->count())->toBe(1);
    DB::table('quote_versions')->where('quote_id', $quote->id)->update(['valid_until' => now()->subDays(100)->toDateString()]);
    $data->forget('nora@customer.test', $this->admin);
    expect(QuoteDelivery::query()->count())->toBe(0);
});

it('takes only exactly the address, also where the database takes a letter with a mark for one without (S-1783, review)', function () {
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Anna', 'last_name' => 'Right', 'email_normalized' => 'anna@example.test', 'invoice_recipient' => false]);
    $data = app(ContactData::class);
    expect($data->found('anna@exämple.test'))->toBe([]);
    $data->forget('anna@exämple.test', $this->admin);
    expect(Contact::query()->where('last_name', 'Right')->count())->toBe(1)->and($data->found('ANNA@example.test'))->toHaveCount(1);
});

it('says before a removal who gets no invoices any more and who has an account (S-1783, review)', function () {
    Contact::query()->where('company_id', $this->company->id)->delete();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Nora', 'last_name' => 'Neu', 'email_normalized' => 'nora@customer.test', 'invoice_recipient' => true]);
    app()->setLocale('en');
    $warnings = fn (): array => app(ContactData::class)->warnings('nora@customer.test');
    expect($warnings())->toHaveCount(1)->and($warnings()[0])->toContain('Nobody else gets the invoices of: '.$this->company->name);
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Second', 'last_name' => 'Person', 'email_normalized' => 'second@customer.test', 'invoice_recipient' => true]);
    expect($warnings())->toBe([]);
    User::factory()->create(['email' => 'nora@customer.test']);
    expect($warnings())->toHaveCount(1)->and($warnings()[0])->toContain('with an account uses this address');
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->postJson('/admin/outside-people/find', ['email' => 'nora@customer.test'])->assertOk()->assertJsonCount(1, 'warnings');
});

it('warns when the person is a client themselves, and does the same over the API (S-1783, review)', function () {
    $private = Company::query()->create(['number' => 'C-00099', 'name' => 'Nora Neu', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    DB::table('company_tax_profiles')->where('company_id', $this->company->id)->update(['tax_status' => 'private']);
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Nora', 'last_name' => 'Neu', 'email_normalized' => 'nora@customer.test', 'invoice_recipient' => false]);
    app()->setLocale('en');
    expect(implode(' ', app(ContactData::class)->warnings('nora@customer.test')))->toContain('private');
    Sanctum::actingAs($this->admin, ['crm:write']);
    $this->postJson('/api/v1/outside-people/data', ['email' => 'nora@customer.test'])->assertForbidden();
    Sanctum::actingAs($this->admin, ['core:privacy']);
    $this->postJson('/api/v1/outside-people/data', ['email' => 'nora@customer.test'])->assertOk();
    $this->postJson('/api/v1/outside-people/remove', ['email' => 'nora@customer.test'])->assertSuccessful();
    expect(Contact::query()->where('email_normalized', 'nora@customer.test')->count())->toBe(0)->and($private->exists)->toBeTrue();
});

it('says on a draft that a later VAT status changes the tax, and holds a move to a country without its tax class (S-1787)', function () {
    $quote = quoteDraft([quoteLine(['rate_class' => 'standard', 'description' => 'Course'])]);
    expect(quoteProps($quote)['version']['tax_changes'])->toBeFalse();
    app(CompanyBasics::class)->change(['vat_status' => 'small_business', 'vat_status_from' => '2027-01-01'], $this->admin);
    app()->forgetScopedInstances();
    expect(quoteProps($quote)['version']['tax_changes'])->toBeTrue();

    QuoteLine::query()->update(['rate_class' => 'exempt']);
    expect(fn () => app(CheckCountry::class)->handle(new CountryChanging('BA', [], $this->admin)))->toThrow(ValidationException::class, 'Course');
});

it('drafts the invoice of a quote in the look of the customer, not in that of the quote (S-1853)', function () {
    $looks = app(DocumentLooks::class);
    [$studio, $other] = [$looks->save(null, 'Studio', ['layout' => 'modern', 'color' => '#112233'], $this->admin), $looks->save(null, 'Other', ['layout' => 'classic', 'color' => '#445566'], $this->admin)];
    $quote = quoteDraft();
    $this->put("/quotes/{$quote->id}/look", ['look' => $other->id])->assertSessionHasNoErrors();
    $looks->choose($quote->company_id, $studio->id, $this->admin);
    $this->post("/quotes/{$quote->id}/send", quoteSeen($quote))->assertSessionHasNoErrors();
    quoteDecision($quote)->assertSessionHasNoErrors();
    $this->post("/quotes/{$quote->id}/invoice")->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $invoice = Invoice::query()->sole();
    expect($invoice->document_look_id)->toBeNull()
        ->and(app(Invoices::class)->draftContent($invoice)['design'])->toMatchArray(['layout' => 'modern', 'accent' => '#112233']);
});
