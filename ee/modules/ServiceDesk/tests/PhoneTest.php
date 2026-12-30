<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';

/* A request staff enter for a customer, after a call or a talk (S-1972). */

beforeEach(function () {
    // Monday, 09:14 in Travnik.
    $this->travelTo(Carbon::parse('2027-02-15 09:14:20', 'Europe/Sarajevo'));
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskOnly('Selma Service', 'servicedesk.view_queues', 'servicedesk.agent', 'crm.view');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->contact = deskContact($this->demo, 'Lena');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->selma);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->enter = fn (array $more = [], $who = null) => $this->actingAs($who ?? $this->selma)->post('/service-desk/requests', [
        'company_id' => $this->demo, 'contact_id' => $this->contact->id, 'requester_name' => '', 'request_type_id' => '', 'subject' => 'Printer does not print', 'body' => 'It hums and stops.',
        'channel' => 'phone', 'called_at' => '2027-02-15T09:10', 'receipt' => true, ...$more,
    ]);
});

it('keeps a request of the phone with the time of the call, places it and tells the contact when asked', function () {
    ($this->enter)()->assertSessionHasNoErrors()->assertRedirect();

    $request = ServiceRequest::query()->sole();
    expect($request->channel)->toBe('phone')
        ->and($request->arrived_at->toIso8601ZuluString())->toBe('2027-02-15T08:10:00Z')
        ->and($request->entered_by)->toBe($this->selma->id)
        ->and($request->requester_name)->toBe('Lena Synthetic')
        ->and($request->project_id)->toBe($this->project->id)
        ->and($request->created_at->toIso8601ZuluString())->toBe('2027-02-15T08:14:20Z');
    $message = ServiceMessage::query()->sole();
    expect($message->side)->toBe('customer')->and($message->body)->toBe('It hums and stops.')->and($message->author_name)->toBe('Lena Synthetic')
        ->and(ServiceMail::query()->sole()->only(['kind', 'recipient']))->toBe(['kind' => 'receipt', 'recipient' => 'lena@example.com']);
    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.channel', 'phone')->where('request.entered_by', 'Selma Service')->where('request.history.0.kind', 'arrived')->where('request.history.0.by', 'Selma Service')->etc());

    ($this->enter)(['subject' => 'No receipt', 'receipt' => false])->assertSessionHasNoErrors();
    expect(ServiceMail::query()->count())->toBe(1);
});

it('shows it in the portal as if the contact had written it, with the note that the team entered it', function () {
    $lena = deskPerson($this->contact);
    ($this->enter)()->assertSessionHasNoErrors();
    $request = ServiceRequest::query()->sole();
    expect($request->requester_id)->toBe($lena->id)->and($request->requester_name)->toBeNull();
    deskAsk($lena, 'Written by herself');

    $this->actingAs($lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.entered', false)->where('requests.1.subject', 'Printer does not print')->where('requests.1.entered', true));
    $page = $this->get("/portal/requests/{$request->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.entered', true)->where('request.messages.0.author', $lena->name));
    // Who of the team it was stays inside.
    expect($page->getContent())->not->toContain('Selma');
});

it('takes a caller who is no contact by name, tells nobody, and takes the contact later', function () {
    ($this->enter)(['contact_id' => '', 'requester_name' => ''])->assertSessionHasErrors('requester_name');
    ($this->enter)(['contact_id' => '', 'requester_name' => 'Neighbour of Lena'])->assertSessionHasNoErrors();
    $request = ServiceRequest::query()->sole();
    expect($request->contact_id)->toBeNull()->and($request->requester_name)->toBe('Neighbour of Lena')->and(ServiceMail::query()->count())->toBe(0);
    $lena = deskPerson($this->contact);
    $this->actingAs($lena)->get("/portal/requests/{$request->number}")->assertNotFound();

    $other = deskContact(deskCustomer('Primjer d.o.o.'), 'Tarik');
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('contacts.0.id', $this->contact->id)->has('contacts', 1));
    $this->put("/service-desk/requests/{$request->id}/contact", ['contact_id' => $other->id])->assertSessionHasErrors('contact_id');
    $this->put("/service-desk/requests/{$request->id}/contact", ['contact_id' => $this->contact->id])->assertSessionHasNoErrors();
    expect($request->refresh()->only(['contact_id', 'requester_id', 'requester_name']))->toBe(['contact_id' => $this->contact->id, 'requester_id' => $lena->id, 'requester_name' => null]);
    // It has one now: nobody else gets it by this way.
    $this->put("/service-desk/requests/{$request->id}/contact", ['contact_id' => deskContact($this->demo, 'Emir')->id])->assertSessionHasErrors('contact_id');
    $this->actingAs($lena)->get("/portal/requests/{$request->number}")->assertOk();
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('contacts', null)->where('request.requester', $lena->name));
});

it('refuses a call in the future, one of an hour the clock skipped, and one of long ago', function (string $time) {
    $this->travelTo(Carbon::parse('2027-04-05 09:14', 'Europe/Sarajevo'));
    ($this->enter)(['called_at' => $time])->assertSessionHasErrors('called_at');
    expect(ServiceRequest::query()->count())->toBe(0);
})->with(['tomorrow' => '2027-04-06T09:00', 'in a minute' => '2027-04-05T09:15', 'skipped hour' => '2027-03-28T02:30', 'years ago' => '2024-01-01T09:00', 'no time' => 'yesterday']);

it('refuses a contact of another customer and a customer that does not exist', function () {
    $primjer = deskCustomer('Primjer d.o.o.');
    ($this->enter)(['company_id' => $primjer])->assertSessionHasErrors('contact_id');
    ($this->enter)(['company_id' => 'nobody'])->assertSessionHasErrors('company_id');
    expect(ServiceRequest::query()->count())->toBe(0);
});

it('offers it only to who works on requests', function () {
    $emir = deskOnly('Emir Reader', 'servicedesk.view_queues');
    $this->actingAs($emir)->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('may.take', false));
    $this->get('/service-desk/requests/new')->assertForbidden();
    ($this->enter)([], $emir)->assertForbidden();
    $this->actingAs($this->selma)->get('/service-desk/requests/new?company='.$this->demo)->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Enter', false)
        ->where('companies.0.name', 'Demo d.o.o.')->where('contacts.0.id', $this->contact->id)->where('now', '2027-02-15T09:14')->where('company', $this->demo));
});

it('sends the same form twice as one request', function () {
    ($this->enter)(['key' => 'same'])->assertSessionHasNoErrors();
    ($this->enter)(['key' => 'same'])->assertSessionHasNoErrors();
    expect(ServiceRequest::query()->count())->toBe(1)->and(ServiceMail::query()->count())->toBe(1);
});
