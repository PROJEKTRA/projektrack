<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Contact;
use Modules\ServiceDesk\Domain\BlockedSender;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\IncomingMails;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;

/* S-1977: mails of unknown senders wait for a person, and nobody who wrote one hears anything. */

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->amra, $this->selma);
    deskPlace($this->demo, $this->project->id);
    deskContact($this->demo, 'Lena');
    mbBox();
    $this->nina = function (string $text = 'I am new here.', array $headers = []): InboundMail {
        mbArrive(mbMail($text, $headers, 'Nina Nova <nina@example.com>'));

        return InboundMail::query()->orderByDesc('id')->firstOrFail();
    };
});

it('lets a mail of an unknown sender wait without an answer, and makes a request and a contact of it when somebody says so', function () {
    $mail = ($this->nina)();
    expect($mail->only(['status', 'reason']))->toBe(['status' => 'waiting', 'reason' => 'unknown'])->and(ServiceRequest::query()->exists())->toBeFalse()->and(ServiceMail::query()->exists())->toBeFalse();
    $this->travel(2)->hours();
    $this->actingAs($this->amra)->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo, 'add_contact' => true])->assertSessionHasNoErrors();

    $request = ServiceRequest::query()->sole();
    $contact = Contact::query()->where('email_normalized', 'nina@example.com')->sole();
    expect($contact->only(['first_name', 'last_name', 'company_id']))->toBe(['first_name' => 'Nina', 'last_name' => 'Nova', 'company_id' => $this->demo])->and($request->contact_id)->toBe($contact->id)
        ->and($request->arrived_at->toIso8601ZuluString())->toBe('2027-02-15T09:00:00Z')->and($request->messages()->sole()->body)->toBe('I am new here.')
        ->and(ServiceMail::query()->sole()->only(['kind', 'recipient']))->toBe(['kind' => 'receipt', 'recipient' => 'nina@example.com'])->and($mail->refresh()->only(['status', 'body', 'decided_by']))->toBe(['status' => 'request', 'body' => null, 'decided_by' => $this->amra->id]);
    // Decided is decided.
    $this->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo])->assertSessionHasErrors('mail');
    expect(ServiceRequest::query()->count())->toBe(1);
});

it('makes a request without a contact, and then nobody gets a receipt', function () {
    $mail = ($this->nina)();
    $this->actingAs($this->selma)->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo])->assertSessionHasNoErrors();
    expect(ServiceRequest::query()->sole()->only(['contact_id', 'requester_name', 'requester_email']))->toBe(['contact_id' => null, 'requester_name' => 'Nina Nova', 'requester_email' => 'nina@example.com'])->and(ServiceMail::query()->exists())->toBeFalse();
});

it('sends no receipt to a contact who was only chosen for the mail of somebody else', function () {
    $mail = ($this->nina)();
    $lena = Contact::query()->where('email_normalized', 'lena@example.com')->sole();
    $this->actingAs($this->selma)->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo, 'contact_id' => $lena->id])->assertSessionHasNoErrors();
    expect(ServiceRequest::query()->sole()->contact_id)->toBe($lena->id)->and(ServiceMail::query()->exists())->toBeFalse();
});

it('adds a contact only with the right to change contacts', function () {
    $mail = ($this->nina)();
    $only = deskOnly('Tarik', 'servicedesk.view_queues', 'servicedesk.agent');
    $this->actingAs($only)->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo, 'add_contact' => true])->assertForbidden();
    expect(Contact::query()->where('email_normalized', 'nina@example.com')->exists())->toBeFalse()->and($mail->refresh()->status)->toBe('waiting');
});

it('answers none of 200 strangers and makes no request of their mails', function () {
    foreach (array_chunk(range(1, 200), 50) as $some) {
        mbArrive(...array_map(fn (int $n): string => mbMail("Offer {$n}", from: "x{$n}@promo{$n}.example.net"), $some));
    }
    expect(InboundMail::query()->where('status', 'waiting')->count())->toBe(200)->and(ServiceRequest::query()->exists())->toBeFalse()->and(ServiceMail::query()->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('sends a blocked sender and a blocked domain to spam, never the contacts of a customer with that domain', function () {
    $mail = ($this->nina)();
    mbArrive(mbMail(from: 'a@news.promo.example.net'));
    $promo = InboundMail::query()->where('email', 'a@news.promo.example.net')->sole();
    $this->actingAs($this->selma)->post("/service-desk/mails/{$promo->id}/block", ['domain' => true])->assertSessionHasNoErrors();
    $this->post("/service-desk/mails/{$mail->id}/block", ['domain' => true])->assertSessionHasNoErrors();
    expect(BlockedSender::query()->orderBy('id')->pluck('domain')->all())->toBe(['news.promo.example.net', 'example.com'])->and($mail->refresh()->only(['status', 'reason']))->toBe(['status' => 'spam', 'reason' => 'blocked']);
    mbArrive(mbMail(from: 'b@deep.news.promo.example.net'), mbMail(from: 'c@notnews.promo.example.net'), mbMail(from: 'lena@example.com'), mbMail(from: 'omar@example.com'));
    expect(InboundMail::query()->orderBy('id')->offset(2)->limit(9)->pluck('status')->all())->toBe(['spam', 'waiting', 'request', 'spam']);
    // The list of blocks, and one taken back.
    $this->get('/service-desk/mails?show=blocks')->assertInertia(fn (AssertableInertia $p) => $p->has('blocks', 2)->where('blocks.1.who', 'news.promo.example.net')->where('blocks.1.by', 'Selma'));
    $this->delete('/service-desk/mails/blocks/'.BlockedSender::query()->where('domain', 'example.com')->value('id'))->assertSessionHasNoErrors();
    expect(($this->nina)('Again')->status)->toBe('waiting');
    // An address that was blocked itself goes to spam also when it is a contact.
    BlockedSender::query()->create(['email' => 'lena@example.com', 'blocked_by' => $this->amra->id]);
    mbArrive(mbMail('Once more'));
    expect(InboundMail::query()->orderByDesc('id')->value('status'))->toBe('spam');
});

it('makes a request of spam that was none, with the time the mail arrived', function () {
    $mail = ($this->nina)();
    $this->actingAs($this->selma)->post("/service-desk/mails/{$mail->id}/spam")->assertSessionHasNoErrors();
    $this->travel(10)->days();
    $this->flushSession()->actingAs($this->selma)->get('/service-desk/mails?show=spam')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('mails.rows', 1));
    $this->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $this->demo])->assertSessionHasNoErrors();
    expect(ServiceRequest::query()->sole()->arrived_at->toDateString())->toBe('2027-02-15');
});

it('lets a mail wait when the check of its sender failed, although the contact is known, and warns', function () {
    mbArrive("Authentication-Results: mx.example.com; dmarc=fail header.from=example.com\r\n".mbMail());
    $mail = InboundMail::query()->sole();
    expect($mail->only(['status', 'reason', 'sender_check']))->toBe(['status' => 'waiting', 'reason' => 'check', 'sender_check' => 'dmarc=fail'])->and(ServiceRequest::query()->exists())->toBeFalse();
});

it('lets wait what names nobody, comes from a list, or says it is from the mailbox itself', function (string $reason, array $headers, string $from) {
    mbArrive(mbMail(headers: $headers, from: $from));
    expect(InboundMail::query()->sole()->reason)->toBe($reason)->and(ServiceMail::query()->exists())->toBeFalse();
})->with([
    'two senders' => ['no_sender', [], 'lena@example.com, mia@example.com'],
    'a list' => ['list', ['List-Id' => '<news.example.com>'], 'lena@example.com'],
    'a form on the website' => ['own_address', ['Reply-To' => 'lena@example.com'], 'Support@Example.com'],
]);

it('removes mail and files after 30 days, keeps in the log that it was there, and does not read it again', function () {
    Storage::fake('local');
    $raw = mbFiles(['ok.png' => mbPng()], 'Words', from: 'nina@example.com');
    mbArrive($raw);
    $key = StoredFile::query()->sole()->storage_key;
    $this->travel(29)->days();
    app(IncomingMails::class)->clean();
    expect(InboundMail::query()->sole()->status)->toBe('waiting');
    $this->travel(2)->days();
    app(IncomingMails::class)->clean();
    expect(InboundMail::query()->sole()->only(['status', 'body', 'subject', 'sender', 'email']))->toBe(['status' => 'gone', 'body' => null, 'subject' => null, 'sender' => null, 'email' => null])->and(StoredFile::query()->exists())->toBeFalse();
    Storage::disk('local')->assertMissing($key);
    mbArrive($raw);
    expect(InboundMail::query()->count())->toBe(1);
    $this->travel(61)->days();
    app(IncomingMails::class)->clean();
    expect(InboundMail::query()->exists())->toBeFalse();
});

it('adds a mail to a request the person sees, and says nothing of one the person does not see', function () {
    $lena = deskPerson(Contact::query()->where('email_normalized', 'lena@example.com')->sole());
    $request = deskAsk($lena);
    [$hidden] = deskProject($this->demo, 'Hidden', $this->amra);
    deskPlace($this->demo, $hidden->id);
    $secret = deskAsk($lena, 'Secret');
    $mail = ($this->nina)('The number is 7.');
    // Somebody who works on requests, in one of the two projects.
    deskJoin($emir = deskOnly('Emir', 'servicedesk.view_queues', 'servicedesk.agent'), $this->project);
    $this->actingAs($emir)->post("/service-desk/mails/{$mail->id}/message", ['number' => $secret->label()])->assertSessionHasErrors(['number' => 'You see no request with this number.']);
    $this->post("/service-desk/mails/{$mail->id}/message", ['number' => 'R-9999'])->assertSessionHasErrors(['number' => 'You see no request with this number.']);
    $this->post("/service-desk/mails/{$mail->id}/message", ['number' => (string) $request->number])->assertSessionHasNoErrors()->assertRedirect("/service-desk/requests/{$request->id}");
    expect(ServiceMessage::query()->where('service_request_id', $request->id)->orderByDesc('id')->first()?->only(['body', 'author_name', 'author_email', 'by_mail', 'side']))->toBe(['body' => 'The number is 7.', 'author_name' => 'Nina Nova', 'author_email' => 'nina@example.com', 'by_mail' => true, 'side' => 'customer']);
});

it('gives the file of a mail only to who decides on mails', function () {
    mbArrive(mbFiles(['ok.png' => mbPng()], from: 'nina@example.com'));
    [$mail, $file] = [InboundMail::query()->sole(), StoredFile::query()->sole()];
    $this->actingAs($this->selma)->get("/service-desk/mails/{$mail->id}/files/{$file->id}")->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=ok.png');
    $emir = deskOnly('Emir', 'servicedesk.view_queues');
    $this->actingAs($emir)->get("/service-desk/mails/{$mail->id}/files/{$file->id}")->assertForbidden();
});

it('answers 403 to who sees requests but does not work on them, on the page and for programs', function () {
    $mail = ($this->nina)();
    $emir = deskOnly('Emir', 'servicedesk.view_queues');
    foreach (['', "/{$mail->id}"] as $path) {
        $this->actingAs($emir)->get("/service-desk/mails{$path}")->assertForbidden();
    }
    foreach (['request', 'message', 'spam', 'block'] as $what) {
        $this->post("/service-desk/mails/{$mail->id}/{$what}")->assertForbidden();
    }
});

it('does the same for programs', function () {
    [$one, $two] = [($this->nina)('One'), ($this->nina)('Two')];
    $token = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($this->amra, 'Test', ['servicedesk:read', 'servicedesk:write'], 30)['secret']];
    auth()->logout();
    $this->getJson('/api/v1/service-desk/mails', $token)->assertOk()->assertJsonPath('total', 2)->assertJsonMissingPath('data.0.body');
    $this->getJson("/api/v1/service-desk/mails/{$one->id}", $token)->assertOk()->assertJsonPath('body', 'One')->assertJsonPath('domain', 'example.com');
    $this->postJson("/api/v1/service-desk/mails/{$one->id}/request", ['company_id' => $this->demo], $token)->assertCreated()->assertJsonPath('number', 'R-1001');
    $this->postJson("/api/v1/service-desk/mails/{$two->id}/message", ['number' => 'R-1001'], $token)->assertOk();
    $three = ($this->nina)('Three');
    $this->postJson("/api/v1/service-desk/mails/{$three->id}/spam", [], $token)->assertOk();
    $this->postJson("/api/v1/service-desk/mails/{$three->id}/block", [], $token)->assertOk();
    $block = $this->getJson('/api/v1/service-desk/mails/blocks', $token)->assertOk()->assertJsonPath('data.0.who', 'nina@example.com')->json('data.0.id');
    $this->deleteJson("/api/v1/service-desk/mails/blocks/{$block}", [], $token)->assertOk();
    $boxes = $this->getJson('/api/v1/service-desk/mailboxes', $token)->assertOk()->assertJsonPath('data.0.today', 3);
    expect((string) $boxes->getContent())->not->toContain('imap.example.com')->not->toContain('secret');
});

it('keeps the words of a mail that waits encrypted', function () {
    ($this->nina)('PLAIN WORDS');
    expect((string) json_encode(DB::table('service_inbound_mails')->get()))->not->toContain('PLAIN WORDS')->not->toContain('Nova')->not->toContain('Printer');
});

it('knows nothing of a mail, a block or a mailbox of another company of the installation', function () {
    [$mail, $block, $box] = app(TenantContext::class)->run(Tenant::factory()->create(), function (): array {
        $box = mbBox(['set_up_by' => User::factory()->create()->id, 'name' => 'Foreign', 'username' => 'foreign@example.com', 'address' => 'foreign@example.com']);
        $mail = InboundMail::query()->create(['mailbox_id' => $box->id, 'uid' => 1, 'status' => 'waiting', 'reason' => 'unknown', 'kind' => 'person', 'email' => 'mia@example.com', 'subject' => 'Foreign', 'body' => 'Foreign text', 'arrived_at' => now()]);

        return [$mail->id, BlockedSender::query()->create(['email' => 'tarik@example.com', 'blocked_by' => $box->set_up_by])->id, $box->id];
    });
    app()->forgetScopedInstances();
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    foreach (['request' => ['company_id' => $this->demo], 'message' => ['number' => 'R-1001'], 'spam' => [], 'block' => []] as $what => $with) {
        $this->post("/service-desk/mails/{$mail}/{$what}", $with)->assertNotFound();
    }
    $this->get("/service-desk/mails/{$mail}")->assertNotFound();
    $this->delete("/service-desk/mails/blocks/{$block}")->assertNotFound();
    $this->put("/service-desk/settings/mailboxes/{$box}", ['name' => 'x', 'host' => 'imap.example.com', 'username' => 'x', 'password' => 'x', 'address' => 'x@example.com'])->assertNotFound();
    $this->post("/service-desk/settings/mailboxes/{$box}/test-mail")->assertNotFound();
    $this->delete("/service-desk/settings/mailboxes/{$box}")->assertNotFound();
    $token = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($this->amra, 'Test', ['servicedesk:read'], 30)['secret']];
    auth()->logout();
    foreach (['mails', 'mails/blocks', 'mailboxes'] as $list) {
        expect((string) $this->getJson("/api/v1/service-desk/{$list}", $token)->assertOk()->getContent())->not->toContain('Foreign')->not->toContain('mia@')->not->toContain('tarik@');
    }

    expect(DB::table('service_inbound_mails')->where('id', $mail)->value('status'))->toBe('waiting')
        ->and(DB::table('service_blocked_senders')->where('id', $block)->exists())->toBeTrue()
        ->and(DB::table('service_mailboxes')->where('id', $box)->value('name'))->toBe('Foreign')
        ->and(ServiceMailbox::query()->count())->toBe(1);
});
