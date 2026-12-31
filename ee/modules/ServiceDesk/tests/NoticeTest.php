<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AppNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\CustomerMail;
use Modules\ServiceDesk\Domain\MailStop;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\ServiceMail;

require_once __DIR__.'/desk.php';

/* S-1974: a contact is told of an answer, and can stop it without signing in. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$project] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $project->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->item = deskAsk($this->lena);
    Notification::fake();
    $this->reply = fn (string $text = 'We come at 10:00') => deskReply($this->amra, $this->item, $text)->assertSessionHasNoErrors();
    $this->sent = fn (): int => Notification::sent(new AnonymousNotifiable, CustomerMail::class)->count();
});

function deskStop(): string
{
    $mail = ServiceMail::query()->orderByDesc('id')->firstOrFail();

    return "/service-desk/mails/{$mail->id}/".MailStops::key($mail);
}

it('sends a receipt, then one mail with the text of a reply, a link to the request and one to stop', function () {
    expect(ServiceMail::query()->sole()->only(['kind', 'recipient', 'status']))->toBe(['kind' => 'receipt', 'recipient' => 'lena@example.com', 'status' => 'sent']);
    ($this->reply)("We come at 10:00\n[not a link](https://example.org)");

    Notification::assertSentTo(new AnonymousNotifiable, CustomerMail::class, function (CustomerMail $mail, array $channels, AnonymousNotifiable $to): bool {
        $built = $mail->toMail($to);
        $html = (string) $built->render();

        return $to->routes['mail'] === 'lena@example.com' && str_contains($html, 'We come at 10:00') && str_contains((string) $built->actionUrl, '/portal/requests/1001')
            && str_contains($html, '/service-desk/mails/') && ! str_contains($html, 'href="https://example.org"') && ! str_contains($html, 'Amra');
    });
    expect(($this->sent)())->toBe(1);
});

it('shows the news in the portal until the request was opened', function () {
    deskRealNotices();
    ($this->reply)();
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('news', 1)->where('news.0.url', '/portal/requests/1001'));
    $this->get('/portal/requests/1001');
    $this->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('news', []));
});

it('tells the customer nothing of a note, an assignee or booked time', function () {
    $this->actingAs($this->amra)->post("/tasks/{$this->item->issue_id}/comments", ['body' => 'Only for us'])->assertSessionHasNoErrors();
    $this->patch("/tasks/{$this->item->issue_id}", ['assignee_id' => $this->amra->id])->assertSessionHasNoErrors();
    expect(($this->sent)())->toBe(0)->and(AppNotification::query()->where('user_id', $this->lena->id)->exists())->toBeFalse();
});

it('says once that a request is solved', function () {
    $this->actingAs($this->amra)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'doing']);
    $this->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done']);
    expect($this->item->refresh()->public_status)->toBe('solved')->and(($this->sent)())->toBe(1)
        ->and(ServiceMail::query()->where('kind', 'solved')->count())->toBe(1);
});

it('stops the mails of one request by a button, not by opening the link, and staff see it', function () {
    $path = deskStop();
    auth()->logout();
    $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Shared', false)->where('done', null)->where('words.request', 'Only about R-1001'));
    expect(MailStop::query()->exists())->toBeFalse();
    $this->post($path, ['what' => 'request'])->assertRedirect($path);

    ($this->reply)();
    expect(($this->sent)())->toBe(0);
    $this->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.mails_stopped', true));
    deskAsk($this->lena, 'Another');
    expect(($this->sent)())->toBe(1);
});

it('stops all mails of an address when asked', function () {
    $path = deskStop();
    auth()->logout();
    $this->post($path, ['what' => 'all'])->assertRedirect($path);
    ($this->reply)();
    deskAsk($this->lena, 'Another');
    expect(($this->sent)())->toBe(0);
});

it('stops nothing and tells nothing for a link changed by one character', function () {
    $path = deskStop();
    auth()->logout();
    $changed = substr($path, 0, -1).($path[-1] === '0' ? '1' : '0');
    $this->get($changed)->assertNotFound();
    $this->post($changed, ['what' => 'all'])->assertNotFound();
    expect(MailStop::query()->exists())->toBeFalse();
});

it('sends only the kinds the person keeps in the portal', function () {
    $this->actingAs($this->lena)->put('/portal/settings', ['locale' => 'en', 'mails' => ['solved']])->assertSessionHasNoErrors();
    ($this->reply)();
    expect(($this->sent)())->toBe(0);
    $this->actingAs($this->lena)->get('/portal/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('mails', ['solved']));
});

it('keeps the key of the link that stops mails out of the session', function () {
    $path = deskStop();
    auth()->logout();
    session()->flush();
    $this->get($path)->assertOk();
    expect((string) json_encode(session()->all()))->not->toContain('service-desk');
});

it('says before the reply when nobody at the customer reads it', function () {
    $reads = fn (bool $nobody) => $this->actingAs($this->amra)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.nobody_reads', $nobody));
    $reads(false);
    // Mails were stopped, but the person has the portal.
    MailStops::stop('lena@example.com');
    $reads(false);
    app(PortalAccounts::class)->close(deskTie($this->lena), null, $this->amra);
    $reads(true);
    // A colleague who sees all requests of the customer reads it.
    $mia = deskPerson(deskContact($this->demo, 'Mia'), seesAll: true);
    $reads(false);
    $this->item->update(['only_requester' => true]);
    $reads(true);
    $this->item->update(['only_requester' => false]);
    app(PortalAccounts::class)->close(deskTie($mia), null, $this->amra);

    // Without an account there are only mails, until the contact stops them.
    $this->item->update(['contact_id' => deskContact($this->demo, 'Tarik')->id]);
    $reads(false);
    MailStops::stop('tarik@example.com');
    $reads(true);
});
