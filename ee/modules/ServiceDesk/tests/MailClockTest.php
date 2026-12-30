<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Contact;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Symfony\Component\Mime\Email;

/* Requests by mail and the clock of the service desk (S-1901, S-1999 with S-1896, S-1900, S-1996). Times are those of Sarajevo. */

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

beforeEach(function () {
    $this->travelTo('2027-01-04 07:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    deskRealNotices();
    config(['mail.default' => 'array', 'mail.from.address' => 'desk@our.example']);
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->selma, $this->amra);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    deskContact($this->demo, 'Lena');
    $this->kind = deskKind('Fault');
    deskTargets(deskHours());
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
    /** @var list<Email> $sent */
    $this->sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e): void {
        if ($e->message->getTo()[0]->getAddress() === 'lena@example.com') {
            $this->sent[] = $e->message;
        }
    });
    ($this->at)('2027-01-11 08:00');
    mbBox(['request_type_id' => $this->kind->id]);
    mbArrive(mbMail('It hums.'));
    $this->item = ServiceRequest::query()->sole();
    $this->actingAs($this->selma)->post("/service-desk/requests/{$this->item->id}/take")->assertSessionHasNoErrors();
    /** The answer of a mail program to the last mail Lena got. */
    $this->answer = fn (string $text, array $more = [], string $from = 'Lena <lena@example.com>'): string => mbMail($text, ['Subject' => 'Re: printer', 'In-Reply-To' => trim(last($this->sent)->getHeaders()->get('Message-ID')->getBodyAsString()), ...$more], $from);
    $this->clock = fn (string $kind, ?ServiceRequest $of = null): array => collect(app(Clocks::class)->of(($of ?? $this->item)->refresh())['clocks'])->firstWhere('kind', $kind);
    $this->close = fn () => $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
});

it('counts a request by mail from when the mail arrived, not from when it was read', function () {
    expect($this->item->agreement['scope'])->toBe('all')->and($this->item->channel)->toBe('mail');
    ($this->at)('2027-01-11 09:04');
    $from = deskAt('2027-01-11 09:00')->format('d-M-Y H:i:s O');
    mbServer(mbTalk([20 => [mbMail('The scanner too.', ['Subject' => 'Scanner']), $from]]));
    app(MailIntake::class)->check();
    $second = ServiceRequest::query()->where('subject', 'Scanner')->sole();
    expect(deskDue($second, 'reply'))->toBe('2027-01-11 10:00')->and(deskDue($second, 'solve'))->toBe('2027-01-12 09:00')->and(($this->clock)('reply', $second)['used_minutes'])->toBe(4);
});

it('counts a mail that waited from its arrival as well, when somebody makes a request of it', function () {
    mbArrive(mbMail('I am new.', ['Subject' => 'New one'], 'Nina Nova <nina@example.com>'));
    ($this->at)('2027-01-11 10:00');
    $this->actingAs($this->selma)->post('/service-desk/mails/'.InboundMail::query()->where('status', 'waiting')->value('id').'/request', ['company_id' => $this->demo])->assertSessionHasNoErrors();
    $request = ServiceRequest::query()->where('subject', 'New one')->sole();
    expect(($this->clock)('reply', $request))->toMatchArray(['state' => 'running', 'used_minutes' => 120, 'missed_at' => deskAt('2027-01-11 09:00')->toIso8601String()]);
});

it('ends the first reply with an answer that leaves by mail, never with a receipt or an absence notice', function () {
    // The receipt has left already.
    expect(ServiceMail::query()->pluck('kind')->all())->toBe(['receipt']);
    ($this->at)('2027-01-11 08:10');
    mbArrive(($this->answer)('I am away.', ['Auto-Submitted' => 'auto-replied']));
    expect(($this->clock)('reply'))->toMatchArray(['state' => 'running', 'used_minutes' => 10]);
    ($this->at)('2027-01-11 08:20');
    deskReply($this->selma, $this->item, 'We come at ten.')->assertSessionHasNoErrors();
    expect(($this->clock)('reply'))->toMatchArray(['state' => 'ended', 'used_minutes' => 20, 'missed_at' => null])
        ->and(ServiceMail::query()->where('kind', 'answer')->sole()->status)->toBe('sent');
});

it('goes on counting with an answer by mail, not with an absence notice', function () {
    ($this->at)('2027-01-11 09:00');
    deskReply($this->selma, $this->item, 'Which model?', true)->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 11:00');
    mbArrive(($this->answer)('I am away.', ['Auto-Submitted' => 'auto-replied']));
    expect($this->item->refresh()->public_status)->toBe('waiting')->and(($this->clock)('solve'))->toMatchArray(['state' => 'paused', 'used_minutes' => 60]);
    ($this->at)('2027-01-11 12:00');
    mbArrive(($this->answer)('Model 7'));
    ($this->at)('2027-01-11 12:30');
    expect($this->item->refresh()->public_status)->toBe('in_work')->and(($this->clock)('solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 90]);
});

it('keeps an answer by mail to a closed request there: it stays closed, its time too, and whoever had it hears of it', function () {
    ($this->at)('2027-01-11 09:00');
    ($this->close)();
    ($this->at)('2027-01-12 09:00');
    Notification::fake();
    mbArrive(($this->answer)('Thank you'));
    expect(ServiceRequest::query()->count())->toBe(1)->and($this->item->refresh()->public_status)->toBe('solved')->and($this->item->solved_at)->not->toBeNull()
        ->and($this->item->messages()->get()->last()?->body)->toBe('Thank you')
        ->and(($this->clock)('solve'))->toMatchArray(['state' => 'ended', 'used_minutes' => 60]);
    Notification::assertSentToTimes($this->selma, StaffNotice::class, 1);
    // Somebody who reads it can open it: the time goes on where it stood.
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    ($this->at)('2027-01-12 09:30');
    expect(($this->clock)('solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 90]);
});

it('lets a contact with an account close and open a request that came by mail', function () {
    $lena = deskPerson(Contact::query()->sole());
    ($this->at)('2027-01-11 09:00');
    mbArrive(mbMail('By mail again.', ['Subject' => 'Second']));
    $second = ServiceRequest::query()->where('subject', 'Second')->sole();
    $this->actingAs($lena)->post("/portal/requests/{$second->number}/solved")->assertSessionHasNoErrors();
    expect($second->refresh()->public_status)->toBe('solved')->and(($this->clock)('solve', $second)['state'])->toBe('ended');
    $this->post("/portal/requests/{$second->number}/again", ['body' => 'It is back'])->assertSessionHasNoErrors();
    expect($second->refresh()->public_status)->not->toBe('solved')->and(($this->clock)('solve', $second)['state'])->toBe('running');
    // A new request in the portal can follow one by mail.
    expect(deskAsk($lena, 'About it', ['request_type_id' => $this->kind->id, 'about' => $second->number])->follows_id)->toBe($second->id);
});

it('keeps the link to the request a waiting mail names when it becomes a new one, never to one of another customer', function () {
    $muster = deskCustomer('Muster GmbH');
    foreach ([$this->demo, $muster] as $company) {
        mbArrive(($this->answer)('It hums again', ['Subject' => 'Again'], 'Mia <mia@example.com>'));
        $mail = InboundMail::query()->where('reason', 'other_address')->where('status', 'waiting')->sole();
        $this->actingAs($this->amra)->post("/service-desk/mails/{$mail->id}/request", ['company_id' => $company])->assertSessionHasNoErrors();
    }
    $made = ServiceRequest::query()->whereKeyNot($this->item->id)->orderBy('number')->get();
    expect($made->pluck('follows_id', 'company_id')->all())->toBe([$this->demo => $this->item->id, $muster => null]);
    $this->get("/service-desk/requests/{$made[0]->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.follows', ['id' => $this->item->id, 'number' => 'R-1001']));
});

it('tells of a target also while many mails are one notice', function () {
    $answers = array_map(fn (int $n): string => ($this->answer)("Ping {$n}"), range(1, 12));
    ($this->at)('2027-01-11 08:40');
    Notification::fake();
    mbArrive(...$answers);
    expect($this->item->refresh()->mails_paused_until?->isFuture())->toBeTrue();
    ($this->at)('2027-01-11 09:01');
    mbArrive(($this->answer)('Ping 13'));
    app(Clocks::class)->scan();
    $told = Notification::sent($this->selma, StaffNotice::class)->map->message()->countBy()->all();
    expect($told['servicedesk:notice.target_reply_missed'] ?? 0)->toBe(1)->and($told['servicedesk:notice.flood'])->toBe(1)->and($told['servicedesk:notice.answered'])->toBeLessThan(12);
});

it('shows, filters, queues, gives and exports by one list of ways a request can come', function () {
    $lena = deskPerson(Contact::query()->sole());
    deskAsk($lena, 'By portal', ['request_type_id' => $this->kind->id]);
    $enter = fn (string $channel, string $subject) => $this->actingAs($this->selma)->post('/service-desk/requests', ['company_id' => $this->demo, 'requester_name' => 'Lena', 'request_type_id' => $this->kind->id, 'subject' => $subject, 'body' => 'x', 'channel' => $channel, 'called_at' => '2027-01-11T08:00', 'receipt' => false]);
    $enter('phone', 'By phone')->assertSessionHasNoErrors();
    // How it came is never said by hand for a mail.
    $enter('mail', 'Not so')->assertSessionHasErrors('channel');
    $rows = fn (string $query): array => array_column($this->actingAs($this->selma)->get("/service-desk?{$query}")->assertOk()->inertiaProps('requests.rows'), 'channel', 'number');
    expect($rows('sort=oldest'))->toEqual(['R-1001' => 'mail', 'R-1002' => 'portal', 'R-1003' => 'phone'])->and($rows('channel=mail'))->toBe(['R-1001' => 'mail'])->and(array_keys($rows('channel=portal,phone&sort=oldest')))->toEqualCanonicalizing(['R-1002', 'R-1003'])
        ->and($this->get('/service-desk')->inertiaProps('choices.channels'))->toBe(['portal', 'mail', 'api', 'phone', 'on_site', 'other']);
    $this->actingAs($this->amra)->post('/service-desk/queues', ['name' => 'Mail', 'sort' => 'oldest', 'filter' => ['channel' => 'mail']])->assertSessionHasNoErrors();
    expect(collect($this->get('/service-desk')->inertiaProps('queues'))->firstWhere('name', 'Mail')['count'])->toBe(1);
    $lines = explode("\r\n", trim((string) $this->get('/service-desk/export?format=csv&channel=mail')->assertOk()->getContent()));
    expect($lines)->toHaveCount(2)->and($lines[0])->toContain('"How it came"')->and($lines[1])->toContain('"by mail"');
    $with = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($this->amra, 'Script', ['servicedesk:read'], 30)['secret']];
    auth()->forgetGuards();
    $this->getJson('/api/v1/service-desk/requests?channel=mail', $with)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.channel', 'mail');
    $this->getJson('/api/v1/service-desk/requests?channel=pigeon', $with)->assertUnprocessable();
});
