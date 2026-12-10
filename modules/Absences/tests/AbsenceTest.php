<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\CompanyDay;
use Modules\Absences\Domain\Holidays;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Domain\TimeEntry;

/*
 * S-0998: absences with approval, public holidays, privacy and the timesheet.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('absences');
    app(TenantModules::class)->enable('timesheets');
    $this->travelTo('2026-11-05 09:00:00');
    $this->employee = absenceUser('employee');
    $this->controller = absenceUser('controller');
    absenceRegion('ba_fbih');
});

function absenceUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function absenceRegion(string $region): void
{
    app(Settings::class)->save('absences', ['region' => $region, 'vacation_days' => 20], test()->controller);
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $more */
function askAbsence(User $user, string $from, string $to, string $type = 'vacation', array $more = []): TestResponse
{
    return test()->actingAs($user)->post('/absences', ['type' => $type, 'start_date' => $from, 'end_date' => $to, ...$more]);
}

function decideAbsence(User $approver, AbsenceRequest $request, string $decision = 'approve', ?string $reason = null): TestResponse
{
    return test()->actingAs($approver)->post('/absences/approvals', ['ids' => [$request->id], 'decision' => $decision, 'reason' => $reason]);
}

function lastAbsence(): AbsenceRequest
{
    return AbsenceRequest::query()->orderByDesc('id')->firstOrFail();
}

/** @param array<string, string> $members user id => project role */
function absenceProject(array $members, string $number = 'P-00001'): Project
{
    $company = Company::query()->firstOrCreate(['number' => 'C-00001'], ['name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => $number, 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ($members as $id => $role) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $project;
}

it('knows the public holidays of both regions', function () {
    expect(array_keys(Holidays::of('ba_fbih', 2026)))->toBe(['2026-01-01', '2026-01-02', '2026-03-01', '2026-05-01', '2026-05-02', '2026-11-25'])
        ->and(array_keys(Holidays::of('de_bw', 2026)))->toBe(['2026-01-01', '2026-01-06', '2026-04-03', '2026-04-06', '2026-05-01', '2026-05-14', '2026-05-25', '2026-06-04', '2026-10-03', '2026-11-01', '2026-12-25', '2026-12-26'])
        ->and(array_keys(Holidays::of('de_bw', 2027)))->toBe(['2027-01-01', '2027-01-06', '2027-03-26', '2027-03-29', '2027-05-01', '2027-05-06', '2027-05-17', '2027-05-27', '2027-10-03', '2027-11-01', '2027-12-25', '2027-12-26'])
        ->and(Holidays::of('none', 2026))->toBe([]);
});

it('counts working days without weekends and the holidays of the region, and tells the approver', function (string $region, int $halves) {
    absenceRegion($region);
    askAbsence($this->employee, '2026-12-22', '2027-01-02')->assertSessionHasNoErrors()->assertRedirect('/absences?year=2026');

    expect(lastAbsence())->halves->toBe($halves)->status->toBe('requested')
        ->and(AppNotification::query()->where('user_id', $this->controller->id)->where('type', 'absences.requested')->count())->toBe(1)
        ->and(AppNotification::query()->where('user_id', $this->employee->id)->count())->toBe(0);
})->with([
    // 22 to 31 December are 8 weekdays; 1 January is a holiday on a Friday.
    'Federation of BiH' => ['ba_fbih', 16],
    // Christmas Day is a Friday.
    'Baden-Württemberg' => ['de_bw', 14],
    'no holidays' => ['none', 18],
]);

it('lets the region of a person win over the one of the company, and company days count as off', function () {
    $this->actingAs($this->controller)->put("/absences/people/{$this->employee->id}", ['year' => 2026, 'halves' => 50, 'carried_halves' => 5, 'region' => 'de_bw'])->assertSessionHasNoErrors();
    $this->post('/absences/company-days', ['day' => '2026-12-24', 'name' => 'Closed'])->assertSessionHasNoErrors();
    $this->post('/absences/company-days', ['day' => '2026-12-24', 'name' => 'Again'])->assertSessionHasErrors('day');
    askAbsence($this->employee, '2026-12-22', '2027-01-02')->assertSessionHasNoErrors();

    expect(lastAbsence()->halves)->toBe(12)
        // Two days of December are in this year only up to the 31st.
        ->and(app(Absences::class)->balance($this->employee->id, 2026))->toBe(['entitled' => 50, 'carried' => 5, 'approved' => 0, 'requested' => 12, 'left' => 43])
        ->and(app(Absences::class)->balance($this->employee->id, 2027))->toBe(['entitled' => 40, 'carried' => 0, 'approved' => 0, 'requested' => 0, 'left' => 40]);

    $this->actingAs($this->controller)->delete('/absences/company-days/'.CompanyDay::query()->firstOrFail()->id)->assertSessionHasNoErrors();
    expect(CompanyDay::query()->count())->toBe(0)->and(lastAbsence()->halves)->toBe(12);
});

it('takes half days at the ends', function () {
    askAbsence($this->employee, '2026-11-09', '2026-11-11', 'vacation', ['half_start' => true, 'half_end' => true])->assertSessionHasNoErrors();
    expect(lastAbsence()->halves)->toBe(4);
    askAbsence($this->employee, '2026-11-12', '2026-11-12', 'vacation', ['half_start' => true])->assertSessionHasNoErrors();
    expect(lastAbsence()->halves)->toBe(1);
    // The other half of that day is still free, a third is not.
    askAbsence($this->employee, '2026-11-12', '2026-11-12', 'training', ['half_start' => true])->assertSessionHasNoErrors();
    askAbsence($this->employee, '2026-11-12', '2026-11-12', 'travel', ['half_start' => true])->assertSessionHasErrors('start_date');

    askAbsence($this->employee, '2026-11-14', '2026-11-16', 'vacation', ['half_start' => true])->assertSessionHasErrors('half_start');
    askAbsence($this->employee, '2026-11-17', '2026-11-17', 'vacation', ['half_end' => true])->assertSessionHasErrors('half_end');
});

it('refuses periods without a working day, overlaps and wrong input', function () {
    askAbsence($this->employee, '2026-11-14', '2026-11-15')->assertSessionHasErrors('end_date');
    askAbsence($this->employee, '2026-11-25', '2026-11-25')->assertSessionHasErrors('end_date');
    askAbsence($this->employee, '2026-11-10', '2026-11-09')->assertSessionHasErrors('end_date');
    askAbsence($this->employee, '2026-01-05', '2027-01-06')->assertSessionHasErrors('end_date');
    askAbsence($this->employee, '2026-11-09', '2026-11-10', 'holiday')->assertSessionHasErrors('type');
    askAbsence($this->employee, '2026-11-09', '2026-11-10', 'vacation', ['deputy_id' => $this->employee->id])->assertSessionHasErrors('deputy_id');
    askAbsence($this->employee, '2026-11-09', '2026-11-10', 'vacation', ['deputy_id' => $this->controller->id])->assertSessionHasErrors('deputy_id');
    expect(AbsenceRequest::query()->count())->toBe(0);

    askAbsence($this->employee, '2026-11-09', '2026-11-11')->assertSessionHasNoErrors();
    askAbsence($this->employee, '2026-11-11', '2026-11-13')->assertSessionHasErrors('start_date');
    expect(AbsenceRequest::query()->count())->toBe(1);
});

it('approves or rejects with a reason, never the own, and a decided one only once', function () {
    askAbsence($this->employee, '2026-11-09', '2026-11-10');
    $first = lastAbsence();
    decideAbsence($this->controller, $first, 'reject')->assertSessionHasErrors('reason');
    decideAbsence($this->controller, $first, 'reject', 'Release week')->assertSessionHasNoErrors();
    expect($first->refresh())->status->toBe('rejected')->decision_note->toBe('Release week')->decided_by->toBe($this->controller->id)
        ->and(AbsenceDay::query()->count())->toBe(0)
        ->and(AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'absences.decided')->count())->toBe(1);

    // The days are free again.
    askAbsence($this->employee, '2026-11-09', '2026-11-10')->assertSessionHasNoErrors();
    $second = lastAbsence();
    // A reason typed before approving is not sent along.
    decideAbsence($this->controller, $second, 'approve', 'Enjoy')->assertSessionHasNoErrors();
    expect(AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'absences.decided')->get()->toJson())->toContain('absences:notice.approved"')->not->toContain('Enjoy');
    decideAbsence($this->controller, $second, 'reject', 'Too late');
    decideAbsence($this->controller, $first);
    expect($second->refresh()->status)->toBe('approved')->and($first->refresh()->status)->toBe('rejected');

    absenceUser('admin');
    askAbsence($this->controller, '2026-11-09', '2026-11-10');
    $own = lastAbsence();
    decideAbsence($this->controller, $own);
    expect($own->refresh()->status)->toBe('requested');
    decideAbsence($this->employee, $own)->assertForbidden();
});

it('approves at once when nobody else could decide, and says so in the audit log', function () {
    askAbsence($this->controller, '2026-11-09', '2026-11-10')->assertSessionHasNoErrors();

    expect(lastAbsence())->status->toBe('approved')->decided_by->toBeNull()
        ->and(AuditEntry::query()->where('action', 'absences.requested')->firstOrFail()->contextData())->toMatchArray(['approved_without_approver' => true]);
});

it('lets a project lead decide on the people of the own projects only', function () {
    $lead = absenceUser('project_lead');
    $stranger = absenceUser('employee');
    absenceProject([$lead->id => 'project_lead', $this->employee->id => 'project_member']);
    absenceProject([$lead->id => 'project_member', $stranger->id => 'project_member'], 'P-00002');
    askAbsence($this->employee, '2026-11-09', '2026-11-10');
    $mine = lastAbsence();
    askAbsence($stranger, '2026-11-09', '2026-11-10');
    $other = lastAbsence();

    $this->actingAs($lead)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->component('Absences::Approvals', false)->has('requests', 1)->where('requests.0.id', $mine->id)->where('requests.0.type', 'vacation')->where('requests.0.left', 36));
    decideAbsence($lead, $other);
    $this->post("/absences/{$other->id}/cancel")->assertForbidden();
    decideAbsence($lead, $mine);

    expect($mine->refresh()->status)->toBe('approved')->and($other->refresh()->status)->toBe('requested')
        ->and(AppNotification::query()->where('user_id', $lead->id)->where('type', 'absences.requested')->count())->toBe(1);
});

it('shows why somebody is away only to who may know', function () {
    $lead = absenceUser('project_lead');
    $colleague = absenceUser('employee');
    absenceProject([$lead->id => 'project_lead', $this->employee->id => 'project_member', $colleague->id => 'project_member']);
    askAbsence($this->employee, '2026-11-09', '2026-11-09', 'sick', ['note' => 'Secret diagnosis']);
    $sick = lastAbsence();
    askAbsence($this->employee, '2026-11-10', '2026-11-10');
    $vacation = lastAbsence();

    // Before the decision only the person and the approvers see it.
    $type = fn (User $viewer, string $day): mixed => collect($this->actingAs($viewer)->getJson('/absences/team?month=2026-11', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->json('props.people'))->firstWhere('id', $this->employee->id)['absences'][$day][0]['type'] ?? null;
    expect($type($colleague, '2026-11-09'))->toBeNull();

    $page = $this->actingAs($lead)->get('/absences/approvals')->assertOk();
    expect((string) $page->getContent())->not->toContain('sick')->not->toContain('Secret diagnosis');
    $page->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.type', 'absent')->where('requests.0.note', null)->where('requests.1.type', 'vacation'));
    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.type', 'sick')->where('requests.0.note', 'Secret diagnosis'));

    decideAbsence($lead, $sick);
    decideAbsence($lead, $vacation);
    expect([$type($colleague, '2026-11-09'), $type($colleague, '2026-11-10')])->toBe(['absent', 'absent'])
        ->and([$type($lead, '2026-11-09'), $type($lead, '2026-11-10')])->toBe(['absent', 'vacation'])
        ->and([$type($this->controller, '2026-11-09'), $type($this->employee, '2026-11-09')])->toBe(['sick', 'sick']);

    // Neither the log nor the notices tell, and the note is encrypted.
    expect(AuditEntry::query()->where('action', 'like', 'absences.%')->get()->toJson())->not->toContain('sick')
        ->and(AppNotification::query()->where('type', 'like', 'absences.%')->get()->toJson())->not->toContain('sick')
        ->and((string) DB::table('absence_requests')->where('id', $sick->id)->value('note'))->not->toContain('Secret');
});

it('shows people of the own projects only, and everybody to who may see the team', function () {
    $colleague = absenceUser('employee');
    $stranger = absenceUser('employee');
    absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
    $seen = fn (User $viewer): array => app(Absences::class)->visibleTo($viewer)->pluck('id')->sort()->values()->all();

    expect($seen($this->employee))->toBe(collect([$this->employee->id, $colleague->id])->sort()->values()->all())
        ->and($seen($this->controller))->toContain($stranger->id, $this->employee->id);
});

it('cancels: the own before it begins, later only an approver', function () {
    askAbsence($this->employee, '2026-11-05', '2026-11-06');
    $today = lastAbsence();
    askAbsence($this->employee, '2026-11-16', '2026-11-17');
    $later = lastAbsence();
    decideAbsence($this->controller, $today);
    decideAbsence($this->controller, $later);

    $this->actingAs($this->employee)->post("/absences/{$today->id}/cancel")->assertForbidden();
    $this->post("/absences/{$later->id}/cancel")->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post("/absences/{$today->id}/cancel", ['reason' => 'Worked after all'])->assertSessionHasNoErrors();
    $this->post("/absences/{$today->id}/cancel")->assertForbidden();

    expect($later->refresh()->status)->toBe('cancelled')->and($today->refresh())->status->toBe('cancelled')->decision_note->toBe('Worked after all')
        ->and(AbsenceDay::query()->count())->toBe(0)
        ->and(AppNotification::query()->where('user_id', $this->controller->id)->where('type', 'absences.decided')->count())->toBe(1);
    expect(fn () => $today->delete())->toThrow(LogicException::class);
});

it('shows days off in the timesheet and takes no booking on an approved full day', function () {
    $project = absenceProject([$this->employee->id => 'project_member']);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
    $book = fn (string $date, int $minutes): TestResponse => $this->actingAs($this->employee)->putJson('/timesheets/cells', ['work_package_id' => $package->id, 'date' => $date, 'minutes' => $minutes]);
    $book('2026-11-23', 60)->assertOk();
    foreach ([['2026-11-23', 'sick', []], ['2026-11-24', 'remote', []], ['2026-11-26', 'vacation', ['half_start' => true]], ['2026-11-27', 'vacation', []]] as [$day, $type, $more]) {
        askAbsence($this->employee, $day, $day, $type, $more)->assertSessionHasNoErrors();
        if ($day !== '2026-11-27') {
            decideAbsence($this->controller, lastAbsence());
        }
    }

    $this->actingAs($this->employee)->get('/timesheets?date=2026-11-23')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('days.0.off', ['label' => 'Sick leave', 'away' => true])
        ->where('days.1.off', ['label' => 'Remote work', 'away' => false])
        ->where('days.2.off', ['label' => 'Statehood Day of Bosnia and Herzegovina', 'away' => false])
        ->where('days.3.off', ['label' => 'Vacation', 'away' => false])
        ->where('days.4.off', null));

    // Less than before is taken, more is not; waiting and half days can be booked.
    $book('2026-11-23', 90)->assertUnprocessable()->assertJsonValidationErrors('date');
    $book('2026-11-23', 30)->assertOk();
    $book('2026-11-23', 0)->assertOk();
    $book('2026-11-23', 30)->assertUnprocessable();
    foreach (['2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'] as $day) {
        $book($day, 60)->assertOk();
    }

    // Switched off for the company: nothing is blocked and nothing is lost.
    app(TenantModules::class)->disable('absences');
    $book('2026-11-23', 60)->assertOk();
    expect(TimeEntry::query()->count())->toBe(5)->and(AbsenceRequest::query()->count())->toBe(4);
});

it('tells the deputy and shows it to the approver', function () {
    $colleague = absenceUser('employee');
    absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
    askAbsence($this->employee, '2026-11-09', '2026-11-10', 'vacation', ['deputy_id' => $colleague->id])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.deputy', $colleague->name));
    decideAbsence($this->controller, lastAbsence());

    expect(AppNotification::query()->where('user_id', $colleague->id)->where('type', 'absences.decided')->count())->toBe(1);
});

it('keeps vacation figures and company days to who manages them', function () {
    $this->actingAs($this->employee)->get('/absences/manage')->assertForbidden();
    $this->put("/absences/people/{$this->employee->id}", ['year' => 2026, 'halves' => 400, 'carried_halves' => 0])->assertForbidden();
    $this->post('/absences/company-days', ['day' => '2026-12-24', 'name' => 'x'])->assertForbidden();

    $this->actingAs($this->controller)->get('/absences/manage?year=2026')->assertInertia(fn (AssertableInertia $p) => $p->component('Absences::Manage', false)->has('people', 2)->where('companyRegion', 'ba_fbih'));
    $this->put("/absences/people/{$this->employee->id}", ['year' => 2026, 'halves' => -1, 'carried_halves' => 0, 'region' => 'XX'])->assertSessionHasErrors(['halves', 'region']);
});

it('keeps employees who ask for absences on the light license', function () {
    expect($this->employee->refresh()->user_type->value)->toBe('light');
});

it('offers the same over the API', function () {
    $token = fn (User $user): string => app(ApiTokens::class)->create($user, 't', ['absences:read', 'absences:write'], 30)['secret'];
    // Tokens are for who may manage them; each user still decides only on others.
    $person = absenceUser('admin');
    [$own, $boss] = [$token($person), $token(absenceUser('admin'))];

    $id = $this->withToken($own)->postJson('/api/v1/absences', ['type' => 'vacation', 'start_date' => '2026-11-09', 'end_date' => '2026-11-10'])->assertOk()->assertJson(['status' => 'requested', 'halves' => 4])->json('id');
    $this->getJson('/api/v1/absences?year=2026')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('vacation.left', 36);
    $this->getJson('/api/v1/absences/team?month=2026-11')->assertOk()->assertJsonCount(4, 'people');
    $this->getJson('/api/v1/absences/approvals')->assertOk()->assertExactJson(['data' => []]);

    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    $this->withToken($boss)->getJson('/api/v1/absences/approvals')->assertOk()->assertJsonPath('data.0.id', $id);
    $this->postJson('/api/v1/absences/approvals', ['ids' => [$id], 'decision' => 'approve'])->assertOk()->assertExactJson(['decided' => 1]);
    $this->postJson("/api/v1/absences/{$id}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
    $this->putJson("/api/v1/absences/people/{$person->id}", ['year' => 2026, 'halves' => 44, 'carried_halves' => 0, 'region' => null])->assertOk()->assertJsonPath('left', 44);
    $this->getJson('/api/v1/absences/people?year=2026')->assertOk()->assertJsonCount(4, 'data');
    $day = $this->postJson('/api/v1/absences/company-days', ['day' => '2026-12-24', 'name' => 'Closed'])->assertOk()->json('id');
    $this->getJson('/api/v1/absences/company-days?year=2026')->assertOk()->assertJsonPath('data.0.id', $day);
    $this->deleteJson("/api/v1/absences/company-days/{$day}")->assertOk()->assertExactJson(['removed' => true]);
});
