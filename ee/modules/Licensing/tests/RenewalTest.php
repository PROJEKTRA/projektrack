<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\LicenseKeys;
use App\Licensing\LicenseToken;
use App\Models\AppNotification;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Licensing\Domain\Changes;
use Modules\Licensing\Domain\LicenseCheckout;
use Modules\Licensing\Domain\LicenseMail;
use Modules\Licensing\Domain\LicenseOrder;
use Modules\Licensing\Domain\LicenseOrderChange;
use Modules\Licensing\Domain\LicenseOrderEvent;
use Modules\Licensing\Domain\LicensePlan;

/*
 * PRD-LIC-08 and PRD-LIC-11: the next term and more users of a sold license.
 * PRD-LIC-09: licenses bought online through a merchant of record.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    app(TenantModules::class)->enable('licensing');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Licensor', 'street' => 'Testna 1', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4000000000000', 'vat_id' => '123456789012', 'vat_status' => 'registered', 'bank' => null, 'iban' => null, 'bic' => null, 'contact' => null, 'contact_name' => null, 'contact_phone' => null, 'contact_email' => null, 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->plan = LicensePlan::query()->create(['key' => 'business', 'name' => 'Business', 'edition' => 'business', 'term_months' => 12, 'price_lock_months' => 12, 'full_price' => '240', 'light_price' => '96.50', 'onboarding_price' => '0', 'currency' => 'EUR', 'active' => true, 'provider_product' => 'prod_synthetic']);
    $this->instance = 'inst_01JD8Q7Z5M3K9V2X4B6N8P0R1T';
});

/** An order sold directly, its first invoice paid, 10 full and 5 light users. */
function soldLicense(): LicenseOrder
{
    $order = orderedLicense();
    settleLast();

    return $order->refresh();
}

function orderedLicense(): LicenseOrder
{
    $company = app(Companies::class)->create(['company' => ['name' => 'Beispiel GmbH', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE123456789'], 'address' => ['line1' => 'Weg 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'country_code' => 'DE']], test()->admin);
    asSeller()->post('/licensing/orders', ['plan_id' => test()->plan->id, 'company_id' => $company->id, 'full_seats' => 10, 'light_seats' => 5, 'instance_id' => test()->instance, 'domain' => 'projects.customer.test', 'customer_name' => 'Beispiel GmbH', 'starts_on' => '2026-12-01'])->assertSessionHasNoErrors();

    return LicenseOrder::query()->sole();
}

function asSeller(): mixed
{
    // A new sign-in: sessions end while the test travels.
    auth()->logout();

    return test()->flushSession()->actingAs(test()->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
}

function issueLast(): Invoice
{
    $invoice = Invoice::query()->where('status', 'draft')->sole();
    // The vendor sits in Bosnia and Herzegovina: a person enters the fiscal receipt number.
    $invoice->update(['fiscal_reference' => 'BF-TEST']);
    app(Invoices::class)->finalizeUnseen($invoice, test()->admin);

    return $invoice->refresh();
}

function settleLast(): Invoice
{
    $invoice = issueLast();
    app(Invoices::class)->pay($invoice, now()->toDateString(), $invoice->gross_minor, null, test()->admin);

    return $invoice->refresh();
}

it('invoices more users for the days that are left and counts them once paid', function () {
    $order = soldLicense();
    $this->travelTo('2027-06-02 09:00:00');
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 0, 'light' => 0])->assertSessionHasErrors('light');
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 2, 'light' => 1])->assertSessionHasNoErrors();

    // 2 June to 30 November are 182 of 365 days: 2 x 119.67 + 48.12.
    $change = LicenseOrderChange::query()->sole();
    expect([$change->net_minor, $change->full_seats, $change->light_seats])->toBe([28746, 12, 6])
        ->and($order->refresh()->full_seats)->toBe(10);
    asSeller()->post("/licensing/orders/{$order->id}/renewal")->assertSessionHasErrors('order');
    asSeller()->post("/licensing/orders/{$order->id}/cancel")->assertSessionHasErrors('order');

    settleLast();
    expect([$order->refresh()->full_seats, $order->light_seats, $order->status, $order->serial, $order->ends_on->toDateString()])->toBe([12, 6, 'paid', 3, '2027-11-30']);
    $this->artisan('projektrack:licensing:check');
    expect([$order->refresh()->status, $order->serial])->toBe(['paid', 3]);

    // The money of the change is given back: nothing more is signed until somebody looked.
    $invoice = Invoice::query()->findOrFail($change->invoice_id);
    app(Invoices::class)->pay($invoice, '2027-06-02', -100, 'returned', $this->admin);
    $this->artisan('projektrack:licensing:check');
    expect($order->refresh()->status)->toBe('review');
});

it('tells about the end, drafts the next term and prolongs the license on payment', function () {
    $order = soldLicense();
    $notices = fn (): int => AppNotification::query()->where('type', 'licensing.order')->count();
    $told = $notices();
    $this->travelTo('2027-10-01 09:00:00');
    $this->artisan('projektrack:licensing:check');
    $this->artisan('projektrack:licensing:check');
    expect($notices())->toBe($told + 1)->and(LicenseOrderChange::query()->count())->toBe(0);

    $this->travelTo('2027-10-31 09:00:00');
    $this->artisan('projektrack:licensing:check');
    $this->artisan('projektrack:licensing:check');
    $change = LicenseOrderChange::query()->sole();
    expect($notices())->toBe($told + 2)
        ->and([$change->kind, $change->net_minor, $change->ends_on->toDateString()])->toBe(['renewal', 288250, '2028-11-30']);

    settleLast();
    expect([$order->refresh()->ends_on->toDateString(), $order->serial, $order->renewal_notice])->toBe(['2028-11-30', 3, null]);
});

it('drafts no next term for a license that does not renew, and takes an open change back', function () {
    $order = soldLicense();
    asSeller()->post("/licensing/orders/{$order->id}/renews")->assertSessionHasNoErrors();
    $this->travelTo('2027-11-20 09:00:00');
    $this->artisan('projektrack:licensing:check');
    expect(LicenseOrderChange::query()->count())->toBe(0);

    asSeller()->post("/licensing/orders/{$order->id}/renewal")->assertSessionHasNoErrors();
    asSeller()->delete("/licensing/orders/{$order->id}/change")->assertSessionHasNoErrors();
    expect(LicenseOrderChange::query()->sole()->status)->toBe('withdrawn')->and(Invoice::query()->where('status', 'draft')->count())->toBe(0);
    asSeller()->get("/licensing/orders/{$order->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('order.renews', false)->where('changes.0.status', 'withdrawn')->where('can.change', true));
});

it('shows what the licenses bring, what ends and what was lost', function () {
    soldLicense();
    // 10 x 240 + 5 x 96.50 a year.
    $sum = fn (): array => app(Changes::class)->overview();
    expect($sum())->toBe([['currency' => 'EUR', 'monthly' => 24021, 'yearly' => 288250, 'licenses' => 1, 'ending' => 0, 'ending_monthly' => 0, 'lost' => 0, 'lost_monthly' => 0]]);
    $this->travelTo('2027-11-01 09:00:00');
    expect($sum()[0]['ending'])->toBe(1);
    $this->travelTo('2028-01-01 09:00:00');
    expect([$sum()[0]['licenses'], $sum()[0]['lost'], $sum()[0]['lost_monthly']])->toBe([0, 1, 24021]);
    asSeller()->get('/licensing')->assertOk();
});

it('charges added users for the days that are left and for every later term already paid', function (array $terms, string $today, string $price) {
    $terms = array_map(fn (array $t): array => ['from' => $t[0], 'to' => $t[1], 'full' => $t[2], 'light' => '0'], $terms);
    expect(Changes::share($terms, $today))->toBe([$price, '0.0000']);
})->with([
    'first day' => [[['2026-12-01', '2027-11-30', '240']], '2026-12-01', '240.0000'],
    'last day' => [[['2026-12-01', '2027-11-30', '240']], '2027-11-30', '0.6575'],
    'leap year' => [[['2027-12-01', '2028-11-30', '366']], '2028-02-29', '276.0000'],
    // 30 January to 28 February: 30 days, not the 28 of February.
    'short month' => [[['2027-01-30', '2027-02-28', '30']], '2027-02-01', '28.0000'],
    'next term paid early' => [[['2026-12-01', '2027-11-30', '240'], ['2027-12-01', '2028-11-30', '300']], '2027-11-10', '313.8082'],
]);

/** An open invoice draft of the order is issued with another price and paid. */
function settleOtherwise(string $price): void
{
    $draft = Invoice::query()->where('status', 'draft')->sole();
    app(Invoices::class)->change($draft, $draft->service_from->toDateString(), $draft->service_to->toDateString(), [['description' => 'x', 'quantity' => '10', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard']], test()->admin);
    settleLast();
}

it('keeps a term that was paid otherwise for a person, who accepts it', function () {
    $order = soldLicense();
    $this->travelTo('2027-11-10 09:00:00');
    asSeller()->post("/licensing/orders/{$order->id}/renewal")->assertSessionHasNoErrors();
    expect(Invoice::query()->where('status', 'draft')->sole())->billed_in_advance->toBeTrue()->service_from->toDateString()->toBe('2027-12-01')->service_to->toDateString()->toBe('2028-11-30');
    settleOtherwise('200');
    expect([$order->refresh()->status, $order->ends_on->toDateString(), LicenseOrderChange::query()->sole()->status])->toBe(['review', '2027-11-30', 'review']);
    $serial = $order->serial;
    $this->artisan('projektrack:licensing:check');
    $this->artisan('projektrack:licensing:check');
    expect([$order->refresh()->status, $order->serial])->toBe(['review', $serial]);

    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect([$order->refresh()->status, $order->ends_on->toDateString(), $order->serial])->toBe(['paid', '2028-11-30', $serial + 1]);
    $this->artisan('projektrack:licensing:check');
    expect($order->refresh()->status)->toBe('paid');

    // A user more, in both terms that are paid: 240 x 21 / 365 + 240.
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 1, 'light' => 0])->assertSessionHasNoErrors();
    expect(LicenseOrderChange::query()->orderByDesc('id')->firstOrFail()->net_minor)->toBe(25381);
});

it('takes added users back once their invoice was given back', function () {
    $order = soldLicense();
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 2, 'light' => 0])->assertSessionHasNoErrors();
    $invoice = settleLast();
    expect($order->refresh()->full_seats)->toBe(12);
    app(Invoices::class)->pay($invoice, now()->toDateString(), -$invoice->paid_minor, 'returned', $this->admin);
    $this->artisan('projektrack:licensing:check');
    // Money back without a credit note: the invoice is open again, so somebody settles it first.
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasErrors('order');
    app(Invoices::class)->cancel($invoice->refresh(), $this->admin);
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect([$order->refresh()->full_seats, $order->status, LicenseOrderChange::query()->sole()->status])->toBe([10, 'paid', 'reversed']);
});

it('adds users that cost nothing at once, and renews at the new price after the lock', function () {
    $this->plan->update(['light_price' => '0']);
    $order = soldLicense();
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 0, 'light' => 3])->assertSessionHasNoErrors();
    expect([$order->refresh()->light_seats, $order->status, Invoice::query()->where('status', 'draft')->count()])->toBe([8, 'paid', 0]);
    asSeller()->post("/licensing/plans/{$this->plan->id}/prices", ['full_price' => '300,00', 'light_price' => '0'])->assertSessionHasNoErrors();
    $this->travelTo('2027-11-10 09:00:00');
    asSeller()->post("/licensing/orders/{$order->id}/renewal")->assertSessionHasNoErrors();
    expect(LicenseOrderChange::query()->where('kind', 'renewal')->sole()->net_minor)->toBe(300000);
});

/** Ordered on the page of the order, its invoice issued and paid. */
function buyMore(LicenseOrder $order, string $what, int $full = 0): Invoice
{
    asSeller()->post("/licensing/orders/{$order->id}/{$what}", ['full' => $full, 'light' => 0])->assertSessionHasNoErrors();

    return settleLast();
}

function giveBack(Invoice $invoice, bool $cancel = true): void
{
    $invoice->refresh();
    app(Invoices::class)->pay($invoice, now()->toDateString(), -$invoice->paid_minor, 'returned', test()->admin);
    if ($cancel) {
        app(Invoices::class)->cancel($invoice->refresh(), test()->admin);
    }
    test()->artisan('projektrack:licensing:check');
}

/** @return array{int, string, string} full users, last day and status */
function standsNow(LicenseOrder $order): array
{
    return [$order->refresh()->full_seats, $order->ends_on->toDateString(), $order->status];
}

it('counts the corrected invoice and bills nothing twice', function () {
    $order = orderedLicense();
    app(Invoices::class)->correct(issueLast(), $this->admin);
    asSeller()->post("/licensing/orders/{$order->id}/invoice")->assertSessionHasErrors('order');
    settleLast();
    $this->artisan('projektrack:licensing:check');
    expect(standsNow($order))->toBe([10, '2027-11-30', 'paid']);

    $this->travelTo('2027-11-02 09:00:00');
    asSeller()->post("/licensing/orders/{$order->id}/renewal")->assertSessionHasNoErrors();
    app(Invoices::class)->correct(issueLast(), $this->admin);
    settleLast();
    $this->artisan('projektrack:licensing:check');
    $this->artisan('projektrack:licensing:check');
    expect(standsNow($order))->toBe([10, '2028-11-30', 'paid'])
        ->and(LicenseOrderChange::query()->sole()->status)->toBe('applied')
        ->and(Invoice::query()->where('status', 'draft')->count())->toBe(0);
});

it('takes no term back while a later change is still open', function () {
    $order = soldLicense();
    $this->travelTo('2027-11-10 09:00:00');
    $renewal = buyMore($order, 'renewal');
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 1, 'light' => 0])->assertSessionHasNoErrors();
    giveBack($renewal);
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasErrors('order');
    asSeller()->delete("/licensing/orders/{$order->id}/change")->assertSessionHasNoErrors();
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect(standsNow($order))->toBe([10, '2027-11-30', 'paid']);
});

it('takes several refunded changes back, the last one first', function () {
    $order = soldLicense();
    $this->travelTo('2027-06-02 09:00:00');
    $seats = buyMore($order, 'seats', 2);
    $this->travelTo('2027-11-10 09:00:00');
    $renewal = buyMore($order, 'renewal');
    expect(standsNow($order))->toBe([12, '2028-11-30', 'paid']);
    giveBack($seats);
    giveBack($renewal);
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect(standsNow($order))->toBe([10, '2027-11-30', 'paid']);

    $terms = [buyMore($order, 'renewal'), buyMore($order, 'renewal')];
    expect(standsNow($order))->toBe([10, '2029-11-30', 'paid']);
    array_map(giveBack(...), $terms);
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect(standsNow($order))->toBe([10, '2027-11-30', 'paid']);
});

it('takes no term back that added users were paid for, until they are refunded too', function () {
    $order = soldLicense();
    $this->travelTo('2027-11-10 09:00:00');
    $renewal = buyMore($order, 'renewal');
    $seats = buyMore($order, 'seats', 1);
    giveBack($renewal);
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasErrors('order');
    expect(standsNow($order))->toBe([11, '2028-11-30', 'review']);
    giveBack($seats);
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect(standsNow($order))->toBe([10, '2027-11-30', 'paid']);
});

it('looks again at an accepted invoice once its money is gone, and at a new one from the start', function () {
    $order = orderedLicense();
    settleOtherwise('200');
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    $this->artisan('projektrack:licensing:check');
    expect($order->refresh()->status)->toBe('paid');
    giveBack(Invoice::query()->sole(), cancel: false);
    expect($order->refresh()->status)->toBe('review');

    app(Invoices::class)->cancel(Invoice::query()->sole(), $this->admin);
    asSeller()->post("/licensing/orders/{$order->id}/invoice")->assertSessionHasNoErrors();
    settleOtherwise('1');
    expect($order->refresh()->status)->toBe('review');
});

it('drafts the next term once an order for more users is out of the way', function () {
    $order = soldLicense();
    $this->travelTo('2027-10-28 09:00:00');
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 1, 'light' => 0])->assertSessionHasNoErrors();
    foreach (['2027-10-31', '2027-11-23'] as $day) {
        $this->travelTo("{$day} 09:00:00");
        $this->artisan('projektrack:licensing:check');
    }
    $this->travelTo('2027-11-24 09:00:00');
    settleLast();
    $this->travelTo('2027-11-25 09:00:00');
    $this->artisan('projektrack:licensing:check');
    $draft = LicenseOrderChange::query()->where('kind', 'renewal')->sole();
    expect([$draft->full_seats, $draft->status])->toBe([11, 'open']);

    // Withdrawn by a person: it does not come back by itself.
    asSeller()->delete("/licensing/orders/{$order->id}/change")->assertSessionHasNoErrors();
    $this->artisan('projektrack:licensing:check');
    expect(LicenseOrderChange::query()->where('status', 'open')->count())->toBe(0);
});

it('cancels no order whose added users are still paid', function () {
    $order = soldLicense();
    $first = Invoice::query()->sole();
    $seats = buyMore($order, 'seats', 1);
    giveBack($first);
    asSeller()->post("/licensing/orders/{$order->id}/cancel")->assertSessionHasErrors('order');
    giveBack($seats);
    asSeller()->post("/licensing/orders/{$order->id}/cancel")->assertSessionHasNoErrors();
    expect($order->refresh()->status)->toBe('cancelled');
});

it('counts the price of a next term from its first day', function () {
    $order = soldLicense();
    asSeller()->post("/licensing/plans/{$this->plan->id}/prices", ['full_price' => '300,00', 'light_price' => '96,50'])->assertSessionHasNoErrors();
    $this->travelTo('2027-11-10 09:00:00');
    buyMore($order, 'renewal');
    expect(app(Changes::class)->overview()[0]['yearly'])->toBe(288250);
    $this->travelTo('2027-12-01 09:00:00');
    expect(app(Changes::class)->overview()[0]['yearly'])->toBe(348250);
});

it('adds users at once whose share of the days is less than a cent', function () {
    $this->plan->update(['light_price' => '1']);
    $order = soldLicense();
    $this->travelTo('2027-11-30 09:00:00');
    asSeller()->post("/licensing/orders/{$order->id}/seats", ['full' => 0, 'light' => 1])->assertSessionHasNoErrors();
    expect([$order->refresh()->light_seats, LicenseOrderChange::query()->sole()->invoice_id])->toBe([6, null]);
});

// PRD-LIC-09

function sellOnline(): void
{
    config(['licensing.polar.access_token' => 'synthetic', 'licensing.polar.webhook_secret' => 'whsec_'.base64_encode('synthetic-secret-of-the-test')]);
    Http::preventStrayRequests();
    Http::fake(['api.polar.sh/v1/checkouts/' => Http::response(['url' => 'https://polar.sh/checkout/synthetic'], 201)]);
}

/** The jobs that sign and mail, also where the queue is a table; they leave no tenant behind. */
function runLicenseJobs(): void
{
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set(test()->admin->tenant()->firstOrFail());
}

/** @param array<string, mixed> $data */
function providerSays(string $type, array $data, string $id = 'msg_1', ?string $key = null, ?int $at = null): TestResponse
{
    $at ??= now()->getTimestamp();
    $body = json_encode(['type' => $type, 'data' => $data]);
    $signature = base64_encode(hash_hmac('sha256', "{$id}.{$at}.{$body}", $key ?? 'synthetic-secret-of-the-test', true));

    $response = test()->call('POST', '/licensing/payments', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_WEBHOOK_ID' => $id, 'HTTP_WEBHOOK_TIMESTAMP' => (string) $at, 'HTTP_WEBHOOK_SIGNATURE' => 'v1,bm90aGluZw== v1,'.$signature], (string) $body);
    runLicenseJobs();

    return $response;
}

/** @return array<string, mixed> */
function providerOrder(array $changes = []): array
{
    return [...['metadata' => ['license_checkout' => LicenseCheckout::query()->sole()->id], 'subscription_id' => 'sub_synthetic', 'billing_reason' => 'subscription_create', 'net_amount' => 57650, 'currency' => 'eur'], ...$changes];
}

function buyOnline(array $changes = []): TestResponse
{
    return test()->post('/licensing/buy', [...['plan_id' => test()->plan->id, 'full_seats' => 2, 'light_seats' => 1, 'customer_name' => 'Beispiel GmbH', 'email' => 'buyer@customer.test', 'instance_id' => test()->instance, 'domain' => 'projects.customer.test'], ...$changes]);
}

it('sells nothing online until a provider is set up', function () {
    $this->get('/licensing/buy')->assertNotFound();
    buyOnline()->assertNotFound();
    providerSays('order.paid', [])->assertNotFound();
});

it('sells a license online, signs it here and mails it, once per message', function () {
    Notification::fake();
    sellOnline();
    $this->get('/licensing/buy?instance='.$this->instance.'&domain=<x>')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Licensing::Shared', false)->where('instance', $this->instance)->where('domain', '')->where('plans.0.full', 24000));
    buyOnline(['domain' => 'x'])->assertSessionHasErrors('domain');
    buyOnline()->assertRedirect('https://polar.sh/checkout/synthetic');
    $return = null;
    Http::assertSent(function (ClientRequest $request) use (&$return): bool {
        $return = $request['success_url'];

        // 2 x 240 + 96.50: the price is the one agreed here.
        return $request->hasHeader('Authorization', 'Bearer synthetic') && $request['prices']['prod_synthetic'][0]['price_amount'] === 57650 && $request['allow_discount_codes'] === false;
    });
    $page = parse_url((string) $return, PHP_URL_PATH);
    $state = fn (): string => (string) $this->get((string) $page)->assertOk()->inertiaProps('state');
    expect($state())->toBe('waiting')->and($this->get('/licensing/buy/'.str_repeat('x', 43))->status())->toBe(404);

    // A key file as ee/licensing/issue.php writes it, for a key this instance trusts.
    $pair = sodium_crypto_sign_keypair();
    [$salt, $nonce] = [random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES), random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)];
    $lock = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'synthetic passphrase', $salt, SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $file = tempnam(sys_get_temp_dir(), 'key');
    file_put_contents($file, json_encode(['kid' => 'test', 'salt' => base64_encode($salt), 'nonce' => base64_encode($nonce), 'key' => base64_encode(sodium_crypto_secretbox(sodium_crypto_sign_secretkey($pair), $nonce, $lock))]));
    config(['licensing.signing.key_file' => $file, 'licensing.signing.passphrase' => 'synthetic passphrase']);
    $keys = new LicenseKeys([['kid' => 'test', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2000-01-01T00:00:00Z', 'valid_until' => '2100-01-01T00:00:00Z', 'status' => 'active']]);
    app()->instance(LicenseKeys::class, $keys);

    providerSays('order.paid', providerOrder())->assertStatus(202);
    providerSays('order.paid', providerOrder())->assertStatus(202);
    $order = LicenseOrder::query()->sole();
    $license = LicenseToken::decode((string) $order->token, $keys);
    expect([$order->status, $order->serial, $order->channel, $order->company_id])->toBe(['active', 1, 'checkout', null])
        ->and([$license->fullSeats, $license->lightSeats, $license->declaredStatus, $license->expiresAt->toDateString()])->toBe([2, 1, 'active', '2027-12-01'])
        ->and($state())->toBe('ready')
        ->and(Invoice::query()->count())->toBe(0);
    Notification::assertSentOnDemandTimes(LicenseMail::class, 1);

    // The next term, then the buyer stops it.
    providerSays('order.paid', providerOrder(['billing_reason' => 'subscription_cycle']), 'msg_2')->assertStatus(202);
    expect([$order->refresh()->ends_on->toDateString(), $order->serial, $order->status])->toBe(['2028-11-30', 2, 'active']);
    Notification::assertSentOnDemandTimes(LicenseMail::class, 2);
    providerSays('subscription.canceled', ['id' => 'sub_synthetic', 'metadata' => providerOrder()['metadata']], 'msg_3')->assertStatus(202);
    expect($order->refresh()->renews)->toBeFalse();

    // Money given back: for a person.
    providerSays('order.refunded', providerOrder(), 'msg_4')->assertStatus(202);
    expect($order->refresh()->status)->toBe('review')->and($state())->toBe('checking');
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    runLicenseJobs();
    expect([$order->refresh()->status, $order->serial])->toBe(['active', 3]);
    asSeller()->get("/licensing/orders/{$order->id}")->assertOk();
    asSeller()->get('/licensing')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('orders.0.company', 'Beispiel GmbH'));
    unlink($file);
});

it('takes only what the provider signed, just now, for licenses', function () {
    sellOnline();
    buyOnline();
    providerSays('order.paid', providerOrder(), key: 'another secret')->assertForbidden();
    providerSays('order.paid', providerOrder(), at: now()->subMinutes(6)->getTimestamp())->assertForbidden();
    $this->post('/licensing/payments', ['type' => 'order.paid'])->assertForbidden();
    // Another product of the same seller, and a message that overtook the first one.
    providerSays('order.paid', providerOrder(['metadata' => []]), 'msg_a')->assertStatus(202);
    providerSays('order.paid', providerOrder(['billing_reason' => 'subscription_cycle']), 'msg_b')->assertStatus(409);
    expect(LicenseOrder::query()->count())->toBe(0);
});

it('asks a person when another amount arrives, and signs offline without a key here', function () {
    sellOnline();
    buyOnline();
    providerSays('order.paid', providerOrder(['net_amount' => 1]))->assertStatus(202);
    $order = LicenseOrder::query()->sole();
    expect([$order->status, $order->token])->toBe(['review', null]);
    asSeller()->post("/licensing/orders/{$order->id}/checked");
    expect($order->refresh()->status)->toBe('paid');
    asSeller()->get("/licensing/orders/{$order->id}/payload")->assertOk()->assertJsonPath('status', 'active');
    // The same installation cannot buy twice.
    buyOnline()->assertSessionHasErrors('instance_id');
});

it('leaves a renewal with another amount, a refund and a second license to a person, and tells why', function () {
    sellOnline();
    buyOnline();
    $first = LicenseCheckout::query()->sole();
    buyOnline();
    $second = LicenseCheckout::query()->whereKeyNot($first->id)->sole();
    $say = fn (LicenseCheckout $of, string $type, array $changes, string $id): TestResponse => providerSays($type, [...['metadata' => ['license_checkout' => $of->id], 'subscription_id' => "sub_{$of->id}", 'billing_reason' => 'subscription_create', 'net_amount' => 57650, 'currency' => 'eur'], ...$changes], $id)->assertStatus(202);
    $say($first, 'order.paid', [], 'msg_1');
    $say($second, 'order.paid', [], 'msg_2');
    $order = LicenseOrder::query()->findOrFail($first->refresh()->license_order_id);
    expect([$order->status, LicenseOrder::query()->findOrFail($second->refresh()->license_order_id)->status])->toBe(['paid', 'review']);

    $told = AppNotification::query()->count();
    $say($first, 'order.paid', ['billing_reason' => 'subscription_cycle', 'net_amount' => 57000], 'msg_3');
    expect([$order->refresh()->status, $order->ends_on->toDateString()])->toBe(['review', '2027-11-30']);
    // Given back while somebody is at it: told again, and in the history.
    $say($first, 'order.refunded', [], 'msg_4');
    expect(AppNotification::query()->count())->toBe($told + 2)
        ->and(LicenseOrderEvent::query()->where('license_order_id', $order->id)->orderBy('id')->get()->pluck('event')->all())->toContain('amount_differs', 'refunded');
    asSeller()->post("/licensing/orders/{$order->id}/checked")->assertSessionHasNoErrors();
    expect([$order->refresh()->status, $order->ends_on->toDateString()])->toBe(['paid', '2028-11-30']);
});

it('signs nothing for a test payment and forgets what nobody paid', function () {
    sellOnline();
    config(['licensing.polar.sandbox' => true]);
    buyOnline()->assertRedirect();
    providerSays('order.paid', providerOrder())->assertStatus(202);
    expect(LicenseOrder::query()->sole()->status)->toBe('review')
        // No money came, so it brings nothing.
        ->and(app(Changes::class)->overview())->toBe([]);
    buyOnline(['instance_id' => 'inst_01JD8Q7Z5M3K9V2X4B6N8P0R2T']);
    $this->travel(31)->days();
    $this->artisan('projektrack:licensing:check');
    expect(LicenseCheckout::query()->sole()->license_order_id)->not->toBeNull();
});

it('sells a license that is valid at once, also after midnight here', function () {
    sellOnline();
    // 00:30 on the 2nd in Sarajevo is still the 1st in UTC, by which a license is read.
    $this->travelTo('2027-07-01 22:30:00');
    buyOnline();
    providerSays('order.paid', providerOrder())->assertStatus(202);
    $order = LicenseOrder::query()->sole();
    expect([$order->starts_on->toDateString(), $order->ends_on->toDateString()])->toBe(['2027-07-01', '2028-06-30']);

    // Paid again after it was cancelled here: in the history, and somebody is told.
    asSeller()->post("/licensing/orders/{$order->id}/cancel")->assertSessionHasNoErrors();
    providerSays('order.paid', providerOrder(['billing_reason' => 'subscription_cycle']), 'msg_2')->assertStatus(202);
    expect(LicenseOrderEvent::query()->orderByDesc('id')->firstOrFail()->event)->toBe('renewed')
        ->and([$order->refresh()->status, $order->ends_on->toDateString()])->toBe(['cancelled', '2028-06-30']);
});

it('says so when the payment page cannot be opened', function () {
    config(['licensing.polar.access_token' => 'synthetic', 'licensing.polar.webhook_secret' => 'whsec_synthetic']);
    Http::fake(['*' => Http::response(['url' => 'https://polar.sh.evil.test/x'], 201)]);
    buyOnline()->assertSessionHasErrors('plan_id');
});
