<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AppNotification;
use App\Models\AuditEntry;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\ServiceEvent;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\Work\Contracts\Tasks;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/desk.php';

/* S-1896 and S-1993: staff work on a request as on a task; the history and the audit log say who did what. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->selma);
    deskPlace($this->demo, $this->project->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->item = deskAsk($this->lena);
    $this->desk = "/service-desk/requests/{$this->item->id}";
});

it('sends a reply the customer reads, and shows staff who wrote it', function () {
    deskReply($this->selma, $this->item, 'We will be there at 10:00', true)->assertSessionHasNoErrors();

    $this->get("/tasks/{$this->item->issue_id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('panel.request.messages.1.side', 'staff')->where('panel.request.messages.1.author', 'Selma Service')->where('panel.request.public_status', 'waiting'));
    $this->actingAs($this->lena)->get('/portal/requests/1001')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('request.messages.1.body', 'We will be there at 10:00')->where('request.status', 'waiting'));
});

it('keeps a note inside: it is in no page and no file for the customer', function () {
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/comments", ['body' => 'Third fault this month, check the contract'])->assertSessionHasNoErrors();

    expect(ServiceMessage::query()->count())->toBe(1);
    $page = $this->actingAs($this->lena)->get('/portal/requests/1001')->assertOk();
    expect($page->getContent())->not->toContain('Third fault')->not->toContain('check the contract');
});

it('has no address that changes or deletes a message, and the record refuses it too', function () {
    deskReply($this->selma, $this->item, 'Tomorrow at 10:00')->assertSessionHasNoErrors();
    $message = ServiceMessage::query()->where('side', 'staff')->sole();

    expect(fn () => $message->update(['body' => 'Never']))->toThrow(LogicException::class)
        ->and(fn () => $message->delete())->toThrow(LogicException::class);
    $this->put("{$this->desk}/messages/{$message->id}", ['body' => 'Never'])->assertNotFound();
    expect($message->fresh()?->body)->toBe('Tomorrow at 10:00');
});

it('removes a text that must not stand there on both sides, and logs who did it without the text', function () {
    $this->actingAs($this->lena)->post('/portal/requests/1001/messages', ['body' => 'My password is Hidden-1234'])->assertSessionHasNoErrors();
    $message = ServiceMessage::query()->orderByDesc('id')->firstOrFail();
    $this->actingAs($this->selma)->delete("{$this->desk}/messages/{$message->id}")->assertForbidden();
    $this->actingAs($this->amra)->delete("{$this->desk}/messages/{$message->id}")->assertSessionHasNoErrors();

    foreach ([[$this->amra, $this->desk], [$this->lena, '/portal/requests/1001']] as [$person, $page]) {
        expect($this->actingAs($person)->get($page)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('request.messages.1.body', null)->where('request.messages.1.removed_at', now()->toIso8601String()))->getContent())->not->toContain('Hidden-1234');
    }
    expect(AuditEntry::query()->where('action', 'servicedesk.text_removed')->sole()->actor_id)->toBe($this->amra->id)
        ->and((string) json_encode(AuditEntry::query()->get()))->not->toContain('Hidden-1234')
        ->and((string) json_encode(ServiceEvent::query()->get()))->not->toContain('Hidden-1234');
});

it('keeps the subject of the customer when the task gets another title', function () {
    $this->actingAs($this->selma)->patch("/tasks/{$this->item->issue_id}", ['title' => 'Printer room 2, change drum'])->assertSessionHasNoErrors();
    $page = $this->actingAs($this->lena)->get('/portal/requests/1001')->assertInertia(fn (AssertableInertia $p) => $p->where('request.subject', 'Printer does not print'));
    expect($page->getContent())->not->toContain('change drum');
});

it('lets somebody read who may not reply, and hides the part of the customer from who has no right of the service desk', function () {
    $emir = deskOnly('Emir Reader', 'servicedesk.view_queues');
    deskJoin($emir, $this->project);
    $this->actingAs($emir)->get("/tasks/{$this->item->issue_id}")->assertInertia(fn (AssertableInertia $p) => $p->where('panel.request.may.reply', false));
    $this->post("{$this->desk}/messages", ['body' => 'Hello'])->assertForbidden();
    $this->post("/tasks/{$this->item->issue_id}/comments", ['body' => 'A note'])->assertSessionHasNoErrors();

    $mia = deskUser('employee', 'Mia Member');
    deskJoin($mia, $this->project);
    $page = $this->actingAs($mia)->get("/tasks/{$this->item->issue_id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('panel', null));
    expect($page->getContent())->not->toContain('It hums and stops.');
});

it('answers 404 for a request in a project the person does not see', function () {
    $this->actingAs(deskOnly('Tarik Elsewhere', 'servicedesk.view_queues', 'servicedesk.agent', 'servicedesk.reply_public'))->get($this->desk)->assertNotFound();
    $this->post("{$this->desk}/messages", ['body' => 'Hello'])->assertNotFound();
    $this->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.total', 0));
});

it('shows a reply of somebody else before a second one goes out', function () {
    $seen = ServiceMessage::query()->sole()->id;
    $this->actingAs($this->amra)->post("{$this->desk}/messages", ['body' => 'I am on it', 'seen' => $seen])->assertSessionHasNoErrors();
    $this->actingAs($this->selma)->post("{$this->desk}/messages", ['body' => 'We come at 10:00', 'seen' => $seen])->assertSessionHasErrors('seen');
    expect(ServiceMessage::query()->where('side', 'staff')->count())->toBe(1);

    $this->post("{$this->desk}/messages", ['body' => 'We come at 10:00', 'seen' => ServiceMessage::query()->where('side', 'staff')->sole()->id])->assertSessionHasNoErrors();
});

it('tells the history of a request in order, with names, for staff only', function () {
    $this->travel(1)->minutes();
    $this->actingAs($this->selma)->patch("/tasks/{$this->item->issue_id}", ['assignee_id' => $this->selma->id])->assertSessionHasNoErrors();
    foreach (['First', 'Second'] as $text) {
        $this->travel(1)->minutes();
        deskReply($this->selma, $this->item, $text)->assertSessionHasNoErrors();
    }
    $this->travel(1)->minutes();
    $this->post("/tasks/{$this->item->issue_id}/comments", ['body' => 'Only for us'])->assertSessionHasNoErrors();

    $this->actingAs($this->amra)->get($this->desk)->assertInertia(fn (AssertableInertia $p) => $p
        ->where('request.history', fn ($steps): bool => collect($steps)->pluck('kind')->all() === ['arrived', 'placed', 'taken', 'replied', 'replied', 'note'])
        ->where('request.history.0.by', $this->lena->name)->where('request.history.2.data.who', 'Selma Service')->where('request.history.3.by', 'Selma Service'));
    expect($this->actingAs($this->lena)->get('/portal/requests/1001')->getContent())->not->toContain('history')->not->toContain('placed');
});

it('cannot be changed: no address and no record lets a step be edited or removed', function () {
    $step = ServiceEvent::query()->firstOrFail();
    expect(fn () => $step->update(['kind' => 'other']))->toThrow(LogicException::class)
        ->and(fn () => $step->delete())->toThrow(LogicException::class)
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($r): bool => str_contains($r->uri(), 'service-desk') && str_contains($r->uri(), 'history'))->all())->toBe([]);
});

it('says in the audit log that a message arrived, never what stood in it', function () {
    $this->actingAs($this->lena)->post('/portal/requests/1001/messages', ['body' => 'The code of the door is 4711-X'])->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'servicedesk.message_arrived')->exists())->toBeTrue()
        ->and((string) json_encode(AuditEntry::query()->get()))->not->toContain('4711-X')->not->toContain('It hums and stops.');
});

it('moves the public status with the task, and says so in the words of the settings', function () {
    $issue = Issue::query()->findOrFail($this->item->issue_id);
    $this->actingAs($this->selma)->post("/tasks/{$issue->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('in_work');

    $page = $this->actingAs($this->amra)->get('/service-desk/settings')->assertOk()->inertiaProps('settings.workflows');
    $workflow = collect($page)->firstWhere('id', app(Tasks::class)->facts([$issue->id])[$issue->id]['workflow_id']);
    $this->put('/service-desk/settings/statuses', ['statuses' => collect($workflow['statuses'])->map(fn (array $s): array => ['workflow_id' => $workflow['id'], 'status' => $s['key'], 'public_status' => $s['key'] === 'doing' ? 'waiting' : $s['public_status']])->all()])->assertSessionHasNoErrors();
    $this->actingAs($this->selma)->post("/tasks/{$issue->id}/move", ['status' => 'todo']);
    $this->post("/tasks/{$issue->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('waiting');
});

it('keeps the request when its task is deleted, and finds the task again when it comes back', function () {
    $issues = app(Issues::class);
    $issue = Issue::query()->findOrFail($this->item->issue_id);
    $this->actingAs($this->amra);
    $issues->delete($issue->id, $this->amra);
    expect($this->item->refresh()->unplaced())->toBeTrue();
    $this->actingAs($this->lena)->get('/portal/requests/1001')->assertOk();
    $this->actingAs($this->amra)->post("/tasks/{$issue->id}/restore")->assertSessionHasNoErrors();
    expect($this->item->refresh()->unplaced())->toBeFalse();
});

it('tells the assignee that the customer wrote', function () {
    deskRealNotices();
    $this->actingAs($this->amra)->patch("/tasks/{$this->item->issue_id}", ['assignee_id' => $this->selma->id])->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->post('/portal/requests/1001/messages', ['body' => 'It is room 2'])->assertSessionHasNoErrors();
    expect(AppNotification::query()->where('user_id', $this->selma->id)->where('type', 'servicedesk.answered')->count())->toBe(1);
});
