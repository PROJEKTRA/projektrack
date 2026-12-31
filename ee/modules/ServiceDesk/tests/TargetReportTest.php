<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Modules\TenantModules;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';

/*
 * How many targets were met, by customer and contract (S-1907). Service from Monday to Friday, 08:00 to 16:00 in
 * Sarajevo; for "high" a reply within 60 and a solution within 480 minutes. All times are those of Sarajevo.
 */

beforeEach(function () {
    $this->travelTo('2027-01-04 07:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->mirza = deskUser('project_lead', 'Mirza Lead');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->mirza, $this->amra);
    $this->contract = deskContract($this->project, 'Support 2027', $this->package, '2027-01-01', '2027-12-31');
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->kind = deskKind('Fault');
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
    $this->ask = function (string $at, ?string $subject = null): ServiceRequest {
        ($this->at)($at);

        return deskAsk($this->lena, $subject ?? 'Printer does not print', ['request_type_id' => $this->kind->id]);
    };
    $this->reply = function (ServiceRequest $request, string $at, bool $wait = false): void {
        ($this->at)($at);
        deskReply($this->mirza, $request, 'We look at it', $wait)->assertSessionHasNoErrors();
    };
    $this->reads = function ($who, string $query = ''): AssertableInertia|array {
        app()->forgetScopedInstances();

        return $this->actingAs($who)->get("/service-desk/reports/targets?{$query}")->assertOk()->inertiaProps();
    };
    $this->february = 'from=2027-02-01&to=2027-02-28';
});

/** Clocks as they are after so many first replies: those in time used 30 minutes, the late ones 90. */
function trReplies(ServiceRequest $like, int $met, int $late, string $at = '2027-02-10 10:00'): void
{
    $day = deskAt($at)->utc();
    foreach (range(1, $met + $late) as $i) {
        $request = $like->replicate(['number', 'sent_key', 'issue_id'])->fill(['number' => 5000 + ServiceRequest::query()->count(), 'issue_id' => $like->issue_id]);
        $request->save();
        ServiceClock::query()->create(['service_request_id' => $request->id, 'service_hours_id' => ServiceClock::query()->firstOrFail()->service_hours_id, 'kind' => 'reply', 'target_minutes' => 60, 'used_minutes' => $i <= $met ? 30 : 90, 'missed_at' => $i <= $met ? null : $day, 'ended_at' => $day]);
        ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => 'staff', 'author_name' => 'Mirza', 'body' => 'We look at it', 'written_at' => $day]);
    }
}

it('says by contract how many first replies of a month were in time, and counts an open one as late once its time has run out', function () {
    deskTargets(deskHours(), ['high' => ['reply' => 60, 'solve' => null]]);
    $open = ($this->ask)('2027-02-26 09:00', 'Still open');
    trReplies($open, 38, 2);
    // It still has its hour: it counts in no month yet.
    expect(($this->reads)($this->mirza, $this->february)['rows'])->toEqual([[
        'company_id' => $this->demo, 'company' => 'Demo d.o.o.', 'contract_id' => $this->contract->id, 'contract' => 'Support 2027',
        'reply' => ['met' => 38, 'due' => 40, 'late' => 2, 'percent' => 95.0], 'solve' => ['met' => 0, 'due' => 0, 'late' => 0, 'percent' => null], 'median_reply_minutes' => 30,
    ]]);
    // Nobody has looked since, and in March it is still a miss of February.
    ($this->at)('2027-03-03 09:00');
    expect(($this->reads)($this->mirza, $this->february)['rows'][0]['reply'])->toEqual(['met' => 38, 'due' => 41, 'late' => 3, 'percent' => 92.7])
        ->and(($this->reads)($this->mirza)['rows'])->toBe([]);
    ($this->reply)($open, '2027-03-03 09:30');
    expect(($this->reads)($this->mirza, $this->february)['rows'][0]['reply'])->toEqual(['met' => 38, 'due' => 41, 'late' => 3, 'percent' => 92.7]);
    // As a file with the same numbers, the time zone and the day.
    $file = $this->get("/service-desk/reports/targets/export?format=csv&{$this->february}")->assertOk()->getContent();
    expect($file)->toContain('"Demo d.o.o.";"Support 2027";"38";"41";"92.7";"0";"0";"";"0:30";"2027-02-01";"2027-02-28";"Europe/Sarajevo";"2027-03-03"');
});

it('takes a reply at the last minute as in time and one a minute later as late, by the target each began with', function () {
    $hours = deskHours();
    deskTargets($hours, ['high' => ['reply' => 240, 'solve' => null]]);
    [$first, $second] = [($this->ask)('2027-02-08 08:00', 'First'), ($this->ask)('2027-02-09 08:00', 'Second')];
    ($this->reply)($first, '2027-02-08 12:00');
    ($this->reply)($second, '2027-02-09 12:01');
    // The target is one hour since: those of before keep their four.
    ($this->at)('2027-02-14 09:00');
    deskTargets($hours, ['high' => ['reply' => 60, 'solve' => null]], 'company', $this->demo);
    $third = ($this->ask)('2027-02-15 08:00', 'Third');
    ($this->reply)($third, '2027-02-15 10:00');
    $row = ($this->reads)($this->mirza, $this->february)['rows'][0];
    // Of three a percentage would say more than is known.
    expect($row['reply'])->toEqual(['met' => 1, 'due' => 3, 'late' => 2, 'percent' => null])->and($row['median_reply_minutes'])->toBe(240);
    $late = ($this->reads)($this->mirza, "{$this->february}&late=reply&company_id={$this->demo}&contract_id={$this->contract->id}")['late'];
    expect(array_map(fn (array $r): array => [$r['subject'], $r['target_minutes'], $r['late_minutes']], $late['requests']))->toBe([['Third', 60, 60], ['Second', 240, 1]]);
});

it('keeps a miss and the target that was missed when the priority changes afterwards (F1)', function () {
    deskTargets(deskHours(), ['high' => ['reply' => 60, 'solve' => null], 'low' => ['reply' => 240, 'solve' => null]]);
    $to = function (ServiceRequest $request, string $priority, string $at): void {
        ($this->at)($at);
        $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['priority' => $priority])->assertSessionHasNoErrors();
    };
    // Nobody answers until 09:30: missed at 09:00. "Normal" has no target, "low" has four hours.
    $none = ($this->ask)('2027-02-08 08:00', 'None');
    $to($none, 'normal', '2027-02-08 09:30');
    $longer = ($this->ask)('2027-02-09 08:00', 'Longer');
    $to($longer, 'low', '2027-02-09 09:30');
    // Before it is missed the new priority counts.
    $early = ($this->ask)('2027-02-10 08:00', 'Early');
    $to($early, 'low', '2027-02-10 08:30');
    foreach ([[$none, '2027-02-08'], [$longer, '2027-02-09'], [$early, '2027-02-10']] as [$request, $day]) {
        ($this->reply)($request, "{$day} 10:30");
    }
    expect(($this->reads)($this->mirza, $this->february)['rows'][0]['reply'])->toEqual(['met' => 1, 'due' => 3, 'late' => 2, 'percent' => null]);
    $late = ($this->reads)($this->mirza, "{$this->february}&late=reply&company_id={$this->demo}&contract_id={$this->contract->id}")['late'];
    expect(array_map(fn (array $r): array => [$r['subject'], $r['target_minutes'], $r['late_minutes']], $late['requests']))->toBe([['Longer', 60, 90], ['None', 60, 90]]);
});

it('counts no first reply for a request that was solved without one (F2)', function () {
    deskTargets(deskHours());
    $solved = fn (ServiceRequest $request, string $at) => [($this->at)($at), $this->actingAs($this->amra)->post("/tasks/{$request->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors()];
    $quiet = ($this->ask)('2027-02-08 08:00', 'Quiet');
    $solved($quiet, '2027-02-08 08:10');
    $row = ($this->reads)($this->mirza, $this->february)['rows'][0];
    expect($row['reply']['due'])->toBe(0)->and($row['median_reply_minutes'])->toBeNull()->and($row['solve'])->toMatchArray(['met' => 1, 'due' => 1]);
    // What staff write later was no first reply within ten minutes.
    ($this->reply)($quiet, '2027-02-09 08:00');
    // One that ran out before it was solved stays late, and tells nothing of the time to a reply.
    $solved(($this->ask)('2027-02-10 08:00', 'Late'), '2027-02-10 10:00');
    ($this->reply)(($this->ask)('2027-02-11 08:00', 'Answered'), '2027-02-11 08:30');
    $row = ($this->reads)($this->mirza, $this->february)['rows'][0];
    expect($row['reply'])->toEqual(['met' => 1, 'due' => 2, 'late' => 1, 'percent' => null])->and($row['median_reply_minutes'])->toBe(30);
});

it('counts no first reply for a reminder of a rule', function () {
    deskTargets(deskHours());
    app(TenantModules::class)->enable('automation');
    app(Desk::class)->save(['rules_close' => true], $this->amra);
    $wait = ['do' => 'servicedesk.wait', 'settings' => ['days' => '5']];
    $text = ['text_bs' => 'Molimo odgovor.', 'text_en' => 'Please answer.'];
    deskRule($this->amra, 'servicedesk.waiting', [$wait, ['do' => 'servicedesk.remind', 'settings' => $text], $wait, ['do' => 'servicedesk.close', 'settings' => $text]]);
    $this->actingAs($this->amra)->put('/service-desk/settings/statuses', ['statuses' => [['workflow_id' => deskIssueWorkflow(), 'status' => 'doing', 'public_status' => 'waiting', 'pauses' => true]]])->assertSessionHasNoErrors();
    $request = ($this->ask)('2027-02-08 08:00', 'Quiet');
    ($this->at)('2027-02-08 08:10');
    $this->actingAs($this->amra)->post("/tasks/{$request->issue_id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    expect($request->refresh()->public_status)->toBe('waiting');
    foreach (['2027-02-15 08:10', '2027-02-22 08:10'] as $at) {
        ($this->at)($at);
        $this->artisan('projektrack:automation:due')->assertSuccessful();
    }
    expect($request->refresh()->rule_closed_at)->not->toBeNull()->and(ServiceMessage::query()->whereNotNull('rule')->count())->toBe(2);
    $row = ($this->reads)($this->mirza, $this->february)['rows'][0];
    expect($row['reply']['due'])->toBe(0)->and($row['median_reply_minutes'])->toBeNull()->and($row['solve'])->toMatchArray(['met' => 1, 'due' => 1]);
});

it('takes a request that is opened again out of the month it was solved in (F6)', function () {
    deskTargets(deskHours(), ['high' => ['reply' => null, 'solve' => 480]]);
    $request = ($this->ask)('2027-02-10 08:00');
    ($this->at)('2027-02-10 10:00');
    $this->actingAs($this->amra)->post("/tasks/{$request->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    expect(($this->reads)($this->mirza, $this->february)['rows'][0]['solve'])->toMatchArray(['met' => 1, 'due' => 1]);
    ($this->at)('2027-03-03 08:00');
    $this->actingAs($this->amra)->post("/tasks/{$request->issue_id}/move", ['status' => 'todo'])->assertSessionHasNoErrors();
    expect(($this->reads)($this->mirza, $this->february)['rows'])->toBe([]);
});

it('lists the late ones with why their time stood still', function () {
    deskTargets(deskHours());
    $request = ($this->ask)('2027-02-08 08:00');
    ($this->reply)($request, '2027-02-08 08:30', true);
    ($this->at)('2027-02-09 08:00');
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Here it is'])->assertSessionHasNoErrors();
    ($this->at)('2027-02-10 09:00');
    $late = ($this->reads)($this->mirza, "{$this->february}&late=solve&company_id={$this->demo}&contract_id={$this->contract->id}")['late'];
    // 30 minutes before the question, a day of eight hours after the answer, and one more hour: 90 over 480.
    expect($late['requests'])->toHaveCount(1)->and($late['requests'][0])->toMatchArray(['number' => $request->label(), 'used_minutes' => 570, 'late_minutes' => 90, 'ended_at' => null])
        ->and($late['requests'][0]['pauses'])->toBe([['why' => 'waiting', 'status' => null, 'from' => '2027-02-08T07:30:00+00:00', 'to' => '2027-02-09T07:00:00+00:00']]);
});

it('shows each person the requests of their projects only, no figures by person, and the portal nothing', function () {
    // Nobody has had a target: the page says where they are set.
    expect(($this->reads)($this->mirza))->toMatchArray(['any' => false, 'rows' => [], 'may' => ['kinds' => false, 'targets' => false, 'settings' => false]]);
    deskTargets(deskHours());
    $other = deskCustomer('Other d.o.o.');
    [$project, $package] = deskProject($other, 'Other support', $this->amra);
    deskPlace($other, $project->id, $package->id);
    $emir = deskPerson(deskContact($other, 'Emir'));
    ($this->reply)(($this->ask)('2027-02-08 08:00'), '2027-02-08 08:10');
    $theirs = deskAsk($emir, 'Not for Mirza', ['request_type_id' => $this->kind->id]);
    ($this->at)('2027-02-12 09:00');

    expect(array_column(($this->reads)($this->mirza, $this->february)['rows'], 'company'))->toBe(['Demo d.o.o.'])
        ->and(($this->reads)($this->mirza, "{$this->february}&late=reply&company_id={$other}")['late']['requests'])->toBe([])
        ->and(array_column(($this->reads)($this->amra, $this->february)['rows'], 'company'))->toBe(['Demo d.o.o.', 'Other d.o.o.'])
        ->and(json_encode(($this->reads)($this->amra, "{$this->february}&late=reply&company_id={$other}")['late']))->toContain($theirs->label())->not->toContain('Emir');
    $this->actingAs(deskUser('service_agent', 'Selma Service'))->get('/service-desk/reports/targets')->assertForbidden();
    $this->actingAs($this->lena)->get('/service-desk/reports/targets')->assertNotFound();

    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->amra, 'Script', ['servicedesk:read'], 30)['secret'];
    auth()->forgetGuards();
    $with = ['Authorization' => "Bearer {$secret}"];
    $this->getJson("/api/v1/service-desk/reports/targets?{$this->february}", $with)->assertOk()->assertJsonPath('rows.0.reply.met', 1)->assertJsonCount(2, 'rows');
    $this->get("/api/v1/service-desk/reports/targets/export?{$this->february}", $with)->assertOk();
});
