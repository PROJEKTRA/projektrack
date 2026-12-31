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
use App\Models\Tenant;
use App\Models\User;
use App\Modules\EditionNotLicensed;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Contact;
use Modules\Dunning\Domain\ContactReminders;
use Modules\Dunning\Domain\Dunning;
use Modules\Dunning\Domain\DunningDelivery;
use Modules\Dunning\Domain\DunningLevel;
use Modules\Dunning\Domain\DunningNotice;
use Modules\Dunning\Domain\NoticeMail;
use Modules\Dunning\Domain\NoticePdf;
use Modules\Dunning\Domain\SendNotice;
use Modules\Dunning\Http\DunningController;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\Invoices;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * PRD-INV-17: reminders for overdue invoices.
 */

beforeEach(function () {
    // E-mails go out at once, also where the environment has a queue.
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-10-01 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    // The one made before does not know this key.
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetInstance(InstanceLicense::class);
    app(TenantModules::class)->enable('dunning');
    app()->forgetScopedInstances();
    $this->controller = dunUser('controller');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], dunUser('admin'));
    app()->forgetScopedInstances();
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], $this->controller);
});

afterEach(fn () => @unlink($this->file));

/** Days later nobody is signed in any more, so a new session begins. */
function dunAt(string $time): void
{
    test()->travelTo($time);
    test()->flushSession();
    test()->actingAs(test()->controller);
}

function dunUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** Issued on 1 October, due on 15 October: 1,000.00 and 190.00 tax. */
function dunInvoice(): Invoice
{
    $draft = app(Invoices::class)->draft(test()->company->id, '2026-09-01', '2026-09-30', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '1000.00', 'rate_class' => 'standard']], test()->controller);

    return app(Invoices::class)->finalizeUnseen($draft, test()->controller);
}

/** @param list<array{0: int, 1: int, 2: string, 3: string}> $levels */
function dunLevels(array $levels = [[7, 7, '0', '0'], [21, 7, '5.00', '9.27'], [35, 5, '10.00', '9.27']]): TestResponse
{
    return test()->actingAs(test()->controller)->put('/dunning/levels', ['levels' => array_map(fn (array $l): array => ['days_after_due' => $l[0], 'pay_within_days' => $l[1], 'fee' => $l[2], 'interest' => $l[3]], $levels)]);
}

function dunIssue(Invoice $invoice, int $level, bool $send = false): TestResponse
{
    return test()->actingAs(test()->controller)->post('/dunning', ['items' => [['invoice_id' => $invoice->id, 'level_no' => $level]], 'send' => $send]);
}

/** @return array<string, mixed> */
function dunRow(int $i = 0): array
{
    return test()->actingAs(test()->controller)->get('/dunning')->assertOk()->inertiaProps('overdue')[$i];
}

it('needs the license of its edition', function () {
    DB::table('instance_licenses')->delete();
    app()->forgetInstance(InstanceLicense::class);
    app()->forgetScopedInstances();
    // Without it what was issued can still be read, but nothing new is made.
    $this->actingAs($this->controller)->get('/dunning')->assertOk();
    dunLevels()->assertForbidden();
    app(TenantModules::class)->disable('dunning');
    $this->get('/dunning')->assertNotFound();
    expect(fn () => app(TenantModules::class)->enable('dunning'))->toThrow(EditionNotLicensed::class);
});

it('shows an overdue invoice and when each reminder may go out', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    // On the due date nothing is overdue.
    dunAt('2026-10-15 21:00:00');
    expect($this->get('/dunning')->inertiaProps('overdue'))->toBe([]);
    dunAt('2026-10-21 09:00:00');
    expect(dunRow())->toMatchArray(['number' => $invoice->number, 'overdue_days' => 6, 'open_minor' => 119_000, 'next' => 1, 'next_on' => '2026-10-22', 'ready' => false]);
    dunIssue($invoice, 1)->assertSessionHasErrors('items');
    dunAt('2026-10-22 09:00:00');
    expect(dunRow()['ready'])->toBeTrue();
});

it('counts fee and interest once, half up, and keeps the fees of earlier reminders', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    expect(DunningNotice::query()->sole()->total_minor)->toBe(119_000);

    dunAt('2026-11-05 09:00:00');
    dunIssue($invoice, 2)->assertSessionHasNoErrors();
    $second = DunningNotice::query()->where('level_no', 2)->sole();
    // 1,190.00 x 9.27 % x 21 / 365 = 6.3468...
    expect($second->interest_minor)->toBe(635)->and($second->fee_minor)->toBe(500)->and($second->total_minor)->toBe(120_135)
        ->and($second->pay_until->toDateString())->toBe('2026-11-12');

    dunAt('2026-11-19 09:00:00');
    dunIssue($invoice, 3)->assertSessionHasNoErrors();
    $third = DunningNotice::query()->where('level_no', 3)->sole();
    // 35 days: 10.578; the interest of before is in it, the fee of before is added.
    expect($third->interest_minor)->toBe(1058)->and($third->total_minor)->toBe(119_000 + 1058 + 500 + 1000);
    expect(dunRow())->toMatchArray(['next' => null, 'ready' => false]);
    // The invoice itself owes what it owed.
    expect($invoice->refresh()->openMinor())->toBe(119_000);
});

it('does not draw the next reminder right after a late one', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-12-01 09:00:00');
    dunIssue($invoice, 2)->assertSessionHasErrors('items');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    expect(dunRow())->toMatchArray(['next' => 2, 'next_on' => '2026-12-15', 'ready' => false]);
    // A second click, or a page out of date, reminds nobody twice.
    dunIssue($invoice, 1)->assertSessionHasErrors('items');
    expect(DunningNotice::query()->count())->toBe(1);
});

it('reminds of what is open after a payment, and not at all once it is paid', function () {
    $invoice = dunInvoice();
    dunLevels([[7, 7, '0', '10']])->assertSessionHasNoErrors();
    dunAt('2026-10-25 09:00:00');
    app(Invoices::class)->pay($invoice, '2026-10-20', 46_000, null, $this->controller);
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    // 730.00 x 10 % x 10 / 365 = 2.00
    expect(DunningNotice::query()->sole()->only(['open_minor', 'interest_minor', 'total_minor']))->toBe(['open_minor' => 73_000, 'interest_minor' => 200, 'total_minor' => 73_200]);
    app(Invoices::class)->pay($invoice->refresh(), '2026-10-25', 73_000, null, $this->controller);
    expect($this->get('/dunning')->inertiaProps('overdue'))->toBe([]);
});

it('issues all chosen reminders or none', function () {
    [$one, $two] = [dunInvoice(), dunInvoice()];
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    app(Invoices::class)->pay($two, '2026-10-21', 119_000, null, $this->controller);
    $this->post('/dunning', ['items' => [['invoice_id' => $one->id, 'level_no' => 1], ['invoice_id' => $two->id, 'level_no' => 1]]])->assertSessionHasErrors('items');
    expect(DunningNotice::query()->count())->toBe(0);
});

it('leaves an invoice on hold alone until the day', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    $this->put("/dunning/holds/{$invoice->id}", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->put("/dunning/holds/{$invoice->id}", ['reason' => 'Disputed', 'until' => '2026-10-30'])->assertSessionHasNoErrors();
    dunIssue($invoice, 1)->assertSessionHasErrors('items');
    expect(dunRow())->toMatchArray(['ready' => false, 'hold' => ['reason' => 'Disputed', 'until' => '2026-10-30']]);
    dunAt('2026-10-31 09:00:00');
    expect(dunRow()['ready'])->toBeTrue();
    $this->delete("/dunning/holds/{$invoice->id}")->assertSessionHasNoErrors();
});

it('mails letter and invoice in the language of the document, and not once it is paid', function () {
    Notification::fake();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => 'bills@customer.test', 'invoice_recipient' => true]);
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1, true)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    Notification::assertSentOnDemandTimes(NoticeMail::class, 1);
    expect(DunningDelivery::query()->sole()->status)->toBe('sent')
        ->and(app(ContactReminders::class)->export('bills@customer.test')['sent'][0])->toMatchArray(['issued_on' => '2026-10-22', 'status' => 'sent']);

    $notice = DunningNotice::query()->sole();
    expect($notice->content()['title'])->toBe('Payment reminder')->and(app(NoticePdf::class)->render($notice))->toStartWith('%PDF');
    $this->get("/dunning/notices/{$notice->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    app(Invoices::class)->pay($invoice->refresh(), '2026-10-22', 119_000, null, $this->controller);
    $this->post("/dunning/notices/{$notice->id}/send")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    Notification::assertSentOnDemandTimes(NoticeMail::class, 1);
    expect(DunningDelivery::query()->orderByDesc('id')->firstOrFail()->status)->toBe('failed');
});

it('says when a customer has nobody who gets invoices', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1, true)->assertSessionHasErrors('items');
    expect(DunningNotice::query()->count())->toBe(0);
});

it('never changes an issued reminder', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    $notice = DunningNotice::query()->sole();
    dunLevels([[3, 7, '99', '0']])->assertSessionHasNoErrors();
    expect($notice->refresh()->content()['pay_until'])->toBe('2026-10-29')
        ->and(fn () => $notice->update(['total_minor' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $notice->refresh()->delete())->toThrow(LogicException::class)
        ->and(AuditEntry::query()->where('action', 'dunning.issued')->count())->toBe(1);
});

it('refuses levels that make no sense and keeps own texts only', function () {
    dunLevels([[21, 7, '0', '0'], [7, 7, '0', '0']])->assertSessionHasErrors('levels');
    dunLevels([[7, 7, '1.005', '0']])->assertSessionHasErrors('levels.0.fee');
    dunLevels([[7, 7, '0', '100']])->assertSessionHasErrors('levels.0.interest');
    $this->put('/dunning/levels', ['levels' => [['days_after_due' => 7, 'pay_within_days' => 7, 'fee' => '0', 'interest' => '0', 'texts' => ['en' => ['title' => 'Payment reminder', 'text' => 'Please pay.']]]]])->assertSessionHasNoErrors();
    expect(DunningLevel::query()->sole()->texts)->toBe(['en' => ['text' => 'Please pay.']]);
});

it('keeps reminders inside the company', function () {
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    $notice = DunningNotice::query()->sole();
    // The same rows seen from another company: nothing is there to read or to change.
    app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($notice, $invoice): void {
        expect(DunningNotice::query()->find($notice->id))->toBeNull()
            ->and(app(Dunning::class)->overview())->toBe([])
            ->and(fn () => app(Dunning::class)->hold($invoice->id, 'Taken over', null, test()->controller))->toThrow(NotFoundHttpException::class);
    });
});

it('keeps reminders with those who may', function () {
    $invoice = dunInvoice();
    $employee = dunUser('employee');
    $this->actingAs($employee)->get('/dunning')->assertForbidden();
    $this->post('/dunning', ['items' => [['invoice_id' => $invoice->id, 'level_no' => 1]]])->assertForbidden();
    $this->put('/dunning/levels', ['levels' => []])->assertForbidden();
});

it('names the fields of a level by what they are', function (string $locale, string $fee, string $interest, string $days) {
    $strings = json_decode((string) file_get_contents(base_path("ee/modules/Dunning/lang/{$locale}/dunning.json")), true);
    expect($strings['levels.fee'])->toBe($fee)->and($strings['levels.interest'])->toBe($interest)->and($strings['levels.pay_within_days'])->toBe($days)->and($strings['levels.number'])->toContain('{level}');
})->with([['en', 'Fee ({currency})', 'Default interest, % a year', 'Days to pay'], ['bs', 'Naknada ({currency})', 'Zatezna kamata, % godišnje', 'Dana za plaćanje'], ['de', 'Gebühr ({currency})', 'Verzugszinsen, % im Jahr', 'Zahlungsfrist in Tagen']]);

it('asks private customers for the interest that holds for them, none until it is set', function () {
    $this->company->taxProfiles()->update(['tax_status' => 'private']);
    $invoice = dunInvoice();
    dunLevels([[7, 7, '0', '9.27'], [14, 7, '0', '9.27']])->assertSessionHasNoErrors();
    dunAt('2026-11-19 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    expect(DunningNotice::query()->sole()->interest_minor)->toBe(0);
    $this->put('/dunning/levels', ['levels' => array_map(fn (int $days): array => ['days_after_due' => $days, 'pay_within_days' => 7, 'fee' => '0', 'interest' => '9.27', 'interest_private' => '5,2755'], [7, 14])])->assertSessionHasNoErrors();
    dunAt('2026-11-26 09:00:00');
    dunIssue($invoice, 2)->assertSessionHasNoErrors();
    $notice = DunningNotice::query()->where('level_no', 2)->sole();
    // 1,190.00 x 5.2755 % x 42 / 365 = 7.2238..., and the letter names the rate it counts with.
    expect($notice->interest_minor)->toBe(722)->and($notice->content()['interest_ppm'])->toBe(52_755)->and(DunningController::percent(52_755))->toBe('5.2755')->and(DunningController::percent(90_000))->toBe('9');
});

it('counts from the next working day when the due date is on a weekend or a holiday', function () {
    app(TenantModules::class)->enable('absences');
    app(Settings::class)->save('absences', ['region' => 'de_bw', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], dunUser('admin'));
    app()->forgetScopedInstances();
    // 14 days from 3 October: Saturday the 17th, so Monday the 19th is in time.
    dunAt('2026-10-03 09:00:00');
    $weekend = dunInvoice();
    dunLevels([[1, 7, '0', '9.27']])->assertSessionHasNoErrors();
    dunAt('2026-10-19 09:00:00');
    expect($this->get('/dunning')->inertiaProps('overdue'))->toBe([]);
    dunAt('2026-10-24 09:00:00');
    expect(dunRow())->toMatchArray(['overdue_days' => 5, 'next_on' => '2026-10-20']);
    dunIssue($weekend, 1)->assertSessionHasNoErrors();
    // 1,190.00 x 9.27 % x 5 / 365 = 1.5111...; the letter still names the printed due date.
    expect(DunningNotice::query()->sole()->interest_minor)->toBe(151)->and(DunningNotice::query()->sole()->content()['due_date'])->toBe('2026-10-17');
    // 11 December and 14 days: Christmas on a Friday, then Saturday and Sunday.
    dunAt('2026-12-11 09:00:00');
    $christmas = dunInvoice();
    // The free days run past today: not overdue yet.
    dunAt('2026-12-27 09:00:00');
    expect(collect($this->get('/dunning')->inertiaProps('overdue'))->firstWhere('number', $christmas->number))->toBeNull();
    dunAt('2026-12-30 09:00:00');
    expect(collect($this->get('/dunning')->inertiaProps('overdue'))->firstWhere('number', $christmas->number)['overdue_days'])->toBe(2);
});

it('reads the holidays of the company once, however many invoices are overdue (R35-202)', function () {
    app(TenantModules::class)->enable('absences');
    app(Settings::class)->save('absences', ['region' => 'de_bw', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], dunUser('admin'));
    app()->forgetScopedInstances();
    dunLevels([[1, 7, '0', '9.27']])->assertSessionHasNoErrors();
    foreach (['2026-10-01', '2026-10-03', '2026-12-11'] as $day) {
        dunAt("{$day} 09:00:00");
        dunInvoice();
    }
    // The first two are due on a Thursday and a Saturday, the third at Christmas: until Monday the 28th.
    dunAt('2026-12-30 09:00:00');
    $asked = 0;
    DB::listen(function ($query) use (&$asked) {
        $asked += str_contains($query->sql, 'absence_region_changes') ? 1 : 0;
    });
    $rows = app(Dunning::class)->overview();
    expect(array_column($rows, 'overdue_days'))->toBe([76, 72, 2])->and(array_column($rows, 'next_on'))->toBe(['2026-10-16', '2026-10-20', '2026-12-29'])->and($asked)->toBe(1);
});

it('does not send a reminder again that names a wrong amount', function () {
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => 'bills@customer.test', 'invoice_recipient' => true]);
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    app(Invoices::class)->pay($invoice->refresh(), '2026-10-22', 69_000, null, $this->controller);
    $this->post('/dunning/notices/'.DunningNotice::query()->sole()->id.'/send')->assertSessionHasErrors('items');
    expect(DunningDelivery::query()->count())->toBe(0);
});

it('sends nothing for an invoice on hold, also when the mail was waiting', function () {
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => 'bills@customer.test', 'invoice_recipient' => true]);
    Notification::fake();
    Queue::fake();
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    $notice = DunningNotice::query()->sole();
    app(Dunning::class)->send($notice, ['bills@customer.test'], $this->controller);
    app(Dunning::class)->hold($invoice->id, 'Disputed hours', null, $this->controller);
    $delivery = DunningDelivery::query()->latest('id')->firstOrFail();
    (new SendNotice($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);
    expect($delivery->refresh()->status)->toBe('failed')->and(DB::table('dunning_holds')->value('reason'))->not->toContain('Disputed');
    $this->post("/dunning/notices/{$notice->id}/send")->assertSessionHasErrors('items');
});

/*
 * BL-101: the policy for external sharing holds for dunning notices.
 */

/** Allows mails to people outside only for these domains, as Admin > Settings does. */
function dunAllowDomains(?string $domains): void
{
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => $domains], dunUser('admin'));
    app()->forgetScopedInstances();
}

it('issues and mails nothing to a contact outside the allowed domains and keeps the audit entry (BL-101)', function () {
    Notification::fake();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => 'bills@customer.test', 'invoice_recipient' => true]);
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Sam', 'last_name' => 'Spy', 'email_normalized' => 'spy@evil.example', 'invoice_recipient' => true]);
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAllowDomains('customer.test');
    dunAt('2026-10-22 09:00:00');

    dunIssue($invoice, 1, true)->assertSessionHasErrors('items');
    app(TenantContext::class)->set($this->tenant);

    // All or none: no reminder is issued, and the refusal stays, with the domain only.
    expect(DunningNotice::query()->count())->toBe(0)->and(DunningDelivery::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'dunning', 'count' => 1, 'domains' => ['evil.example']]);
    Notification::assertNothingSent();
});

it('refuses to send an issued reminder again to a contact outside the allowed domains (BL-101)', function () {
    Notification::fake();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Sam', 'last_name' => 'Spy', 'email_normalized' => 'spy@evil.example', 'invoice_recipient' => true]);
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    dunAllowDomains('customer.test');

    $this->post('/dunning/notices/'.DunningNotice::query()->sole()->id.'/send')->assertSessionHasErrors('items');
    app(TenantContext::class)->set($this->tenant);

    expect(DunningDelivery::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toBe(['context' => 'dunning', 'count' => 1, 'domains' => ['evil.example']]);
    Notification::assertNothingSent();
});

it('mails a reminder to an allowed domain as before (BL-101)', function () {
    Notification::fake();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => 'bills@customer.test', 'invoice_recipient' => true]);
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAllowDomains('Customer.test');
    dunAt('2026-10-22 09:00:00');

    dunIssue($invoice, 1, true)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);

    expect(DunningDelivery::query()->sole()->status)->toBe('sent')->and(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(0);
    Notification::assertSentOnDemandTimes(NoticeMail::class, 1);
});

it('does not mail a reminder that waited in the queue when the policy changed meanwhile (BL-101)', function () {
    Notification::fake();
    Queue::fake();
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Sam', 'last_name' => 'Spy', 'email_normalized' => 'spy@evil.example', 'invoice_recipient' => true]);
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunIssue($invoice, 1, true)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $delivery = DunningDelivery::query()->sole();

    dunAllowDomains('customer.test');
    (new SendNotice($this->tenant->id, $delivery->id))->handle(app(TenantContext::class));
    app(TenantContext::class)->set($this->tenant);

    expect($delivery->refresh()->status)->toBe('failed')
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->sole()->contextData())->toMatchArray(['context' => 'dunning_mail', 'domains' => ['evil.example']]);
    Notification::assertNothingSent();
});

it('says when nothing shows that the client got the invoice (G2)', function () {
    dunLevels();
    app(Companies::class)->update($this->company, ['company' => ['delivery_channel' => 'portal']], dunUser('admin'));
    $invoice = dunInvoice();
    dunAt('2026-10-25 09:00:00');
    expect(dunRow()['undelivered'])->toBeTrue()->and(dunRow()['ready'])->toBeTrue();
    // The copy of a mail to the own archive says nothing about the client (L2).
    InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'recipient' => 'archive@example.test', 'kind' => 'bcc', 'status' => 'sent', 'sent_by' => $this->controller->id]);
    expect(dunRow()['undelivered'])->toBeTrue();
    test()->post("/invoices/{$invoice->id}/handover", ['channel' => 'portal', 'delivered_on' => '2026-10-02'])->assertSessionHasNoErrors()->assertRedirect();
    expect(dunRow()['undelivered'])->toBeFalse();
});

it('says nothing of the kind for a client who gets mails, unless each of them failed (L3)', function () {
    dunLevels();
    $invoice = dunInvoice();
    dunAt('2026-10-25 09:00:00');
    expect(dunRow()['undelivered'])->toBeFalse();
    $mail = fn (string $kind, string $status) => InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'recipient' => 'office@example.test', 'kind' => $kind, 'status' => $status, 'sent_by' => $this->controller->id]);
    $mail('to', 'failed');
    expect(dunRow()['undelivered'])->toBeTrue();
    // A copy for somebody else is no delivery to the client.
    $mail('bcc', 'sent');
    expect(dunRow()['undelivered'])->toBeTrue();
    $mail('to', 'queued');
    expect(dunRow()['undelivered'])->toBeFalse();
});

it('puts a reminder in the history of the client, only for who may see reminders and invoices (S-1834)', function () {
    $this->travelTo('2026-10-01 09:00:00');
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-23 09:00:00');
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    $history = function (User $user): array {
        app()->forgetScopedInstances();

        return $this->actingAs($user)->get("/crm/companies/{$this->company->id}/history")->assertOk()->inertiaProps('history');
    };
    $page = $history($this->controller);
    expect($page['kinds'])->toContain('dunning')->and($page['data'][0])->toMatchArray(['day' => '2026-10-23', 'kind' => 'dunning', 'text' => 'dunning:client_event.reminded', 'args' => ['number' => $invoice->number, 'level' => 1], 'amount_minor' => 119_000, 'currency' => 'EUR', 'file' => true]);
    $this->get($page['data'][0]['href'])->assertOk();
    // The amounts of a reminder are those of the invoice.
    $role = Role::query()->create(['key' => 'reminds', 'name' => 'Reminds', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($role, ['crm.view', 'dunning.view'], null);
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, $role);
    expect($history($user->fresh())['kinds'])->toBe([]);
});

/** A contact added today that is to get the invoices, beside one everybody knows. */
function dunNewContact(): void
{
    foreach (['bills@customer.test' => null, 'fresh@else.test' => now()] as $address => $since) {
        Contact::query()->create(['company_id' => test()->company->id, 'first_name' => 'Bea', 'last_name' => 'Buyer', 'email_normalized' => $address, 'invoice_recipient' => true])->forceFill(['email_since' => $since])->save();
    }
}

it('asks before a reminder with its invoice goes to an address that is new for the customer (S-1845)', function () {
    Notification::fake();
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunNewContact();
    $items = ['items' => [['invoice_id' => $invoice->id, 'level_no' => 1]], 'send' => true];

    dunIssue($invoice, 1, true)->assertSessionHasErrors('confirmed_recipients');
    expect(session('errors')->first('confirmed_recipients'))->toContain('fresh@else.test')->not->toContain('bills@customer.test')
        ->and(session('inertia.flash_data')['new_recipients'])->toBe(['fresh@else.test']);
    // Named, but who sends has not shown who they are for a while.
    $this->post('/dunning', [...$items, 'confirmed_recipients' => ['fresh@else.test']])->assertSessionHasErrors('confirmation');
    // Nor do capital letters lead around the question (security review of 0.28, M2).
    $this->post('/dunning', ['items' => [['invoice_id' => strtoupper($invoice->id), 'level_no' => 1]], 'send' => true, 'confirmed_recipients' => ['fresh@else.test']])->assertSessionHasErrors('confirmation');
    app(TenantContext::class)->set($this->tenant);
    expect(DunningNotice::query()->count())->toBe(0);
    Notification::assertNothingSent();

    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->post('/dunning', [...$items, 'confirmed_recipients' => ['Fresh@else.test']])->assertSessionHasNoErrors()->assertRedirect('/dunning');
    app(TenantContext::class)->set($this->tenant);
    expect(DunningDelivery::query()->count())->toBe(2)->and(AuditEntry::query()->where('action', 'dunning.sent')->sole()->contextData())->toMatchArray(['recipients' => 2, 'new_recipients' => 1]);
});

it('asks the same when an issued reminder is sent, and nothing for one that is only issued', function () {
    Notification::fake();
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunNewContact();
    dunIssue($invoice, 1)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $send = '/dunning/notices/'.DunningNotice::query()->sole()->id.'/send';
    $this->post($send)->assertSessionHasErrors('confirmed_recipients');
    $this->post($send, ['confirmed_recipients' => ['fresh@else.test']])->assertSessionHasErrors('confirmation');
    Notification::assertNothingSent();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->post($send, ['confirmed_recipients' => ['fresh@else.test']])->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(NoticeMail::class, 2);
});

it('refuses a new address over the API unless it is named (S-1845)', function () {
    Notification::fake();
    $invoice = dunInvoice();
    dunLevels()->assertSessionHasNoErrors();
    dunAt('2026-10-22 09:00:00');
    dunNewContact();
    $secret = app(ApiTokens::class)->create(dunUser('admin'), 't', ['dunning:write', 'dunning:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret);
    $items = ['items' => [['invoice_id' => $invoice->id, 'level_no' => 1]], 'send' => true];
    $this->postJson('/api/v1/dunning', $items)->assertUnprocessable()->assertJsonValidationErrors('confirmed_recipients');
    $id = $this->postJson('/api/v1/dunning', [...$items, 'confirmed_recipients' => ['fresh@else.test']])->assertOk()->json('ids.0');
    $this->postJson("/api/v1/dunning/notices/{$id}/send")->assertUnprocessable()->assertJsonValidationErrors('confirmed_recipients');
    $this->postJson("/api/v1/dunning/notices/{$id}/send", ['confirmed_recipients' => ['fresh@else.test']])->assertOk()->assertJsonPath('recipients', 2);
});
