<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Modules\TenantModules;
use Inertia\Testing\AssertableInertia;
use Modules\Invoices\Domain\Invoices;
use Modules\Rates\Domain\Rates;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceReports\Domain\Reports;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueTypes;

require_once __DIR__.'/desk.php';

/* Time on a request goes into the timesheet, the service report and the invoice, once (S-1905). */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    foreach (['rates', 'service_reports', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->amra);
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->selma, $this->amra);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->book = fn (ServiceRequest $r, int $minutes, array $more = []) => $this->actingAs($this->selma)->post("/service-desk/requests/{$r->id}/time", ['date' => '2027-02-15', 'minutes' => $minutes, ...$more]);
});

/** Hands in and approves everything of Selma, and gives the lines of the report of the month. */
function timeReport(): array
{
    app(Timesheets::class)->submitWeek(test()->selma, '2027-02-15');
    app(Timesheets::class)->approve(test()->amra, TimeEntry::query()->where('status', 'submitted')->pluck('id')->all());
    app()->forgetScopedInstances();

    return app(Reports::class)->generate(test()->project->id, '2027-02-01', '2027-02-28', false, test()->amra)->content()['lines'];
}

it('books minutes on the package of the request, and the report says what the customer knows', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['title' => 'Change the drum'])->assertSessionHasNoErrors();
    ($this->book)($request, 45)->assertSessionHasNoErrors();

    $entry = TimeEntry::query()->sole();
    expect($entry->duration_minutes)->toBe(45)->and($entry->work_package_id)->toBe($this->package->id)->and($entry->work_date->toDateString())->toBe('2027-02-15')->and($entry->user_id)->toBe($this->selma->id);
    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.time.minutes', 45)->where('request.time.book', true)->where('request.time.today', '2027-02-15'));
    $lines = timeReport();
    expect(array_column($lines, 'description'))->toBe(['R-1001: Printer does not print'])->and(array_column($lines, 'minutes'))->toBe([45]);
});

it('says only the number for a request that is only for who asked, as others of the customer read the report', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $kind = deskKind('Salary', [], ['only_requester' => true]);
    $request = deskAsk($this->lena, 'My salary is wrong', ['request_type_id' => $kind->id]);
    ($this->book)($request, 30)->assertSessionHasNoErrors();
    expect(array_column(timeReport(), 'description'))->toBe(['R-1001']);
});

it('counts time of the task and of a part of it once, in the request, the report and the invoice', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    ($this->book)($request, 45)->assertSessionHasNoErrors();
    $type = collect(app(IssueTypes::class)->all())->first(fn ($t): bool => $t->level === -1)->id;
    $part = app(Issues::class)->create($this->project->id, ['title' => 'Order a drum', 'issue_type_id' => $type, 'parent_id' => $request->issue_id], [], $this->amra);
    $this->actingAs($this->selma)->post("/tasks/{$part->id}/time", ['date' => '2027-02-15', 'minutes' => 30])->assertSessionHasNoErrors();

    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.time.minutes', 75));
    // The part is work on the same request, for the customer it has no name of its own.
    expect(TimeEntry::query()->sole()->description)->toBe('R-1001: Printer does not print');
    $lines = timeReport();
    expect(array_sum(array_column($lines, 'minutes')))->toBe(75);
    $draft = app(Invoices::class)->draftFromTime($this->project->id, '2027-02-01', '2027-02-28', $this->amra);
    expect($draft->net_minor)->toBe(12500);
});

it('keeps the text while other time of the request needs it, and takes it out with the last', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    $type = collect(app(IssueTypes::class)->all())->first(fn ($t): bool => $t->level === -1)->id;
    $part = app(Issues::class)->create($this->project->id, ['title' => 'Order a drum', 'issue_type_id' => $type, 'parent_id' => $request->issue_id], [], $this->amra);
    ($this->book)($request, 45)->assertSessionHasNoErrors();
    $this->post("/tasks/{$part->id}/time", ['date' => '2027-02-15', 'minutes' => 30])->assertSessionHasNoErrors();
    ($this->book)($request, 15, ['note' => 'Second visit'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->description)->toBe('R-1001: Printer does not print; R-1001: Second visit');

    $time = fn (int $minutes): IssueTime => IssueTime::query()->where('minutes', $minutes)->sole();
    $this->delete("/tasks/{$part->id}/time/{$time(30)->id}")->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->only(['description', 'duration_minutes']))->toBe(['description' => 'R-1001: Printer does not print; R-1001: Second visit', 'duration_minutes' => 60]);
    $this->delete("/tasks/{$request->issue_id}/time/{$time(15)->id}")->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->only(['description', 'duration_minutes']))->toBe(['description' => 'R-1001: Printer does not print', 'duration_minutes' => 45]);
    $this->delete("/tasks/{$request->issue_id}/time/{$time(45)->id}")->assertSessionHasNoErrors();
    expect(TimeEntry::query()->count())->toBe(0);
});

it('starts a timer on the task with the words of the customer', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    $this->actingAs($this->selma)->post("/tasks/{$request->issue_id}/timer")->assertSessionHasNoErrors();
    $this->travel(20)->minutes();
    $this->post("/tasks/{$request->issue_id}/timer/stop", ['description' => 'By phone'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->description)->toBe('R-1001: Printer does not print; By phone');
});

it('asks for project and package first while the request has none, and then keeps the minutes', function () {
    $request = deskAsk($this->lena);
    expect($request->unplaced())->toBeTrue();
    ($this->book)($request, 45)->assertSessionHasErrors(['project_id', 'work_package_id']);
    expect(TimeEntry::query()->count())->toBe(0)->and($request->refresh()->unplaced())->toBeTrue();

    ($this->book)($request, 45, ['project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    expect($request->refresh()->project_id)->toBe($this->project->id)
        ->and(TimeEntry::query()->sole()->only(['duration_minutes', 'work_package_id']))->toBe(['duration_minutes' => 45, 'work_package_id' => $this->package->id]);
});

it('refuses a day of a month that was approved, and puts the request nowhere because of it', function () {
    $this->travelTo('2027-01-20 09:00:00');
    $entry = app(Timesheets::class)->book($this->selma, $this->package->id, '2027-01-20', 60, 'Before');
    app(Timesheets::class)->submitWeek($this->selma, '2027-01-20');
    app(Timesheets::class)->approve($this->amra, [(string) $entry?->id]);
    TimePeriod::query()->updateOrCreate(['month' => '2027-01'], ['locked' => true]);
    $this->travelTo('2027-02-15 09:00:00');
    $request = deskAsk($this->lena);
    ($this->book)($request, 45, ['date' => '2027-01-20', 'project_id' => $this->project->id, 'work_package_id' => $this->package->id])->assertSessionHasErrors();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(60)->and($request->refresh()->unplaced())->toBeTrue();
});

it('shows the customer no minutes, and lets nobody book without the right', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    ($this->book)($request, 45)->assertSessionHasNoErrors();
    $page = $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertOk();
    expect($page->inertiaProps('request'))->not->toHaveKey('time');

    $emir = deskOnly('Emir Reader', 'servicedesk.view_queues', 'servicedesk.agent');
    deskJoin($emir, $this->project);
    $this->actingAs($emir)->post("/service-desk/requests/{$request->id}/time", ['date' => '2027-02-15', 'minutes' => 10])->assertForbidden();
    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.time.book', false));
});

it('says on the page of the task too that the customer reads the note', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $hint = fn (string $issue): ?string => $this->actingAs($this->selma)->get("/tasks/{$issue}")->assertOk()->inertiaProps('issue.time.hint');
    expect($hint((string) deskAsk($this->lena)->issue_id))->toBe(__('servicedesk:time.hint'));
    $kind = deskKind('Salary', [], ['only_requester' => true]);
    expect($hint((string) deskAsk($this->lena, 'Mine', ['request_type_id' => $kind->id])->issue_id))->toBe(__('servicedesk:time.hint_only'));
    $own = app(Issues::class)->create($this->project->id, ['title' => 'Ours', 'issue_type_id' => app(IssueTypes::class)->all()[0]->id], [], $this->amra);
    expect($hint($own->id))->toBeNull();
});
