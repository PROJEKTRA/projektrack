<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\CompanyDay;
use Modules\Projects\Domain\Contract;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\TargetSet;

require_once __DIR__.'/desk.php';

/* Hours of service, and targets by priority, customer and contract (S-1899). Times are those of Sarajevo. */

beforeEach(function () {
    $this->travelTo('2027-01-04 08:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->selma, $this->amra);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->urgent = deskKind('Fault');
    $this->ask = function (string $at): ServiceRequest {
        $this->travelTo(deskAt($at));
        // Days have gone by: everybody signs in anew.
        $this->flushSession();

        return deskAsk($this->lena, 'Printer does not print', ['request_type_id' => $this->urgent->id]);
    };
});

it('counts the hours: what arrives on Friday at 15:30 is due on Monday at 08:30', function () {
    deskTargets(deskHours());
    $request = ($this->ask)('2027-01-08 15:30');

    expect(deskDue($request, 'reply'))->toBe('2027-01-11 08:30')->and(deskDue($request, 'solve'))->toBe('2027-01-11 15:30');
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('request.clocks.from', 'all')->where('request.clocks.clocks.0.kind', 'reply')->where('request.clocks.clocks.0.target_minutes', 60)->where('request.clocks.clocks.0.due_at', '2027-01-11T07:30:00+00:00'));
});

it('leaves out a public holiday of the region of the service, and a day the company is closed', function () {
    app(TenantModules::class)->enable('absences');
    app()->forgetScopedInstances();
    $hours = deskHours(['region' => 'ba_fbih', 'company_days' => true]);
    deskTargets($hours);
    $request = ($this->ask)('2027-02-26 15:30');
    expect(deskDue($request, 'reply'))->toBe('2027-03-02 08:30');

    CompanyDay::query()->create(['day' => '2027-03-02', 'name' => 'Move of the office']);
    expect(deskDue(($this->ask)('2027-02-26 15:30'), 'reply'))->toBe('2027-03-03 08:30');
    deskHours(['region' => 'ba_fbih', 'company_days' => false], $hours);
    expect(deskDue(($this->ask)('2027-02-26 15:30'), 'reply'))->toBe('2027-03-02 08:30');
});

it('works without the module Absences by days entered by hand, whole and half ones', function () {
    $hours = deskHours(['days' => [['date' => '2027-03-01', 'name' => 'Holiday', 'spans' => []], ['date' => '2027-03-02', 'name' => 'Stock-taking', 'spans' => [['from' => '12:00', 'to' => '16:00']]]]]);
    deskTargets($hours);
    expect(deskDue(($this->ask)('2027-02-26 15:30'), 'reply'))->toBe('2027-03-02 12:30');
    // The region is offered by that module, and the page says what is missing.
    $this->actingAs($this->amra)->get('/service-desk/settings/targets')->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Targets', false)->where('holidays', false)->where('regions', [])->where('hours.0.days.1.spans', [['from' => '12:00', 'to' => '16:00']]));
    $this->post('/service-desk/settings/hours', deskHoursInput(['name' => 'Other', 'region' => 'ba_fbih']))->assertSessionHasErrors('region');
});

it('counts minutes that have passed in the night the clock is put forward', function () {
    deskTargets(deskHours(['week' => array_fill(0, 7, [['from' => '00:00', 'to' => '00:00']])]), ['high' => ['reply' => null, 'solve' => 480]]);
    expect(deskDue(($this->ask)('2027-03-27 22:00'), 'solve'))->toBe('2027-03-28 07:00');
});

it('lets the contract win over the customer and the customer over all, and says which it was', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', '2027-01-31');
    $hours = deskHours();
    deskTargets($hours, ['high' => ['reply' => 240, 'solve' => null]]);
    deskTargets($hours, ['high' => ['reply' => 120, 'solve' => null]], 'company', $this->demo);
    deskTargets($hours, ['high' => ['reply' => 60, 'solve' => null]], 'contract', $contract->id);

    $request = ($this->ask)('2027-01-29 08:00');
    expect(deskDue($request, 'reply'))->toBe('2027-01-29 09:00')->and(deskDue($request, 'solve'))->toBeNull();
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.clocks.from', 'contract')->where('request.clocks.contract', 'V-2027-01'));

    // The contract ended on 31 January: on 1 February the target of the customer counts, and after it is gone that for all.
    expect(deskDue(($this->ask)('2027-02-01 08:00'), 'reply'))->toBe('2027-02-01 10:00');
    $this->actingAs($this->amra)->delete('/service-desk/settings/targets/'.TargetSet::query()->where('scope', "company:{$this->demo}")->sole()->id)->assertSessionHasNoErrors();
    expect(deskDue(($this->ask)('2027-02-01 08:00'), 'reply'))->toBe('2027-02-01 12:00');
});

it('counts the last day of a contract in the time zone of the company', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', '2027-01-31');
    $always = deskHours(['week' => array_fill(0, 7, [['from' => '00:00', 'to' => '00:00']])]);
    deskTargets($always, ['high' => ['reply' => 60, 'solve' => null]], 'contract', $contract->id);

    // 23:30 UTC on 31 January is already February in Sarajevo.
    expect(($this->ask)('2027-01-31 23:59')->agreement['number'])->toBe('V-2027-01')
        ->and(($this->ask)('2027-02-01 00:30')->agreement)->toBeNull();
    $contract->update(['status' => 'closed']);
    expect(($this->ask)('2027-01-20 10:00')->agreement)->toBeNull();
});

it('counts a request that waited for its project from its arrival, by the contract it lands on', function () {
    $contract = deskContract($this->project, 'V-2027-01', $this->package, '2027-01-01', null);
    $hours = deskHours();
    deskTargets($hours, ['high' => ['reply' => 240, 'solve' => null]]);
    deskTargets($hours, ['high' => ['reply' => 60, 'solve' => null]], 'contract', $contract->id);
    deskPlace($this->demo, null);
    $request = ($this->ask)('2027-01-08 08:00');
    expect(deskDue($request, 'reply'))->toBe('2027-01-08 12:00');

    $this->travelTo(deskAt('2027-01-08 08:40'));
    $this->actingAs($this->amra)->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    expect(deskDue($request, 'reply'))->toBe('2027-01-08 09:00')->and(ServiceClock::query()->where('service_request_id', $request->id)->whereIn('kind', ServiceClock::KINDS)->count())->toBe(2);
});

it('keeps the target of open requests when it is changed, and gives the new one to new requests', function () {
    $hours = deskHours();
    $set = deskTargets($hours);
    $old = ($this->ask)('2027-01-08 09:00');
    $this->actingAs($this->amra)->put("/service-desk/settings/targets/{$set->id}", deskTargetsInput($hours, ['high' => ['reply' => 30, 'solve' => null]]))->assertSessionHasNoErrors();

    expect(deskDue(($this->ask)('2027-01-08 09:00'), 'reply'))->toBe('2027-01-08 09:30')
        ->and(deskDue($old, 'reply'))->toBe('2027-01-08 10:00')
        ->and($old->refresh()->agreement['targets']['high']['reply'])->toBe(60)
        ->and(AuditEntry::query()->where('action', 'servicedesk.targets_changed')->count())->toBe(2);
});

it('works without a clock while nothing is set', function () {
    $request = ($this->ask)('2027-01-08 09:00');
    expect(ServiceClock::query()->count())->toBe(0);
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.clocks', null));
    $this->actingAs($this->amra)->get('/service-desk/settings/targets')->assertInertia(fn (AssertableInertia $p) => $p->where('hours', [])->where('targets', []));
});

it('lets Selma read the target of a request, but neither read nor change the sets', function () {
    $hours = deskHours();
    $set = deskTargets($hours);
    $request = ($this->ask)('2027-01-08 09:00');
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.clocks.clocks.0.target_minutes', 60));

    $this->get('/service-desk/settings/targets')->assertForbidden();
    $this->post('/service-desk/settings/hours', deskHoursInput(['name' => 'Mine']))->assertForbidden();
    $this->put("/service-desk/settings/hours/{$hours->id}", deskHoursInput())->assertForbidden();
    $this->post('/service-desk/settings/targets', deskTargetsInput($hours))->assertForbidden();
    $this->put("/service-desk/settings/targets/{$set->id}", deskTargetsInput($hours))->assertForbidden();
    $this->delete("/service-desk/settings/targets/{$set->id}")->assertForbidden();
    $this->delete("/service-desk/settings/hours/{$hours->id}")->assertForbidden();
});

it('refuses a target of zero, hours that overlap, and a second set for the same', function () {
    $hours = deskHours();
    $this->actingAs($this->amra);
    $this->post('/service-desk/settings/targets', deskTargetsInput($hours, ['high' => ['reply' => 0, 'solve' => null]]))->assertSessionHasErrors('targets.high.reply');
    $this->post('/service-desk/settings/targets', deskTargetsInput($hours, ['high' => ['reply' => 1.5, 'solve' => null]]))->assertSessionHasErrors('targets.high.reply');
    $this->post('/service-desk/settings/targets', deskTargetsInput($hours, for: 'company', id: 'nobody'))->assertSessionHasErrors('for_id');
    $this->post('/service-desk/settings/targets', deskTargetsInput($hours, for: 'contract', id: null))->assertSessionHasErrors('for_id');
    deskTargets($hours);
    $this->post('/service-desk/settings/targets', deskTargetsInput($hours))->assertSessionHasErrors('for');

    $week = fn (array ...$spans): array => deskHoursInput(['name' => 'Other', 'week' => [$spans, [], [], [], [], [], []]]);
    $this->post('/service-desk/settings/hours', $week(['from' => '08:00', 'to' => '12:00'], ['from' => '11:00', 'to' => '16:00']))->assertSessionHasErrors('week.0');
    $this->post('/service-desk/settings/hours', $week(['from' => '16:00', 'to' => '08:00']))->assertSessionHasErrors('week.0');
    $this->post('/service-desk/settings/hours', $week())->assertSessionHasErrors('week');
    $this->post('/service-desk/settings/hours', deskHoursInput(['name' => 'Other', 'timezone' => 'Europe/Nowhere']))->assertSessionHasErrors('timezone');
    $this->post('/service-desk/settings/hours', deskHoursInput())->assertSessionHasErrors('name');
    // What targets are counted by cannot be removed.
    $this->delete("/service-desk/settings/hours/{$hours->id}")->assertSessionHasErrors('hours');
    // Written in any order, kept in order.
    $this->post('/service-desk/settings/hours', $week(['from' => '13:00', 'to' => '16:00'], ['from' => '08:00', 'to' => '12:00']))->assertSessionHasNoErrors();
    expect(ServiceHours::query()->where('name', 'Other')->sole()->week[0])->toEqual([[480, 720], [780, 960]]);
});

it('tells no customer of a target, by the page or in what is behind it', function () {
    deskTargets(deskHours());
    $request = ($this->ask)('2027-01-08 09:00');
    $page = $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertOk();
    expect(json_encode($page->viewData('page')))->not->toContain('due_at')->not->toContain('target')->not->toContain('agreement');
    $this->get('/service-desk/settings/targets')->assertNotFound();
});

it('sets hours and targets by the API as on the page, and knows none of another company', function () {
    $token = fn (string ...$scopes): array => ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($this->amra, 'Script', array_values($scopes), 30)['secret']];
    $write = $token('servicedesk:read', 'servicedesk:write');
    $hours = $this->postJson('/api/v1/service-desk/settings/hours', deskHoursInput(), $write)->assertCreated()->assertJsonPath('week.0.0.from', '08:00')->json('id');
    $set = $this->postJson('/api/v1/service-desk/settings/targets', deskTargetsInput(ServiceHours::query()->findOrFail($hours)), $write)->assertCreated()->assertJsonPath('for', 'all')->assertJsonPath('targets.high.reply', 60)->json('id');
    $this->getJson('/api/v1/service-desk/settings/hours', $write)->assertOk()->assertJsonPath('data.0.id', $hours);
    $this->getJson('/api/v1/service-desk/settings/targets', $write)->assertOk()->assertJsonPath('data.0.id', $set);
    $this->putJson("/api/v1/service-desk/settings/targets/{$set}", deskTargetsInput(ServiceHours::query()->findOrFail($hours), ['low' => ['reply' => 480, 'solve' => 4800]]), $write)->assertOk()->assertJsonPath('targets.low.solve', 4800);

    $read = $token('servicedesk:read');
    auth()->forgetGuards();
    $this->postJson('/api/v1/service-desk/settings/hours', deskHoursInput(['name' => 'Two']), $read)->assertForbidden();
    auth()->forgetGuards();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): array => [
        'hours' => $h = ServiceHours::query()->create(['name' => 'Foreign', 'timezone' => 'UTC', 'region' => 'none', 'company_days' => false, 'week' => array_fill(0, 7, []), 'days' => []])->id,
        'targets' => TargetSet::query()->create(['service_hours_id' => $h, 'scope' => 'all', 'targets' => [], 'warn_percent' => 75])->id,
    ]);
    $this->putJson("/api/v1/service-desk/settings/hours/{$foreign['hours']}", deskHoursInput(['name' => 'Mine now']), $write)->assertNotFound();
    $this->deleteJson("/api/v1/service-desk/settings/hours/{$foreign['hours']}", [], $write)->assertNotFound();
    $this->deleteJson("/api/v1/service-desk/settings/targets/{$foreign['targets']}", [], $write)->assertNotFound();
    $input = [...deskTargetsInput(ServiceHours::query()->findOrFail($hours)), 'service_hours_id' => $foreign['hours']];
    $this->putJson("/api/v1/service-desk/settings/targets/{$set}", $input, $write)->assertJsonValidationErrors('service_hours_id');
    expect(Arr::pluck($this->getJson('/api/v1/service-desk/settings/hours', $write)->json('data'), 'name'))->toBe(['Office']);

    $this->deleteJson("/api/v1/service-desk/settings/targets/{$set}", [], $write)->assertOk();
    $this->deleteJson("/api/v1/service-desk/settings/hours/{$hours}", [], $write)->assertOk();
    expect(ServiceHours::query()->count())->toBe(0);
});

it('refuses a target that would never be due', function () {
    $hours = deskHours();
    $this->actingAs($this->amra)->post('/service-desk/settings/targets', deskTargetsInput($hours, ['high' => ['reply' => 60, 'solve' => 525600]]))->assertSessionHasErrors('targets.high.solve')->assertSessionDoesntHaveErrors('targets.high.reply');
    expect(TargetSet::query()->count())->toBe(0);
    // Round the clock a year is a year.
    deskTargets(deskHours(['name' => 'Always', 'week' => array_fill(0, 7, [['from' => '00:00', 'to' => '00:00']])]), ['high' => ['reply' => 60, 'solve' => 525600]]);
});
