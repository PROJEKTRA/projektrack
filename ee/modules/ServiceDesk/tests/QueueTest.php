<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\Queues;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Contracts\Tasks;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';

/* S-1897: staff work through requests in queues. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->emir = deskUser('service_agent', 'Emir Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->muster = deskCustomer('Muster GmbH');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->selma, $this->emir);
    [$this->other] = deskProject($this->muster, 'Support Muster', $this->selma);
    deskPlace($this->demo, $this->project->id);
    deskPlace($this->muster, $this->other->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->tarik = deskPerson(deskContact($this->muster, 'Tarik'));
    $this->ask = function (User $who, string $subject): ServiceRequest {
        $this->travel(1)->minutes();

        return deskAsk($who, $subject);
    };
    /** Numbers of a queue as somebody sees it, in its order. */
    $this->in = function (User $who, string $queue): array {
        app()->forgetScopedInstances();

        return array_column($this->actingAs($who)->get("/service-desk?queue={$queue}")->assertOk()->inertiaProps('requests.rows'), 'number');
    };
    $this->count = fn (User $who, string $queue): ?int => collect($this->actingAs($who)->get('/service-desk')->assertOk()->inertiaProps('queues'))->firstWhere('key', $queue)['count'] ?? null;
    $this->own = function (array $filter, string $order = 'oldest', string $name = 'Demo, urgent'): ServiceQueue {
        $this->actingAs($this->amra)->post('/service-desk/queues', ['name' => $name, 'filter' => $filter, 'sort' => $order])->assertSessionHasNoErrors();

        return ServiceQueue::query()->orderByDesc('id')->firstOrFail();
    };
});

it('takes the first of five new requests, which then stands with the own ones', function () {
    foreach (range(1, 5) as $n) {
        ($this->ask)($this->lena, "Fault {$n}");
    }
    expect(($this->in)($this->selma, 'new'))->toBe(['R-1001', 'R-1002', 'R-1003', 'R-1004', 'R-1005']);
    $first = ServiceRequest::query()->where('number', 1001)->sole();
    $this->post("/service-desk/requests/{$first->id}/take")->assertSessionHasNoErrors();

    expect(Issue::query()->findOrFail($first->issue_id)->assignee_id)->toBe($this->selma->id)
        ->and(($this->in)($this->selma, 'mine'))->toBe(['R-1001'])
        ->and(($this->count)($this->selma, 'new'))->toBe(4)
        ->and(($this->count)($this->emir, 'mine'))->toBe(0);
});

it('gives a request to one of two who take it, and tells the other who has it', function () {
    $request = ($this->ask)($this->lena, 'Fault');
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take")->assertSessionHasNoErrors();
    $this->actingAs($this->emir)->post("/service-desk/requests/{$request->id}/take")->assertSessionHasErrors(['take' => __('servicedesk:errors.taken', ['name' => 'Selma Service'])]);
    // Again by who has it: nothing to say.
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take")->assertSessionHasNoErrors();

    expect(Issue::query()->findOrFail($request->issue_id)->assignee_id)->toBe($this->selma->id)
        ->and(app(Tasks::class)->take((string) $request->issue_id, $this->emir))->toBe($this->selma->id);
});

it('holds in an own queue exactly the open requests of its filter, never one of another customer', function () {
    $urgent = deskKind('Fault', [], ['priority' => 'highest']);
    $calm = deskKind('Question', [], ['priority' => 'low']);
    $as = fn (User $who, string $subject, string $kind): ServiceRequest => deskAsk($who, $subject, ['request_type_id' => $kind]);
    $first = $as($this->lena, 'One', $urgent->id);
    $as($this->lena, 'Two', $calm->id);
    $as($this->tarik, 'Three', $urgent->id);
    $raised = $as($this->lena, 'Four', $calm->id);
    $solved = $as($this->lena, 'Five', $urgent->id);
    $this->actingAs($this->selma)->patch("/tasks/{$raised->issue_id}", ['priority' => 'high'])->assertSessionHasNoErrors();
    foreach (['doing', 'done'] as $step) {
        $this->post("/tasks/{$solved->issue_id}/move", ['status' => $step])->assertSessionHasNoErrors();
    }
    $queue = ($this->own)(['company_id' => $this->demo, 'priority' => 'highest,high', 'status' => 'received,in_work,waiting']);

    expect(($this->in)($this->selma, $queue->id))->toBe([$first->label(), $raised->label()])
        ->and(($this->count)($this->selma, $queue->id))->toBe(2);
});

it('counts and lists only requests of projects the person sees', function () {
    // A service agent sees every project; Emir only that of Demo.
    $this->emir = deskOnly('Emir Elsewhere', 'servicedesk.view_queues', 'servicedesk.agent');
    deskJoin($this->emir, $this->project);
    foreach ([$this->lena, $this->lena, $this->lena, $this->tarik, $this->tarik] as $n => $who) {
        ($this->ask)($who, "Fault {$n}");
    }
    expect(($this->count)($this->emir, 'new'))->toBe(3)
        ->and(($this->in)($this->emir, 'new'))->toHaveCount(3)
        ->and(($this->count)($this->selma, 'new'))->toBe(5);
});

it('says on the first day that there is nothing yet and leads to the settings those who may set them', function () {
    $this->actingAs($this->amra)->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('first', true)->where('may.settings', true)->where('queue', 'new'));
    $this->actingAs($this->selma)->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('first', true)->where('may.settings', false)->where('may.queues', false)->where('choices', null));
    ($this->ask)($this->lena, 'Fault');
    $this->actingAs($this->selma)->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('first', false));
});

it('keeps the page from who has no right, and what waits for a project from who does not work on requests', function () {
    $this->actingAs(deskUser('employee', 'Mia Member'))->get('/service-desk')->assertForbidden();
    $reader = deskOnly('Tarik Reader', 'servicedesk.view_queues');
    deskJoin($reader, $this->project);
    $request = ($this->ask)($this->lena, 'Fault');
    $this->actingAs($reader)->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('queues', fn ($queues): bool => ! collect($queues)->pluck('key')->contains('unplaced')));
    $this->get('/service-desk?queue=unplaced')->assertForbidden();
    $this->get('/service-desk?queue=nothing')->assertNotFound();
    $this->post("/service-desk/requests/{$request->id}/take")->assertForbidden();
    $this->post('/service-desk/queues', ['name' => 'Mine', 'filter' => [], 'sort' => 'oldest'])->assertForbidden();
});

it('puts what waits for the customer into its own queue until the customer answers', function () {
    $request = ($this->ask)($this->lena, 'Fault');
    deskReply($this->selma, $request, 'Which printer?', true)->assertSessionHasNoErrors();
    expect(($this->in)($this->selma, 'waiting'))->toBe(['R-1001'])->and(($this->in)($this->selma, 'new'))->toBe([]);

    $this->actingAs($this->lena)->post('/portal/requests/1001/messages', ['body' => 'Room 2'])->assertSessionHasNoErrors();
    expect(($this->in)($this->selma, 'waiting'))->toBe([])->and(($this->in)($this->selma, 'new'))->toBe(['R-1001']);
});

it('orders a queue by age or by priority, and what has no task yet comes first', function () {
    $low = deskKind('Question', [], ['priority' => 'low']);
    $high = deskKind('Fault', [], ['priority' => 'high']);
    foreach ([$low, $high, $low] as $kind) {
        $this->travel(1)->minutes();
        deskAsk($this->lena, 'x', ['request_type_id' => $kind->id]);
    }
    deskPlace($this->demo, null);
    $this->travel(1)->minutes();
    deskAsk($this->lena, 'Waits', ['request_type_id' => $low->id]);
    $status = ['status' => 'received,in_work,waiting'];

    expect(($this->in)($this->selma, ($this->own)($status, 'priority', 'By priority')->id))->toBe(['R-1004', 'R-1002', 'R-1001', 'R-1003'])
        ->and(($this->in)($this->selma, ($this->own)($status, 'newest', 'Newest')->id))->toBe(['R-1004', 'R-1003', 'R-1002', 'R-1001'])
        // An own queue for a priority also holds what waits for a project, by the priority of its kind.
        ->and(($this->in)($this->selma, ($this->own)([...$status, 'priority' => 'low'], 'oldest', 'Low')->id))->toBe(['R-1001', 'R-1003', 'R-1004'])
        ->and(($this->in)($this->selma, 'unplaced'))->toBe(['R-1004']);
});

it('leads from one request of a queue to the next without going back, also when it has left the queue', function () {
    $items = array_map(fn (int $n): ServiceRequest => ($this->ask)($this->lena, "Fault {$n}"), [1, 2, 3]);
    $at = fn (ServiceRequest $r): array => $this->actingAs($this->selma)->get("/service-desk/requests/{$r->id}?queue=new")->assertOk()->inertiaProps('queue');

    expect($at($items[1]))->toMatchArray(['key' => 'new', 'previous' => $items[0]->id, 'next' => $items[2]->id, 'position' => 2, 'total' => 3])
        ->and($at($items[0])['previous'])->toBeNull()
        ->and($at($items[2])['next'])->toBeNull();
    $this->post("/service-desk/requests/{$items[1]->id}/take")->assertSessionHasNoErrors();
    expect($at($items[1]))->toMatchArray(['previous' => $items[0]->id, 'next' => $items[2]->id, 'position' => null, 'total' => 2]);

    $this->get("/service-desk/requests/{$items[0]->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('queue', null));
    $this->get("/service-desk/requests/{$items[0]->id}?queue=nothing")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('queue', null));
});

it('offers on the page of a request the steps of its task that ask for nothing more', function () {
    $request = ($this->ask)($this->lena, 'Fault');
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.may.take', true)->where('request.steps', fn ($steps): bool => collect($steps)->isNotEmpty()));
    $reader = deskOnly('Tarik Reader', 'servicedesk.view_queues');
    deskJoin($reader, $this->project);
    $this->actingAs($reader)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.may.take', false));
});

it('changes and removes an own queue, and refuses what is no filter', function () {
    $queue = ($this->own)(['company_id' => $this->demo]);
    $this->put("/service-desk/queues/{$queue->id}", ['name' => 'All of Demo', 'filter' => ['company_id' => $this->demo, 'other' => 'x'], 'sort' => 'newest'])->assertSessionHasNoErrors();
    expect($queue->refresh()->name)->toBe('All of Demo')->and($queue->filter)->toEqual(['company_id' => $this->demo])->and($queue->sort)->toBe('newest');

    foreach ([['company_id' => 'nobody'], ['priority' => 'high,soon'], ['status' => 'late'], ['project_id' => 'x'], ['assignee' => 'x'], ['request_type_id' => 'x']] as $filter) {
        $this->put("/service-desk/queues/{$queue->id}", ['name' => 'x', 'filter' => $filter, 'sort' => 'oldest'])->assertSessionHasErrors('filter.'.array_key_first($filter));
    }
    $this->post('/service-desk/queues', ['name' => 'All of Demo', 'filter' => [], 'sort' => 'oldest'])->assertSessionHasErrors('name');
    $this->delete("/service-desk/queues/{$queue->id}")->assertSessionHasNoErrors();
    expect(ServiceQueue::query()->count())->toBe(0);
});

it('stops at thirty own queues, as every page counts them all', function () {
    foreach (range(1, 30) as $n) {
        app(Queues::class)->save(null, "Queue {$n}", [], 'oldest', $this->amra);
    }
    expect(fn () => app(Queues::class)->save(null, 'One more', [], 'oldest', $this->amra))->toThrow(ValidationException::class);
});
