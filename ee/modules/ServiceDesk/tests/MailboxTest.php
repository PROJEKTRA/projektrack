<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\Tenant;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;
use Modules\EinvoiceInbound\Domain\Mailbox;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\MailboxNotice;
use Modules\ServiceDesk\Domain\MailboxTest;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\RequestMailboxes;
use Modules\ServiceDesk\Domain\ServiceMailbox;

/* S-1976: a mailbox for requests is tried before it is saved, tested in both directions and watched. */

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->box = ['name' => 'Support', 'address' => 'support@example.com', 'host' => 'imap.example.com', 'username' => 'support@example.com', 'password' => 'top secret', 'request_type_id' => null];
});

it('tests a mailbox without saving or taking anything', function () {
    mbServer(mbHello(mails: 12)."A3 OK\r\n");
    $this->post('/service-desk/settings/mailboxes/test', $this->box)->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'Signing in works. Mails in the mailbox: 12. Nothing was saved.');
    expect(ServiceMailbox::query()->exists())->toBeFalse();
});

it('saves a mailbox with its password encrypted, never shows it again, and reads only mails from now on', function () {
    mbServer(mbHello(4001)."A3 OK\r\n");
    $this->post('/service-desk/settings/mailboxes', $this->box)->assertSessionHasNoErrors()->assertRedirect('/service-desk/settings/mailboxes');
    $box = ServiceMailbox::query()->sole();
    expect($box->last_uid)->toBe(4000)->and($box->password)->toBe('top secret')->and((string) DB::table('service_mailboxes')->value('password'))->not->toContain('secret');
    expect((string) $this->get('/service-desk/settings/mailboxes')->assertOk()->getContent())->not->toContain('top secret')->toContain('support@example.com');
    // Empty keeps the password, but only for the same server and user.
    mbServer(mbHello(4001)."A3 OK\r\n");
    $this->put("/service-desk/settings/mailboxes/{$box->id}", [...$this->box, 'name' => 'Help', 'password' => ''])->assertSessionHasNoErrors();
    expect($box->refresh()->name)->toBe('Help')->and($box->password)->toBe('top secret');
    $this->put("/service-desk/settings/mailboxes/{$box->id}", [...$this->box, 'host' => 'imap.evil.example', 'password' => ''])->assertSessionHasErrors('password');
});

it('starts from a day somebody chose', function () {
    mbServer(mbHello(4001)."* SEARCH 3990 3991\r\nA3 OK\r\nA4 OK\r\n");
    $this->post('/service-desk/settings/mailboxes', [...$this->box, 'from' => '2027-02-10'])->assertSessionHasNoErrors();
    expect(ServiceMailbox::query()->sole()->last_uid)->toBe(3989);
});

it('saves nothing with a wrong password and does not repeat it', function () {
    mbServer("* OK ready\r\n+ go\r\n+ go\r\nA1 NO wrong\r\n");
    $answer = $this->from('/service-desk/settings/mailboxes')->post('/service-desk/settings/mailboxes', $this->box)->assertSessionHasErrors(['password' => 'The mail server refuses the user name or the password.']);
    expect(ServiceMailbox::query()->exists())->toBeFalse()->and((string) json_encode(session()->all()))->not->toContain('top secret')->and((string) $answer->getContent())->not->toContain('top secret');
});

it('refuses a server inside the network, by address and by name', function () {
    $this->post('/service-desk/settings/mailboxes', [...$this->box, 'host' => '10.0.0.5'])->assertSessionHasErrors('host');
    $this->post('/service-desk/settings/mailboxes', [...$this->box, 'host' => 'localhost'])->assertSessionHasErrors(['host' => 'This server name does not lead to a public mail server.']);
    expect(ServiceMailbox::query()->exists())->toBeFalse();
});

it('refuses a mailbox that is read for invoices, one that is there already, and a sixth', function () {
    Mailbox::query()->create(['host' => 'mail.example.com', 'username' => 'Invoices@example.com', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->amra->id]);
    $this->post('/service-desk/settings/mailboxes', [...$this->box, 'username' => 'invoices@example.com'])->assertSessionHasErrors(['username' => 'This mailbox is already read for e-invoices. Use another one for requests.']);
    mbBox();
    $this->post('/service-desk/settings/mailboxes', [...$this->box, 'username' => 'SUPPORT@example.com'])->assertSessionHasErrors(['username' => 'This mailbox is in the list already.']);
    foreach (range(2, 5) as $n) {
        mbBox(['username' => "box{$n}"]);
    }
    $this->post('/service-desk/settings/mailboxes', [...$this->box, 'username' => 'another'])->assertSessionHasErrors('name');
    // And the other way round.
    expect(app(RequestMailboxes::class)->reads('mail.example.com', 'support@example.com'))->toBeTrue();
    app(TenantModules::class)->enable('einvoice_inbound');
    app()->forgetScopedInstances();
    $this->put('/incoming-invoices/mailbox', ['host' => 'mail.example.com', 'username' => 'support@example.com', 'password' => 'x'])->assertSessionHasErrors(['username' => 'This mailbox is already read for the service desk. Use another one for invoices.']);
});

it('shows that sending and receiving work once the test mail came in, and not when it came back undelivered', function () {
    $box = mbBox();
    $this->post("/service-desk/settings/mailboxes/{$box->id}/test-mail")->assertSessionHasNoErrors();
    $subject = '';
    Notification::assertSentTo(new AnonymousNotifiable, MailboxTest::class, function (MailboxTest $test, array $channels, AnonymousNotifiable $to) use (&$subject): bool {
        $subject = $test->locale('en')->toMail($to)->subject;

        return $to->routes['mail'] === 'support@example.com';
    });
    expect($box->refresh()->testState())->toBe('sent')->and($box->test_hash)->not->toContain(substr((string) strrchr($subject, '-'), 1));
    mbArrive(mbMail('x', ['Subject' => "Undelivered: {$subject}", 'Content-Type' => 'multipart/report; report-type=delivery-status; boundary=x'], 'MAILER-DAEMON@mx.example.com'));
    expect($box->refresh()->testState())->toBe('sent');
    mbArrive(mbMail('x', ['Subject' => $subject], 'noreply@example.com'));
    $this->get('/service-desk/settings/mailboxes')->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Mailboxes', false)->where('mailboxes.0.test', 'works')->where('mailboxes.0.error', null));
    // The test itself is no mail that waits.
    expect(InboundMail::query()->pluck('status')->all())->toBe(['returned']);
});

it('says when the test mail does not arrive', function () {
    $box = mbBox(['test_sent_at' => now(), 'test_hash' => str_repeat('a', 64)]);
    $this->travel(11)->minutes();
    expect($box->testState())->toBe('late');
});

it('tells who manages mailboxes once after 30 minutes without reading, and once that it works again', function () {
    $emir = deskOnly('Emir', 'servicedesk.view_queues');
    $box = mbBox();
    $fail = function (): void {
        mbServer("* OK ready\r\n+ go\r\n+ go\r\nA1 NO wrong\r\n");
        app(MailIntake::class)->check();
    };
    $fail();
    expect($box->refresh()->error)->toBe('mail_login');
    Notification::assertNothingSent();
    foreach ([31, 5, 5] as $minutes) {
        $this->travel($minutes)->minutes();
        $fail();
    }
    Notification::assertSentToTimes($this->amra, MailboxNotice::class, 1);
    mbArrive();
    mbArrive();
    Notification::assertSentToTimes($this->amra, MailboxNotice::class, 2);
    Notification::assertNothingSentTo($emir);
    expect($box->refresh()->error)->toBeNull();
});

it('reads the next mailbox when one does not answer', function () {
    mbBox(['host' => 'imap.broken.example', 'username' => 'broken', 'checked_at' => now()->subHour()]);
    $box = mbBox();
    mbServer('* BYE', mbTalk([5 => mbMail(from: 'nina@example.com')]));
    app(MailIntake::class)->check();
    expect($box->refresh()->last_uid)->toBe(5)->and(InboundMail::query()->count())->toBe(1)->and(ServiceMailbox::query()->where('username', 'broken')->value('error'))->toBe('mail_protocol');
});

it('answers 403 without the right and asks for the password before the page', function () {
    $this->actingAs(deskUser('service_agent', 'Selma'))->withSession(['auth.password_confirmed_at' => now()->timestamp])->get('/service-desk/settings/mailboxes')->assertForbidden();
    $this->post('/service-desk/settings/mailboxes', $this->box)->assertForbidden();
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => 0])->get('/service-desk/settings/mailboxes')->assertRedirect('/user/confirm-password');
});

it('keeps what came from a mailbox when it is removed', function () {
    $box = mbBox();
    mbArrive(mbMail(from: 'nina@example.com'));
    $this->delete("/service-desk/settings/mailboxes/{$box->id}")->assertRedirect();
    expect(ServiceMailbox::query()->exists())->toBeFalse()->and(InboundMail::query()->count())->toBe(1);
});

it('reads each company in a process of its own, only with a license and the module', function () {
    mbBox();
    $other = Tenant::factory()->create();
    Process::fake(['*' => Process::result('ok')]);
    $this->artisan('projektrack:service-desk:mails')->assertSuccessful();
    Process::assertRanTimes(fn (PendingProcess $p): bool => is_array($p->command) && in_array('projektrack:service-desk:mails', $p->command, true), 1);
    Process::assertDidntRun(fn (PendingProcess $p): bool => is_array($p->command) && in_array("--tenant={$other->slug}", $p->command, true));
    app(TenantContext::class)->set($this->tenant);
    mbServer(mbTalk([5 => mbMail(from: 'nina@example.com')]));
    $this->artisan('projektrack:service-desk:mails', ['--tenant' => $this->tenant->slug])->assertSuccessful()->expectsOutputToContain('1 mail(s)');
});
