<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\InvitationLink;
use App\Privacy\ContactData;
use App\Users\People;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Contact;
use Modules\ServiceDesk\Domain\AcceptedNotice;
use Modules\ServiceDesk\Domain\CustomerMail;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\PortalInvitation;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\SendCustomerMail;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceMessageFile;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/desk.php';

/* The end of an access reaches everything: portal, mails, mails that wait, news and a later invitation (review of 0.32). */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $this->project->id);
    $this->contact = deskContact($this->demo, 'Lena');
    $this->lena = deskPerson($this->contact);
    $this->item = deskAsk($this->lena);
    Notification::fake();
    $this->sent = fn (): int => Notification::sent(new AnonymousNotifiable, CustomerMail::class)->count();
    $this->invite = fn (string $company, string $contact) => $this->post("/service-desk/customers/{$company}/contacts/{$contact}");
    $this->answered = fn (): array => ServiceMail::query()->where('kind', 'answer')->orderBy('id')->pluck('recipient')->all();
    $this->admin = fn () => $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

it('writes and tells nothing to a person whose access has ended, however it ended', function (Closure $end) {
    $end();
    app()->forgetScopedInstances();
    deskRealNotices();
    Notification::fake([CustomerMail::class]);
    deskReply($this->amra, $this->item, 'Only for who is still there')->assertSessionHasNoErrors();

    expect(($this->sent)())->toBe(0)
        ->and(ServiceMail::query()->where('kind', 'answer')->exists())->toBeFalse()
        ->and(AppNotification::query()->where('user_id', $this->lena->id)->exists())->toBeFalse();
})->with([
    'the contact was removed on the page of the customer' => [fn () => Contact::query()->whereKey(test()->contact->id)->delete()],
    'the address was erased' => [fn () => app(ContactData::class)->forget('lena@example.com', test()->amra)],
    'the account was deactivated under Users' => [fn () => app(People::class)->deactivate(test()->amra, test()->lena->id)],
    'the account is inactive and its tie was left open' => [fn () => test()->lena->forceFill(['deactivated_at' => now()])->save()],
    'the contact belongs to another customer now' => [fn () => test()->contact->update(['company_id' => deskCustomer('Muster GmbH')])],
]);

it('does not send a mail that waited when the access ended meanwhile', function (Closure $end) {
    Queue::fake([SendCustomerMail::class]);
    deskReply($this->amra, $this->item, 'Too late')->assertSessionHasNoErrors();
    $job = null;
    Queue::assertPushed(SendCustomerMail::class, function (SendCustomerMail $pushed) use (&$job): bool {
        $job = $pushed;

        return true;
    });
    $end();
    app()->forgetScopedInstances();
    app()->call([$job, 'handle']);

    expect(($this->sent)())->toBe(0)->and(ServiceMail::query()->where('kind', 'answer')->sole()->status)->toBe('failed');
})->with([
    'the account was closed' => [fn () => app(PortalAccounts::class)->close(deskTie(test()->lena), null, test()->amra)],
    'the contact was removed' => [fn () => Contact::query()->whereKey(test()->contact->id)->delete()],
    'the module was switched off' => [fn () => app(TenantModules::class)->disable('servicedesk')],
]);

it('still sends a mail that waited to who has access', function () {
    Queue::fake([SendCustomerMail::class]);
    deskReply($this->amra, $this->item, 'In time')->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    Queue::assertPushed(SendCustomerMail::class, function (SendCustomerMail $job): bool {
        app()->call([$job, 'handle']);

        return true;
    });
    expect(($this->sent)())->toBe(1);
});

it('ends every tie of a person who is deactivated under Users, and signs them out', function () {
    $muster = deskCustomer('Muster GmbH');
    deskPerson(deskContact($muster, 'Lena'));
    $version = $this->lena->refresh()->session_version;
    ($this->admin)()->post("/admin/users/{$this->lena->id}/deactivate")->assertSessionHasNoErrors();

    expect(deskTie($this->lena, $this->demo)->closed_at)->not->toBeNull()
        ->and(deskTie($this->lena, $muster)->closed_at)->not->toBeNull()
        ->and($this->lena->refresh()->session_version)->toBeGreaterThan($version)
        ->and(AuditEntry::query()->where('action', 'servicedesk.portal_closed')->count())->toBe(2);
});

it('keeps an account that was deactivated under Users from who may only invite', function () {
    $lead = deskOnly('Emir Lead', 'crm.view', 'servicedesk.portal.invite');
    app(People::class)->deactivate($this->amra, $this->lena->id);
    $muster = deskCustomer('Muster GmbH');
    $there = deskContact($muster, 'Lena');
    $this->actingAs($lead);

    ($this->invite)($muster, $there->id)->assertSessionHasErrors(['contact' => __('servicedesk:errors.deactivated')]);
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasErrors('contact');
    Notification::assertNothingSent();
    expect($this->lena->refresh()->deactivated_at)->not->toBeNull();
});

it('gives nothing of the first customer back when who manages people invites the person again', function () {
    // Left open by an earlier version: the tie of a person who is deactivated.
    $this->lena->forceFill(['deactivated_at' => now()])->save();
    $muster = deskCustomer('Muster GmbH');
    $this->actingAs($this->amra);
    ($this->invite)($muster, deskContact($muster, 'Lena')->id)->assertSessionHasNoErrors();

    expect($this->lena->refresh()->deactivated_at)->toBeNull()
        ->and(deskTie($this->lena, $this->demo)->closed_at)->not->toBeNull()
        ->and(deskTie($this->lena, $muster)->closed_at)->toBeNull();
    $entry = AuditEntry::query()->where('action', 'users.reactivated')->where('subject_id', $this->lena->id)->sole();
    expect($entry->actor_id)->toBe($this->amra->id);
});

it('lets who may invite open an account again that was closed on the page of the customer', function () {
    $lead = deskOnly('Emir Lead', 'crm.view', 'servicedesk.portal.invite');
    app(PortalAccounts::class)->close(deskTie($this->lena), null, $lead);
    $this->actingAs($lead);
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();

    expect($this->lena->refresh()->deactivated_at)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'users.reactivated')->sole()->actor_id)->toBe($lead->id);
});

it('invites a contact that was removed and added again', function () {
    $this->contact->delete();
    $again = deskContact($this->demo, 'Lena');
    $this->actingAs($this->amra);
    ($this->invite)($this->demo, $again->id)->assertSessionHasNoErrors();
    expect(deskTie($this->lena)->contact_id)->toBe($again->id);

    // The earlier request still names the contact that is gone: its answer arrives all the same.
    app(PortalAccounts::class)->confirm(deskTie($this->lena), $this->lena->refresh());
    app()->forgetScopedInstances();
    deskReply($this->amra, $this->item, 'Welcome back')->assertSessionHasNoErrors();
    expect(($this->answered)())->toBe(['lena@example.com'])->and(app(PortalAccounts::class)->reader($this->item)?->id)->toBe($this->lena->id);
});

it('leaves requests only the requester may see where they are, and says before how many', function () {
    $kind = deskKind('Matters of staff', [], ['only_requester' => true]);
    $plain = deskKind('Printer');
    $private = deskAsk($this->lena, 'My contract', ['request_type_id' => $kind->id]);
    $open = deskAsk($this->lena, 'No toner', ['request_type_id' => $plain->id]);
    $mia = deskPerson($other = deskContact($this->demo, 'Mia'), seesAll: true);
    $this->actingAs($this->amra)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contacts.0.open_requests', 3)->where('panel.contacts.0.private_requests', 1));
    $this->delete("/service-desk/customers/{$this->demo}/accounts/".deskTie($this->lena)->id, ['contact_id' => $other->id])->assertSessionHasNoErrors();

    expect($private->refresh()->contact_id)->toBe($this->contact->id)->and($open->refresh()->contact_id)->toBe($other->id);
    $this->actingAs($mia)->get("/portal/requests/{$private->number}")->assertNotFound();
    $this->get("/portal/requests/{$open->number}")->assertOk();
});

it('asks who looks at the portal as a contact for the right to see requests', function () {
    $look = fn ($viewer) => $this->actingAs($viewer)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post("/admin/users/{$this->lena->id}/preview")->assertRedirect('/portal');
    $look(deskOnly('Tarik Roles', 'core.users.manage', 'core.roles.manage'));
    $this->get('/portal')->assertNotFound();
    // The look has ended with it: the other pages are there again.
    $this->get('/dashboard')->assertOk();
    $this->get('/portal/requests/1001')->assertNotFound();

    // A request and a file, each as the first page of a new look.
    Storage::fake('local');
    session()->flush();
    $request = deskAsk($this->lena, 'With a picture', ['files' => [UploadedFile::fake()->image('fault.png', 40, 40)]]);
    $file = "/portal/requests/{$request->number}/files/".ServiceMessageFile::query()->sole()->file_id;
    // To see the list of requests is not enough: the desk shows only those of the own projects.
    foreach (["/portal/requests/{$request->number}" => [], $file => ['servicedesk.view_queues']] as $page => $more) {
        session()->flush();
        $look(deskOnly('Tarik Roles', 'core.users.manage', 'core.roles.manage', ...$more));
        $this->get($page)->assertNotFound();
        $this->get('/dashboard')->assertOk();
    }

    session()->flush();
    $look(deskOnly('Selma Desk', 'core.users.manage', 'core.roles.manage', 'servicedesk.view_queues', 'servicedesk.agent'));
    $this->get('/portal')->assertOk();
    $this->get("/portal/requests/{$request->number}")->assertOk();
    $this->get($file)->assertRedirect();
    // Whoever looks decides nothing for the person.
    $this->post('/portal/second-step/later')->assertForbidden();
    expect(deskTie($this->lena)->second_step_declined)->toBeFalse();
});

it('gives a look-alike address no customer of somebody else', function () {
    // MySQL and MariaDB take these two for one address when they compare; the others make a second account.
    $jose = deskPerson(deskContact($this->demo, 'Jose', 'jose@example.com'));
    $muster = deskCustomer('Muster GmbH');
    Notification::fake();
    $this->actingAs($this->amra);
    $invited = ($this->invite)($muster, deskContact($muster, 'José', 'josé@example.com')->id)->assertRedirect();
    if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $invited->assertSessionHasErrors(['contact' => __('servicedesk:errors.address_alike')]);
    }

    expect(DB::table('portal_accounts')->where('user_id', $jose->id)->pluck('company_id')->all())->toBe([$this->demo]);
    Notification::assertNotSentTo($jose, PortalInvitation::class);
});

it('ends the link that confirms a second customer after 7 days, and says so in the mail', function () {
    $muster = deskCustomer('Muster GmbH');
    $this->actingAs($this->amra);
    ($this->invite)($muster, deskContact($muster, 'Lena')->id)->assertSessionHasNoErrors();
    Notification::assertSentTo($this->lena, PortalInvitation::class, fn (PortalInvitation $mail): bool => str_contains(implode("\n", $mail->toMail($this->lena)->introLines).implode("\n", $mail->toMail($this->lena)->outroLines), (string) InvitationLink::DAYS));
    $tie = deskTie($this->lena, $muster);
    $this->travel(7)->days();
    $this->travel(2)->minutes();
    // Signed in anew: the old session has passed its own end.
    $this->flushSession();

    $this->actingAs($this->lena)->get("/portal/confirm/{$tie->id}")->assertNotFound();
    $this->post("/portal/confirm/{$tie->id}")->assertNotFound();
    // Nor does the link of another invitation bring it back.
    app(PortalAccounts::class)->accepted($this->lena);
    expect($tie->refresh()->confirmed_at)->toBeNull();
});

it('mails nobody while the module is off, and knows afterwards that the task was done', function () {
    app(TenantModules::class)->disable('servicedesk');
    app()->forgetScopedInstances();
    $this->actingAs($this->amra)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();

    expect(($this->sent)())->toBe(0)->and(ServiceMail::query()->where('kind', 'solved')->exists())->toBeFalse()
        ->and($this->item->refresh()->public_status)->toBe('solved');
    Notification::assertNothingSentTo($this->lena);
});

it('keeps a private request from who takes over the contact, in the portal and in mails', function () {
    $kind = deskKind('Matters of staff', [], ['only_requester' => true]);
    $private = deskAsk($this->lena, 'My contract', ['request_type_id' => $kind->id]);
    // The usual way to say that somebody else is there now.
    $this->contact->update(['first_name' => 'Mia', 'email_normalized' => 'mia@example.com']);
    $this->actingAs($this->amra)->get("/crm/companies/{$this->demo}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contacts.0.other_address', true)->where('panel.contacts.0.private_requests', 1));
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
    $mia = User::query()->where('email', 'mia@example.com')->sole();

    // Before Mia accepts, and after.
    deskReply($this->amra, $private, 'For Lena only')->assertSessionHasNoErrors();
    app(PortalAccounts::class)->confirm(deskTie($mia), $mia);
    app()->forgetScopedInstances();
    deskReply($this->amra, $private, 'Still for Lena only')->assertSessionHasNoErrors();
    expect(($this->answered)())->toBe([])->and(app(PortalAccounts::class)->reader($private))->toBeNull();
    $this->actingAs($mia)->get("/portal/requests/{$private->number}")->assertNotFound();
    // The others are the business of the contact, whoever that is.
    $this->get("/portal/requests/{$this->item->number}")->assertOk();
    deskReply($this->amra, $this->item, 'The printer is repaired')->assertSessionHasNoErrors();
    expect(($this->answered)())->toBe(['mia@example.com']);
});

it('writes about a private request to who asked, and by the contact where nobody asked with an account', function () {
    $kind = deskKind('Matters of staff', [], ['only_requester' => true]);
    $private = deskAsk($this->lena, 'My contract', ['request_type_id' => $kind->id]);
    expect(app(PortalAccounts::class)->recipient($private))->toBe(['lena@example.com', $this->lena->preferredLocale(), true]);

    $called = ServiceRequest::query()->create(['number' => 4000, 'company_id' => $this->demo, 'contact_id' => deskContact($this->demo, 'Tarik')->id, 'requester_name' => 'Tarik', 'only_requester' => true, 'subject' => 'By phone', 'channel' => 'phone', 'public_status' => 'received', 'arrived_at' => now()]);
    expect(app(PortalAccounts::class)->recipient($called)[0])->toBe('tarik@example.com');
});

it('writes to a contact without an account who took a request over, not to who had it before', function () {
    $tarik = deskContact($this->demo, 'Tarik');
    app(PortalAccounts::class)->close(deskTie($this->lena), $tarik->id, $this->amra);
    app()->forgetScopedInstances();
    deskReply($this->amra, $this->item, 'For Tarik')->assertSessionHasNoErrors();
    expect(($this->answered)())->toBe(['tarik@example.com']);
});

it('does not write to a person as a contact of another customer when the account was deactivated', function () {
    $muster = deskCustomer('Muster GmbH');
    $mia = deskPerson(deskContact($muster, 'Mia'));
    $request = deskAsk($mia, 'Of Mia');
    $request->update(['contact_id' => deskContact($muster, 'Lena')->id]);
    expect(app(PortalAccounts::class)->recipient($request)[0])->toBe('lena@example.com');
    app(People::class)->deactivate($this->amra, $this->lena->id);
    app()->forgetScopedInstances();
    deskReply($this->amra, $request, 'Not for Lena')->assertSessionHasNoErrors();
    expect(($this->answered)())->toBe([]);
});

it('deletes no account under Users that was in the portal, only one nobody used', function () {
    // Without a request of her own: nothing else holds the account.
    $tarik = deskPerson(deskContact($this->demo, 'Tarik'));
    ($this->admin)()->delete("/admin/users/{$tarik->id}")->assertSessionHasErrors(['user' => __('servicedesk:errors.person_used')]);
    expect(PortalAccount::query()->where('user_id', $tarik->id)->exists())->toBeTrue();

    ($this->invite)($this->demo, deskContact($this->demo, 'Mia')->id)->assertSessionHasNoErrors();
    $mia = User::query()->where('email', 'mia@example.com')->sole();
    ($this->admin)()->delete("/admin/users/{$mia->id}")->assertSessionHasNoErrors();
    expect(User::query()->whereKey($mia->id)->exists())->toBeFalse();
});

it('asks for the right to manage people also when the deactivated person has a new address', function () {
    $lead = deskOnly('Emir Lead', 'crm.view', 'servicedesk.portal.invite');
    app(People::class)->deactivate($this->amra, $this->lena->id);
    $this->contact->update(['email_normalized' => 'lena.new@example.com']);
    $this->actingAs($lead);
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasErrors(['contact' => __('servicedesk:errors.deactivated')]);
    expect(User::query()->where('email', 'lena.new@example.com')->exists())->toBeFalse();

    $this->actingAs($this->amra);
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
    // Decided once: the link is sent again by whoever invites.
    $this->travel(5)->minutes();
    $this->actingAs($lead);
    ($this->invite)($this->demo, $this->contact->id)->assertSessionHasNoErrors();
});

it('lets the person in when the notice about it cannot be sent', function () {
    Exceptions::fake();
    deskRealNotices();
    Event::listen(NotificationSending::class, fn (NotificationSending $e) => $e->notification instanceof AcceptedNotice ? throw new RuntimeException('No mail server') : null);
    $tie = app(PortalAccounts::class)->invite(deskContact($this->demo, 'Mia')->id, false, $this->amra);
    app(PortalAccounts::class)->accepted($tie->user);

    expect($tie->refresh()->confirmed_at)->not->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});

it('tells who invited only while they may see customers', function () {
    deskRealNotices();
    $lead = deskOnly('Emir Lead', 'crm.view', 'servicedesk.portal.invite');
    $tie = app(PortalAccounts::class)->invite(deskContact($this->demo, 'Mia')->id, false, $lead);
    app(RoleManager::class)->revoke($lead, $lead->roles()->firstOrFail());
    app()->forgetScopedInstances();
    app(PortalAccounts::class)->accepted($tie->user);
    expect($tie->refresh()->confirmed_at)->not->toBeNull()->and(AppNotification::query()->where('user_id', $lead->id)->exists())->toBeFalse();
});

it('keeps nothing of a person whose access ended while the message was on its way', function () {
    // Signed in a moment ago; the account ends before the message is saved.
    $lena = $this->lena->fresh();
    app(People::class)->deactivate($this->amra, $this->lena->id);
    $before = [ServiceRequest::query()->count(), ServiceMessage::query()->count()];
    expect(fn () => app(Requests::class)->answer($this->item, $lena, 'Late', [], null))->toThrow(HttpException::class)
        ->and(fn () => app(Requests::class)->arrive(['company_id' => $this->demo, 'contact_id' => $this->contact->id, 'type' => null, 'subject' => 'Late', 'body' => 'Late', 'answers' => [], 'files' => [], 'sent_key' => null, 'follows_id' => null], $lena))->toThrow(HttpException::class)
        ->and([ServiceRequest::query()->count(), ServiceMessage::query()->count()])->toBe($before);
});

it('ends the ties of a person who is deactivated while the module is off', function () {
    app(TenantModules::class)->disable('servicedesk');
    app()->forgetScopedInstances();
    app(People::class)->deactivate($this->amra, $this->lena->id);
    expect(deskTie($this->lena))->closed_at->not->toBeNull()->barred->toBeTrue();
});
