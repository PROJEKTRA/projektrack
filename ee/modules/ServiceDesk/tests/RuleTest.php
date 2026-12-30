<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Automation\Happened;
use App\Models\ProjectRole;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Run;
use Modules\Projects\Domain\ProjectMember;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\DeskAutomation;
use Modules\ServiceDesk\Domain\History;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/desk.php';

/*
 * Warned before a target is missed, and handed up (S-1911). Service from Monday to Friday, 08:00 to 16:00 in Sarajevo;
 * four hours to the first reply, a warning at 75 percent. 2 March 2027 is a Tuesday. All times are those of Sarajevo.
 */

beforeEach(function () {
    $this->travelTo('2027-02-22 07:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    app(TenantModules::class)->enable('automation');
    app()->forgetScopedInstances();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->tarik = deskUser('service_agent', 'Tarik Head');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->selma, $this->tarik, $this->amra);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->kind = deskKind('Fault');
    $this->targets = deskTargets(deskHours(), ['high' => ['reply' => 240, 'solve' => null], 'highest' => ['reply' => 240, 'solve' => null]]);
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
    $this->ask = function (string $at = '2027-03-02 08:00'): ServiceRequest {
        ($this->at)($at);

        return deskAsk($this->lena, 'Printer does not print', ['request_type_id' => $this->kind->id]);
    };
    /** The scheduler of a minute: first the clocks, then the runs that wait. */
    $this->minute = function (string $at): void {
        ($this->at)($at);
        $this->artisan('projektrack:servicedesk:clocks')->assertSuccessful();
        $this->artisan('projektrack:automation:due')->assertSuccessful();
    };
    $this->queue = function (string $name, array $more = []): ServiceQueue {
        $this->actingAs($this->amra)->post('/service-desk/queues', ['name' => $name, 'filter' => [], 'sort' => 'due', ...$more])->assertSessionHasNoErrors();

        return ServiceQueue::query()->where('name', $name)->sole();
    };
    $this->rule = fn (string $trigger, array $steps, array $on = [], ?User $by = null): Rule => deskRule($by ?? $this->amra, $trigger, $steps, $on);
    $this->holds = fn (User $who, ServiceQueue $queue): array => array_column($this->actingAs($who)->get("/service-desk?queue={$queue->id}")->assertOk()->inertiaProps('requests.rows'), 'number');
});

/** @param list<array{do: string, settings: array<string, mixed>}> $steps */
function deskRule(User $by, string $trigger, array $steps, array $on = []): Rule
{
    $name = 'Rule '.(Rule::query()->count() + 1);
    test()->actingAs($by)->post('/automation', ['name' => $name, 'project_id' => null, 'trigger' => $trigger, 'on' => $on, 'query' => '', 'steps' => $steps])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->where('name', $name)->sole();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

function ruleTold(User $person): int
{
    return Notification::sent($person, RuleNotice::class)->count();
}

/** @return list<array{0: string, 1: string}> kind and time by the clock in Sarajevo */
function ruleHistory(ServiceRequest $request, string ...$kinds): array
{
    return collect(app(History::class)->of($request))->whereIn('kind', $kinds)->map(fn (array $e): array => [$e['kind'], (new DateTimeImmutable($e['at']))->setTimezone(new DateTimeZone('Europe/Sarajevo'))->format('H:i')])->values()->all();
}

it('tells its person once when a target is close, and shows it at the top of the queue', function () {
    ($this->rule)('servicedesk.target_warning', [['do' => 'automation.notify', 'settings' => ['to' => ['work.assignee'], 'text' => '{{request.number}} of {{request.customer}}: {{request.target}}']]], ['target' => 'reply']);
    $calm = ($this->ask)('2027-03-01 08:00');
    deskReply($this->selma, $calm, 'We look at it.');
    $request = ($this->ask)();
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take");
    ($this->minute)('2027-03-02 10:59');
    expect(ruleTold($this->selma))->toBe(0);
    ($this->minute)('2027-03-02 11:00');
    ($this->minute)('2027-03-02 11:01');
    expect(ruleTold($this->selma))->toBe(1)
        ->and(Notification::sent($this->selma, RuleNotice::class)->sole()->arguments()['text'])->toBe("{$request->label()} of Demo d.o.o.: Prvi odgovor")
        ->and(array_column($this->actingAs($this->selma)->get('/service-desk?queue=open')->inertiaProps('requests.rows'), 'number')[0])->toBe($request->label());
});

it('sets the priority and tells the head of the queue when a target was missed, once', function () {
    $queue = ($this->queue)('Demo', ['filter' => ['company_id' => $this->demo], 'head_id' => $this->tarik->id]);
    $rule = ($this->rule)('servicedesk.target_missed', [
        ['do' => 'work.edit', 'settings' => ['priority' => 'highest']],
        ['do' => 'automation.notify', 'settings' => ['to' => ['servicedesk.head'], 'text' => 'Missed']],
    ], ['target' => 'reply', 'queue' => $queue->id]);
    $request = ($this->ask)();
    foreach (['2027-03-02 12:00', '2027-03-02 12:01', '2027-03-02 12:02'] as $at) {
        ($this->minute)($at);
    }
    expect(Issue::query()->findOrFail($request->issue_id)->priority)->toBe('highest')->and(ruleTold($this->tarik))->toBe(1)
        ->and(Run::query()->where('automation_rule_id', $rule->id)->count())->toBe(1)
        ->and(ruleHistory($request, 'target_missed'))->toBe([['target_missed', '12:00']]);
});

it('hands the request to the next queue after another hour without an answer, and not when one was given', function () {
    $second = ($this->queue)('Second level', ['handed_only' => true, 'head_id' => $this->tarik->id]);
    ($this->rule)('servicedesk.target_missed', [
        ['do' => 'servicedesk.hand', 'settings' => ['to' => "queue:{$second->id}", 'after' => '60']],
        ['do' => 'automation.notify', 'settings' => ['to' => ['servicedesk.head'], 'text' => 'Second level']],
    ], ['target' => 'reply']);
    $request = ($this->ask)();
    $answered = ($this->ask)();
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take");
    ($this->minute)('2027-03-02 12:01');
    ($this->minute)('2027-03-02 12:50');
    deskReply($this->selma, $answered, 'We come today.')->assertSessionHasNoErrors();
    ($this->minute)('2027-03-02 12:59');
    expect(($this->holds)($this->selma, $second))->toBe([]);
    ($this->minute)('2027-03-02 13:00');

    expect(($this->holds)($this->selma, $second))->toBe([$request->label()])
        ->and(Issue::query()->findOrFail($request->issue_id)->assignee_id)->toBeNull()
        ->and(ruleHistory($request, 'handed'))->toBe([['handed', '13:00']])
        ->and(collect(app(History::class)->of($request))->firstWhere('kind', 'handed')['data'])->toEqual(['queue' => 'Second level', 'who' => null, 'rule' => 'Rule 1'])
        ->and(ruleHistory($answered, 'handed'))->toBe([]);
});

it('warns of nothing while the customer has to answer, and goes on with the hours that were left', function () {
    $second = ($this->queue)('Second level', ['handed_only' => true]);
    $warned = ($this->rule)('servicedesk.target_warning', [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Close']]], ['target' => 'solve']);
    ($this->rule)('servicedesk.target_missed', [['do' => 'servicedesk.hand', 'settings' => ['to' => "queue:{$second->id}", 'after' => '60']]], ['target' => 'solve']);
    $this->targets->delete();
    deskTargets(ServiceHours::query()->sole(), ['high' => ['reply' => null, 'solve' => 240]]);
    $request = ($this->ask)();
    ($this->at)('2027-03-02 10:00');
    deskReply($this->selma, $request, 'Which printer?', true)->assertSessionHasNoErrors();
    ($this->minute)('2027-03-02 11:00');
    expect(Run::query()->where('automation_rule_id', $warned->id)->count())->toBe(0);
    $answer = fn (string $at) => [($this->at)($at), $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Room 2.'])->assertSessionHasNoErrors()];
    $answer('2027-03-02 13:00');
    ($this->minute)('2027-03-02 13:59');
    expect(Run::query()->where('automation_rule_id', $warned->id)->count())->toBe(0);
    ($this->minute)('2027-03-02 14:00');
    expect(Run::query()->where('automation_rule_id', $warned->id)->count())->toBe(1);

    // Missed at 15:00. After half an hour of the second level it waits for the customer again until the next morning.
    ($this->minute)('2027-03-02 15:01');
    ($this->at)('2027-03-02 15:30');
    deskReply($this->selma, $request, 'And the room?', true)->assertSessionHasNoErrors();
    ($this->minute)('2027-03-03 08:30');
    $answer('2027-03-03 09:00');
    ($this->minute)('2027-03-03 09:29');
    expect(($this->holds)($this->selma, $second))->toBe([]);
    ($this->minute)('2027-03-03 09:30');
    expect(($this->holds)($this->selma, $second))->toBe([$request->label()]);
});

it('warns at ten in the morning, not in the night', function () {
    $rule = ($this->rule)('servicedesk.target_warning', [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Close']]], ['target' => 'reply']);
    $request = ($this->ask)('2027-03-02 15:00');
    ($this->minute)('2027-03-02 23:00');
    ($this->minute)('2027-03-03 09:59');
    expect(Run::query()->where('automation_rule_id', $rule->id)->count())->toBe(0);
    ($this->minute)('2027-03-03 10:00');
    expect(Run::query()->where('automation_rule_id', $rule->id)->count())->toBe(1)->and(ruleHistory($request, 'target_warning'))->toBe([['target_warning', '10:00']]);
});

it('keeps warning and miss with their true times when the server stood still, tells the later one and runs each rule once', function () {
    $rules = array_map(fn (string $what): Rule => ($this->rule)("servicedesk.target_{$what}", [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => $what]]], ['target' => 'reply']), ['warning', 'missed']);
    $request = ($this->ask)();
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take");
    ($this->minute)('2027-03-02 10:30');
    ($this->minute)('2027-03-02 12:30');
    ($this->minute)('2027-03-02 12:31');

    expect(ruleHistory($request, 'target_warning', 'target_missed'))->toBe([['target_warning', '11:00'], ['target_missed', '12:00']])
        ->and(Notification::sent($this->selma, StaffNotice::class)->map(fn (StaffNotice $n): string => $n->message())->all())->toBe(['servicedesk:notice.target_reply_missed'])
        ->and(array_map(fn (Rule $r): int => Run::query()->where('automation_rule_id', $r->id)->count(), $rules))->toBe([1, 1]);
});

it('runs a rule once when nobody has taken a request for a time', function () {
    $this->targets->delete();
    deskTargets(ServiceHours::query()->sole(), ['high' => ['reply' => 240, 'solve' => null]], more: ['nobody_minutes' => 30]);
    $rule = ($this->rule)('servicedesk.nobody', [['do' => 'servicedesk.hand', 'settings' => ['to' => $this->tarik->id]]], ['priority' => 'high']);
    $free = ($this->ask)();
    $taken = ($this->ask)();
    ($this->at)('2027-03-02 08:20');
    $this->actingAs($this->selma)->post("/service-desk/requests/{$taken->id}/take");
    ($this->minute)('2027-03-02 08:30');
    expect(Run::query()->count())->toBe(0);
    ($this->minute)('2027-03-02 08:31');
    // Given back later: it was told already.
    ($this->at)('2027-03-02 09:00');
    app(Issues::class)->change((string) $free->issue_id, ['assignee_id' => null], null, null, $this->amra);
    ($this->minute)('2027-03-02 11:00');

    expect(Run::query()->where('automation_rule_id', $rule->id)->count())->toBe(1)
        ->and(ruleHistory($free, 'nobody', 'handed'))->toBe([['nobody', '08:30'], ['handed', '08:31']])
        ->and(collect(app(History::class)->of($free))->firstWhere('kind', 'handed')['data']['who'])->toBe('Tarik Head')
        ->and(Issue::query()->findOrFail($taken->issue_id)->assignee_id)->toBe($this->selma->id)
        // It is no target of the customer: neither the page nor the list counts it.
        ->and(array_column(app(Clocks::class)->of($taken->refresh())['clocks'], 'kind'))->toBe(['reply', 'solve']);
});

it('raises none of it without targets, and tells no customer', function () {
    ($this->rule)('servicedesk.target_missed', [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Missed']]]);
    $request = ($this->ask)();
    ($this->minute)('2027-03-02 12:01');
    $page = $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertOk()->getContent();
    expect($page)->not->toContain('target')->not->toContain('missed')->and(ruleTold($this->lena))->toBe(0)->and(Notification::sent($this->lena, StaffNotice::class))->toHaveCount(0);

    $this->targets->delete();
    $runs = Run::query()->count();
    ($this->ask)('2027-03-03 08:00');
    ($this->minute)('2027-03-03 15:00');
    expect(Run::query()->count())->toBe($runs);
});

it('tells who leads the project of the customer when a request that waits for a place is late', function () {
    $lead = deskUser('service_agent', 'Emir Lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    $this->project->update(['status' => 'closed']);
    $rule = ($this->rule)('servicedesk.target_missed', [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'Missed']]]);
    $request = ($this->ask)();
    ($this->minute)('2027-03-02 12:01');
    expect($request->unplaced())->toBeTrue()
        ->and(Notification::sent($lead, StaffNotice::class)->map(fn (StaffNotice $n): string => $n->message())->all())->toContain('servicedesk:notice.target_reply_missed')
        // Without a task there is nothing a rule could do.
        ->and(Run::query()->where('automation_rule_id', $rule->id)->count())->toBe(0);
});

it('lets a rule hand on only what its owner may assign, and to nobody outside the project', function () {
    $other = deskUser('employee', 'Emir Elsewhere');
    $hand = fn (string $to, User $as) => app(DeskAutomation::class)->act('servicedesk.hand', ['to' => $to, 'after' => ''], new Happened('servicedesk.target_missed', $this->request->issue_id, $this->project->id, null, ['target' => 'reply']), $as, false);
    $this->request = ($this->ask)();
    expect(fn () => $hand($this->tarik->id, $other))->toThrow(HttpException::class)
        ->and(fn () => $hand($other->id, $this->amra))->toThrow(ValidationException::class)
        ->and(Issue::query()->findOrFail($this->request->issue_id)->assignee_id)->toBeNull();
    $foreign = '01HZZZZZZZZZZZZZZZZZZZZZZZ';
    $this->actingAs($this->amra)->post('/service-desk/queues', ['name' => 'X', 'filter' => [], 'sort' => 'due', 'head_id' => $foreign])->assertSessionHasErrors('head_id');
});
