<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\ByMailNotice;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\MailStop;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\MailThread;
use Modules\ServiceDesk\Domain\MailWords;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Symfony\Component\Mime\Email;

/* S-1902 and S-1999: replies go out by mail, their answers come back into the request, and no two machines write to each other. */

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    deskRealNotices();
    config(['mail.default' => 'array', 'mail.from.address' => 'desk@our.example']);
    /** @var list<Email> $sent */
    $this->sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e): void {
        $this->sent[] = $e->message;
    });
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $this->project->id);
    $this->contact = deskContact($this->demo, 'Lena');
    mbBox();
    mbArrive(mbMail('It hums.', ['Message-ID' => '<first@example.com>']));
    $this->item = ServiceRequest::query()->sole();
    // Mails to Lena only: staff get their own.
    $this->toLena = fn (): array => array_values(array_filter($this->sent, fn (Email $m): bool => $m->getTo()[0]->getAddress() === 'lena@example.com'));
    $this->reply = fn (string $text = 'We come at 10:00') => deskReply($this->amra, $this->item, $text)->assertSessionHasNoErrors();
    /** The answer of a mail program to the last mail Lena got. */
    $this->answer = function (string $text, array $more = [], string $from = 'Lena <lena@example.com>'): string {
        $mail = last(($this->toLena)());
        $id = trim($mail->getHeaders()->get('Message-ID')->getBodyAsString());

        return mbMail($text, ['Subject' => 'Re: '.$mail->getSubject(), 'In-Reply-To' => $id, 'References' => $mail->getHeaders()->get('References')->getBodyAsString()." {$id}", ...$more], $from);
    };
});

it('sends a reply with text, number and subject into the thread of the mails before, to be answered to the mailbox', function () {
    $this->travel(1)->minutes();
    ($this->reply)();
    [$receipt, $reply] = ($this->toLena)();
    $header = fn (Email $m, string $name): ?string => $m->getHeaders()->get($name)?->getBodyAsString();
    expect($reply->getSubject())->toBe('[R-1001] Printer does not print')->and($receipt->getSubject())->toBe($reply->getSubject())->and((string) $reply->getTextBody())->toContain('We come at 10:00')
        ->and($reply->getReplyTo()[0]->getAddress())->toBe('support@example.com')
        ->and($header($reply, 'References'))->toStartWith('<first@example.com> '.$header($receipt, 'Message-ID'))->and($header($reply, 'In-Reply-To'))->toBe($header($receipt, 'Message-ID'))->and($header($receipt, 'In-Reply-To'))->toBe('<first@example.com>')
        // Written by a machine or by a person: the mail says it.
        ->and($header($receipt, 'Auto-Submitted'))->toBe('auto-generated')->and($header($reply, 'Auto-Submitted'))->toBeNull()
        ->and((string) $reply->getTextBody())->toStartWith('##- Please write your answer above this line -##')->and((string) $reply->getHtmlBody())->toContain('##- Please write your answer above this line -##');
    // The key itself is nowhere in the database.
    $key = MailThread::key(ServiceMail::query()->where('kind', 'answer')->sole()->id);
    expect($header($reply, 'Message-ID'))->toBe("<rq-{$key}@our.example>")->and((string) json_encode(DB::table('service_mails')->get()))->not->toContain($key);
});

it('sends no word of an internal note', function () {
    $this->actingAs($this->amra);
    foreach (['Note one', 'Note two', 'Note three'] as $note) {
        $this->post("/tasks/{$this->item->issue_id}/comments", ['body' => $note])->assertSessionHasNoErrors();
    }
    ($this->reply)();
    foreach (($this->toLena)() as $mail) {
        expect($mail->getTextBody().$mail->getHtmlBody())->not->toContain('Note');
    }
});

it('puts an answer into its request, with what it quotes folded and without the links of our mail', function (string $body, string $type) {
    ($this->reply)();
    $stop = '/service-desk/mails/01JD8QA2H6W4C8E0G2J4L6N8Q0/'.str_repeat('a', 40);
    mbArrive(($this->answer)(str_replace('STOP', "https://our.example{$stop}", $body), ['Content-Type' => $type]));
    expect(ServiceRequest::query()->count())->toBe(1);
    $message = ServiceMessage::query()->orderByDesc('id')->firstOrFail();
    expect($message->only(['body', 'by_mail', 'author_name', 'side']))->toBe(['body' => 'Thank you, that suits us.', 'by_mail' => true, 'author_name' => 'Lena Synthetic', 'side' => 'customer'])
        ->and($message->quoted)->toContain('We come at 10:00')->not->toContain('/service-desk/mails/');
    $this->actingAs($this->amra)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.messages.2.quoted', $message->quoted));
})->with([
    'plain' => ["Thank you, that suits us.\r\n\r\nOn Mon, 15 Feb 2027 at 09:00, Support <desk@our.example>\r\nwrote:\r\n\r\n> ##- Please write your answer above this line -##\r\n>\r\n> We come at 10:00\r\n> STOP", 'text/plain; charset=utf-8'],
    'plain without signs' => ["Thank you, that suits us.\r\n\r\n________________________________\r\nVon: Support <desk@our.example>\r\nGesendet: Montag, 15. Februar 2027 09:00\r\nAn: Lena\r\nBetreff: [R-1001] Printer\r\n\r\n##- Bitte schreiben Sie Ihre Antwort über diese Zeile -##\r\nWe come at 10:00\r\nSTOP", 'text/plain; charset=utf-8'],
    'html' => ['<div>Thank you, that suits us.</div><br><div>Dana 15. 2. 2027. Support je napisao:<br></div><blockquote><div>##- Odgovor napišite iznad ovog reda -##</div><p>We come at 10:00</p><a href="STOP">x</a></blockquote>', 'text/html; charset=utf-8'],
]);

it('shows a mail as it was written when the answer stands between or below the quoted lines', function () {
    $text = "> When do you come?\nAt ten.\n> And the printer?\nTake it along.";
    expect(MailWords::split($text, true))->toBe([$text, ''])->and(MailWords::split("> only\n> quoted", true))->toBe(["> only\n> quoted", '']);
});

it('moves a request that waits for the customer on, and tells who works on it', function () {
    $this->actingAs($this->amra)->patch("/tasks/{$this->item->issue_id}", ['assignee_id' => $this->amra->id])->assertSessionHasNoErrors();
    deskReply($this->amra, $this->item, 'Which model?', true)->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('waiting');
    Notification::fake();
    mbArrive(($this->answer)('Model 7'));
    expect($this->item->refresh()->public_status)->toBe('in_work');
    Notification::assertSentToTimes($this->amra, StaffNotice::class, 1);
});

it('takes a mail with only the number of a request as a new one', function () {
    mbArrive(mbMail('And another thing', ['Subject' => 'Re: [R-1001] Printer does not print']));
    expect(ServiceRequest::query()->count())->toBe(2)->and($this->item->messages()->count())->toBe(1);
});

it('lets a mail with the right key wait when it comes from somebody else, also from a colleague', function (string $from) {
    deskContact($this->demo, 'Mia');
    mbArrive(($this->answer)('Please cancel everything', from: $from));
    $mail = InboundMail::query()->orderByDesc('id')->firstOrFail();
    expect($this->item->messages()->count())->toBe(1)->and($mail->only(['status', 'reason']))->toBe(['status' => 'waiting', 'reason' => 'other_address']);
    // The request is named to who decides, but only when the person sees it.
    $this->actingAs($this->amra)->get("/service-desk/mails/{$mail->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mail.request', 'R-1001'));
    $this->actingAs(deskOnly('Tarik', 'servicedesk.view_queues', 'servicedesk.agent'))->get("/service-desk/mails/{$mail->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mail.request', null));
})->with(['a stranger' => ['x@evil.example'], 'a colleague' => ['mia@example.com']]);

it('finds nothing with the key of another company, and lets the mail wait', function () {
    $answer = ($this->answer)('Hello');
    $other = Tenant::factory()->create();
    $context = app(TenantContext::class);
    $context->run($other, function () use ($answer): void {
        preg_match('/rq-[a-f0-9]{64}@/', $answer, $m);
        expect(MailThread::find([$m[0]]))->toBe([true, null]);
    });
    // As it looks from here: a key nobody knows.
    mbArrive(mbMail('Hello', ['In-Reply-To' => '<rq-'.str_repeat('a', 64).'@other.example>']));
    expect(InboundMail::query()->orderByDesc('id')->value('reason'))->toBe('unknown_key')->and(ServiceRequest::query()->count())->toBe(1);
});

it('finds the request also when a mail server gave our mail another id', function () {
    $references = last(($this->toLena)())->getHeaders()->get('References')->getBodyAsString();
    mbArrive(mbMail('Hello again', ['In-Reply-To' => '<changed@relay.example>', 'References' => "{$references} <changed@relay.example>"]));
    expect($this->item->messages()->count())->toBe(2);
});

it('keeps an absence notice in the log and answers nothing', function () {
    ($this->reply)();
    $before = count($this->sent);
    mbArrive(($this->answer)('I am away', ['Auto-Submitted' => 'auto-replied']));
    expect(InboundMail::query()->orderByDesc('id')->first()?->only(['status', 'body']))->toBe(['status' => 'machine', 'body' => null])->and($this->item->messages()->count())->toBe(2)->and(count($this->sent))->toBe($before);
});

it('stops automatic mails for an hour after 10 mails in 10 minutes and tells the assignee once', function () {
    $this->actingAs($this->amra)->patch("/tasks/{$this->item->issue_id}", ['assignee_id' => $this->amra->id])->assertSessionHasNoErrors();
    $answers = array_map(fn (int $n): string => ($this->answer)("Ping {$n}"), range(1, 12));
    Notification::fake();
    mbArrive(...$answers);
    $floods = Notification::sent($this->amra, StaffNotice::class, fn (StaffNotice $n): bool => $n->type() === 'servicedesk.flood');
    expect($floods)->toHaveCount(1)->and($this->item->messages()->count())->toBe(13);
    // Solved: the portal says it, no mail does.
    $this->actingAs($this->amra)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'doing']);
    $this->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done']);
    expect($this->item->refresh()->public_status)->toBe('solved')->and(ServiceMail::query()->where('kind', 'solved')->exists())->toBeFalse();
    // What a person writes still leaves.
    ($this->reply)();
    expect(ServiceMail::query()->where('kind', 'answer')->count())->toBe(1);
    $this->travel(61)->minutes();
    $this->post("/tasks/{$this->item->issue_id}/move", ['status' => 'doing']);
    $this->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done']);
    expect(ServiceMail::query()->where('kind', 'solved')->count())->toBe(1);
});

it('says that a mail came back, sends nothing more to the address, and goes on after somebody confirmed it', function () {
    ($this->reply)();
    $id = last(($this->toLena)())->getHeaders()->get('Message-ID')->getBodyAsString();
    $bounce = fn (string $action): string => mbMail("--b1\r\nContent-Type: text/plain\r\n\r\nSorry\r\n--b1\r\nContent-Type: message/delivery-status\r\n\r\nFinal-Recipient: rfc822; lena@example.com\r\nAction: {$action}\r\nStatus: 5.1.1\r\n--b1\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: {$id}\r\n--b1--", ['Content-Type' => 'multipart/report; report-type=delivery-status; boundary=b1', 'Subject' => 'Undeliverable', 'Return-Path' => '<>'], 'MAILER-DAEMON@mx.example.net');
    mbArrive($bounce('delayed'), $bounce('delivered'), $bounce('relayed'));
    expect(MailStop::query()->exists())->toBeFalse();
    mbArrive($bounce('failed'));
    $this->actingAs($this->amra)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.delivery', ['state' => 'bounced', 'email' => 'lena@example.com']));
    $before = count(($this->toLena)());
    ($this->reply)('Did you get this?');
    expect(count(($this->toLena)()))->toBe($before)->and(InboundMail::query()->orderByDesc('id')->value('status'))->toBe('returned');
    // The settings of the portal do not end it.
    MailStops::want('lena@example.com', MailStops::KINDS);
    expect(MailStops::bounced('lena@example.com'))->toBeTrue();
    $this->actingAs(deskOnly('Tarik', 'servicedesk.view_queues', 'servicedesk.agent'))->post("/service-desk/requests/{$this->item->id}/mails/confirm")->assertForbidden();
    $this->actingAs($this->amra)->post("/service-desk/requests/{$this->item->id}/mails/confirm")->assertSessionHasNoErrors();
    ($this->reply)('And now?');
    expect(count(($this->toLena)()))->toBe($before + 1);
});

it('stops nobody by a notice that names no mail of ours', function () {
    mbArrive(mbMail('lena@example.com does not exist', ['Content-Type' => 'multipart/report; report-type=delivery-status; boundary=x'], 'MAILER-DAEMON@evil.example'));
    expect(MailStop::query()->exists())->toBeFalse();
});

it('keeps a reply when the mail server is down, and says that it has not left yet', function () {
    config(['queue.default' => 'database']);
    app()->forgetInstance(Factory::class);
    ($this->reply)();
    expect(ServiceMail::query()->where('kind', 'answer')->sole()->status)->toBe('queued');
    $this->travel(3)->minutes();
    $this->actingAs($this->amra)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.delivery.state', 'queued')->has('request.messages', 2));
});

it('keeps a reply also without a queue when the mail server is down', function () {
    config(['mail.mailers.down' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1], 'mail.default' => 'down']);
    Mail::purge();
    ($this->reply)();
    expect($this->item->messages()->count())->toBe(2)->and(ServiceMail::query()->where('kind', 'answer')->sole()->status)->toBe('failed');
});

it('gives nothing of a mail of staff to the customer and tells them once to answer in the program', function () {
    $before = count(($this->toLena)());
    Notification::fake();
    mbArrive(($this->answer)('Internal: they never pay', from: $this->amra->email), mbMail('Again', from: $this->amra->email));
    expect($this->item->messages()->count())->toBe(1)->and(InboundMail::query()->where('reason', 'staff')->count())->toBe(2)->and(count(($this->toLena)()))->toBe($before);
    Notification::assertSentToTimes($this->amra, ByMailNotice::class, 1);
});

it('takes "Approved" by mail as words only', function () {
    mbArrive(($this->answer)('Approved'));
    expect($this->item->refresh()->public_status)->not->toBe('solved')->and($this->item->messages()->get()->last()?->body)->toBe('Approved');
});
