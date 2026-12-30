<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\ProjectRole;
use App\Modules\TenantModules;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\RoleQuotas;
use Modules\Timesheets\Domain\Timesheets;

require_once __DIR__.'/desk.php';

/* S-1908: what requests have used up of the hours of their contract. */

beforeEach(function () {
    $this->travelTo('2027-03-10 08:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    app(TenantModules::class)->enable('timesheets');
    $this->emir = deskUser('service_agent', 'Emir Service');
    $this->mirza = deskUser('project_lead', 'Mirza Lead');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->emir);
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->mirza->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->sole()->id]);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->contract = deskContract($this->project, 'Support 2027', $this->package, '2027-01-01', '2027-12-31');
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->plan = fn () => app(RoleQuotas::class)->put($this->contract, [['job_role_id' => null, 'period' => 'month', 'minutes' => 600]], $this->amra);
    $this->work = function (string $day, int $minutes, bool $approve = true): void {
        $entry = app(Timesheets::class)->book($this->emir, $this->package->id, $day, $minutes, 'Support '.$day) ?? throw new LogicException('Not booked.');
        app(Timesheets::class)->submitWeek($this->emir, $day);
        $approve && app(Timesheets::class)->approve($this->amra, [$entry->id]);
        app()->forgetScopedInstances();
    };
    $this->reads = fn ($who, $request) => $this->actingAs($who)->get("/service-desk/requests/{$request->id}")->assertOk()->inertiaProps('request.hours');
});

it('says on the request what is used, waits and is left, and the page of the project says the same', function () {
    $request = deskAsk($this->lena);
    // Nothing planned: nothing stands there.
    expect(($this->reads)($this->amra, $request))->toBeNull();
    ($this->plan)();
    ($this->work)('2027-03-01', 480);
    ($this->work)('2027-03-09', 90, false);
    $hours = ($this->reads)($this->amra, $request);
    expect($hours)->toMatchArray(['contract' => 'Support 2027', 'ask' => null])
        ->and($hours['periods'])->toEqual([['period' => 'month', 'from' => '2027-03-01', 'to' => '2027-03-31', 'minutes' => 600, 'used_minutes' => 480, 'waiting_minutes' => 90, 'left_minutes' => 120]])
        ->and($this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0.quotas.0'))->toMatchArray(['used_minutes' => 480, 'waiting_minutes' => 90, 'left_minutes' => 120]);
    // Who leads the project gets the warnings of these hours, so the lead reads them too; the page of the project stays as it is.
    expect(($this->reads)($this->mirza, $request))->toEqual($hours)->and($this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0.quotas'))->toBeEmpty();
    // Who sees no budgets reads nothing until they are used up, then only whom to ask. The customer reads nothing at all.
    expect(($this->reads)($this->emir, $request))->toBeNull();
    ($this->work)('2027-03-10', 120);
    expect(($this->reads)($this->emir, $request))->toBe(['contract' => 'Support 2027', 'periods' => null, 'ask' => 'Mirza Lead'])
        ->and($this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertOk()->inertiaProps('request'))->not->toHaveKey('hours');
});
