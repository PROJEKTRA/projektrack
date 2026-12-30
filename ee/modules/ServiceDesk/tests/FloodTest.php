<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AuditEntry;
use App\Models\StoredFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\LimitNotice;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

// S-1992: one person or one broken machine does not stop the desk for all.
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->amra, $this->selma);
    deskPlace($this->demo, $this->project->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->limits = fn (array $more) => $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => 'team', 'welcome' => [], 'two_factor' => false, ...$more]);
    $this->told = fn (string $kind): int => collect([$this->amra, $this->selma])->sum(fn ($who): int => Notification::sent($who, LimitNotice::class, fn (LimitNotice $n): bool => $n->message() === "servicedesk:notice.limits_{$kind}")->count());
});

it('lets a usual hour through, refuses the 11th request with the time when it goes on, and tells the administrator once', function () {
    $first = deskAsk($this->lena, 'Request 1');
    foreach (range(2, 5) as $n) {
        deskAsk($this->lena, "Request {$n}");
    }
    foreach (range(1, 20) as $n) {
        $this->actingAs($this->lena)->post("/portal/requests/{$first->number}/messages", ['body' => "Answer {$n}"])->assertSessionHasNoErrors();
    }
    $this->travel(10)->minutes();
    foreach (range(6, 10) as $n) {
        deskAsk($this->lena, "Request {$n}");
    }
    // The first five are over at 11:00 in Sarajevo.
    foreach (range(1, 2) as $try) {
        $this->post('/portal/requests', ['subject' => 'Request 11', 'body' => 'Text'])->assertSessionHasErrors(['subject' => 'You have sent many requests. The next one is possible at 11:00. Your text stays here.']);
    }
    expect(ServiceRequest::query()->count())->toBe(10)->and(($this->told)('account'))->toBe(1);
    $this->travelTo('2027-02-15 10:00:01');
    deskAsk($this->lena, 'Request 11');

    ($this->limits)(['limit_messages' => 1])->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->post("/portal/requests/{$first->number}/messages", ['body' => 'One more'])->assertSessionHasErrors('body');
});

it('makes 20 requests of 300 mails of one machine, shows the rest as one group that goes with one yes, and delays nobody', function () {
    deskContact($this->demo, 'Tarik');
    mbBox();
    // In three checks: one alone ends after 40 seconds, which a slow machine needs for so many.
    foreach (array_chunk([...array_map(fn (int $n): string => mbMail("Alarm {$n}"), range(1, 300)), mbMail('Can you help?', from: 'Tarik Synthetic <tarik@example.com>'), mbMail('I am new', from: 'nina@example.com')], 101) as $mails) {
        mbArrive(...$mails);
    }
    expect(ServiceRequest::query()->count())->toBe(21)->and(InboundMail::query()->where('status', 'waiting')->count())->toBe(281)->and(($this->told)('mails'))->toBe(1);

    $group = null;
    $this->actingAs($this->selma)->get('/service-desk/mails')->assertInertia(function ($page) use (&$group): void {
        $page->has('mails.rows', 1)->where('mails.rows.0.email', 'nina@example.com')->has('groups', 1)->where('groups.0.count', 280)->where('groups.0.email', 'lena@example.com')->where('groups.0.reason', 'too_many');
        $group = $page->toArray()['props']['groups'][0];
    });
    $this->get('/service-desk/mails?from=lena@example.com')->assertInertia(fn ($page) => $page->where('mails.total', 280));
    // One that comes while Selma decides was not in what she saw.
    mbArrive(mbMail('Alarm 301'));
    $this->delete('/service-desk/mails/group', ['email' => $group['email'], 'last' => $group['last']])->assertSessionHasNoErrors();
    expect(InboundMail::query()->where('status', 'waiting')->pluck('email')->sort()->values()->all())->toBe(['lena@example.com', 'nina@example.com'])->and(InboundMail::query()->where('status', 'gone')->count())->toBe(280);
    $this->actingAs(deskOnly('Tarik', 'servicedesk.view_queues'))->delete('/service-desk/mails/group', ['email' => 'nina@example.com', 'last' => $group['last']])->assertForbidden();
});

it('lets mails wait for a person above the limit of a day, without losing one', function () {
    ($this->limits)(['limit_mails' => 10])->assertSessionHasNoErrors();
    mbBox();
    mbArrive(...array_map(fn (int $n): string => mbMail("Text {$n}"), range(1, 12)));
    expect(ServiceRequest::query()->count())->toBe(10)->and(InboundMail::query()->where('status', 'waiting')->pluck('reason')->all())->toBe(['company_day', 'company_day']);
});

it('slows down an account that guesses numbers, and keeps it in the audit log', function () {
    $own = deskAsk($this->lena);
    $answers = array_map(fn (int $n): int => $this->actingAs($this->lena)->get("/portal/requests/{$n}")->getStatusCode(), range(5001, 5030));
    expect($answers[0])->toBe(404)->and($answers[29])->toBe(429)->and(AuditEntry::query()->where('action', 'servicedesk.numbers_guessed')->where('actor_id', $this->lena->id)->count())->toBe(1);
    $this->get("/portal/requests/{$own->number}")->assertStatus(429);
    $this->travel(61)->seconds();
    $this->get("/portal/requests/{$own->number}")->assertOk();
});

it('gives customers a share of the storage, warns before it is full, and leaves the rest to staff', function () {
    config(['uploads.quota_tenant_mb' => 10, 'uploads.portal_share' => 50]);
    $file = fn (int $bytes) => StoredFile::query()->create(['context' => 'attachments', 'disk' => 'local', 'storage_key' => 'x'.$bytes, 'original_name' => 'log.txt', 'mime_type' => 'text/plain', 'size_bytes' => $bytes, 'sha256' => str_repeat('a', 64), 'scan_status' => 'clean', 'uploaded_by' => $this->lena->id]);
    $file(4 * 1024 * 1024 - 10);
    $request = deskAsk($this->lena, 'With a file', ['files' => [UploadedFile::fake()->createWithContent('log.txt', str_repeat('a', 100))]]);
    expect(($this->told)('storage'))->toBe(1);
    $file(1024 * 1024 - 200);
    $sent = ['body' => 'Another one', 'files' => [UploadedFile::fake()->createWithContent('log.txt', str_repeat('b', 200))]];
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", $sent)->assertSessionHasErrors('files');
    expect(ServiceMessage::query()->where('body', 'Another one')->exists())->toBeFalse();
    // Mails stay in the mailbox until there is room.
    $box = mbBox();
    mbArrive(mbMail(str_repeat('Long text. ', 50)));
    expect($box->refresh()->error)->toBe('mail_quota')->and(ServiceMailbox::query()->sole()->last_uid)->toBe(4);
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/messages", [...$sent, 'wait' => false, 'seen' => ServiceMessage::query()->where('service_request_id', $request->id)->value('id')])->assertSessionHasNoErrors();
    $this->actingAs($this->amra)->get('/service-desk/settings')->assertInertia(fn ($page) => $page->where('settings.storage', ['used' => 5, 'share' => 5]));
});

it('shows and changes the limits only with the right', function () {
    ($this->limits)(['limit_requests' => 0])->assertSessionHasErrors('limit_requests');
    ($this->limits)(['limit_requests' => 25])->assertSessionHasNoErrors();
    $this->get('/service-desk/settings')->assertInertia(fn ($page) => $page->where('settings.limit_requests', 25)->where('settings.limit_messages', 60)->where('settings.limit_sender', 20)->where('settings.limit_mails', 500));
    $this->actingAs($this->selma)->get('/service-desk/settings')->assertForbidden();
    $this->put('/service-desk/settings', ['limit_requests' => 1])->assertForbidden();
});
