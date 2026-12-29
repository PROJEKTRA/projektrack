<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\ServiceDesk\Domain\CustomerMail;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\PortalInvitation;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';

/* S-1893 and S-1981: a contact gets an account of the portal, and loses it again. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.', 'bs');
    $this->contact = deskContact($this->demo, 'Lena');
    $this->invite = fn (string $company, string $contact) => $this->actingAs($this->amra)->post("/service-desk/customers/{$company}/contacts/{$contact}");
});

/** The path of the newest invitation of a person. */
function deskLink(User $person): string
{
    $url = '';
    Notification::assertSentTo($person, PortalInvitation::class, function (PortalInvitation $mail) use ($person, &$url): bool {
        $url = (string) $mail->toMail($person)->actionUrl;

        return true;
    });

    return (string) preg_replace('#^https?://[^/]+#', '', $url);
}

it('invites a contact by a mail in the language of the customer, and shows the state', function () {
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
    $lena = User::query()->where('email', 'lena@example.com')->sole();

    expect($lena->user_type->value)->toBe('portal')->and($lena->preferredLocale())->toBe('bs');
    Notification::assertSentTo($lena, PortalInvitation::class, fn (PortalInvitation $mail): bool => str_contains((string) json_encode([$mail->toMail($lena)->subject, ...$mail->toMail($lena)->introLines], JSON_UNESCAPED_UNICODE), 'Demo d') && str_starts_with((string) $mail->toMail($lena)->subject, 'Vaš pristup'));
    $this->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contacts.0.state', 'invited')->where('panel.contacts.0.account.invited_at', now()->toIso8601String()));
});

it('lets the person in after a password was set by the link, and logs who invited', function () {
    ($this->invite)($this->demo, $this->contact->id);
    $lena = User::query()->where('email', 'lena@example.com')->sole();
    $link = deskLink($lena);
    auth()->logout();
    $this->travel(1)->days();
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $this->get($link)->assertOk();
    $this->post('/reset-password', ['invite' => '1', 'token' => basename((string) parse_url($link, PHP_URL_PATH)), 'email' => $query['email'], 'password' => 'A-long-password-of-Lena-7', 'password_confirmation' => 'A-long-password-of-Lena-7'])->assertSessionHasNoErrors();
    $this->post('/login', ['email' => 'lena@example.com', 'password' => 'A-long-password-of-Lena-7'])->assertSessionHasNoErrors()->assertRedirect('/portal');
    $this->get('/portal')->assertOk();

    expect(deskTie($lena)->confirmed_at)->not->toBeNull()
        ->and(AuditEntry::query()->where('action', 'servicedesk.portal_invited')->sole()->actor_id)->toBe($this->amra->id);
    session()->flush();
    $this->actingAs($this->amra)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contacts.0.state', 'active'));
});

it('ends the link after 7 days without telling a name, and an old one when a new one goes out', function () {
    ($this->invite)($this->demo, $this->contact->id);
    $lena = User::query()->where('email', 'lena@example.com')->sole();
    $old = deskLink($lena);
    $this->travel(8)->days();
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
    auth()->logout();
    $set = fn (string $link) => $this->post('/reset-password', ['invite' => '1', 'token' => basename((string) parse_url($link, PHP_URL_PATH)), 'email' => 'lena@example.com', 'password' => 'A-long-password-of-Lena-7', 'password_confirmation' => 'A-long-password-of-Lena-7']);

    $set($old)->assertSessionHasErrors('email');
    expect($this->get($old)->getContent())->not->toContain('Demo d.o.o.')->not->toContain('Synthetic');
    expect(PortalAccount::query()->count())->toBe(1)->and(deskTie($lena)->confirmed_at)->toBeNull();
});

it('refuses the address of a member of staff and of a domain that is not allowed, and sends nothing', function () {
    $selma = deskUser('service_agent', 'Selma Service');
    ($this->invite)($this->demo, deskContact($this->demo, 'Selma', $selma->email)->id)->assertSessionHasErrors('contact');

    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => 'example.com'], $this->amra);
    ($this->invite)($this->demo, deskContact($this->demo, 'Tarik', 'tarik@example.org')->id)->assertSessionHasErrors('contact');

    Notification::assertNothingSent();
    expect(PortalAccount::query()->exists())->toBeFalse()->and(User::query()->where('user_type', 'portal')->exists())->toBeFalse();
});

it('gives a second customer to the same account, after the person confirms', function () {
    $lena = deskPerson($this->contact);
    $muster = deskCustomer('Muster GmbH');
    ($this->invite)($muster, deskContact($muster, 'Lena')->id)->assertSessionHasNoErrors();
    $tie = deskTie($lena, $muster);

    expect(User::query()->where('user_type', 'portal')->count())->toBe(1)->and($tie->confirmed_at)->toBeNull();
    $this->actingAs($lena)->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->has('companies', 1));
    $this->get("/portal/confirm/{$tie->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::portal/Confirm', false)->where('company', 'Muster GmbH'));
    expect($tie->refresh()->confirmed_at)->toBeNull();
    $this->post("/portal/confirm/{$tie->id}")->assertRedirect('/portal');
    $this->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->has('companies', 2));

    // The link opens nothing for somebody else.
    $third = deskCustomer('Treća d.o.o.');
    $mia = deskPerson(deskContact($this->demo, 'Mia'));
    ($this->invite)($third, deskContact($third, 'Lena')->id);
    $this->actingAs($mia)->get('/portal/confirm/'.deskTie($lena, $third)->id)->assertNotFound();
    $this->post('/portal/confirm/'.deskTie($lena, $third)->id)->assertNotFound();
});

it('shows the state without a button to who may not invite, and answers 403', function () {
    $lead = deskUser('project_lead', 'Emir Lead');
    $emir = deskOnly('Emir Reader', 'crm.view');
    $this->actingAs($emir)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contacts.0.state', 'none')->where('panel.may.invite', false));
    $this->post("/service-desk/customers/{$this->demo}/contacts/{$this->contact->id}")->assertForbidden();
    $this->actingAs($lead)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.may.invite', true));
});

it('refuses a contact of another customer and of another company of the installation', function () {
    $muster = deskCustomer('Muster GmbH');
    ($this->invite)($muster, $this->contact->id)->assertNotFound();
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => $this->foreign = Company::query()->count());
    expect($this->foreign)->toBe(0);
});

it('signs the person out at once when the account is closed, and tells nothing at the next sign-in', function () {
    $lena = deskPerson($this->contact);
    $lena->forceFill(['password' => 'A-long-password-of-Lena-7'])->save();
    $this->post('/login', ['email' => 'lena@example.com', 'password' => 'A-long-password-of-Lena-7'])->assertRedirect('/portal');
    $this->get('/portal')->assertOk();
    // Somebody else closes it while the person has the portal open.
    app(PortalAccounts::class)->close(deskTie($lena), null, $this->amra);
    auth()->forgetGuards();
    $this->get('/portal')->assertRedirect('/login');

    expect($lena->refresh()->deactivated_at)->not->toBeNull();
    $this->post('/login', ['email' => 'lena@example.com', 'password' => 'A-long-password-of-Lena-7']);
    $closed = json_encode(session('errors'));
    session()->flush();
    $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'A-long-password-of-Lena-7']);
    expect($closed)->toContain('email')->toBe(json_encode(session('errors')));
    $this->assertGuest();
});

it('hands the requests of who leaves to another contact, and staff still read who wrote', function () {
    [$project] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $project->id);
    $lena = deskPerson($this->contact);
    $mia = deskPerson($other = deskContact($this->demo, 'Mia'));
    $first = deskAsk($lena, 'First');
    deskAsk($lena, 'Second');
    $this->actingAs($this->amra)->delete("/service-desk/customers/{$this->demo}/accounts/".deskTie($lena)->id, ['contact_id' => $other->id])->assertSessionHasNoErrors();

    $this->actingAs($mia)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 2));
    $this->actingAs($this->amra)->get("/service-desk/requests/{$first->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.messages.0.author', $lena->name));
    Notification::fake();
    deskReply($this->amra, $first, 'Done')->assertSessionHasNoErrors();
    Notification::assertSentTo(new AnonymousNotifiable, CustomerMail::class, fn ($mail, $channels, $to): bool => $to->routes['mail'] === 'mia@example.com');
});

it('keeps the address of the account when the contact gets another one, until the new one is invited', function () {
    $lena = deskPerson($this->contact);
    $this->contact->update(['email_normalized' => 'lena.new@example.com']);
    $this->actingAs($this->amra)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contacts.0.other_address', true)->where('panel.contacts.0.account.email', 'lena@example.com'));
    expect(User::query()->where('email', 'lena.new@example.com')->exists())->toBeFalse()->and($lena->refresh()->email)->toBe('lena@example.com');

    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
    expect(deskTie($lena)->closed_at)->not->toBeNull()->and($lena->refresh()->deactivated_at)->not->toBeNull();
});

it('takes one of two customers away and leaves the other', function () {
    $muster = deskCustomer('Muster GmbH');
    $lena = deskPerson($this->contact);
    deskPerson(deskContact($muster, 'Lena'));
    deskAsk($lena, 'For Demo', ['company_id' => $this->demo]);
    deskAsk($lena, 'For Muster', ['company_id' => $muster]);
    $this->actingAs($this->amra)->delete("/service-desk/customers/{$this->demo}/accounts/".deskTie($lena, $this->demo)->id)->assertSessionHasNoErrors();

    expect($lena->refresh()->deactivated_at)->toBeNull();
    $this->actingAs($lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 1)->where('requests.0.subject', 'For Muster'));
    $this->get('/portal/requests/1001')->assertNotFound();
});

it('opens a closed account again with a new password, and the old requests are there', function () {
    $lena = deskPerson($this->contact);
    $lena->forceFill(['password' => 'A-long-password-of-Lena-7'])->save();
    deskAsk($lena);
    $close = fn () => $this->actingAs($this->amra)->delete("/service-desk/customers/{$this->demo}/accounts/".deskTie($lena)->id);
    $close()->assertSessionHasNoErrors();
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
    auth()->logout();
    $this->post('/login', ['email' => 'lena@example.com', 'password' => 'A-long-password-of-Lena-7']);
    $this->assertGuest();

    $link = deskLink($lena->refresh());
    $this->post('/reset-password', ['invite' => '1', 'token' => basename((string) parse_url($link, PHP_URL_PATH)), 'email' => 'lena@example.com', 'password' => 'Another-long-password-8', 'password_confirmation' => 'Another-long-password-8'])->assertSessionHasNoErrors();
    session()->flush();
    $this->actingAs($lena->refresh())->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 1));
    expect(PortalAccount::query()->count())->toBe(1)->and(ServiceRequest::query()->count())->toBe(1);
});

it('closes the accounts when the customer is archived, and says before how many', function () {
    $lena = deskPerson($this->contact);
    $this->actingAs($this->amra)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.archive_warning', fn (?string $text): bool => str_contains((string) $text, '1')));
    $company = Company::query()->findOrFail($this->demo);
    $this->put("/crm/companies/{$this->demo}", [...$company->only(['name', 'kind', 'document_locale', 'currency', 'payment_days', 'einvoice_format']), 'status' => 'archived'])->assertSessionHasNoErrors()->assertRedirect();

    expect($company->refresh()->status)->toBe('archived')->and(deskTie($lena)->closed_at)->not->toBeNull()->and($lena->refresh()->deactivated_at)->not->toBeNull();
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasErrors('contact');
});

it('tells who invited that the invitation was accepted, once for each customer', function () {
    ($this->invite)($this->demo, $this->contact->id);
    $lena = User::query()->where('email', 'lena@example.com')->sole();
    deskRealNotices();
    app(PortalAccounts::class)->accepted($lena);
    app(PortalAccounts::class)->accepted($lena);

    $notice = AppNotification::query()->where('user_id', $this->amra->id)->sole();
    expect($notice->type)->toBe('servicedesk.accepted')
        ->and($notice->data['url'])->toBe("/crm/companies/{$this->demo}")
        ->and($notice->data['args'])->toEqual(['name' => $lena->name, 'company' => 'Demo d.o.o.']);
});

it('offers a second step after the first sign-in, until the person sets one up or says no', function () {
    $lena = deskPerson($this->contact);
    $offered = fn (User $who): bool => (bool) $this->actingAs($who)->get('/portal')->assertOk()->viewData('page')['props']['offerSecondStep'];
    expect($offered($lena))->toBeTrue();
    $this->post('/portal/second-step/later')->assertRedirect('/portal');
    expect($offered($lena))->toBeFalse();

    $mia = deskPerson(deskContact($this->demo, 'Mia'));
    $mia->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    expect($offered($mia))->toBeFalse();
});
