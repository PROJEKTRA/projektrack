<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Files\MalwareScan;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\ServiceEvent;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;

/* S-1901: a mail of a known contact becomes a request, once, whatever is in it. */

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $this->project->id);
    $this->lena = deskContact($this->demo, 'Lena');
    $this->box = mbBox();
});

it('makes a request of a mail from a known contact, marked "by mail", with its task and one receipt', function () {
    mbArrive(mbMail("It hums and stops.\r\n\r\nLena"));

    $request = ServiceRequest::query()->sole();
    expect($request->only(['subject', 'company_id', 'contact_id', 'requester_id', 'requester_name', 'requester_email', 'channel']))->toBe(['subject' => 'Printer does not print', 'company_id' => $this->demo, 'contact_id' => $this->lena->id, 'requester_id' => null, 'requester_name' => 'Lena Synthetic', 'requester_email' => 'lena@example.com', 'channel' => 'mail'])
        ->and($request->issue_id)->not->toBeNull()->and($request->mailbox_id)->toBe($this->box->id);
    $message = ServiceMessage::query()->sole();
    expect($message->only(['body', 'by_mail', 'author_id', 'author_name', 'side']))->toBe(['body' => "It hums and stops.\n\nLena", 'by_mail' => true, 'author_id' => null, 'author_name' => 'Lena Synthetic', 'side' => 'customer']);
    // Nobody signed in, so nobody is named as who did it.
    expect(ServiceEvent::query()->where('kind', 'arrived')->sole()->only(['actor_id', 'data']))->toBe(['actor_id' => null, 'data' => ['channel' => 'mail']])
        ->and(ServiceMail::query()->sole()->only(['kind', 'recipient', 'status']))->toBe(['kind' => 'receipt', 'recipient' => 'lena@example.com', 'status' => 'sent']);
    // The words stand in the request and nowhere else.
    expect(InboundMail::query()->sole()->only(['status', 'body', 'subject', 'sender', 'service_request_id']))->toBe(['status' => 'request', 'body' => null, 'subject' => null, 'sender' => null, 'service_request_id' => $request->id]);
    $this->actingAs($this->amra)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.channel', 'mail')->where('request.messages.0.by_mail', true)->where('request.requester', 'Lena Synthetic'));
});

it('gives the request to the account of the portal, so that its person sees it there', function () {
    $person = deskPerson($this->lena);
    mbArrive(mbMail());
    expect(ServiceRequest::query()->sole()->only(['requester_id', 'requester_name']))->toBe(['requester_id' => $person->id, 'requester_name' => null]);
    $this->actingAs($person)->get('/portal/requests/1001')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('request.messages.0.by_mail', true));
});

it('takes the same mail once: read again, from two mailboxes, and after the server numbered it anew', function () {
    $second = mbBox(['name' => 'Help', 'username' => 'help@example.com', 'address' => 'help@example.com']);
    $mail = mbMail();
    mbServer(mbTalk([5 => $mail, 6 => $mail]), mbTalk([5 => "Received: from mx2\r\n{$mail}"]));
    app(MailIntake::class)->check();
    expect(ServiceRequest::query()->count())->toBe(1);
    mbServer(mbTalk([1 => $mail], 8), mbTalk([]));
    app(MailIntake::class)->check();
    expect(ServiceRequest::query()->count())->toBe(1)->and($this->box->refresh()->only(['uid_validity', 'last_uid']))->toBe(['uid_validity' => 8, 'last_uid' => 1])->and($second->refresh()->last_uid)->toBe(5);
});

it('makes no request of mails from before the mailbox, when the server numbers them anew', function () {
    mbServer(mbTalk([1 => [mbMail(), '15-Feb-2027 07:00:00 +0000'], 2 => [mbMail('New'), '15-Feb-2027 09:00:00 +0000']], 8));
    app(MailIntake::class)->check();
    expect(ServiceMessage::query()->sole()->body)->toBe('New');
});

it('shows a mail that ended the process halfway and goes on with the next one', function () {
    InboundMail::query()->create(['mailbox_id' => $this->box->id, 'uid' => 5, 'status' => 'unreadable', 'arrived_at' => now()]);
    $this->box->update(['last_uid' => 5]);
    mbArrive(mbMail());
    expect(ServiceRequest::query()->count())->toBe(1);
    $this->actingAs($this->amra)->get('/service-desk/mails')->assertInertia(fn (AssertableInertia $p) => $p->where('mails.rows.0.status', 'unreadable'));
});

it('names a mail without subject and text by its day and keeps the picture', function () {
    mbArrive(mbFiles(['screen.png' => mbPng()], '', ['Subject' => '']));
    $request = ServiceRequest::query()->sole();
    expect($request->subject)->toStartWith('E-mail od 15')->and($request->messages()->sole()->files()->sole()->original_name)->toBe('screen.png')->and(StoredFile::query()->count())->toBe(1);
});

it('shows a mail with only HTML as text, without its script, and asks no other server', function () {
    mbArrive(mbMail('<p>It <b>hums</b></p><script>steal()</script><img src="https://track.example.net/a.gif">', ['Content-Type' => 'text/html; charset=utf-8']));
    expect(ServiceMessage::query()->sole()->body)->toBe('It hums');
});

it('takes in what it may of the files and names the others with the reason', function () {
    $files = ['ok.png' => mbPng(), 'invoice.pdf.exe' => 'MZ', 'page.html' => '<html></html>', 'winmail.dat' => 'x'];
    foreach (range(1, 8) as $n) {
        $files["note{$n}.txt"] = "Note {$n}";
    }
    mbArrive(mbFiles($files));
    $message = ServiceMessage::query()->sole();
    expect($message->files()->count())->toBe(7)->and($message->held_back)->toEqual([
        ['name' => 'note7.txt', 'why' => 'count'], ['name' => 'note8.txt', 'why' => 'count'], ['name' => 'invoice.pdf.exe', 'why' => 'type'], ['name' => 'page.html', 'why' => 'type'], ['name' => 'winmail.dat', 'why' => 'type'],
    ])->and((string) DB::table('service_messages')->value('held_back'))->not->toContain('invoice');
});

it('keeps a very long mail whole: what is beyond a message is folded below it', function () {
    mbArrive(mbMail(str_repeat('ž', 10_000).'THE END', ['Content-Type' => 'text/plain; charset=utf-8']));
    $message = ServiceMessage::query()->sole();
    expect(mb_strlen((string) $message->body))->toBe(10_000)->and($message->quoted)->toBe('THE END');
});

it('waits for a person when the address belongs to contacts of two customers, and shows both', function () {
    $muster = deskCustomer('Muster GmbH');
    deskContact($muster, 'Lena');
    mbArrive(mbMail());
    expect(ServiceRequest::query()->exists())->toBeFalse()->and(ServiceMail::query()->exists())->toBeFalse();
    $mail = InboundMail::query()->sole();
    $this->actingAs($this->amra)->get("/service-desk/mails/{$mail->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Mail', false)->where('mail.reason', 'several')->has('mail.candidates', 2)->where('mail.candidates', fn ($c): bool => collect($c)->pluck('company')->sort()->values()->all() === ['Demo d.o.o.', 'Muster GmbH']));
    $this->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $muster])->assertSessionHasNoErrors();
    expect(ServiceRequest::query()->sole()->company_id)->toBe($muster)->and(ServiceMail::query()->sole()->recipient)->toBe('lena@example.com');
});

it('lands only in the company of its mailbox, also when another one knows the address', function () {
    $other = Tenant::factory()->create();
    mbArrive(mbMail());
    expect(ServiceRequest::query()->count())->toBe(1)->and(DB::table('service_requests')->where('tenant_id', '!=', $this->tenant->id)->count())->toBe(0);
    app(TenantContext::class)->run($other, function (): void {
        expect(InboundMail::query()->exists())->toBeFalse()->and(ServiceMailbox::query()->exists())->toBeFalse();
    });
});

it('makes no request for a contact whose access ended or whose customer is archived', function () {
    $person = deskPerson($this->lena);
    app(PortalAccounts::class)->close(deskTie($person), null, $this->amra);
    mbArrive(mbMail());
    expect(ServiceRequest::query()->exists())->toBeFalse()->and(InboundMail::query()->sole()->reason)->toBe('no_access');
});

it('uses the kind of request of its mailbox', function () {
    $kind = deskKind('Problem');
    $this->box->update(['request_type_id' => $kind->id]);
    mbArrive(mbMail());
    expect(ServiceRequest::query()->sole()->request_type_id)->toBe($kind->id);
});

it('writes nothing of a mail into the log when it breaks, and leaves it to a person', function () {
    Exceptions::fake();
    ServiceRequest::creating(fn () => throw new RuntimeException('insert into x values (SECRET WORDS)'));
    mbArrive(mbMail('SECRET WORDS'));
    Exceptions::assertReported(fn (RuntimeException $e): bool => ! str_contains($e->getMessage(), 'SECRET') && $e->getPrevious() === null);
    expect(InboundMail::query()->sole()->only(['status', 'reason', 'body']))->toBe(['status' => 'waiting', 'reason' => 'interrupted', 'body' => 'SECRET WORDS'])->and((string) DB::table('service_inbound_mails')->value('body'))->not->toContain('SECRET');
});

it('reads a mail again when the virus scanner gave no answer, and keeps nothing of it until then', function () {
    config(['uploads.clamd' => 'tcp://127.0.0.1:1', 'uploads.clamd_timeout' => 1]);
    app()->forgetInstance(MalwareScan::class);
    mbArrive(mbFiles(['ok.png' => mbPng()]));
    expect(InboundMail::query()->exists())->toBeFalse()->and(StoredFile::query()->exists())->toBeFalse()->and($this->box->refresh()->only(['last_uid', 'error']))->toBe(['last_uid' => 4, 'error' => 'mail_scan']);
    config(['uploads.clamd' => '']);
    app()->forgetInstance(MalwareScan::class);
    mbArrive(mbFiles(['ok.png' => mbPng()]));
    expect(ServiceRequest::query()->count())->toBe(1);
});

it('shows a mail over 15 MB with its sender and subject', function () {
    mbArrive('LARGE'.mbMail(''));
    expect(InboundMail::query()->sole()->only(['status', 'reason', 'subject', 'email']))->toBe(['status' => 'waiting', 'reason' => 'too_large', 'subject' => 'Printer does not print', 'email' => 'lena@example.com']);
});

it('stops making requests after 20 of one address in a day, and receipts after 5 in an hour', function () {
    mbArrive(...array_map(fn (int $n): string => mbMail("Text {$n}"), range(1, 22)));
    expect(ServiceRequest::query()->count())->toBe(20)->and(InboundMail::query()->where('reason', 'too_many')->count())->toBe(2)->and(ServiceMail::query()->count())->toBe(5);
});

it('makes a request of an automatic mail of a contact, without a receipt', function () {
    mbArrive(mbMail('Disk is full', ['Auto-Submitted' => 'auto-generated']));
    expect(ServiceRequest::query()->count())->toBe(1)->and(ServiceMail::query()->exists())->toBeFalse();
});
