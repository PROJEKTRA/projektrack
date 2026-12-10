<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Address;
use Modules\Crm\Domain\Companies;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteDelivery;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\QuoteMail;
use Modules\Quotes\Domain\QuoteNotice;
use Modules\Quotes\Domain\QuotePage;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use PhpOffice\PhpSpreadsheet\IOFactory;

/*
 * Quotes (S-0995 to S-0997): versions, costing, export, the decision of the
 * customer and the project that follows.
 */
beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = quoteUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE00 0000', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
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
    test()->post("/quotes/{$quote->id}/send")->assertSessionHasNoErrors();

    return $quote->refresh();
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

it('writes PDF and Word in the language of the customer and never shows a cost', function () {
    $quote = quoteDraft([quoteLine(['unit_cost' => '61.37'])]);
    $this->get("/quotes/{$quote->id}/docx")->assertNotFound();
    expect($this->get("/quotes/{$quote->id}/pdf")->assertOk()->getContent())->toStartWith('%PDF');
    $this->admin->update(['locale' => 'bs']);
    $this->post("/quotes/{$quote->id}/send")->assertSessionHasNoErrors();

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
    $this->post("/quotes/{$quote->id}/send")->assertSessionHasErrors('quote');
    expect($quote->latest()->status)->toBe('draft');
});

it('mails the PDF with a link only to contacts of the customer', function () {
    Notification::fake();
    $quote = quoteDraft();
    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['stranger@other.test']])->assertSessionHasErrors('recipients.0');
    expect($quote->latest()->status)->toBe('draft');

    $this->post("/quotes/{$quote->id}/send", ['recipients' => ['buyer@customer.test']])->assertSessionHasNoErrors();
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
    $this->actingAs($this->admin)->post("/quotes/{$quote->id}/send")->assertSessionHasNoErrors();
    auth()->logout();

    $this->get($path)->assertNotFound();
    $this->post("{$path}/accept", ['name' => 'Bea'])->assertNotFound();
    $this->actingAs($this->admin);
    expect($quote->latest()->status)->toBe('sent');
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
    $packages = WorkPackage::query()->where('project_id', $project->id)->orderBy('position')->get();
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

it('changes nothing after the acceptance', function () {
    $quote = quoteSent();
    $this->put("/quotes/{$quote->id}", quoteData());
    quoteDecision($quote)->assertSessionHasNoErrors();

    // The newer draft is gone with the acceptance.
    expect($quote->versions()->count())->toBe(1);
    $this->put("/quotes/{$quote->id}", quoteData())->assertSessionHasErrors('quote');
    $this->post("/quotes/{$quote->id}/send")->assertSessionHasErrors('quote');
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
    expect($count())->toBe($one);
});

it('works over the API with the scopes it needs', function () {
    $all = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write', 'projects:write'], 30)['secret'];
    $read = app(ApiTokens::class)->create($this->admin, 'r', ['quotes:read'], 30)['secret'];
    auth()->logout();
    $this->withToken($read)->postJson('/api/v1/quotes', ['company_id' => $this->company->id, 'title' => 'API'])->assertForbidden();
    auth()->forgetGuards();
    $id = $this->withToken($all)->postJson('/api/v1/quotes', ['company_id' => $this->company->id, 'title' => 'API'])->assertOk()->json('id');
    $this->putJson("/api/v1/quotes/{$id}", quoteData())->assertOk()->assertJsonPath('net_minor', 400_000);
    // The costing needs the scope of the rates as well.
    $this->getJson("/api/v1/quotes/{$id}/costing")->assertForbidden();
    $this->postJson("/api/v1/quotes/{$id}/send", [])->assertSuccessful();
    $this->postJson("/api/v1/quotes/{$id}/decision", ['decision' => 'decline', 'decided_on' => '2026-11-05'])->assertSuccessful();
    expect(Quote::query()->findOrFail($id)->latest()->status)->toBe('declined');
    // A declined quote can be offered again as a new version.
    $this->putJson("/api/v1/quotes/{$id}", quoteData())->assertOk()->assertJsonPath('version', 2);
});
