<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';

/* S-1894: kinds of requests with questions of their own. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
});

it('offers a general request while there are no kinds', function () {
    $this->actingAs($this->lena)->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->has('kinds', 1)->where('kinds.0.id', null)->where('kinds.0.name', 'General request')->where('kinds.0.questions', []));
    expect(deskAsk($this->lena)->number)->toBe(1001);
});

it('shows a kind with its questions in the portal and keeps the answers with the question as it was', function () {
    [$project] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $project->id);
    $kind = deskKind('Fault', [deskQuestion('text', 'Which device?', true), deskQuestion('date', 'Since when?'), deskQuestion('choices', 'Where?', false, 'Office', 'Hall')]);
    $questions = $this->actingAs($this->lena)->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->has('kinds', 1)->where('kinds.0.name', 'Fault')->has('kinds.0.questions', 3))->inertiaProps('kinds.0.questions');
    [$device, $since, $where] = array_column($questions, 'id');
    $hall = $questions[2]['options'][1]['id'];
    $request = deskAsk($this->lena, 'Fault in the hall', ['request_type_id' => $kind->id, 'body' => null, 'answers' => [$device => 'Printer 7', $since => '2027-02-14', $where => [$hall]]]);

    $saved = $kind->refresh()->questions;
    $saved[0]['label'] = ['en' => 'Which device and where?'];
    $this->actingAs($this->amra)->put("/service-desk/settings/kinds/{$kind->id}", ['name' => ['en' => 'Fault'], 'description' => [], 'icon' => 'wrench', 'issue_type_id' => null, 'priority' => 'high', 'questions' => $saved, 'only_requester' => false, 'active' => true])->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('request.answers.0', ['label' => 'Which device?', 'value' => 'Printer 7'])->where('request.answers.2.value', 'Hall'));
    $this->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->where('kinds.0.questions.0.label', 'Which device and where?')->where('kinds.0.questions.0.id', $device));
    expect(Issue::query()->findOrFail($request->issue_id)->priority)->toBe('high');
});

it('asks again for a needed answer, a wrong date and a choice that does not exist', function () {
    $kind = deskKind('Fault', [deskQuestion('text', 'Which device?', true), deskQuestion('date', 'Since when?'), deskQuestion('choice', 'Where?', false, 'Office', 'Hall'), deskQuestion('number', 'How many?')]);
    [$device, $since, $where, $many] = array_column($kind->questions, 'id');
    $this->actingAs($this->lena)->post('/portal/requests', ['subject' => 'Fault', 'request_type_id' => $kind->id, 'answers' => [$since => '2027-02-31', $where => 'nowhere', $many => 'three']])
        ->assertSessionHasErrors(["answers.{$device}", "answers.{$since}", "answers.{$where}", "answers.{$many}"]);
    expect(ServiceRequest::query()->exists())->toBeFalse();
});

it('reads a language that is not written yet in another one, and says so in the settings', function () {
    $kind = deskKind('Kvar', [], ['name' => ['bs' => 'Kvar']]);
    $this->lena->forceFill(['locale' => 'de'])->save();
    $this->actingAs($this->lena)->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->where('kinds.0.name', 'Kvar'));
    $this->actingAs($this->amra)->get('/service-desk/settings/kinds')->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Kinds', false)->where('kinds.0.id', $kind->id)->where('kinds.0.missing', fn ($missing): bool => collect($missing)->contains('en') && ! collect($missing)->contains('bs')));
});

it('no longer offers a kind that is switched off, and leaves its requests as they are', function () {
    $kind = deskKind('Fault');
    $request = deskAsk($this->lena, 'Old fault', ['request_type_id' => $kind->id]);
    $this->actingAs($this->amra)->put("/service-desk/settings/kinds/{$kind->id}", ['name' => ['en' => 'Fault'], 'description' => [], 'icon' => 'wrench', 'issue_type_id' => null, 'priority' => 'normal', 'questions' => [], 'only_requester' => false, 'active' => false])->assertSessionHasNoErrors();

    $this->actingAs($this->lena)->get('/portal/new')->assertInertia(fn (AssertableInertia $p) => $p->where('kinds.0.id', null));
    $this->post('/portal/requests', ['subject' => 'New', 'body' => 'x', 'request_type_id' => $kind->id])->assertSessionHasErrors('request_type_id');
    $this->get("/portal/requests/{$request->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.kind', 'Fault'));
});

it('takes 20 questions, not 21, and no choice without two options', function () {
    $save = fn (array $questions) => $this->actingAs($this->amra)->post('/service-desk/settings/kinds', ['name' => ['en' => 'Long'], 'description' => [], 'icon' => 'wrench', 'priority' => 'normal', 'questions' => $questions, 'only_requester' => false, 'active' => true]);
    $save(array_fill(0, 21, deskQuestion('text', 'Again?')))->assertSessionHasErrors('questions');
    $save([deskQuestion('choice', 'Where?', false, 'Only here')])->assertSessionHasErrors('questions.0.options');
    $save([deskQuestion('text', '')])->assertSessionHasErrors('questions.0.label');
    $save(array_fill(0, 20, deskQuestion('text', 'Again?')))->assertSessionHasNoErrors();
    expect(count(RequestType::query()->sole()->questions))->toBe(20);
});

it('closes the settings of kinds for who has no right to them', function () {
    $kind = deskKind('Fault');
    $this->actingAs(deskUser('service_agent', 'Selma Service'))->get('/service-desk/settings/kinds')->assertForbidden();
    $this->put("/service-desk/settings/kinds/{$kind->id}", [])->assertForbidden();
    expect(User::query()->where('name', 'Selma Service')->exists())->toBeTrue();
});
