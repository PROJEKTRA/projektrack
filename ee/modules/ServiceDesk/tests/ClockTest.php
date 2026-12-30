<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Automation\Happened;
use App\Models\ProjectRole;
use App\Models\User;
use App\Modules\TenantModules;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\CompanyDay;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\History;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceEvent;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Modules\ServiceDesk\Domain\TargetSet;
use Modules\Work\Contracts\Tasks;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';

/*
 * The clocks of a request: pause, warning and miss (S-1900). Service from Monday to Friday, 08:00 to 16:00 in Sarajevo;
 * for "high" a reply within 60 and a solution within 480 minutes. All times are those of Sarajevo.
 */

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
    $this->hours = deskHours();
    $this->set = deskTargets($this->hours);
    // Days go by: everybody signs in anew.
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
    $this->ask = function (string $at): ServiceRequest {
        ($this->at)($at);

        return deskAsk($this->lena, 'Printer does not print', ['request_type_id' => $this->kind->id]);
    };
    $this->take = fn (ServiceRequest $r) => $this->actingAs($this->selma)->post("/service-desk/requests/{$r->id}/take")->assertSessionHasNoErrors();
    $this->move = fn (ServiceRequest $r, string $to) => $this->actingAs($this->selma)->post("/tasks/{$r->issue_id}/move", ['status' => $to])->assertSessionHasNoErrors();
    $this->scan = function (string $at): void {
        ($this->at)($at);
        $this->artisan('projektrack:servicedesk:clocks')->assertSuccessful();
    };
});

function clockOf(ServiceRequest $request, string $kind): ServiceClock
{
    return ServiceClock::query()->where('service_request_id', $request->id)->where('kind', $kind)->sole();
}

/** @return array<string, mixed> as staff read it now */
function clockSeen(ServiceRequest $request, string $kind): array
{
    return collect(app(Clocks::class)->of($request->refresh())['clocks'])->firstWhere('kind', $kind);
}

/** The workflow the tasks of requests follow. */
function deskIssueWorkflow(): string
{
    return app(Tasks::class)->workflows()[0]['id'];
}

function clockTold(User $person, string $kind): int
{
    return Notification::sent($person, StaffNotice::class, fn (StaffNotice $n): bool => $n->message() === "servicedesk:notice.{$kind}")->count();
}

it('meets the first reply with a public reply, not with a note before it', function () {
    $request = ($this->ask)('2027-01-08 15:30');
    ($this->at)('2027-01-11 08:10');
    $this->actingAs($this->selma)->post("/tasks/{$request->issue_id}/comments", ['body' => 'I look at it'])->assertSessionHasNoErrors();
    expect(clockSeen($request, 'reply'))->toMatchArray(['state' => 'running', 'used_minutes' => 40, 'left_minutes' => 20]);
    ($this->at)('2027-01-11 08:20');
    deskReply($this->selma, $request, 'We come at ten.')->assertSessionHasNoErrors();

    expect(clockSeen($request, 'reply'))->toMatchArray(['state' => 'ended', 'used_minutes' => 50, 'missed_at' => null])
        ->and(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 50, 'left_minutes' => 430]);
    // A second reply changes nothing.
    ($this->at)('2027-01-11 09:00');
    deskReply($this->selma, $request, 'On our way.')->assertSessionHasNoErrors();
    expect(clockSeen($request, 'reply')['used_minutes'])->toBe(50);
});

it('meets a target in its last minute, and misses it in the next', function () {
    $met = ($this->ask)('2027-01-08 09:00');
    ($this->at)('2027-01-08 10:00:59');
    deskReply($this->selma, $met, 'Just in time.');
    $late = ($this->ask)('2027-01-08 11:00');
    ($this->at)('2027-01-08 12:01');
    deskReply($this->selma, $late, 'Sorry.');

    expect(clockSeen($met, 'reply')['missed_at'])->toBeNull()
        ->and(clockSeen($late, 'reply'))->toMatchArray(['state' => 'ended', 'used_minutes' => 61, 'missed_at' => '2027-01-08T11:00:00+00:00']);
});

it('stands still while it waits for the customer: 330 minutes are left, due on Tuesday at 14:30', function () {
    $request = ($this->ask)('2027-01-08 15:30');
    ($this->at)('2027-01-11 10:00');
    deskReply($this->selma, $request, 'Which printer is it?', true)->assertSessionHasNoErrors();
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'paused', 'used_minutes' => 150, 'left_minutes' => 330, 'due_at' => null]);

    ($this->at)('2027-01-12 09:00');
    expect(clockSeen($request, 'solve')['used_minutes'])->toBe(150);
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'The one in room 2.'])->assertSessionHasNoErrors();
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'left_minutes' => 330])
        ->and(deskDue($request, 'solve'))->toBe('2027-01-12 14:30');
});

it('counts through several pauses, one of them over a weekend', function () {
    $request = ($this->ask)('2027-01-07 08:00');
    foreach ([['2027-01-07 09:00', '2027-01-07 11:00'], ['2027-01-08 15:00', '2027-01-11 09:30'], ['2027-01-11 10:00', '2027-01-11 10:00:40']] as [$stop, $go]) {
        ($this->at)($stop);
        deskReply($this->selma, $request, 'And now?', true)->assertSessionHasNoErrors();
        ($this->at)($go);
        $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Yes.'])->assertSessionHasNoErrors();
    }
    // Used: 60 + 300 (Thursday) + 420 (Friday) is more than there was: missed on Friday, before the second pause.
    expect(clockSeen($request, 'solve')['missed_at'])->toBe(deskAt('2027-01-08 10:00')->toIso8601String())
        ->and(clockOf($request, 'solve')->used_minutes)->toBe(60 + 300 + 420 + 30);
});

it('stands still in a status that is marked so, and customers read their usual word', function () {
    $status = fn (bool $pauses): array => ['statuses' => [['workflow_id' => Issue::query()->firstOrFail()->workflow_id, 'status' => 'doing', 'public_status' => 'in_work', 'pauses' => $pauses]]];
    $request = ($this->ask)('2027-01-11 08:00');
    $this->actingAs($this->amra)->put('/service-desk/settings/statuses', $status(true))->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 09:00');
    ($this->move)($request, 'doing');
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'paused', 'used_minutes' => 60])->and($request->refresh()->public_status)->toBe('in_work');
    // Unlike waiting for the customer, a message of theirs does not end it.
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'And?'])->assertSessionHasNoErrors();
    expect(clockSeen($request, 'solve')['state'])->toBe('paused');

    ($this->at)('2027-01-11 12:00');
    ($this->move)($request, 'todo');
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'left_minutes' => 420]);
    $this->actingAs($this->amra)->get('/service-desk/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('settings.workflows.0.statuses', fn ($all): bool => collect($all)->firstWhere('key', 'doing')['pauses'] === true && collect($all)->firstWhere('key', 'todo')['pauses'] === false));
});

it('warns the assignee once at 75 percent, and not again after a pause', function () {
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->take)($request);
    deskReply($this->selma, $request, 'We look at it.');
    ($this->scan)('2027-01-11 13:59');
    expect(clockTold($this->selma, 'target_solve_warning'))->toBe(0);
    // 360 of 480 minutes; two workers at the same time tell it once.
    ($this->scan)('2027-01-11 14:00');
    ($this->scan)('2027-01-11 14:00');
    expect(clockTold($this->selma, 'target_solve_warning'))->toBe(1);

    ($this->at)('2027-01-11 14:30');
    deskReply($this->selma, $request, 'Which one?', true);
    ($this->at)('2027-01-12 09:00');
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Room 2.']);
    ($this->scan)('2027-01-12 09:05');
    expect(clockTold($this->selma, 'target_solve_warning'))->toBe(1)->and(clockTold($this->selma, 'target_solve_missed'))->toBe(0);
});

it('counts as missed when the time runs out, tells it once, and solving it later does not make it met', function () {
    Event::fake([Happened::class]);
    $request = ($this->ask)('2027-01-11 08:00');
    Issue::query()->whereKey($request->issue_id)->update(['assignee_id' => $this->selma->id]);
    ($this->scan)('2027-01-11 09:00');
    expect(clockSeen($request, 'reply')['missed_at'])->toBeNull();
    ($this->scan)('2027-01-11 09:01');
    ($this->scan)('2027-01-11 09:02');

    expect(clockSeen($request, 'reply')['missed_at'])->toBe('2027-01-11T08:00:00+00:00')
        ->and(clockTold($this->selma, 'target_reply_missed'))->toBe(1);
    // Rules hear of the warning and of the miss, each once.
    foreach (['servicedesk.target_warning', 'servicedesk.target_missed'] as $trigger) {
        expect(Event::dispatched(Happened::class, fn (Happened $e): bool => $e->trigger === $trigger && $e->itemId === $request->issue_id && $e->projectId === $this->project->id && $e->facts['target'] === 'reply'))->toHaveCount(1);
    }

    deskReply($this->selma, $request, 'Sorry for the wait.');
    expect(clockSeen($request, 'reply'))->toMatchArray(['state' => 'ended', 'missed_at' => '2027-01-11T08:00:00+00:00']);
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.clocks.clocks.0.missed_at', '2027-01-11T08:00:00+00:00'));
});

it('counts as missed when the target ended, not when the scheduler came back', function () {
    $request = ($this->ask)('2027-01-11 09:00');
    ($this->scan)('2027-01-11 11:00');
    expect(clockSeen($request, 'reply')['missed_at'])->toBe(deskAt('2027-01-11 10:00')->toIso8601String());
});

it('tells only the miss when the scheduler was off for days and both passed', function () {
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->take)($request);
    ($this->scan)('2027-01-14 08:00');
    expect(clockTold($this->selma, 'target_solve_missed'))->toBe(1)->and(clockTold($this->selma, 'target_solve_warning'))->toBe(0)
        ->and(clockSeen($request, 'solve')['missed_at'])->toBe(deskAt('2027-01-11 16:00')->toIso8601String());
});

it('goes on where it stopped when a request is opened again', function () {
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 11:20');
    ($this->move)($request, 'done');
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'ended', 'used_minutes' => 200])
        // Solved without a word: the first reply is no longer waited for.
        ->and(clockSeen($request, 'reply')['state'])->toBe('ended');
    ($this->at)('2027-01-13 08:00');
    ($this->move)($request, 'todo');
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 200, 'left_minutes' => 280])
        ->and(deskDue($request, 'solve'))->toBe('2027-01-13 12:40')->and(clockSeen($request, 'reply')['state'])->toBe('ended');
});

it('counts by the new priority from the minutes used so far', function () {
    $this->actingAs($this->amra)->put("/service-desk/settings/targets/{$this->set->id}", deskTargetsInput($this->hours, ['high' => ['reply' => 60, 'solve' => 480], 'low' => ['reply' => 240, 'solve' => 4800], 'highest' => ['reply' => 30, 'solve' => 120]]))->assertSessionHasNoErrors();
    $request = ($this->ask)('2027-01-11 08:00');
    $to = fn (string $priority) => $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['priority' => $priority])->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 08:40');
    $to('low');
    expect(deskDue($request, 'reply'))->toBe('2027-01-11 12:00')->and(deskDue($request, 'solve'))->toBe('2027-01-22 16:00');
    // A priority without a target has none, and the minutes are kept.
    $to('normal');
    expect(clockSeen($request, 'reply'))->toMatchArray(['target_minutes' => null, 'due_at' => null]);

    // Less time than was used already: missed from the change on, never before it.
    ($this->at)('2027-01-11 10:30');
    $to('highest');
    expect(clockSeen($request, 'reply')['missed_at'])->toBe(deskAt('2027-01-11 10:30')->toIso8601String())
        ->and(clockSeen($request, 'solve')['missed_at'])->toBe(deskAt('2027-01-11 10:30')->toIso8601String());
});

it('counts by the contract the task is moved to, and keeps what was agreed when nothing else fits', function () {
    $other = app(WorkBreakdown::class)->add($this->project, ['name' => 'Contract', 'billable' => true], null);
    $contract = deskContract($this->project, 'V-2027-01', $other, '2027-01-01', null);
    deskTargets($this->hours, ['high' => ['reply' => 120, 'solve' => null]], 'contract', $contract->id);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 08:30');
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['work_package_id' => $other->id])->assertSessionHasNoErrors();
    expect(deskDue($request, 'reply'))->toBe('2027-01-11 10:00')->and($request->refresh()->agreement['number'])->toBe('V-2027-01')
        ->and(clockSeen($request, 'solve')['target_minutes'])->toBeNull();
});

it('keeps the targets a request arrived with when its task gets another title, label, person or day', function () {
    $patch = fn (ServiceRequest $r, array $values) => $this->actingAs($this->amra)->patch("/tasks/{$r->issue_id}", $values)->assertSessionHasNoErrors();
    // A shorter set for this customer comes after the arrival.
    deskTargets($this->hours, ['high' => ['reply' => 240, 'solve' => 480]], 'company', $this->demo);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 09:00');
    $this->actingAs($this->amra)->delete('/service-desk/settings/targets/'.TargetSet::query()->where('scope', "company:{$this->demo}")->sole()->id)->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 09:10');
    foreach ([['title' => 'The printer again'], ['labels' => ['hardware']], ['due_date' => '2027-01-20'], ['assignee_id' => $this->selma->id], ['work_package_id' => null], ['work_package_id' => $this->package->id]] as $values) {
        $patch($request, $values);
        expect(clockSeen($request, 'reply'))->toMatchArray(['target_minutes' => 240, 'used_minutes' => 70, 'missed_at' => null])->and(deskDue($request, 'reply'))->toBe('2027-01-11 12:00');
    }
});

it('gives no targets to a request that arrived before there were any', function () {
    $this->actingAs($this->amra)->delete("/service-desk/settings/targets/{$this->set->id}")->assertSessionHasNoErrors();
    $request = ($this->ask)('2027-01-06 08:00');
    deskPlace($this->demo, null);
    $waits = ($this->ask)('2027-01-06 08:00');
    ($this->at)('2027-01-11 10:00');
    deskTargets($this->hours);
    ($this->at)('2027-01-11 10:05');
    ($this->take)($request);
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['work_package_id' => null])->assertSessionHasNoErrors();
    // Nor does a project alone bring some.
    $this->actingAs($this->amra)->post("/service-desk/requests/{$waits->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    expect(app(Clocks::class)->of($request->refresh()))->toBeNull()->and(app(Clocks::class)->of($waits->refresh()))->toBeNull();
});

it('keeps the targets of a contract when they are deleted or it ends, also in another package of it', function () {
    $second = app(WorkBreakdown::class)->add($this->project, ['name' => 'On site', 'billable' => true], null);
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', null);
    $second->update(['contract_id' => $contract->id]);
    $own = deskTargets($this->hours, ['high' => ['reply' => 120, 'solve' => 960]], 'contract', $contract->id);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 08:30');
    $this->actingAs($this->amra)->delete("/service-desk/settings/targets/{$own->id}")->assertSessionHasNoErrors();
    $contract->update(['status' => 'closed']);
    foreach ([['labels' => ['hardware']], ['work_package_id' => $second->id]] as $values) {
        $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", $values)->assertSessionHasNoErrors();
        expect(deskDue($request, 'reply'))->toBe('2027-01-11 10:00')->and($request->refresh()->agreement['number'])->toBe('V-2027-01');
    }
});

it('counts the pauses before the first agreement, of a status and of what the customer said', function () {
    $this->actingAs($this->amra)->delete("/service-desk/settings/targets/{$this->set->id}")->assertSessionHasNoErrors();
    $this->actingAs($this->amra)->put('/service-desk/settings/statuses', ['statuses' => [['workflow_id' => deskIssueWorkflow(), 'status' => 'doing', 'public_status' => 'in_work', 'pauses' => true]]])->assertSessionHasNoErrors();
    $other = app(WorkBreakdown::class)->add($this->project, ['name' => 'Contract', 'billable' => true], null);
    $contract = deskContract($this->project, 'V-2027-01', $other, '2027-01-01', null);
    deskTargets($this->hours, ['high' => ['reply' => null, 'solve' => 480]], 'contract', $contract->id);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 09:00');
    ($this->move)($request, 'doing');
    ($this->at)('2027-01-11 12:00');
    ($this->move)($request, 'todo');
    ($this->at)('2027-01-11 13:00');
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['work_package_id' => $other->id])->assertSessionHasNoErrors();
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 120]);
});

it('warns again by the longer target a contract brings on placing', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', null);
    deskTargets($this->hours, ['high' => ['reply' => null, 'solve' => 480]], 'contract', $contract->id);
    $this->actingAs($this->amra)->put("/service-desk/settings/targets/{$this->set->id}", deskTargetsInput($this->hours, ['high' => ['reply' => null, 'solve' => 60]]))->assertSessionHasNoErrors();
    deskPlace($this->demo, null);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->scan)('2027-01-11 08:45');
    ($this->at)('2027-01-11 09:00');
    $this->actingAs($this->amra)->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    ($this->take)($request);
    ($this->scan)('2027-01-11 13:59');
    expect(clockTold($this->selma, 'target_solve_warning'))->toBe(0);
    ($this->scan)('2027-01-11 14:00');
    ($this->scan)('2027-01-11 14:01');
    expect(clockTold($this->selma, 'target_solve_warning'))->toBe(1);
});

it('tells no miss of a call entered later when the contract of its project gives more time', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', null);
    deskTargets($this->hours, ['high' => ['reply' => 240, 'solve' => null]], 'contract', $contract->id);
    ($this->at)('2027-01-11 10:00');
    Event::fake([Happened::class]);
    $this->actingAs($this->selma)->post('/service-desk/requests', ['company_id' => $this->demo, 'requester_name' => 'Emir', 'request_type_id' => $this->kind->id, 'subject' => 'No network', 'body' => 'On the phone.', 'channel' => 'phone', 'called_at' => '2027-01-11T08:00'])->assertSessionHasNoErrors();
    $request = ServiceRequest::query()->sole();
    expect(deskDue($request, 'reply'))->toBe('2027-01-11 12:00')->and(clockSeen($request, 'reply'))->toMatchArray(['used_minutes' => 120, 'missed_at' => null]);
    // That it arrived is told (S-1910); nothing about a target is.
    Event::assertNotDispatched(Happened::class, fn (Happened $e): bool => str_starts_with($e->trigger, 'servicedesk.') && $e->trigger !== 'servicedesk.arrived');
});

it('counts running requests by changed hours from now on, and by the old ones until now', function () {
    $request = ($this->ask)('2027-01-11 14:00');
    ($this->at)('2027-01-11 15:00');
    // From now on service ends at 15:30.
    deskHours(['week' => [...array_fill(0, 5, [['from' => '08:00', 'to' => '15:30']]), [], []]], $this->hours);
    expect(clockSeen($request, 'solve'))->toMatchArray(['used_minutes' => 60, 'left_minutes' => 420])
        // 30 minutes today and 390 tomorrow.
        ->and(deskDue($request, 'solve'))->toBe('2027-01-12 14:30');
});

it('counts again by the calendar before it says missed', function () {
    app(TenantModules::class)->enable('absences');
    $request = ($this->ask)('2027-01-11 15:30');
    deskHours(['company_days' => true], $this->hours);
    CompanyDay::query()->create(['day' => '2027-01-12', 'name' => 'Snow']);
    ($this->scan)('2027-01-13 08:00');
    expect(clockSeen($request, 'reply')['missed_at'])->toBeNull()->and(deskDue($request, 'reply'))->toBe('2027-01-13 08:30');
});

it('starts from the arrival when a waiting request gets its contract, with the reply and the pause before it', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', null);
    deskTargets($this->hours, ['high' => ['reply' => 90, 'solve' => 480]], 'contract', $contract->id);
    deskPlace($this->demo, null);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 09:00');
    deskReply($this->selma, $request, 'Which one?', true);
    ($this->at)('2027-01-11 11:00');
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Room 2.']);
    ($this->at)('2027-01-11 11:30');
    $this->actingAs($this->amra)->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasNoErrors();

    expect(clockSeen($request, 'reply'))->toMatchArray(['state' => 'ended', 'used_minutes' => 60, 'target_minutes' => 90])
        ->and(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 90, 'left_minutes' => 390]);
});

it('puts what is due first at the top of a queue, and shows the time left', function () {
    $first = ($this->ask)('2027-01-11 08:00');
    $second = ($this->ask)('2027-01-11 08:10');
    ($this->at)('2027-01-11 08:20');
    deskReply($this->selma, $first, 'We look at it.');
    ($this->at)('2027-01-11 08:30');
    $this->actingAs($this->selma)->get('/service-desk?queue=new')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('requests.rows.0.number', $second->label())->where('requests.rows.0.clock', ['kind' => 'reply', 'state' => 'running', 'due_at' => deskAt('2027-01-11 09:10')->toIso8601String(), 'left_minutes' => 40, 'missed_at' => null])
        ->where('requests.rows.1.number', $first->label())->where('requests.rows.1.clock.kind', 'solve'));
    ($this->at)('2027-01-11 09:30');
    // Also before the scheduler has come by.
    $this->actingAs($this->selma)->get('/service-desk?queue=new')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.rows.0.clock.missed_at', deskAt('2027-01-11 09:10')->toIso8601String()));
});

it('tells the customer neither a target nor a miss, and leaves out companies without the module', function () {
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->scan)('2027-01-11 12:00');
    foreach (['/portal', "/portal/requests/{$request->number}"] as $page) {
        $seen = json_encode($this->actingAs($this->lena)->get($page)->assertOk()->viewData('page'));
        expect($seen)->not->toContain('due_at')->not->toContain('missed')->not->toContain('clock');
    }
    $this->actingAs($this->lena)->get("/service-desk/requests/{$request->id}")->assertNotFound();

    $next = ($this->ask)('2027-01-12 08:00');
    app(TenantModules::class)->disable('servicedesk');
    ($this->scan)('2027-01-12 12:00');
    expect(clockOf($next, 'reply')->missed_at)->toBeNull();
});

it('is looked at every minute by the scheduler', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_ends_with((string) $event->command, 'projektrack:servicedesk:clocks'));
    expect($event?->expression)->toBe('* * * * *');
});

it('stops the time of requests that are in a status when it is marked, and lets it go on when the mark goes', function () {
    $mark = fn (bool $pauses) => $this->actingAs($this->amra)->put('/service-desk/settings/statuses', ['statuses' => [['workflow_id' => deskIssueWorkflow(), 'status' => 'doing', 'public_status' => 'in_work', 'pauses' => $pauses]]])->assertSessionHasNoErrors();
    $request = ($this->ask)('2027-01-11 08:00');
    $other = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 09:00');
    ($this->move)($request, 'doing');
    ($this->at)('2027-01-11 10:00');
    $mark(true);
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'paused', 'used_minutes' => 120])->and(clockSeen($other, 'solve')['state'])->toBe('running');
    // Saved once more, nothing happens.
    $mark(true);
    ($this->at)('2027-01-12 08:00');
    $mark(false);
    expect(clockSeen($request, 'solve'))->toMatchArray(['state' => 'running', 'used_minutes' => 120])->and(deskDue($request, 'solve'))->toBe('2027-01-12 14:00')
        ->and(ServiceEvent::query()->where('service_request_id', $request->id)->whereIn('kind', ['time_stops', 'time_goes_on'])->orderBy('id')->pluck('kind')->all())->toBe(['time_stops', 'time_goes_on']);
});

it('counts anew each day by the calendar, also when a day off is taken back', function () {
    app(TenantModules::class)->enable('absences');
    deskHours(['company_days' => true], $this->hours);
    $day = CompanyDay::query()->create(['day' => '2027-01-11', 'name' => 'Snow']);
    $request = ($this->ask)('2027-01-08 15:30');
    expect(deskDue($request, 'reply'))->toBe('2027-01-12 08:30');
    $day->delete();
    ($this->at)('2027-01-11 07:00');
    $this->artisan('projektrack:servicedesk:clocks', ['--all' => true])->assertSuccessful();
    expect(deskDue($request, 'reply'))->toBe('2027-01-11 08:30');
    ($this->scan)('2027-01-11 08:31');
    expect(clockSeen($request, 'reply')['missed_at'])->toBe(deskAt('2027-01-11 08:30')->toIso8601String());
    expect(collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'servicedesk:clocks --all') && str_ends_with($event->expression, '* * *') && $event->expression !== '* * * * *'))->toHaveCount(1);
});

it('writes targets, warnings, misses and minutes used into the history, with the times they are true for', function () {
    $contract = deskContract($this->project, 'V-2027-01', $other = app(WorkBreakdown::class)->add($this->project, ['name' => 'Contract', 'billable' => true], null), '2027-01-01', null);
    deskTargets($this->hours, ['high' => ['reply' => 30, 'solve' => 960]], 'contract', $contract->id);
    $request = ($this->ask)('2027-01-11 08:00');
    ($this->scan)('2027-01-11 08:50');
    ($this->scan)('2027-01-11 10:00');
    deskReply($this->selma, $request, 'Sorry for the wait.');
    ($this->at)('2027-01-11 11:00');
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['work_package_id' => $other->id])->assertSessionHasNoErrors();
    ($this->at)('2027-01-11 12:00');
    ($this->move)($request, 'done');
    $history = collect(app(History::class)->of($request))->whereIn('kind', ['target_warning', 'target_missed', 'target_ended', 'agreed'])->map(fn (array $e): array => [$e['kind'], CarbonImmutable::parse($e['at'])->setTimezone('Europe/Sarajevo')->format('H:i'), $e['data']])->values()->all();
    expect($history)->toEqual([
        ['target_warning', '08:45', ['target' => 'reply', 'of' => 60]],
        ['target_missed', '09:00', ['target' => 'reply', 'of' => 60]],
        ['target_ended', '10:00', ['target' => 'reply', 'used' => 120, 'of' => 60]],
        ['agreed', '11:00', ['from' => 'contract', 'contract' => 'V-2027-01']],
        ['target_ended', '12:00', ['target' => 'solve', 'used' => 240, 'of' => 960]],
    ]);
});

it('says when a request was solved without a reply', function () {
    $request = ($this->ask)('2027-01-11 08:00');
    expect(app(Clocks::class)->of($request)['replied'])->toBeFalse();
    ($this->at)('2027-01-11 08:30');
    ($this->move)($request, 'done');
    expect(app(Clocks::class)->of($request->refresh())['replied'])->toBeFalse()->and(clockSeen($request, 'reply')['state'])->toBe('ended');
    deskReply($this->selma, $request, 'Done.');
    expect(app(Clocks::class)->of($request->refresh())['replied'])->toBeTrue();
});

it('tells the leads of the project while nobody has the request, and one summary instead of a flood', function () {
    $lead = deskUser('service_agent', 'Tarik Lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    ($this->ask)('2027-01-11 08:00');
    ($this->scan)('2027-01-11 09:01');
    expect(clockTold($lead, 'target_reply_missed'))->toBe(1)->and(clockTold($this->selma, 'target_reply_missed'))->toBe(0);

    // The module was off for days: six requests are late at once.
    foreach (range(1, 6) as $i) {
        ($this->ask)('2027-01-12 08:00');
    }
    app(TenantModules::class)->disable('servicedesk');
    ($this->scan)('2027-01-18 09:00');
    app(TenantModules::class)->enable('servicedesk');
    ($this->scan)('2027-01-18 09:01');
    expect(clockTold($lead, 'target_reply_missed'))->toBe(1)->and(clockTold($lead, 'target_many'))->toBe(1)
        ->and(ServiceClock::query()->where('kind', 'reply')->whereNotNull('missed_at')->count())->toBe(7)
        ->and(Notification::sent($lead, StaffNotice::class, fn (StaffNotice $n): bool => $n->message() === 'servicedesk:notice.target_many')->sole()->arguments())->toEqual(['count' => 13]);
});

it('stops and goes on exactly as service ends, also with no minute left', function () {
    $some = ($this->ask)('2027-01-11 10:00');
    $none = ($this->ask)('2027-01-11 08:00');
    ($this->at)('2027-01-11 16:00');
    foreach ([$some, $none] as $request) {
        deskReply($this->selma, $request, 'Which one?', true)->assertSessionHasNoErrors();
    }
    ($this->at)('2027-01-12 16:00');
    foreach ([$some, $none] as $request) {
        $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Room 2.'])->assertSessionHasNoErrors();
    }
    expect(clockSeen($some, 'solve'))->toMatchArray(['used_minutes' => 360, 'left_minutes' => 120, 'missed_at' => null])
        ->and(deskDue($some, 'solve'))->toBe('2027-01-13 10:00')
        ->and(clockSeen($none, 'solve'))->toMatchArray(['used_minutes' => 480, 'left_minutes' => 0, 'missed_at' => null]);
    // Nothing is left: it is missed with the next minute of service.
    ($this->scan)('2027-01-13 08:01');
    expect(clockOf($none, 'solve')->missed_at)->not->toBeNull()->and(clockOf($some, 'solve')->missed_at)->toBeNull();
});

it('warns in the minute a target is due when the percentage leaves no time before it', function () {
    $this->set->delete();
    deskTargets($this->hours, ['high' => ['reply' => 60, 'solve' => null]], warn: 99);
    $request = ($this->ask)('2027-01-11 09:00');
    ($this->take)($request);
    ($this->scan)('2027-01-11 10:00');
    expect([clockTold($this->selma, 'target_reply_warning'), clockTold($this->selma, 'target_reply_missed')])->toBe([1, 0]);
    ($this->scan)('2027-01-11 10:01');
    expect([clockTold($this->selma, 'target_reply_warning'), clockTold($this->selma, 'target_reply_missed')])->toBe([1, 1]);
});
