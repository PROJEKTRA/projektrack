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
use App\Users\Departments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\CompanyDay;
use Modules\Absences\Domain\Holidays;
use Modules\Absences\Domain\TeamCalendar;
use Modules\Absences\Domain\UserRegion;
use Modules\Absences\Domain\WorkingTime;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Contracts\WorkedTime;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timer;
use Modules\Work\Contracts\Availability;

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
    app(Settings::class)->save('absences', ['region' => $region, 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], test()->controller);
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

it('knows the public holidays of Republika Srpska, without the days of the churches', function () {
    expect(array_keys(Holidays::of('ba_rs', 2026)))->toBe(['2026-01-01', '2026-01-02', '2026-01-09', '2026-05-01', '2026-05-02', '2026-05-09', '2026-11-21'])
        ->and(Holidays::REGIONS)->toContain('ba_rs');
});

it('moves the second day of New Year and of Labour Day off a Sunday in Republika Srpska, and only that day', function (int $year, array $moved) {
    expect(array_values(array_filter(array_keys(Holidays::of('ba_rs', $year)), fn (string $day): bool => str_ends_with($day, '-03'))))->toBe($moved);
})->with([
    'no Sunday' => [2026, []],
    '2 May is a Sunday' => [2027, ['2027-05-03']],
    '2 January is a Sunday' => [2028, ['2028-01-03']],
    '1 January is a Sunday, the second day is a Monday' => [2023, []],
]);

it('knows what each German state adds to the days of all of them', function (string $region, array $more) {
    $all = ['01-01', '04-03', '04-06', '05-01', '05-14', '05-25', '10-03', '12-25', '12-26'];
    $expected = array_map(fn (string $day): string => "2026-{$day}", [...$all, ...$more]);
    sort($expected);

    expect(array_keys(Holidays::of($region, 2026)))->toBe($expected)->and(Holidays::REGIONS)->toContain($region);
})->with([
    ['de_bw', ['01-06', '06-04', '11-01']],
    ['de_by', ['01-06', '06-04', '11-01']],
    // What only some places have (S-1856).
    ['de_by_catholic', ['01-06', '06-04', '08-15', '11-01']],
    ['de_by_augsburg', ['01-06', '06-04', '08-08', '08-15', '11-01']],
    ['de_sn_catholic', ['06-04', '10-31', '11-18']],
    ['de_th_catholic', ['06-04', '09-20', '10-31']],
    ['de_be', ['03-08']],
    ['de_bb', ['04-05', '05-24', '10-31']],
    ['de_hb', ['10-31']],
    ['de_hh', ['10-31']],
    ['de_he', ['06-04']],
    ['de_mv', ['03-08', '10-31']],
    ['de_ni', ['10-31']],
    ['de_nw', ['06-04', '11-01']],
    ['de_rp', ['06-04', '11-01']],
    ['de_sl', ['06-04', '08-15', '11-01']],
    ['de_sn', ['10-31', '11-18']],
    ['de_st', ['01-06', '10-31']],
    ['de_sh', ['10-31']],
    ['de_th', ['09-20', '10-31']],
]);

it('knows the two days Berlin made a holiday once', function () {
    expect(Holidays::of('de_be', 2025))->toHaveKey('2025-05-08', 'one_off')
        ->and(Holidays::of('de_be', 2028))->toHaveKey('2028-06-17', 'one_off')
        ->and(array_search('one_off', Holidays::of('de_be', 2026), true))->toBeFalse()
        ->and(array_search('one_off', Holidays::of('de_bb', 2028), true))->toBeFalse();
});

it('puts the day of repentance of Saxony on the Wednesday before 23 November', function (int $year, string $day) {
    expect(array_search('repentance', Holidays::of('de_sn', $year), true))->toBe($day);
})->with([[2022, '2022-11-16'], [2023, '2023-11-22'], [2027, '2027-11-17']]);

it('moves New Year and Labour Day of the Federation of BiH off a Sunday', function (int $year, array $moved) {
    expect(array_values(array_filter(array_keys(Holidays::of('ba_fbih', $year)), fn (string $day): bool => str_ends_with($day, '-03'))))->toBe($moved);
})->with([
    'Labour Day, 2 May is a Sunday' => [2021, ['2021-05-03']],
    'both, 2 January and 1 May are Sundays' => [2022, ['2022-01-03', '2022-05-03']],
    'New Year, 1 January is a Sunday' => [2023, ['2023-01-03']],
    'no Sunday' => [2026, []],
    'Labour Day in the year to come' => [2027, ['2027-05-03']],
]);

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
        ->and(AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'absences.decided')->count())->toBe(1)
        // The reason may tell about health: encrypted, and only in the product.
        ->and((string) DB::table('absence_requests')->where('id', $first->id)->value('decision_note'))->not->toContain('Release')
        ->and(AppNotification::query()->get()->toJson())->not->toContain('Release week');
    $this->actingAs($this->employee)->get('/absences?year=2026')->assertInertia(fn (AssertableInertia $p) => $p->where('absences.0.decision_note', 'Release week'));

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

it('lets nobody decide through the role in a project, however it was come by', function () {
    // A lead may make a project and put anybody in it, also a friend as a second lead.
    $lead = absenceUser('project_lead');
    $friend = absenceUser('employee');
    absenceProject([$lead->id => 'project_lead', $friend->id => 'project_lead', $this->employee->id => 'project_member', $this->controller->id => 'project_member']);
    askAbsence($this->employee, '2026-11-09', '2026-11-10', 'vacation', ['note' => 'Wedding']);
    $theirs = lastAbsence();
    askAbsence($lead, '2026-11-09', '2026-11-10');
    $own = lastAbsence();

    foreach ([$lead, $friend] as $person) {
        $this->actingAs($person)->get('/absences/approvals')->assertForbidden();
        decideAbsence($person, $theirs)->assertForbidden();
        $this->actingAs($person)->post("/absences/{$theirs->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->actingAs($person)->get('/absences/team?month=2026-11')->assertOk()->assertDontSee('Wedding');
    }
    decideAbsence($friend, $own)->assertForbidden();

    expect($theirs->refresh()->status)->toBe('requested')->and($own->refresh()->status)->toBe('requested')
        ->and(AppNotification::query()->whereIn('user_id', [$lead->id, $friend->id])->count())->toBe(0);
    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->component('Absences::Approvals', false)->has('requests', 2)->where('requests.0.left', 36));
});

/** Somebody who decides but may not know every reason. */
function absenceApprover(): User
{
    $role = Role::query()->create(['key' => 'approver', 'name_string' => 'Approver']);
    foreach (['absences.request', 'absences.approve'] as $permission) {
        DB::table('role_permissions')->insert(['tenant_id' => $role->tenant_id, 'role_id' => $role->id, 'permission_key' => $permission]);
    }

    return absenceUser('approver');
}

it('shows why somebody is away only to who may know', function () {
    $lead = absenceApprover();
    $colleague = absenceUser('employee');
    absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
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
        ->and([$type($lead, '2026-11-09'), $type($lead, '2026-11-10')])->toBe(['absent', 'absent'])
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
    $this->actingAs($this->controller)->post("/absences/{$today->id}/cancel")->assertSessionHasErrors('reason');
    $this->post("/absences/{$today->id}/cancel", ['reason' => 'Worked after all'])->assertSessionHasNoErrors();
    $this->post("/absences/{$today->id}/cancel", ['reason' => 'Again'])->assertForbidden();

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
        ->where('days.0.off', ['label' => 'Sick leave', 'away' => true, 'works' => false])
        ->where('days.1.off', ['label' => 'Remote work', 'away' => false, 'works' => true])
        ->where('days.2.off', ['label' => 'Statehood Day of Bosnia and Herzegovina', 'away' => false, 'works' => false])
        ->where('days.3.off', ['label' => 'Vacation', 'away' => false, 'works' => true])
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
    $told = fn (User $user): array => AppNotification::query()->where('user_id', $user->id)->where('type', 'absences.decided')->orderBy('id')->get()->map(fn (AppNotification $n): mixed => $n->data['message'] ?? null)->all();
    expect($told($colleague))->toHaveCount(1);

    // And when the deputy is no longer needed.
    $this->actingAs($this->employee)->post('/absences/'.lastAbsence()->id.'/cancel')->assertSessionHasNoErrors();
    expect($told($colleague))->toHaveCount(2);

    // Nobody decides on the only approver: the deputy hears at once.
    askAbsence($this->controller, '2026-11-12', '2026-11-12', 'vacation', ['deputy_id' => $colleague->id])->assertSessionHasNoErrors();
    expect($told($colleague))->toHaveCount(3);
});

it('keeps vacation figures and company days to who manages them', function () {
    $this->actingAs($this->employee)->get('/absences/manage')->assertForbidden();
    $this->put("/absences/people/{$this->employee->id}", ['year' => 2026, 'halves' => 400, 'carried_halves' => 0])->assertForbidden();
    $this->post('/absences/company-days', ['day' => '2026-12-24', 'name' => 'x'])->assertForbidden();

    $this->actingAs($this->controller)->get('/absences/manage?year=2026')->assertInertia(fn (AssertableInertia $p) => $p->component('Absences::Manage', false)->has('people', 2)->where('companyRegion', 'ba_fbih'));
    $this->put("/absences/people/{$this->employee->id}", ['year' => 2026, 'halves' => -1, 'carried_halves' => 0, 'region' => 'XX'])->assertSessionHasErrors(['halves', 'region']);
});

it('lets nobody set the own vacation while somebody else can, and keeps a region that is not sent', function () {
    $own = ['year' => 2026, 'halves' => 60, 'carried_halves' => 0];
    $this->actingAs($this->controller)->put("/absences/people/{$this->controller->id}", $own)->assertSessionHasNoErrors();
    $other = absenceUser('controller');
    $this->actingAs($this->controller)->put("/absences/people/{$this->controller->id}", [...$own, 'halves' => 80])->assertSessionHasErrors('halves');
    $this->actingAs($other)->put("/absences/people/{$this->controller->id}", [...$own, 'region' => 'de_bw'])->assertSessionHasNoErrors();
    $this->put("/absences/people/{$this->controller->id}", [...$own, 'halves' => 50])->assertSessionHasNoErrors();

    expect(app(Absences::class)->balance($this->controller->id, 2026)['entitled'])->toBe(50)
        ->and(UserRegion::query()->where('user_id', $this->controller->id)->value('region'))->toBe('de_bw');
});

it('shows the approver the year with less vacation left', function () {
    $this->actingAs($this->controller)->put("/absences/people/{$this->employee->id}", ['year' => 2027, 'halves' => 2, 'carried_halves' => 0])->assertSessionHasNoErrors();
    askAbsence($this->employee, '2026-12-30', '2027-01-08')->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.left', -8));
});

it('starts no timer on an approved day off', function () {
    $package = app(WorkBreakdown::class)->add(absenceProject([$this->employee->id => 'project_member']), ['name' => 'Consulting', 'billable' => true], null);
    askAbsence($this->employee, '2026-11-05', '2026-11-05')->assertSessionHasNoErrors();
    decideAbsence($this->controller, lastAbsence());

    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $package->id])->assertSessionHasErrors('work_package_id');
    expect(Timer::query()->count())->toBe(0);
});

it('asks the database no more for many people and days than for few', function () {
    $count = function (string $page): int {
        app()->forgetScopedInstances();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->get($page)->assertOk();

        return $queries;
    };
    $people = [$this->employee];
    foreach (range(1, 12) as $i) {
        $people[] = absenceUser('employee');
    }
    absenceProject(array_fill_keys(array_map(fn (User $u): string => $u->id, $people), 'project_member'));
    foreach ($people as $person) {
        foreach (['2026-11-02', '2026-11-09', '2026-11-16'] as $day) {
            $request = AbsenceRequest::query()->create(['user_id' => $person->id, 'type' => 'vacation', 'start_date' => $day, 'end_date' => $day, 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'approved']);
            AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $person->id, 'day' => $day, 'halves' => 2]);
        }
    }

    $this->actingAs($this->employee);
    // Three more since S-1843, the same for any number of people: projects to choose, own weeks, usual weeks.
    // And since S-2034 what is known of the first and last day of all people at once.
    expect($count('/absences/team?month=2026-11'))->toBeLessThan(50);
    // Who could decide is asked once, not once per absence.
    expect($count('/absences?year=2026'))->toBeLessThan(80);
});

it('shows three months of the team at once, on the page and over the API (PRD-ABS-02)', function () {
    askAbsence($this->employee, '2026-12-14', '2026-12-14');

    $this->actingAs($this->employee)->get('/absences/team?month=2026-11&view=quarter')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('view', 'quarter')->where('previous', '2026-08')->where('next', '2027-02')
        ->has('days', 92)->where('days.0.date', '2026-11-01')->where('days.91.date', '2027-01-31')
        ->where('people', fn ($people) => collect($people)->firstWhere('id', $this->employee->id)['absences']['2026-12-14'][0]['waiting'] === true));
    $person = absenceUser('admin');
    $token = app(ApiTokens::class)->create($person, 't', ['absences:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/absences/team?month=2026-11&view=quarter')->assertOk()->assertJsonCount(92, 'days');
    $this->getJson('/api/v1/absences/team?month=2026-11')->assertOk()->assertJsonCount(30, 'days');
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
    $this->postJson("/api/v1/absences/{$id}/cancel", ['reason' => 'Release week'])->assertOk()->assertJsonPath('status', 'cancelled');
    $this->putJson("/api/v1/absences/people/{$person->id}", ['year' => 2026, 'halves' => 44, 'carried_halves' => 0, 'region' => null])->assertOk()->assertJsonPath('left', 44);
    $this->getJson('/api/v1/absences/people?year=2026')->assertOk()->assertJsonCount(4, 'data');
    $day = $this->postJson('/api/v1/absences/company-days', ['day' => '2026-12-24', 'name' => 'Closed'])->assertOk()->json('id');
    $this->getJson('/api/v1/absences/company-days?year=2026')->assertOk()->assertJsonPath('data.0.id', $day);
    $this->deleteJson("/api/v1/absences/company-days/{$day}")->assertOk()->assertExactJson(['removed' => true]);
});

it('tells the approver on how many of the days time is booked already (BL-078)', function () {
    app()->bind(WorkedTime::class, fn () => new class implements WorkedTime
    {
        public function minutesByDay(string $userId, string $from, string $to): array
        {
            // The first and the last day, and the Saturday in between.
            return [$from => 120, '2026-12-12' => 90, $to => 60];
        }

        public function settledUntil(array $userIds): ?string
        {
            return null;
        }

        public function firstDays(array $userIds): array
        {
            return [];
        }
    });
    askAbsence($this->employee, '2026-12-11', '2026-12-14')->assertSessionHasNoErrors();

    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.booked', 2));
    lastAbsence()->forceFill(['half_start' => true])->saveQuietly();
    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.booked', 1));

    app(TenantModules::class)->disable('timesheets');
    $this->actingAs($this->controller)->get('/absences/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.0.booked', 0));
});

it('says where somebody is chosen until when a colleague is away, never why (PRD-ABS-08)', function () {
    app(TenantModules::class)->enable('work');
    $colleague = absenceUser('employee');
    $project = absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
    askAbsence($this->employee, '2026-11-05', '2026-11-09', 'sick', ['note' => 'Secret diagnosis']);
    $sick = lastAbsence();
    $away = fn (): mixed => collect($this->actingAs($colleague)->getJson("/tasks/projects/{$project->id}/options")->assertOk()->json('people'))
        ->firstWhere('id', $this->employee->id);

    // A request nobody decided on says nothing.
    expect($away()['away'])->toBeNull();
    decideAbsence($this->controller, $sick)->assertSessionHasNoErrors();
    expect($away())->toBe(['id' => $this->employee->id, 'name' => $this->employee->name, 'away' => '2026-11-09', 'told' => true]);

    // A token reads it only when it may read absences.
    $admin = absenceUser('admin');
    foreach ([[['work:read'], null], [['work:read', 'absences:read'], '2026-11-09']] as [$scopes, $seen]) {
        $token = app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $people = collect($this->withToken($token)->getJson("/api/v1/tasks/projects/{$project->id}/options")->assertOk()->json('people'));
        expect($people->firstWhere('id', $this->employee->id)['away'])->toBe($seen);
    }
    app('auth')->forgetGuards();
    $this->flushHeaders()->flushSession();

    // Working somewhere else is not away.
    askAbsence($colleague, '2026-11-05', '2026-11-06', 'remote');
    decideAbsence($this->controller, lastAbsence())->assertSessionHasNoErrors();
    $people = collect($this->actingAs($this->employee)->getJson("/tasks/projects/{$project->id}/options")->assertOk()->json('people'));
    expect($people->firstWhere('id', $colleague->id)['away'])->toBeNull();

    // A half day at either end of a request is not away on that day.
    $half = absenceUser('employee');
    askAbsence($half, '2026-11-04', '2026-11-05', 'vacation', ['half_end' => true]);
    decideAbsence($this->controller, lastAbsence())->assertSessionHasNoErrors();
    $this->actingAs($this->controller);
    expect(app(Availability::class)->awayUntil([$half->id]))->toBe([]);
    // Two halves of two requests make the whole day.
    askAbsence($half, '2026-11-05', '2026-11-05', 'sick', ['half_start' => true]);
    decideAbsence($this->controller, lastAbsence())->assertSessionHasNoErrors();
    $this->actingAs($this->controller);
    expect(app(Availability::class)->awayUntil([$half->id]))->toBe([$half->id => '2026-11-05']);

    // Only about people of the team calendar, and only to who has it.
    $stranger = absenceUser('employee');
    $asked = function (User $viewer): array {
        $this->actingAs($viewer);

        return app(Availability::class)->awayUntil([$this->employee->id]);
    };
    expect($asked($colleague))->toBe([$this->employee->id => '2026-11-09'])
        ->and($asked($stranger))->toBe([])
        ->and($asked(User::factory()->create()))->toBe([]);

    app(TenantModules::class)->disable('absences');
    expect($asked($colleague))->toBe([]);
    app(TenantModules::class)->enable('absences');

    $this->travelTo('2026-11-10 09:00:00');
    expect(app(Availability::class)->awayUntil([$this->employee->id]))->toBe([]);
});

/** @return array<string, array{int, int}> half days of a day: who would work, and who does */
function thereOn(User $viewer, string $query, string ...$dates): array
{
    $days = collect(test()->actingAs($viewer)->get("/absences/team?{$query}")->assertOk()->inertiaProps('days'))->keyBy('date');

    return array_combine($dates, array_map(fn (string $d): array => [$days[$d]['planned'], $days[$d]['there']], $dates));
}

it('says for each day how many work, with half days, holidays and own working days (S-1843)', function () {
    $half = absenceUser('employee');
    // They were there before the days that are looked at.
    User::query()->update(['created_at' => '2026-01-01 00:00:00']);
    $project = absenceProject([$this->employee->id => 'project_member', $half->id => 'project_member', $this->controller->id => 'project_member']);
    WorkingTime::query()->create(['user_id' => $half->id, 'valid_from' => '2026-11-10', 'minutes' => [480, 480, 0, 0, 0, 0, 0]]);
    askAbsence($this->employee, '2026-11-10', '2026-11-11', 'vacation', ['half_end' => true]);
    decideAbsence($this->controller, lastAbsence());
    // Not decided yet: the person still counts.
    askAbsence($this->employee, '2026-11-13', '2026-11-13');

    expect(thereOn($this->controller, "month=2026-11&project_id={$project->id}", '2026-11-04', '2026-11-10', '2026-11-11', '2026-11-13', '2026-11-14', '2026-11-25'))->toBe([
        '2026-11-04' => [6, 6],
        '2026-11-10' => [6, 4],
        '2026-11-11' => [4, 3],
        '2026-11-13' => [4, 4],
        '2026-11-14' => [0, 0],
        // Statehood Day.
        '2026-11-25' => [0, 0],
    ]);
});

it('counts for each person the holidays of their own region', function () {
    absenceProject([$this->employee->id => 'project_member', $this->controller->id => 'project_member']);
    UserRegion::query()->create(['user_id' => $this->employee->id, 'region' => 'de_bw']);
    expect(thereOn($this->employee, 'month=2026-11', '2026-11-25'))->toBe(['2026-11-25' => [2, 2]]);
});

it('tells nobody by the number that a colleague works away from the office', function () {
    absenceProject([$this->employee->id => 'project_member', $this->controller->id => 'project_member']);
    $colleague = absenceUser('employee');
    absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member'], 'P-00002');
    askAbsence($colleague, '2026-11-10', '2026-11-10', 'remote');
    decideAbsence($this->controller, lastAbsence());

    // Who may know it sees that they work; for the others it is an absence as any other.
    expect(thereOn($this->controller, 'month=2026-11', '2026-11-10'))->toBe(['2026-11-10' => [6, 6]])
        ->and(thereOn($this->employee, 'month=2026-11', '2026-11-10'))->toBe(['2026-11-10' => [6, 4]]);
});

it('shows only the people of a department, and offers only departments with somebody the viewer sees', function () {
    [$colleague, $stranger] = [absenceUser('employee'), absenceUser('employee')];
    absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
    $save = fn (string $name, User ...$people): string => app(Departments::class)->save($this->controller, null, ['name' => $name, 'people' => array_map(fn (User $u): string => $u->id, array_values($people))])->id;
    [$design, $sales] = [$save('Design', $colleague), $save('Sales', $stranger)];
    $seen = fn (User $viewer, string $query): array => $this->actingAs($viewer)->get("/absences/team?month=2026-11{$query}")->assertOk()->inertiaProps();

    // The colleague of a project is seen, the stranger is not: not even that there is such a department.
    expect($seen($this->employee, '')['departments'])->toBe([['id' => $design, 'name' => 'Design']])
        ->and(array_column($seen($this->employee, "&department_id={$design}")['people'], 'id'))->toBe([$colleague->id])
        ->and(array_column($seen($this->controller, "&view=year&department_id={$sales}")['people'], 'id'))->toBe([$stranger->id]);
    // One that is gone, or that the viewer may not know of, shows everybody they see (review of 0.29, L7).
    $everybody = fn (string $query): array => [array_column($seen($this->employee, $query)['people'], 'id'), $seen($this->employee, $query)['department'], $seen($this->employee, $query)['project']];
    foreach (['month', 'quarter', 'year'] as $view) {
        expect($everybody("&view={$view}&department_id={$sales}"))->toEqual($everybody("&view={$view}"))->not->toContain($stranger->id);
    }
    // Leading one shows nobody more.
    app(Departments::class)->save($this->controller, $sales, ['name' => 'Sales', 'lead_id' => $this->employee->id, 'people' => [$stranger->id]]);
    expect($everybody("&department_id={$sales}"))->toEqual($everybody(''))->and($everybody('')[0])->not->toContain($stranger->id)->and($everybody('')[1])->toBeNull();

    $token = app(ApiTokens::class)->create(absenceUser('admin'), 't', ['absences:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson("/api/v1/absences/team?month=2026-11&department_id={$design}")->assertOk()->assertJsonCount(1, 'people');
    $this->getJson('/api/v1/absences/team?month=2026-11&department_id=01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
});

it('shows only the people of a project, and offers only projects a person may choose', function () {
    $colleague = absenceUser('employee');
    $first = absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
    $second = absenceProject([$this->employee->id => 'project_member'], 'P-00002');
    $other = absenceProject([$colleague->id => 'project_member'], 'P-00003');
    $names = fn (User $viewer, string $query): array => collect($this->actingAs($viewer)->get("/absences/team?month=2026-11{$query}")->assertOk()->inertiaProps('people'))->pluck('id')->sort()->values()->all();

    expect($names($this->employee, "&project_id={$second->id}"))->toBe([$this->employee->id])
        ->and($names($this->employee, "&project_id={$first->id}"))->toBe(collect([$this->employee->id, $colleague->id])->sort()->values()->all())
        ->and($names($this->controller, "&project_id={$other->id}"))->toBe([$colleague->id])
        ->and($this->actingAs($this->employee)->get('/absences/team')->inertiaProps('projects'))->toHaveCount(2);
    foreach (['month', 'quarter', 'year'] as $view) {
        expect($names($this->employee, "&view={$view}&project_id={$other->id}"))->toBe($names($this->employee, "&view={$view}"))
            ->and($this->get("/absences/team?view={$view}&project_id={$other->id}")->inertiaProps('project'))->toBeNull();
    }
    // A cancellation comes back to the same choice.
    askAbsence($this->employee, '2026-11-16', '2026-11-16');
    $asked = lastAbsence();
    $this->actingAs($this->controller)->post("/absences/{$asked->id}/cancel?month=2026-11&project_id={$first->id}", ['reason' => 'No'])->assertRedirect("/absences/team?month=2026-11&project_id={$first->id}");
});

it('shows a year with the half days of each month and no sort to who may not know it', function () {
    $colleague = absenceUser('employee');
    $project = absenceProject([$this->employee->id => 'project_member', $colleague->id => 'project_member']);
    askAbsence($colleague, '2026-11-30', '2026-12-01', 'sick');
    decideAbsence($this->controller, lastAbsence());
    askAbsence($colleague, '2026-12-14', '2026-12-14');
    $months = fn (User $viewer): array => collect($this->actingAs($viewer)->get("/absences/team?month=2026-11&view=year&project_id={$project->id}")->assertOk()->inertiaProps('people'))->firstWhere('id', $colleague->id)['months'];

    expect($months($this->controller))->toHaveCount(12)
        ->and($months($this->controller)[10])->toEqual(['month' => '2026-11', 'away' => ['sick' => 2], 'elsewhere' => [], 'waiting' => 0, 'minutes' => 0, 'waiting_minutes' => 0])
        ->and($months($this->controller)[11])->toEqual(['month' => '2026-12', 'away' => ['sick' => 2], 'elsewhere' => [], 'waiting' => 2, 'minutes' => 0, 'waiting_minutes' => 0])
        // The colleague of the project learns neither the sort nor what is only asked for.
        ->and($months($this->employee)[11])->toEqual(['month' => '2026-12', 'away' => ['absent' => 2], 'elsewhere' => [], 'waiting' => 0, 'minutes' => 0, 'waiting_minutes' => 0]);

    $token = app(ApiTokens::class)->create(absenceUser('admin'), 't', ['absences:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $year = $this->withToken($token)->getJson("/api/v1/absences/team?view=year&month=2026-02&project_id={$project->id}")->assertOk()->assertJsonCount(365, 'days')->assertJsonCount(2, 'people');
    expect($year->json('people.0'))->toHaveKeys(['id', 'name', 'months'])->not->toHaveKey('absences')
        ->and($year->json('days.0'))->toEqual(['date' => '2026-01-01', 'weekend' => false, 'planned' => 0, 'there' => 0]);
    $this->getJson('/api/v1/absences/team?project_id=01J00000000000000000000000')->assertNotFound();
});

it('counts in a year only days somebody does not work, so the months agree with the days (S-1843)', function () {
    $saturday = absenceUser('employee');
    $project = absenceProject([$this->employee->id => 'project_member', $saturday->id => 'project_member']);
    WorkingTime::query()->create(['user_id' => $saturday->id, 'valid_from' => '2026-01-01', 'minutes' => [0, 480, 480, 480, 480, 480, 0]]);
    foreach ([['2026-11-09', '2026-11-10', 'remote'], ['2026-11-12', '2026-11-12', 'vacation'], ['2026-11-16', '2026-11-16', 'training']] as [$from, $to, $type]) {
        askAbsence($this->employee, $from, $to, $type);
        decideAbsence($this->controller, lastAbsence());
    }
    // Friday to Tuesday of somebody who works on Saturday, not on Monday.
    askAbsence($saturday, '2026-11-20', '2026-11-24');
    decideAbsence($this->controller, lastAbsence());
    $people = fn (User $viewer): array => $this->actingAs($viewer)->get("/absences/team?month=2026-11&view=year&project_id={$project->id}")->assertOk()->inertiaProps();
    foreach ([$this->controller, $this->employee] as $viewer) {
        $props = $people($viewer);
        $days = collect($props['days'])->filter(fn (array $d): bool => str_starts_with($d['date'], '2026-11'))->sum(fn (array $d): int => $d['planned'] - $d['there']);
        expect(collect($props['people'])->sum(fn (array $p): int => array_sum($p['months'][10]['away'])))->toBe($days);
    }
    $own = collect($people($this->controller)['people'])->firstWhere('id', $this->employee->id)['months'][10];
    expect($own)->toEqual(['month' => '2026-11', 'away' => ['vacation' => 2], 'elsewhere' => ['remote' => 4, 'training' => 2], 'waiting' => 0, 'minutes' => 0, 'waiting_minutes' => 0]);
    // Asked for only: work from elsewhere is still no absence.
    askAbsence($this->employee, '2026-11-26', '2026-11-27', 'remote');
    expect(collect($people($this->controller)['people'])->firstWhere('id', $this->employee->id)['months'][10])->toEqual(['month' => '2026-11', 'away' => ['vacation' => 2], 'elsewhere' => ['remote' => 8, 'training' => 2], 'waiting' => 0, 'minutes' => 0, 'waiting_minutes' => 0]);
    $year = app(TeamCalendar::class)->year($this->controller, 2028);
    expect($year['days'])->toHaveCount(366)->and(collect($year['days'])->firstWhere('date', '2028-02-29'))->toMatchArray(['weekend' => false, 'planned' => 6]);
});

it('opens a year of 200 people without asking for each of them', function () {
    $ids = User::factory()->count(200)->create()->modelKeys();
    foreach (array_chunk($ids, 50) as $some) {
        $asked = array_combine($some, array_map(fn (): string => (string) Str::ulid(), $some));
        DB::table('absence_requests')->insert(array_map(fn (string $id): array => ['id' => $asked[$id], 'tenant_id' => $this->tenant->id, 'user_id' => $id, 'type' => 'vacation', 'start_date' => '2026-08-01', 'end_date' => '2026-08-28', 'half_start' => false, 'half_end' => false, 'halves' => 56, 'status' => 'approved'], $some));
        DB::table('absence_days')->insert(array_merge(...array_map(fn (string $id): array => array_map(fn (int $d): array => ['id' => (string) Str::ulid(), 'tenant_id' => $this->tenant->id, 'request_id' => $asked[$id], 'user_id' => $id, 'day' => sprintf('2026-08-%02d', $d), 'halves' => 2], range(1, 28)), $some)));
    }
    DB::enableQueryLog();
    $cpu = getrusage()['ru_utime.tv_sec'] * 1000 + getrusage()['ru_utime.tv_usec'] / 1000;
    app(TeamCalendar::class)->year($this->controller, 2026);
    $spent = getrusage()['ru_utime.tv_sec'] * 1000 + getrusage()['ru_utime.tv_usec'] / 1000 - $cpu;
    expect(count(DB::getQueryLog()))->toBeLessThan(25);
    // The recording of coverage multiplies the time; every other run measures it.
    if (! extension_loaded('pcov')) {
        expect($spent)->toBeLessThan(1500);
    }
});
