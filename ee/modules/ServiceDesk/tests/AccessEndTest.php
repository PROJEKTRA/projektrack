<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Modules\TenantModules;
use App\Notifications\InvitationLink;
use App\Privacy\ContactData;
use App\Users\People;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Contact;
use Modules\ServiceDesk\Domain\CustomerMail;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\PortalInvitation;
use Modules\ServiceDesk\Domain\SendCustomerMail;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMessageFile;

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
    foreach (["/portal/requests/{$request->number}", $file] as $n => $page) {
        session()->flush();
        $look(deskOnly("Tarik Roles {$n}", 'core.users.manage', 'core.roles.manage'));
        $this->get($page)->assertNotFound();
        $this->get('/dashboard')->assertOk();
    }

    session()->flush();
    $look(deskOnly('Selma Desk', 'core.users.manage', 'core.roles.manage', 'servicedesk.view_queues'));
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
    ($this->invite)($muster, deskContact($muster, 'José', 'josé@example.com')->id)->assertRedirect();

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
