<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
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
        ->and($hours['periods'])->toEqual([['period' => 'month', 'from' => '2027-03-01', 'to' => '2027-03-31', 'minutes' => 600, 'used_minutes' => 480, 'waiting_minutes' => 90, 'left_minutes' => 120, 'part' => false]])
        ->and($this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0.quotas.0'))->toMatchArray(['used_minutes' => 480, 'waiting_minutes' => 90, 'left_minutes' => 120]);
    // Who leads the project gets the warnings of these hours, so the lead reads them too; the page of the project stays as it is.
    expect(($this->reads)($this->mirza, $request))->toEqual($hours)->and($this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0.quotas'))->toBeEmpty();
    // Who sees no budgets reads nothing until they are used up, then only whom to ask. The customer reads nothing at all.
    expect(($this->reads)($this->emir, $request))->toBeNull();
    ($this->work)('2027-03-10', 120);
    expect(($this->reads)($this->emir, $request))->toBe(['contract' => 'Support 2027', 'not_running' => null, 'periods' => null, 'ask' => 'Mirza Lead'])
        ->and($this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertOk()->inertiaProps('request'))->not->toHaveKey('hours');
});

it('offers no hours of a contract that has ended, is closed or has not started, and says when it covers only part of the month', function () {
    $request = deskAsk($this->lena);
    ($this->plan)();
    $says = function (array $contract, $who): ?array {
        $this->contract->update(['status' => 'active', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', ...$contract]);
        app()->forgetScopedInstances();

        return ($this->reads)($who, $this->request);
    };
    $this->request = $request;
    $none = fn (string $why, ?string $on): array => ['contract' => 'Support 2027', 'not_running' => ['why' => $why, 'on' => $on], 'periods' => null, 'ask' => null];
    // It is 10 March: the last day still counts, the day after does not, and everybody on the request reads why.
    expect($says(['end_date' => '2027-03-10'], $this->amra)['periods'][0]['left_minutes'])->toBe(600)
        ->and($says(['end_date' => '2027-03-09'], $this->amra))->toBe($none('ended', '2027-03-09'));
    // The page of the project and its API say the same, and keep what was used (F5).
    $page = $this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0');
    expect($page['not_running'])->toBe(['why' => 'ended', 'on' => '2027-03-09'])->and($page['quotas'][0]['used_minutes'])->toBe(0);
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->amra, 'Script', ['projects:read'], 30)['secret'];
    auth()->forgetGuards();
    $this->getJson("/api/v1/projects/{$this->project->id}/contracts/{$this->contract->id}/quotas", ['Authorization' => "Bearer {$secret}"])->assertOk()
        ->assertJsonPath('not_running', ['why' => 'ended', 'on' => '2027-03-09'])->assertJsonPath('quotas.0.used_minutes', 0);
    auth()->forgetGuards();
    expect($says(['end_date' => '2027-03-10'], $this->amra))->not->toBeNull()
        ->and($this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0.not_running'))->toBeNull()
        ->and($says(['end_date' => '2027-03-09'], $this->emir))->toBe($none('ended', '2027-03-09'))
        ->and($says(['status' => 'closed'], $this->amra))->toBe($none('closed', null))
        ->and($says(['start_date' => '2027-03-11'], $this->amra))->toBe($none('not_started', '2027-03-11'))
        // Full hours all the same, as the page of the project says.
        ->and($says(['start_date' => '2027-03-05'], $this->amra)['periods'][0])->toMatchArray(['minutes' => 600, 'left_minutes' => 600, 'part' => true]);
});
