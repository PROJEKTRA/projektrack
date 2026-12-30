<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\User;
use App\Modules\TenantModules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\ProjectMember;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\History;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/desk.php';

/* S-1914: the deputy of who is away takes over requests, where the company wants it. */

beforeEach(function () {
    // Sunday evening; Selma is away from Monday 8 to Friday 19 March, and Emir is her deputy.
    $this->travelTo('2027-03-07 18:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    foreach (['automation', 'absences'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    [$this->selma, $this->emir, $this->tarik] = array_map(fn (string $n): User => deskUser('service_agent', $n), ['Selma Service', 'Emir Service', 'Tarik Head']);
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->amra, $this->selma, $this->emir, $this->tarik);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->queue = ServiceQueue::query()->create(['name' => 'Support', 'filter' => ['company_id' => $this->demo], 'sort' => 'due', 'head_id' => $this->tarik->id]);
    $this->on = fn () => app(Desk::class)->save(['staff_names' => 'team', 'shows_owner' => false, 'deputies_take' => true, 'welcome' => null, 'reopen_days' => 14], $this->amra);
    $this->leave = fn (User $who, ?User $deputy, array $more = []): AbsenceRequest => AbsenceRequest::query()->create(['user_id' => $who->id, 'type' => 'sick', 'start_date' => '2027-03-08', 'end_date' => '2027-03-19', 'half_start' => false, 'half_end' => false, 'halves' => 20, 'status' => 'approved', 'deputy_id' => $deputy?->id, ...$more]);
    /** The scheduler comes by at this time in Sarajevo, with nobody signed in. */
    $this->at = function (string $time): void {
        $this->travelTo(CarbonImmutable::parse($time, 'Europe/Sarajevo'));
        auth()->forgetGuards();
        // A session of days ago has ended.
        $this->flushSession();
        app()->forgetScopedInstances();
        $this->artisan('projektrack:servicedesk:clocks')->assertSuccessful();
        app()->forgetScopedInstances();
    };
    $this->give = fn (ServiceRequest $r, ?User $to) => app(Issues::class)->change((string) $r->issue_id, ['assignee_id' => $to?->id], null, null, $this->amra);
    /** A request that somebody has, with a target due at this day. */
    $this->of = function (User $who, ?string $due = null): ServiceRequest {
        $request = deskAsk($this->lena);
        ($this->give)($request, $who);
        $due === null || ServiceClock::query()->create(['service_request_id' => $request->id, 'service_hours_id' => (ServiceHours::query()->first() ?? deskHours())->id, 'kind' => 'solve', 'target_minutes' => 600, 'used_minutes' => 0, 'due_at' => $due]);

        return $request->refresh();
    };
    $this->has = fn (ServiceRequest $r): ?string => User::query()->find(Issue::query()->findOrFail($r->issue_id)->assignee_id)?->name;
    $this->told = fn (User $u): array => Notification::sent($u, StaffNotice::class)->filter(fn (StaffNotice $n): bool => $n->type() === 'servicedesk.cover')->map(fn (StaffNotice $n): array => [$n->message(), $n->arguments(), $n->url()])->values()->all();
});

it('gives the deputy what is due before the return, one message about all of them, and offers it back in one click', function () {
    ($this->on)();
    $urgent = ($this->of)($this->selma, '2027-03-19 22:00:00');
    $later = ($this->of)($this->selma, '2027-03-20 08:00:00');
    $third = ($this->of)($this->selma);
    ($this->leave)($this->selma, $this->emir);
    ($this->at)('2027-03-07 23:59');
    expect(($this->has)($urgent))->toBe('Selma Service');

    ($this->at)('2027-03-08 00:00');
    ($this->at)('2027-03-08 00:01');
    expect([($this->has)($urgent), ($this->has)($later), ($this->has)($third)])->toBe(['Emir Service', 'Selma Service', 'Selma Service'])
        ->and(($this->told)($this->emir))->toEqual([['servicedesk:notice.covering', ['name' => 'Selma Service', 'until' => '2027-03-19', 'count' => 3, 'moved' => 1], "/service-desk?assignee={$this->selma->id}"]]);
    // Who looks reads until when and who acts for her, never why.
    $page = $this->actingAs($this->tarik)->get("/service-desk/requests/{$later->id}")->assertOk();
    expect($page->inertiaProps('request.cover'))->toEqual(['until' => '2027-03-19', 'deputy' => 'Emir Service'])->and($page->getContent())->not->toContain('sick');

    // What Emir was given for himself is not offered. While she is away nothing is.
    $own = ($this->of)($this->emir);
    expect($this->actingAs($this->selma)->get('/service-desk')->inertiaProps('handedOver'))->toBeNull();
    ($this->at)('2027-03-22 00:00');
    expect(($this->has)($urgent))->toBe('Emir Service')
        ->and($this->actingAs($this->selma)->get('/service-desk')->inertiaProps('handedOver'))->toEqual(['count' => 1, 'names' => ['Emir Service']]);
    $this->post('/service-desk/handovers', ['take' => true])->assertSessionHasNoErrors();
    expect([($this->has)($urgent), ($this->has)($own)])->toBe(['Selma Service', 'Emir Service'])
        ->and($this->get('/service-desk')->inertiaProps('handedOver'))->toBeNull();
});

it('hands on what she is given while away, by hand and by the answer of a customer, and says for whom', function () {
    ($this->on)();
    $waits = ($this->of)($this->selma);
    ($this->leave)($this->selma, $this->emir);
    ($this->at)('2027-03-10 09:00');
    $new = ($this->of)($this->selma);
    expect(($this->has)($new))->toBe('Emir Service')
        ->and(collect(app(History::class)->of($new))->firstWhere('kind', 'covered')['data'])->toEqual(['who' => 'Emir Service', 'for' => 'Selma Service'])
        ->and(($this->has)($waits))->toBe('Selma Service');
    $this->actingAs($this->lena)->post("/portal/requests/{$waits->number}/messages", ['body' => 'Any news?'])->assertSessionHasNoErrors();
    expect(($this->has)($waits))->toBe('Emir Service');
    // Who takes one while away keeps it.
    $mine = ($this->of)($this->tarik);
    app(Issues::class)->change((string) $mine->issue_id, ['assignee_id' => $this->selma->id], null, null, $this->selma);
    expect(($this->has)($mine))->toBe('Selma Service');
});

it('leaves with her what the deputy may not open, and tells the head, not the deputy', function () {
    ($this->on)();
    $request = ($this->of)($this->selma, '2027-03-10 08:00:00');
    ProjectMember::query()->where('user_id', $this->emir->id)->update(['left_on' => '2027-03-01']);
    ($this->leave)($this->selma, $this->emir);
    ($this->at)('2027-03-08 06:00');
    ($this->at)('2027-03-08 06:01');
    expect(($this->has)($request))->toBe('Selma Service')->and(($this->told)($this->emir))->toBe([])
        ->and(($this->told)($this->tarik))->toEqual([['servicedesk:notice.uncovered', ['number' => $request->label(), 'name' => 'Selma Service'], "/service-desk/requests/{$request->id}"]]);
});

it('gives it out by the rule of the queue when the deputy is away as well, without a chain, and a rule passes over both', function () {
    ($this->on)();
    $this->actingAs($this->amra)->put("/service-desk/queues/{$this->queue->id}", ['name' => 'Support', 'filter' => ['company_id' => $this->demo], 'sort' => 'due', 'head_id' => $this->tarik->id, 'people' => [$this->selma->id, $this->emir->id, $this->tarik->id]])->assertSessionHasNoErrors();
    $request = ($this->of)($this->selma, '2027-03-10 08:00:00');
    deskRule($this->amra, 'servicedesk.arrived', [['do' => 'servicedesk.give', 'settings' => ['queue' => $this->queue->id, 'first' => 'turn']]]);
    ($this->leave)($this->selma, $this->emir);
    ($this->leave)($this->emir, $this->amra);
    ($this->at)('2027-03-08 06:00');
    expect(($this->has)($request))->toBe('Tarik Head')->and(($this->told)($this->emir))->toBe([]);
    // A new one, sent by the customer herself.
    expect(($this->has)(deskAsk($this->lena)))->toBe('Tarik Head');
});

it('asks the deputy of the person in charge, and tells the deputy of a head', function () {
    ($this->on)();
    app(Companies::class)->update(Company::query()->findOrFail($this->demo), ['company' => ['account_owner_id' => $this->selma->id]], $this->amra);
    ($this->leave)($this->selma, $this->emir);
    ($this->leave)($this->tarik, $this->amra);
    ($this->at)('2027-03-08 06:00');
    deskRule($this->amra, 'servicedesk.arrived', [['do' => 'servicedesk.give', 'settings' => ['queue' => $this->queue->id, 'first' => 'owner']]]);
    expect(($this->has)(deskAsk($this->lena)))->toBe('Emir Service');
    ($this->leave)($this->emir, null);
    $lone = deskAsk($this->lena);
    expect(($this->has)($lone))->toBeNull()
        ->and(Notification::sent($this->amra, StaffNotice::class)->map(fn (StaffNotice $n): string => $n->message())->all())->toContain('servicedesk:notice.nobody_free');
    Notification::assertNotSentTo($this->tarik, StaffNotice::class, fn (StaffNotice $n): bool => $n->message() === 'servicedesk:notice.nobody_free');
});

it('hands over nothing for some hours, for leave nobody has approved, without a deputy, or when it is off', function (bool $on, array $leave) {
    $on && ($this->on)();
    $request = ($this->of)($this->selma, '2027-03-10 08:00:00');
    ($this->leave)($this->selma, $this->emir, $leave);
    ($this->at)('2027-03-08 09:00');
    expect(($this->has)($request))->toBe('Selma Service')->and(($this->told)($this->emir))->toBe([]);
})->with([
    'hours' => [true, ['type' => 'vacation', 'end_date' => '2027-03-08', 'from_time' => '09:00', 'to_time' => '11:00', 'minutes' => 120, 'halves' => 0]],
    'not approved' => [true, ['status' => 'requested']],
    'no deputy' => [true, ['deputy_id' => null]],
    'off' => [false, []],
]);

it('ends on the day the absence is cancelled', function () {
    ($this->on)();
    $leave = ($this->leave)($this->selma, $this->emir);
    ($this->at)('2027-03-08 09:00');
    $leave->update(['status' => 'cancelled']);
    ($this->at)('2027-03-08 10:00');
    expect(($this->has)(($this->of)($this->selma)))->toBe('Selma Service');
});
