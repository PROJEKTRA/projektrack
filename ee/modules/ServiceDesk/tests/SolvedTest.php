<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\Robot;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueType;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\WorkflowDefinition;
use Modules\Workflow\Domain\WorkflowVersion;

require_once __DIR__.'/desk.php';

/* A customer says that a request is solved, or not solved (S-1996). Times are those of Sarajevo. */

beforeEach(function () {
    $this->travelTo('2027-01-04 07:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->selma, $this->amra);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->kind = deskKind('Fault');
    deskTargets(deskHours());
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
    ($this->at)('2027-01-11 08:00');
    $this->item = deskAsk($this->lena, 'Printer does not print', ['request_type_id' => $this->kind->id]);
    $this->actingAs($this->selma)->post("/service-desk/requests/{$this->item->id}/take")->assertSessionHasNoErrors();
    $this->solved = fn () => $this->actingAs($this->lena)->post("/portal/requests/{$this->item->number}/solved");
    $this->again = fn (string $text = 'Since this morning again', ?string $key = null) => $this->actingAs($this->lena)->post("/portal/requests/{$this->item->number}/again", ['body' => $text, 'key' => $key]);
});

function solvedClock(ServiceRequest $request): array
{
    return collect(app(Clocks::class)->of($request->refresh())['clocks'])->firstWhere('kind', 'solve');
}

function solvedTold(string $kind): int
{
    return Notification::sent(test()->selma, StaffNotice::class, fn (StaffNotice $n): bool => $n->message() === "servicedesk:notice.{$kind}")->count();
}

it('closes the request when the customer says it is solved, tells the assignee and stops the clock', function () {
    ($this->at)('2027-01-11 09:30');
    ($this->solved)()->assertSessionHasNoErrors()->assertRedirect("/portal/requests/{$this->item->number}");
    $this->item->refresh();

    expect($this->item->public_status)->toBe('solved')->and($this->item->solved_at)->not->toBeNull()
        ->and(Issue::query()->findOrFail($this->item->issue_id))->status_category->toBe('done')->assignee_id->toBe($this->selma->id)
        ->and(solvedClock($this->item))->toMatchArray(['state' => 'ended', 'used_minutes' => 90])
        ->and(solvedTold('said_solved'))->toBe(1)
        // Who says so needs no mail about it.
        ->and(ServiceMail::query()->where('kind', 'solved')->count())->toBe(0);
    // Twice is once.
    ($this->solved)()->assertSessionHasNoErrors();
    expect(solvedTold('said_solved'))->toBe(1);
    $this->actingAs($this->selma)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.history', fn ($all): bool => collect($all)->contains(fn ($e): bool => $e['kind'] === 'said_solved' && $e['by'] === 'Lena Synthetic')));
});

it('opens it again with the same assignee, and the clock goes on where it stood', function () {
    ($this->at)('2027-01-11 11:20');
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    ($this->at)('2027-01-14 08:00');
    ($this->again)(key: 'one')->assertSessionHasNoErrors();
    // The same form over a slow line.
    ($this->again)(key: 'one')->assertSessionHasNoErrors();

    $issue = Issue::query()->findOrFail($this->item->issue_id);
    expect($this->item->refresh()->public_status)->not->toBe('solved')->and($this->item->solved_at)->toBeNull()
        ->and($issue->status_category)->not->toBe('done')->and($issue->assignee_id)->toBe($this->selma->id)
        ->and(solvedClock($this->item))->toMatchArray(['state' => 'running', 'used_minutes' => 200, 'left_minutes' => 280])
        ->and(ServiceMessage::query()->where('body', 'Since this morning again')->where('side', 'customer')->count())->toBe(1)
        ->and(solvedTold('said_again'))->toBe(1);
    ($this->again)('')->assertSessionHasErrors('body');
});

it('offers a new request after the days are over, and the new one names the old one for staff', function () {
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    $page = fn () => $this->actingAs($this->lena)->get("/portal/requests/{$this->item->number}");
    ($this->at)('2027-01-25 07:59');
    $page()->assertInertia(fn (AssertableInertia $p) => $p->where('request.can', ['solved' => false, 'again' => true, 'new' => false]));
    ($this->at)('2027-01-26 08:00');
    $page()->assertInertia(fn (AssertableInertia $p) => $p->where('request.can', ['solved' => false, 'again' => false, 'new' => true]));
    ($this->again)()->assertSessionHasErrors('body');
    expect($this->item->refresh()->public_status)->toBe('solved');

    $this->get("/portal/new?about={$this->item->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('about.number', $this->item->number)->where('about.subject', 'Printer does not print'));
    $new = deskAsk($this->lena, 'It hums again', ['request_type_id' => $this->kind->id, 'about' => $this->item->number]);
    expect($new->follows_id)->toBe($this->item->id);
    $this->actingAs($this->selma)->get("/service-desk/requests/{$new->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.follows', ['id' => $this->item->id, 'number' => $this->item->label()]));
});

it('takes the number of days the company sets, also none', function () {
    $save = fn (int $days) => $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => 'team', 'welcome' => [], 'two_factor' => false, 'reopen_days' => $days]);
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done']);
    $save(0)->assertSessionHasNoErrors();
    ($this->again)()->assertSessionHasErrors('body');
    $save(400)->assertSessionHasErrors('reopen_days');
    $save(30)->assertSessionHasNoErrors();
    ($this->at)('2027-02-05 08:00');
    ($this->again)()->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->not->toBe('solved');
});

it('waits for the assignee where the workflow asks for something, with a note and a clock that stands still', function () {
    // Closing asks for a comment, such as the cause.
    $definition = WorkflowDefinition::query()->findOrFail(Issue::query()->findOrFail($this->item->issue_id)->workflow_id);
    $current = WorkflowVersion::query()->findOrFail($definition->current_version_id);
    $content = $current->content;
    $content['transitions'] = array_map(fn (array $step): array => $step['to'] === 'done' ? [...$step, 'require' => ['comment']] : $step, $content['transitions']);
    app(Definitions::class)->publish($definition->id, $definition->name, $content, [], $current->version_no, $this->amra);
    app()->forgetScopedInstances();
    ($this->at)('2027-01-11 09:30');
    ($this->solved)()->assertSessionHasNoErrors();

    expect($this->item->refresh()->public_status)->not->toBe('solved')->and($this->item->said_solved_at)->not->toBeNull()
        ->and(solvedClock($this->item))->toMatchArray(['state' => 'paused', 'used_minutes' => 90])
        ->and(solvedTold('said_solved'))->toBe(1);
    $this->actingAs($this->selma)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.said_solved_at', '2027-01-11T08:30:00+00:00'));

    // Not solved after all: the time goes on.
    ($this->at)('2027-01-11 10:00');
    ($this->again)('It is back')->assertSessionHasNoErrors();
    expect(solvedClock($this->item))->toMatchArray(['state' => 'running', 'used_minutes' => 90])->and($this->item->refresh()->said_solved_at)->toBeNull();
});

it('opens and closes a request whose workflow has no way back from done', function () {
    $definition = WorkflowDefinition::query()->findOrFail(Issue::query()->findOrFail($this->item->issue_id)->workflow_id);
    $current = WorkflowVersion::query()->findOrFail($definition->current_version_id);
    $content = $current->content;
    // Every step says where it starts, and none starts at done.
    $open = array_values(array_diff(array_column($content['statuses'], 'key'), ['done']));
    $content['transitions'] = array_map(fn (array $step): array => [...$step, 'from' => array_values(array_diff($step['from'] === [] ? $open : $step['from'], ['done'])) ?: $open], $content['transitions']);
    app(Definitions::class)->publish($definition->id, $definition->name, $content, [], $current->version_no, $this->amra);
    app()->forgetScopedInstances();
    ($this->solved)()->assertSessionHasNoErrors();
    ($this->again)()->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('received')->and(Issue::query()->findOrFail($this->item->issue_id)->status_category)->toBe('done')
        ->and(solvedClock($this->item)['state'])->toBe('running');
    ($this->solved)()->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('solved')->and($this->item->said_solved_at)->toBeNull()->and(solvedClock($this->item)['state'])->toBe('ended');
});

it('closes a request that waits for a project, and opens it again', function () {
    deskPlace($this->demo, null);
    $free = deskAsk($this->lena, 'A question', ['request_type_id' => $this->kind->id]);
    $this->actingAs($this->lena)->post("/portal/requests/{$free->number}/solved")->assertSessionHasNoErrors();
    expect($free->refresh()->public_status)->toBe('solved');
    $this->post("/portal/requests/{$free->number}/again", ['body' => 'No, wait'])->assertSessionHasNoErrors();
    expect($free->refresh()->public_status)->toBe('received')->and($free->solved_at)->toBeNull();
});

it('keeps a message after closing and stays closed', function () {
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done']);
    $this->actingAs($this->lena)->post("/portal/requests/{$this->item->number}/messages", ['body' => 'Thank you'])->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('solved')->and(ServiceMessage::query()->where('body', 'Thank you')->exists())->toBeTrue()->and(solvedClock($this->item)['state'])->toBe('ended');
    $this->actingAs($this->selma)->get("/service-desk/requests/{$this->item->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.steps', fn ($steps): bool => collect($steps)->isNotEmpty()));
});

it('lets nobody close, open or name a request of somebody else', function () {
    $mia = deskPerson(deskContact($this->demo, 'Mia'));
    $this->actingAs($mia)->post("/portal/requests/{$this->item->number}/solved")->assertNotFound();
    $this->post("/portal/requests/{$this->item->number}/again", ['body' => 'x'])->assertNotFound();
    $this->get("/portal/new?about={$this->item->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('about', null));
    $this->post('/portal/requests', ['subject' => 'Mine', 'body' => 'x', 'request_type_id' => $this->kind->id, 'about' => $this->item->number])->assertSessionHasErrors('about');
    expect($this->item->refresh()->public_status)->not->toBe('solved')
        // The account that writes for customers never gets a task.
        ->and(Issue::query()->where('assignee_id', app(Robot::class)->account()->id)->exists())->toBeFalse();
});

it('keeps the assignee where a step gives the task to its reporter, who is the account that writes for customers', function () {
    $definition = WorkflowDefinition::query()->findOrFail(Issue::query()->findOrFail($this->item->issue_id)->workflow_id);
    $current = WorkflowVersion::query()->findOrFail($definition->current_version_id);
    $content = $current->content;
    $content['transitions'] = array_map(fn (array $step): array => [...$step, 'assign' => 'reporter'], $content['transitions']);
    app(Definitions::class)->publish($definition->id, $definition->name, $content, [], $current->version_no, $this->amra);
    app()->forgetScopedInstances();
    // By staff and by the customer.
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    expect(Issue::query()->findOrFail($this->item->issue_id)->assignee_id)->toBe($this->selma->id);
    ($this->again)()->assertSessionHasNoErrors();
    expect(Issue::query()->findOrFail($this->item->issue_id)->assignee_id)->toBe($this->selma->id);
});

it('stays solved when it gets its project later, with a task that is done, and counts until it was closed', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', null);
    deskTargets(ServiceHours::query()->sole(), ['high' => ['reply' => 60, 'solve' => 480]], 'contract', $contract->id);
    deskPlace($this->demo, null);
    $place = fn (ServiceRequest $r) => $this->actingAs($this->amra)->post("/service-desk/requests/{$r->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 08:00');
    [$closed, $back] = [deskAsk($this->lena, 'Closed', ['request_type_id' => $this->kind->id]), deskAsk($this->lena, 'Back', ['request_type_id' => $this->kind->id])];
    ($this->at)('2027-01-11 09:00');
    foreach ([$closed, $back] as $r) {
        $this->actingAs($this->lena)->post("/portal/requests/{$r->number}/solved")->assertSessionHasNoErrors();
    }
    ($this->at)('2027-01-12 09:00');
    $this->actingAs($this->lena)->post("/portal/requests/{$back->number}/again", ['body' => 'Not yet'])->assertSessionHasNoErrors();
    ($this->at)('2027-01-12 10:00');
    $place($back);
    expect($back->refresh()->public_status)->toBe('received')->and(solvedClock($back))->toMatchArray(['state' => 'running', 'used_minutes' => 120, 'missed_at' => null]);

    ($this->at)('2027-01-13 08:00');
    $place($closed);
    expect($closed->refresh()->public_status)->toBe('solved')->and($closed->solved_at?->toIso8601String())->toBe('2027-01-11T08:00:00+00:00')
        ->and(Issue::query()->findOrFail($closed->issue_id)->status_category)->toBe('done')
        ->and($closed->agreement['number'])->toBe('V-2027-01')->and(solvedClock($closed))->toMatchArray(['state' => 'ended', 'used_minutes' => 60, 'missed_at' => null]);
});

it('is open again when another type takes its task out of done, and its time goes on', function () {
    $this->actingAs($this->amra)->post('/workflows', ['name' => 'Second look', 'template' => 'simple'])->assertRedirect();
    $definition = WorkflowDefinition::query()->where('name', 'Second look')->sole();
    $current = WorkflowVersion::query()->findOrFail($definition->current_version_id);
    $content = $current->content;
    $content['transitions'] = array_map(fn (array $step): array => $step['to'] === 'done' ? [...$step, 'other' => true] : $step, $content['transitions']);
    app(Definitions::class)->publish($definition->id, $definition->name, $content, [], $current->version_no, $this->amra);
    $other = IssueType::query()->where('standard', 'story')->sole();
    $other->update(['workflow_id' => $definition->id]);
    app()->forgetScopedInstances();
    ($this->at)('2027-01-11 11:20');
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 12:00');
    $this->actingAs($this->amra)->patch("/tasks/{$this->item->issue_id}", ['issue_type_id' => $other->id])->assertSessionHasNoErrors();
    expect(Issue::query()->findOrFail($this->item->issue_id)->status)->toBe('todo')->and($this->item->refresh()->public_status)->toBe('received')->and($this->item->solved_at)->toBeNull()
        ->and(solvedClock($this->item))->toMatchArray(['state' => 'running', 'used_minutes' => 200]);
});

it('stays closed when staff write once more, also when they say that they wait for an answer', function () {
    ($this->at)('2027-01-11 11:20');
    $this->actingAs($this->selma)->post("/tasks/{$this->item->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    ($this->at)('2027-01-13 08:00');
    deskReply($this->selma, $this->item, 'All well now?', true)->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->post("/portal/requests/{$this->item->number}/messages", ['body' => 'Thank you'])->assertSessionHasNoErrors();
    expect($this->item->refresh()->public_status)->toBe('solved')->and(solvedClock($this->item))->toMatchArray(['state' => 'ended', 'used_minutes' => 200]);
});
