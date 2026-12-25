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
    $company = app(Companies::class)->create(['company' => ['name' => 'Beispiel GmbH', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'eu_business', 'country_code' => 'DE', 'vat_id' => 'DE123456789'], 'address' => ['line1' => 'Weg 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'country_code' => 'DE']], test()->admin);
    asSeller()->post('/licensing/orders', ['plan_id' => test()->plan->id, 'company_id' => $company->id, 'full_seats' => 10, 'light_seats' => 5, 'instance_id' => test()->instance, 'domain' => 'projects.customer.test', 'customer_name' => 'Beispiel GmbH', 'starts_on' => '2026-12-01'])->assertSessionHasNoErrors();
    settleLast();

    return LicenseOrder::query()->sole();
}

function asSeller(): mixed
{
    // A new sign-in: sessions end while the test travels.
    auth()->logout();

    return test()->flushSession()->actingAs(test()->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
}

function settleLast(): Invoice
{
    $invoice = app(Invoices::class)->finalizeUnseen(Invoice::query()->where('status', 'draft')->sole(), test()->admin);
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

it('counts the days that are left', function (string $end, int $months, string $today, array $days) {
    expect(Changes::days($end, $months, $today))->toBe($days);
})->with([
    'first day' => ['2027-11-30', 12, '2026-12-01', [365, 365]],
    'last day' => ['2027-11-30', 12, '2027-11-30', [1, 365]],
    'leap year' => ['2028-11-30', 12, '2028-02-29', [276, 366]],
    'month' => ['2027-02-28', 1, '2027-02-15', [14, 28]],
]);

// PRD-LIC-09

function sellOnline(): void
{
    config(['licensing.polar.access_token' => 'synthetic', 'licensing.polar.webhook_secret' => 'whsec_'.base64_encode('synthetic-secret-of-the-test')]);
    Http::preventStrayRequests();
    Http::fake(['api.polar.sh/v1/checkouts/' => Http::response(['url' => 'https://polar.sh/checkout/synthetic'], 201)]);
}

/** @param array<string, mixed> $data */
function providerSays(string $type, array $data, string $id = 'msg_1', ?string $key = null, ?int $at = null): TestResponse
{
    $at ??= now()->getTimestamp();
    $body = json_encode(['type' => $type, 'data' => $data]);
    $signature = base64_encode(hash_hmac('sha256', "{$id}.{$at}.{$body}", $key ?? 'synthetic-secret-of-the-test', true));

    $response = test()->call('POST', '/licensing/payments', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_WEBHOOK_ID' => $id, 'HTTP_WEBHOOK_TIMESTAMP' => (string) $at, 'HTTP_WEBHOOK_SIGNATURE' => 'v1,bm90aGluZw== v1,'.$signature], (string) $body);
    // A job that ran at once leaves no tenant behind.
    app(TenantContext::class)->set(test()->admin->tenant()->firstOrFail());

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
    app(TenantContext::class)->set($this->tenant);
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

it('says so when the payment page cannot be opened', function () {
    config(['licensing.polar.access_token' => 'synthetic', 'licensing.polar.webhook_secret' => 'whsec_synthetic']);
    Http::fake(['*' => Http::response(['url' => 'https://polar.sh.evil.test/x'], 201)]);
    buyOnline()->assertSessionHasErrors('plan_id');
});
