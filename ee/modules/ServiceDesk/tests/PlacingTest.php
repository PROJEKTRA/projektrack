<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AppNotification;
use App\Models\ProjectRole;
use App\Modules\TenantModules;
use Inertia\Testing\AssertableInertia;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\ServiceDesk\Domain\ServicePlace;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\CustomFieldValue;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';

/* S-1994: in which project the requests of a customer land. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->muster = deskCustomer('Muster GmbH');
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    [$this->project, $this->package] = deskProject($this->demo, 'Support Demo', $this->selma);
});

it('makes the task of a new request in the project and package set for the customer', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    $task = Issue::query()->findOrFail($request->issue_id);

    expect($task->project_id)->toBe($this->project->id)
        ->and($task->work_package_id)->toBe($this->package->id)
        ->and($task->title)->toBe('Printer does not print')
        ->and($request->project_id)->toBe($this->project->id);
});

it('uses the project of a kind before the one of the customer', function () {
    [$other] = deskProject($this->demo, 'New workplaces', $this->amra);
    $kind = deskKind('New workplace');
    deskPlace($this->demo, $this->project->id);
    deskPlace($this->demo, $other->id, null, $kind->id);

    expect(deskAsk($this->lena, 'A desk', ['request_type_id' => $kind->id])->project_id)->toBe($other->id);
});

it('keeps a request without a project until a person places it, and remembers the choice when asked', function () {
    $request = deskAsk($this->lena);
    expect($request->issue_id)->toBeNull()->and($request->number)->toBe(1001)->and($request->public_status)->toBe('received');

    $this->actingAs($this->selma)->get('/service-desk?queue=unplaced')->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::Requests', false)->where('requests.rows.0.id', $request->id));
    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('projects', 1)->where('projects.0.id', $this->project->id));
    $this->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id, 'remember' => true])->assertSessionHasNoErrors()->assertRedirect('/tasks/'.$request->refresh()->issue_id);
    expect($request->refresh()->project_id)->toBe($this->project->id)
        ->and(deskAsk($this->lena, 'The next one')->project_id)->toBe($this->project->id);

    // Placed is placed: a second person is told so.
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id])->assertSessionHasErrors('project_id');
});

it('lets requests wait when the project was closed, and tells its lead once', function () {
    deskRealNotices();
    deskPlace($this->demo, $this->project->id);
    $lead = deskUser('project_lead', 'Tarik Lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    $this->project->update(['status' => 'closed']);
    app()->forgetScopedInstances();

    expect(deskAsk($this->lena)->issue_id)->toBeNull()->and(deskAsk($this->lena, 'Another')->issue_id)->toBeNull();
    expect(AppNotification::query()->where('user_id', $lead->id)->where('type', 'servicedesk.unplaced')->count())->toBe(1);
});

it('refuses a project of another customer', function () {
    [$foreign] = deskProject($this->muster, 'Support Muster', $this->selma);
    $request = deskAsk($this->lena);
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/place", ['project_id' => $foreign->id])->assertSessionHasErrors('project_id');
    $this->actingAs($this->amra)->put("/service-desk/customers/{$this->demo}/place", ['project_id' => $foreign->id])->assertSessionHasErrors('project_id');

    expect($request->refresh()->issue_id)->toBeNull()->and(ServicePlace::query()->exists())->toBeFalse();
});

it('leaves booked time in its package when the task moves to another one', function () {
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    $other = app(WorkBreakdown::class)->add($this->project, ['name' => 'Extra', 'billable' => true], null);
    $this->actingAs($this->selma)->post("/tasks/{$request->issue_id}/time", ['date' => '2027-02-15', 'minutes' => 45, 'note' => 'Checked the printer'])->assertSessionHasNoErrors();
    app(Timesheets::class)->submitWeek($this->selma, '2027-02-15');
    $this->patch("/tasks/{$request->issue_id}", ['work_package_id' => $other->id])->assertSessionHasNoErrors();

    expect(Issue::query()->findOrFail($request->issue_id)->work_package_id)->toBe($other->id)
        ->and(TimeEntry::query()->sole()->work_package_id)->toBe($this->package->id);
});

it('keeps placing from who does not see the project or only reads', function () {
    $emir = deskOnly('Emir Elsewhere', 'servicedesk.view_queues', 'servicedesk.agent');
    $request = deskAsk($this->lena);
    $this->actingAs($emir)->get("/service-desk/requests/{$request->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('projects', []));
    $this->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id])->assertSessionHasErrors('project_id');

    $mia = deskOnly('Mia Reader', 'servicedesk.view_queues');
    $this->actingAs($mia)->get('/service-desk?queue=open')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('requests.rows', [])->where('queues', fn ($queues): bool => ! collect($queues)->pluck('key')->contains('unplaced')));
    $this->get('/service-desk?queue=unplaced')->assertForbidden();
    $this->get("/service-desk/requests/{$request->id}")->assertNotFound();
    $this->post("/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id])->assertForbidden();
    expect(ServiceRequest::query()->whereNotNull('issue_id')->exists())->toBeFalse();
});

it('makes no task by itself in a project that belongs to another customer now', function () {
    deskRealNotices();
    deskPlace($this->demo, $this->project->id);
    $lead = deskUser('project_lead', 'Tarik Lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    $this->project->update(['company_id' => $this->muster]);
    app()->forgetScopedInstances();

    expect(deskAsk($this->lena)->issue_id)->toBeNull()->and(Issue::query()->exists())->toBeFalse()
        ->and(AppNotification::query()->where('user_id', $lead->id)->where('type', 'servicedesk.unplaced')->count())->toBe(1);
});

it('gives the task of a request only the requester may see a title that tells nothing', function () {
    deskPlace($this->demo, $this->project->id);
    $kind = deskKind('Matters of staff', [], ['only_requester' => true]);
    $request = deskAsk($this->lena, 'My contract ends', ['request_type_id' => $kind->id]);

    expect(Issue::query()->findOrFail($request->issue_id)->title)->toBe('Zahtjev R-1001')->and($request->subject)->toBe('My contract ends');
});

it('fills no own field of the task with an answer only the requester may see', function () {
    deskPlace($this->demo, $this->project->id);
    $this->actingAs($this->amra)->post('/tasks/fields', ['name' => 'Until', 'kind' => 'text', 'required' => false, 'active' => true])->assertSessionHasNoErrors();
    $ask = [[...deskQuestion('text', 'Until when'), 'field_id' => CustomField::query()->sole()->id]];
    foreach ([[true, 0], [false, 1]] as [$private, $filled]) {
        $kind = deskKind($private ? 'Matters of staff' : 'Fault', $ask, ['only_requester' => $private]);
        $request = deskAsk($this->lena, 'Until', ['request_type_id' => $kind->id, 'answers' => [$kind->questions[0]['id'] => 'End of March']]);
        expect(CustomFieldValue::query()->where('issue_id', $request->issue_id)->count())->toBe($filled)->and($request->answers[0]['value'])->toBe('End of March');
    }
});

it('keeps the customer of a project that holds requests of theirs, and lets every other project change', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk($this->lena);
    [$free] = deskProject($this->demo, 'Without requests');
    $to = fn (Project $p, string $company) => $this->actingAs($this->amra)->put("/projects/{$p->id}", ['name' => $p->name, 'company_id' => $company, 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

    $to($this->project, $this->muster)->assertSessionHasErrors(['company_id' => 'This project holds requests of its customer, with their time. Close it and open a new project for the other customer.']);
    expect($this->project->refresh()->company_id)->toBe($this->demo)->and($request->refresh()->project_id)->toBe($this->project->id);
    // Everything else of it can still change.
    $to($this->project, $this->demo)->assertSessionHasNoErrors();
    $to($free, $this->muster)->assertSessionHasNoErrors();
    expect($free->refresh()->company_id)->toBe($this->muster);
    // A project that belongs to the wrong customer already goes back to the right one.
    Project::query()->whereKey($this->project->id)->update(['company_id' => $this->muster]);
    $to($this->project->refresh(), $this->demo)->assertSessionHasNoErrors();
});
