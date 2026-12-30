<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Automation\Happened;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Notification;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\ProjectMember;
use Modules\ServiceDesk\Domain\DeskAutomation;
use Modules\ServiceDesk\Domain\History;
use Modules\ServiceDesk\Domain\RequestEvents;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Modules\Work\Contracts\Cover;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';

/* S-1910, S-2002: a rule gives new requests out, in turn, to the least busy, by skill, or to the person of the customer. */

beforeEach(function () {
    $this->travelTo('2027-03-08 08:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    app(TenantModules::class)->enable('automation');
    app()->forgetScopedInstances();
    [$this->anna, $this->emir, $this->selma, $this->tarik] = array_map(fn (string $n): User => deskUser('service_agent', $n), ['Anna Service', 'Emir Service', 'Selma Service', 'Tarik Head']);
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->amra, $this->anna, $this->emir, $this->selma, $this->tarik);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->away = [];
    $this->app->instance(Cover::class, new class($this) implements Cover
    {
        public function __construct(private readonly object $test) {}

        public function today(?array $userIds = null): array
        {
            return array_map(fn (string $until): array => ['until' => $until, 'deputy' => null], array_intersect_key($this->test->away, array_flip($userIds ?? [])));
        }
    });
    $this->actingAs($this->amra)->post('/service-desk/queues', ['name' => 'Support', 'filter' => ['company_id' => $this->demo], 'sort' => 'due', 'head_id' => $this->tarik->id, 'people' => [$this->anna->id, $this->emir->id, $this->selma->id]])->assertSessionHasNoErrors();
    $this->queue = ServiceQueue::query()->sole();
    $this->give = fn (string ...$ways) => deskRule($this->amra, 'servicedesk.arrived', [['do' => 'servicedesk.give', 'settings' => ['queue' => $this->queue->id, ...array_combine(array_slice(['first', 'second', 'third'], 0, count($ways)), $ways)]]]);
    $this->ask = function (): ServiceRequest {
        $this->travel(1)->minutes();

        return deskAsk($this->lena);
    };
    $this->has = fn (ServiceRequest $r): ?string => User::query()->find(Issue::query()->findOrFail($r->issue_id)->assignee_id)?->name;
    /** So many open requests somebody has already. */
    $this->busy = function (User $who, int $count): void {
        foreach (range(1, $count) as $n) {
            Issue::query()->whereKey(($this->ask)()->issue_id)->update(['assignee_id' => $who->id]);
        }
    };
    $this->given = fn (ServiceRequest $r): array => collect(app(History::class)->of($r))->firstWhere('kind', 'given')['data'] ?? [];
});

it('gives them out in turn', function () {
    ($this->give)('turn');
    expect(($this->has)(($this->ask)()))->toBe('Anna Service');
    expect(array_map(fn (): ?string => ($this->has)(($this->ask)()), [1, 2, 3]))->toBe(['Emir Service', 'Selma Service', 'Anna Service']);
});

it('gives one to who has the fewest open requests, and the history says how', function () {
    foreach ([[$this->anna, 4], [$this->emir, 2], [$this->selma, 3]] as [$who, $count]) {
        ($this->busy)($who, $count);
    }
    // An account of the portal sends ten in an hour.
    $this->travel(61)->minutes();
    ($this->give)('least');
    $request = ($this->ask)();
    expect(($this->has)($request))->toBe('Emir Service')
        ->and(($this->given)($request))->toEqual(['who' => 'Emir Service', 'way' => 'least', 'rule' => 'Rule 1'])
        // Emir and Selma are equal now: who was given one longer ago comes first, then the other.
        ->and(($this->has)(($this->ask)()))->toBe('Selma Service')
        ->and(($this->has)(($this->ask)()))->toBe('Emir Service');
});

it('passes over who is away, who keeps the place in the turn, and says nothing about why', function () {
    ($this->give)('turn');
    ($this->ask)();
    $this->away = [$this->emir->id => '2027-03-08'];
    $request = ($this->ask)();
    expect(($this->has)($request))->toBe('Selma Service')
        ->and(json_encode(Run::query()->pluck('log')))->not->toContain('Emir');
    $this->away = [];
    expect(($this->has)(($this->ask)()))->toBe('Emir Service');
});

it('leaves a request in the queue when nobody is there, and tells the head once', function () {
    $this->away = [$this->anna->id => '2027-03-08', $this->emir->id => '2027-03-08', $this->selma->id => '2027-03-08'];
    ($this->give)('turn', 'least');
    $request = ($this->ask)();
    expect(($this->has)($request))->toBeNull()
        ->and(Notification::sent($this->tarik, StaffNotice::class)->map(fn (StaffNotice $n): string => $n->message())->all())->toBe(['servicedesk:notice.nobody_free'])
        ->and(Run::query()->sole()->status)->toBe('done');
});

it('gives nothing to who has left the project, and goes on with the others', function () {
    ProjectMember::query()->where('user_id', $this->anna->id)->update(['left_on' => '2027-03-01']);
    app()->forgetScopedInstances();
    ($this->give)('turn');
    expect(($this->has)(($this->ask)()))->toBe('Emir Service');
});

it('leaves a request with who took it before the rule ran, and says so in the log', function () {
    $request = ($this->ask)();
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take")->assertSessionHasNoErrors();
    ($this->give)('turn');
    app(RequestEvents::class)->raise(RequestEvents::ARRIVED, $request->refresh(), now());
    expect(($this->has)($request))->toBe('Selma Service')
        ->and(Run::query()->sole()->log[0]['what'])->toBe(__('servicedesk:auto.did.held', [], 'en'));
});

it('says in a trial who would get it and moves nobody in the turn', function () {
    $request = ($this->ask)();
    $act = fn (bool $trial): string => app(DeskAutomation::class)->act('servicedesk.give', ['queue' => $this->queue->id, 'first' => 'turn'], new Happened('servicedesk.arrived', $request->issue_id, $this->project->id), $this->amra, $trial)->what;
    expect($act(true))->toContain('Anna Service')->and($act(true))->toContain('Anna Service')->and(($this->has)($request))->toBeNull()
        ->and($act(false))->toContain('Anna Service')->and(($this->has)($request))->toBe('Anna Service');
});

it('takes only staff into a queue', function () {
    $this->actingAs($this->amra)->put("/service-desk/queues/{$this->queue->id}", ['name' => 'Support', 'filter' => [], 'sort' => 'due', 'people' => [$this->lena->id]])->assertSessionHasErrors('people.0');
    $this->get('/service-desk')->assertOk()->assertInertia(fn ($p) => $p->where('queues', fn ($q): bool => collect($q)->firstWhere('name', 'Support')['people'] === [$this->anna->id, $this->emir->id, $this->selma->id]));
});

/** S-2002: a kind of request that needs skills, chosen from those of the people of the queue. */
function deskSkilled(string ...$skills): RequestType
{
    test()->actingAs(test()->amra)->post('/service-desk/settings/kinds', ['name' => ['bs' => 'Mreža'], 'icon' => 'wifi', 'priority' => 'normal', 'questions' => [], 'only_requester' => false, 'active' => true, 'skills' => $skills])->assertSessionHasNoErrors();

    return RequestType::query()->sole();
}

it('gives it to the person of the customer first, also from outside the queue, and to the next in the order when away', function () {
    app(Companies::class)->update(Company::query()->findOrFail($this->demo), ['company' => ['account_owner_id' => $this->tarik->id]], $this->amra);
    ($this->give)('owner', 'skill', 'turn');
    $request = ($this->ask)();
    expect(($this->has)($request))->toBe('Tarik Head')->and(($this->given)($request)['way'])->toBe('owner');
    $this->away = [$this->tarik->id => '2027-03-08'];
    expect(($this->has)(($this->ask)()))->toBe('Anna Service');
});

it('gives it to the less busy of those with the skill, however they write it, and to nobody without it', function () {
    $this->emir->forceFill(['skills' => ['firewall']])->save();
    $this->selma->forceFill(['skills' => ['Cabling', 'Fire wall ']])->save();
    ($this->busy)($this->emir, 2);
    ($this->busy)($this->selma, 1);
    $this->actingAs($this->amra)->get('/service-desk/settings/kinds')->assertInertia(fn ($p) => $p->where('skills', ['Cabling', 'firewall']));
    $kind = deskSkilled('firewall');
    ($this->give)('skill', 'turn');
    $ask = function () use ($kind): ServiceRequest {
        $this->travel(1)->minutes();

        return deskAsk($this->lena, more: ['request_type_id' => $kind->id]);
    };
    expect(($this->has)($ask()))->toBe('Selma Service');
    // Anna is there and next in turn, but does not know it: the head reads what is missing.
    $this->away = [$this->emir->id => '2027-03-08', $this->selma->id => '2027-03-08'];
    expect(($this->has)($ask()))->toBeNull()
        ->and(Notification::sent($this->tarik, StaffNotice::class)->map(fn (StaffNotice $n): array => [$n->message(), $n->arguments()['skills'] ?? null])->all())->toBe([['servicedesk:notice.nobody_free_skill', 'firewall']]);
});

it('takes no skill that nobody of a queue has', function () {
    $this->actingAs($this->amra)->post('/service-desk/settings/kinds', ['name' => ['bs' => 'Mreža'], 'icon' => 'wifi', 'priority' => 'normal', 'questions' => [], 'only_requester' => false, 'active' => true, 'skills' => ['Juggling']])->assertSessionHasErrors('skills');
});

it('asks who speaks the language of the contact first', function () {
    $this->selma->forceFill(['languages' => ['Engleski (C1)']])->save();
    $this->lena->update(['locale' => 'en']);
    ($this->give)('language', 'turn');
    expect(($this->has)(($this->ask)()))->toBe('Selma Service');
    $this->lena->update(['locale' => 'bs']);
    expect(($this->has)(($this->ask)()))->toBe('Anna Service');
});

it('shows customers who is in charge of them only when the company chose so, and opens nothing to that person', function () {
    $outsider = deskUser('employee', 'Mirza Outside');
    app(Companies::class)->update(Company::query()->findOrFail($this->demo), ['company' => ['account_owner_id' => $outsider->id]], $this->amra);
    $request = ($this->ask)();
    $this->actingAs($outsider)->get("/service-desk/requests/{$request->id}")->assertForbidden();
    $set = fn (string $names, bool $shows) => $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => $names, 'shows_owner' => $shows, 'welcome' => [], 'two_factor' => false])->assertSessionHasNoErrors();
    $read = fn () => $this->actingAs($this->lena)->get('/portal')->assertOk()->inertiaProps('owners');
    expect($read())->toBe([]);
    $set('first', true);
    expect($read())->toBe([['company' => 'Demo d.o.o.', 'name' => 'Mirza']]);
    $set('team', true);
    expect($read())->toBe([]);
});
