<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\EntryRate;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Domain\EntryTotals;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\RecurringBookings;
use Modules\Timesheets\Domain\Rounding;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timer;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-0944 booking and rounding, S-0945 week, S-0947 approval and correction,
 * S-0948 month close.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    $this->travelTo('2026-11-05 09:00:00');
    [$this->project, $this->package] = timeProject();
    $this->employee = timeUser('employee');
    timeJoin($this->project, $this->employee, 'project_member');
});

function timeUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @return array{0: Project, 1: WorkPackage} */
function timeProject(string $number = 'P-00001'): array
{
    $company = Company::query()->firstOrCreate(['number' => 'C-00001'], ['name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => $number, 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR', 'budget_minutes' => 6000]);

    return [$project, app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null)];
}

function timeJoin(Project $project, User $user, string $role): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

function book(User $user, int $minutes, string $date = '2026-11-03', ?string $note = null, ?string $package = null): TestResponse
{
    return test()->actingAs($user)->putJson('/timesheets/cells', ['work_package_id' => $package ?? test()->package->id, 'date' => $date, 'minutes' => $minutes, 'description' => $note]);
}

function approved(int $minutes, string $date = '2026-11-03'): TimeEntry
{
    $entry = app(Timesheets::class)->book(test()->employee, test()->package->id, $date, $minutes, null);
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(timeUser('controller'), [$entry->id]);

    return $entry->refresh();
}

it('rounds up by step and minimum', function (int $minutes, int $step, int $minimum, int $billable) {
    expect(Rounding::billable($minutes, $step, $minimum))->toBe($billable);
})->with([[22, 15, 15, 30], [30, 15, 15, 30], [31, 15, 15, 45], [1, 15, 15, 15], [5, 1, 0, 5], [5, 1, 30, 30], [20, 15, 20, 30], [0, 15, 15, 0], [-60, 15, 15, 0], [480, 60, 0, 480], [7, 0, 0, 7]]);

it('stores whole minutes, keeps the original and bills by the contract', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 15, 'minimum_minutes' => 15]);
    $this->package->update(['contract_id' => $contract->id]);

    book($this->employee, 22)->assertOk()->assertJsonPath('entry.duration_minutes', 22)->assertJsonPath('entry.billable_minutes', 30);
    expect(TimeEntry::query()->sole()->work_date->toDateString())->toBe('2026-11-03');

    $this->package->update(['billable' => false]);
    book($this->employee, 25)->assertJsonPath('entry.billable_minutes', 0);
    expect(TimeEntry::query()->count())->toBe(1);
});

it('empties a cell with zero and has one entry per cell', function () {
    book($this->employee, 60);
    book($this->employee, 90);
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(90);
    book($this->employee, 0)->assertOk()->assertJsonPath('entry', null);
    expect(TimeEntry::query()->count())->toBe(0);
});

it('refuses what must not be booked', function (Closure $prepare, array $cell, string $field) {
    $prepare->call($this);
    book($this->employee, ...$cell)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'closed package' => [fn () => $this->package->update(['status' => 'closed']), [60], 'work_package_id'],
    'left the team' => [fn () => ProjectMember::query()->update(['left_on' => '2026-11-01']), [60], 'work_package_id'],
    'inactive project' => [fn () => $this->project->update(['status' => 'closed']), [60], 'work_package_id'],
    'more than a day' => [fn () => null, [1441], 'minutes'],
    'negative' => [fn () => null, [-1], 'minutes'],
    'no date' => [fn () => null, [60, '2026-02-30'], 'date'],
    'locked month' => [fn () => app(Timesheets::class)->setLocked(timeUser('controller'), '2026-11', true, null), [60], 'date'],
]);

it('allows no more than 24 hours on a day over all packages', function () {
    $second = app(WorkBreakdown::class)->add($this->project, ['name' => 'B', 'billable' => true], null);
    book($this->employee, 1000)->assertOk();
    book($this->employee, 441, package: $second->id)->assertUnprocessable()->assertJsonValidationErrors('minutes');
    book($this->employee, 440, package: $second->id)->assertOk();
});

it('requires a description by the rule of the company', function () {
    app(Settings::class)->save('timesheets', ['description_from_minutes' => 30, 'day_warning_minutes' => 600, 'people_figures' => 'teams', 'people_least' => 3], timeUser('admin'));
    app()->forgetScopedInstances();
    book($this->employee, 45)->assertUnprocessable()->assertJsonValidationErrors('description')->assertJsonPath('errors.description.0', 'From 30 minutes a description is required.');
    book($this->employee, 29)->assertOk();
    book($this->employee, 45, note: 'Workshop')->assertOk();
    book($this->employee, 45, note: '   ')->assertUnprocessable();
});

it('rolls time up into work package and project, and shows no amounts', function () {
    $second = app(WorkBreakdown::class)->add($this->project, ['name' => 'B', 'billable' => true], null);
    book($this->employee, 60);
    book($this->employee, 30, '2026-11-04');
    book($this->employee, 15, package: $second->id);

    expect(app(BookedTime::class)->minutesByProject([$this->project->id]))->toBe([$this->project->id => 105])
        ->and(app(BookedTime::class)->minutesByWorkPackage($this->project->id))->toEqualCanonicalizing([$this->package->id => 90, $second->id => 15]);

    $page = $this->actingAs($this->employee)->get('/timesheets?date=2026-11-04')->assertInertia(fn (AssertableInertia $p) => $p
        ->component('Timesheets::Week', false)->where('from', '2026-11-02')->has('days', 7)->has('entries', 3)->has('packages', 2));
    // The names of fields: a random name of a person may contain the word.
    expect((string) json_encode($page->inertiaProps()))->toContain('"entries":')->not->toMatch('/(rate|budget)[a-z_]*":/i');
});

it('knows the week across year ends', function (string $date, string $from, string $to) {
    expect(Timesheets::week($date))->toBe([$from, $to]);
})->with([['2026-11-02', '2026-11-02', '2026-11-08'], ['2026-11-08', '2026-11-02', '2026-11-08'], ['2027-01-01', '2026-12-28', '2027-01-03'], ['2028-02-29', '2028-02-28', '2028-03-05'], ['2026-03-29', '2026-03-23', '2026-03-29']]);

it('submits a week and lets the project lead approve it', function () {
    $lead = timeUser('project_lead');
    timeJoin($this->project, $lead, 'project_lead');
    book($this->employee, 60);
    book($this->employee, 45, '2026-11-10');
    $this->post('/timesheets/submit', ['date' => '2026-11-05'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->where('status', 'submitted')->count())->toBe(1);
    // Submitted time is out of the owner's hands; a new draft may stand beside it.
    book($this->employee, 0)->assertOk();
    $id = TimeEntry::query()->where('status', 'submitted')->sole()->id;

    $this->actingAs($lead)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 1)->where('entries.0.user', $this->employee->name));
    $this->post('/timesheets/approvals', ['ids' => [$id], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $entry = TimeEntry::query()->findOrFail($id);
    expect($entry->status)->toBe('approved')->and($entry->approved_by)->toBe($lead->id)->and($entry->approved_at)->not->toBeNull()
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.approved')->count())->toBe(1);
});

it('returns time with a reason and tells the person once', function () {
    book($this->employee, 60);
    book($this->employee, 60, '2026-11-04');
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $ids = TimeEntry::query()->pluck('id')->all();

    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => $ids, 'decision' => 'reject'])->assertSessionHasErrors('reason');
    $this->post('/timesheets/approvals', ['ids' => $ids, 'decision' => 'reject', 'reason' => 'wrong work package'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->where('status', 'rejected')->count())->toBe(2)
        ->and(AppNotification::query()->where('user_id', $this->employee->id)->count())->toBe(1);

    book($this->employee, 30)->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    expect(TimeEntry::query()->where('status', 'submitted')->count())->toBe(2)->and(TimeEntry::query()->whereNotNull('reject_reason')->count())->toBe(0);
});

it('never lets anyone approve own time or time of other projects', function () {
    $lead = timeUser('project_lead');
    timeJoin($this->project, $lead, 'project_lead');
    [$other] = timeProject('P-00002');
    $otherLead = timeUser('project_lead');
    timeJoin($other, $otherLead, 'project_lead');

    foreach ([$lead, $this->employee] as $user) {
        app(Timesheets::class)->book($user, $this->package->id, '2026-11-03', 60, null);
        app(Timesheets::class)->submitWeek($user, '2026-11-03');
    }
    $own = TimeEntry::query()->where('user_id', $lead->id)->sole();
    $this->actingAs($lead)->post('/timesheets/approvals', ['ids' => [$own->id], 'decision' => 'approve']);
    expect($own->refresh()->status)->toBe('submitted');
    $this->actingAs($otherLead)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 0));
    $this->post('/timesheets/approvals', ['ids' => TimeEntry::query()->pluck('id')->all(), 'decision' => 'approve']);
    expect(TimeEntry::query()->where('status', 'approved')->count())->toBe(0);
    $this->actingAs($this->employee)->get('/timesheets/approvals')->assertForbidden();
    $this->post('/timesheets/approvals', ['ids' => [$own->id], 'decision' => 'approve'])->assertForbidden();
});

it('never changes or deletes approved time', function () {
    $entry = approved(240);
    book($this->employee, 60)->assertOk();
    expect($entry->refresh()->duration_minutes)->toBe(240)->and(TimeEntry::query()->count())->toBe(2)
        ->and(fn () => $entry->update(['duration_minutes' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(fn () => $this->employee->forceDelete())->toThrow(Exception::class);
});

it('keeps time that was not billable as it was approved', function () {
    $this->package->update(['billable' => false]);
    $entry = approved(60);
    $this->package->update(['billable' => true]);
    $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 45, 'reason' => 'typing error'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->whereNotNull('corrects_id')->sole()->billable_minutes)->toBe(0);
});

it('corrects with an entry for the difference', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'X', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 60, 'minimum_minutes' => 0]);
    $this->package->update(['contract_id' => $contract->id]);
    $entry = approved(230);
    expect($entry->billable_minutes)->toBe(240);
    $controller = timeUser('controller');

    $this->actingAs($controller)->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 170, 'reason' => 'typing error'])->assertSessionHasNoErrors();
    $correction = TimeEntry::query()->whereNotNull('corrects_id')->sole();
    expect($correction->duration_minutes)->toBe(-60)->and($correction->billable_minutes)->toBe(-60)->and($correction->approved_by)->toBe($controller->id)
        ->and($entry->refresh()->duration_minutes)->toBe(230);

    // A second correction starts from the corrected value.
    $this->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 230, 'reason' => 'was right'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sum('duration_minutes'))->toEqual(230)->and(TimeEntry::query()->sum('billable_minutes'))->toEqual(240);
    $this->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 230, 'reason' => 'x'])->assertSessionHasErrors('minutes');
    $this->post("/timesheets/entries/{$correction->id}/corrections", ['minutes' => 1, 'reason' => 'x'])->assertSessionHasErrors('minutes');
    $this->actingAs($this->employee)->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 1, 'reason' => 'x'])->assertForbidden();

    $rows = app(ApprovedTime::class)->between($this->project->id, '2026-11-01', '2026-11-30');
    expect($rows)->toHaveCount(3)->and(array_sum(array_column($rows, 'billable_minutes')))->toBe(240);

    // The sums count the same, first and last day included.
    $sums = app(ApprovedTime::class)->sums($rows[0]['date'], $rows[2]['date'])[$this->project->id];
    expect(array_column($sums, 'billable_minutes', 'id'))->toEqualCanonicalizing(array_column($rows, 'billable_minutes', 'id'))
        ->and(app(ApprovedTime::class)->sums('2026-12-01', '2026-12-31'))->toBe([]);
});

it('locks a month for bookings, submissions, approvals and corrections', function () {
    $entry = approved(60);
    book($this->employee, 30, '2026-11-04');
    $controller = timeUser('controller');
    $this->actingAs($controller)->get('/timesheets/periods?month=2026-11')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 2)->where('unapproved', 1)->where('nextPage', null)->where('locked', false));
    $this->post('/timesheets/periods', ['month' => '2026-11', 'locked' => true])->assertSessionHasNoErrors();

    book($this->employee, 0, '2026-11-04')->assertUnprocessable();
    $this->actingAs($this->employee)->post('/timesheets/submit', ['date' => '2026-11-04'])->assertSessionHasErrors('date');
    $this->actingAs($controller)->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 1, 'reason' => 'x'])->assertSessionHasErrors('date');
    book($this->employee, 30, '2026-12-01')->assertOk();

    $this->actingAs($controller)->post('/timesheets/periods', ['month' => '2026-11', 'locked' => false])->assertSessionHasErrors('reason');
    $this->post('/timesheets/periods', ['month' => '2026-11', 'locked' => false, 'reason' => 'late booking'])->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'timesheets.period.reopened')->sole()->contextData()['reason'])->toBe('late booking');
    book($this->employee, 45, '2026-11-04')->assertOk();
    $this->post('/timesheets/periods', ['month' => '2026-11', 'locked' => true])->assertForbidden();
});

it('measures real minutes per local day', function (string $from, string $to, array $parts) {
    expect(Timers::split(CarbonImmutable::parse($from), CarbonImmutable::parse($to), 'Europe/Sarajevo'))->toBe($parts);
})->with([
    'a morning' => ['2026-11-05 08:00:00Z', '2026-11-05 09:10:59Z', ['2026-11-05' => 70]],
    'over midnight' => ['2026-11-05 22:30:00Z', '2026-11-05 23:45:00Z', ['2026-11-05' => 30, '2026-11-06' => 45]],
    'clocks back' => ['2026-10-24 23:00:00Z', '2026-10-25 02:00:00Z', ['2026-10-25' => 180]],
    'clocks forward' => ['2026-03-28 23:00:00Z', '2026-03-29 02:00:00Z', ['2026-03-29' => 180]],
    'seconds' => ['2026-11-05 08:00:00Z', '2026-11-05 08:00:59Z', []],
]);

it('books the timer, adds to the cell and runs only once', function () {
    $second = app(WorkBreakdown::class)->add($this->project, ['name' => 'B', 'billable' => true], null);
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    book($this->employee, 20, '2026-11-05', 'Call');
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travel(70)->minutes();
    // A second timer stops and books the first.
    $this->post('/timesheets/timer', ['work_package_id' => $second->id])->assertSessionHasNoErrors();
    expect(Timer::query()->sole()->work_package_id)->toBe($second->id)->and(TimeEntry::query()->sole()->duration_minutes)->toBe(90);
    $this->travel(15)->minutes();
    $this->get('/timesheets')->assertInertia(fn (AssertableInertia $p) => $p->where('timer.work_package_id', $second->id));
    $this->post('/timesheets/timer/stop', ['description' => 'Review'])->assertSessionHasNoErrors();
    expect(Timer::query()->count())->toBe(0)->and(TimeEntry::query()->where('work_package_id', $second->id)->sole()->description)->toBe('Review');

    $this->post('/timesheets/timer', ['work_package_id' => $second->id]);
    $this->travel(5)->minutes();
    app(Timesheets::class)->setLocked(timeUser('controller'), '2026-11', true, null);
    $this->post('/timesheets/timer/stop')->assertSessionHasErrors('date');
    expect(Timer::query()->count())->toBe(1);
    $this->delete('/timesheets/timer');
    expect(Timer::query()->count())->toBe(0);
});

it('books a timer of 25 hours over midnight on both days, nothing lost and no day over 24 hours (QA-07)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->travelTo('2026-11-04 07:00:00');
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travel(25)->hours();
    // The session has passed its lifetime: signed in again.
    $this->flushSession();
    $this->post('/timesheets/timer/stop')->assertSessionHasNoErrors()->assertRedirect('/timesheets');

    expect(Timer::query()->count())->toBe(0)
        ->and(TimeEntry::query()->orderBy('work_date')->get()->map(fn (TimeEntry $e): array => [$e->work_date->toDateString(), $e->duration_minutes])->all())
        ->toBe([['2026-11-04', 960], ['2026-11-05', 540]]);
});

it('books a timer over the whole day of 25 hours of the clock change (QA-07)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->travelTo('2026-10-24 22:00:00');
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo('2026-10-25 23:00:00');
    $this->flushSession();
    $this->post('/timesheets/timer/stop')->assertSessionHasNoErrors()->assertRedirect('/timesheets');

    expect(Timer::query()->count())->toBe(0)->and(TimeEntry::query()->sole()->duration_minutes)->toBe(1500);
    // The day takes no more than its 25 hours; a day of 24 hours still takes 24.
    book($this->employee, 1, '2026-10-25', package: app(WorkBreakdown::class)->add($this->project, ['name' => 'B', 'billable' => true], null)->id)->assertUnprocessable();
    book($this->employee, 1441, '2026-10-26')->assertUnprocessable();
});

it('books and corrects the 25 hours of the clock change by HTTP (QA-07)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    book($this->employee, 1500, '2026-10-25')->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-10-25');
    app(Timesheets::class)->approve(timeUser('admin'), [TimeEntry::query()->sole()->id]);
    $entry = TimeEntry::query()->sole();
    $correct = fn (int $minutes): TestResponse => $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => $minutes, 'reason' => 'x']);

    $correct(1501)->assertSessionHasErrors('minutes');
    $correct(1490)->assertSessionHasNoErrors();
    expect((int) TimeEntry::query()->sum('duration_minutes'))->toBe(1490);
    // More than the longest local day is no input at all.
    book($this->employee, 1561, '2026-10-26')->assertUnprocessable()->assertJsonValidationErrors('minutes');
});

it('takes the length of the local day: 23 hours in spring, the zone of the person before the tenant (QA-07)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    book($this->employee, 1381, '2026-03-29')->assertUnprocessable()->assertJsonPath('errors.minutes.0', 'A day has 24 hours.');
    book($this->employee, 1380, '2026-03-29')->assertOk();

    // New York changes its clocks a week later than Sarajevo.
    $this->employee->update(['timezone' => 'America/New_York']);
    book($this->employee, 1441, '2026-10-25')->assertUnprocessable();
    book($this->employee, 1440, '2026-10-25')->assertOk();
    book($this->employee, 1500, '2026-11-01')->assertOk();
    book($this->employee, 1501, '2026-11-01')->assertUnprocessable();
});

it('always lets a full day be reduced, also after the zone of the person changed (QA-07)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    book($this->employee, 1500, '2026-10-25')->assertOk();
    $this->employee->update(['timezone' => 'UTC']);

    book($this->employee, 1490, '2026-10-25')->assertOk();
    book($this->employee, 1495, '2026-10-25')->assertUnprocessable();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(1490);

    // An approved day of 25 hours can be corrected down as well.
    $this->employee->update(['timezone' => null]);
    app(Timesheets::class)->submitWeek($this->employee, '2026-10-25');
    app(Timesheets::class)->approve(timeUser('admin'), [TimeEntry::query()->sole()->id]);
    $this->employee->update(['timezone' => 'UTC']);
    $this->actingAs(timeUser('controller'))->post('/timesheets/entries/'.TimeEntry::query()->sole()->id.'/corrections', ['minutes' => 1450, 'reason' => 'x'])->assertSessionHasNoErrors();
    expect((int) TimeEntry::query()->sum('duration_minutes'))->toBe(1450);
});

it('refuses a timer where the user cannot book', function () {
    $this->actingAs(timeUser('employee'))->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasErrors('work_package_id');
});

it('warns once per threshold of the contract budget', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0, 'budget_minutes' => 600]);
    $this->package->update(['contract_id' => $contract->id]);
    $lead = timeUser('project_lead');
    timeJoin($this->project, $lead, 'project_lead');
    $count = fn (): int => AppNotification::query()->where('user_id', $lead->id)->where('type', 'projects.budget')->count();

    approved(419);
    expect($count())->toBe(0);
    approved(1, '2026-11-04');
    expect($count())->toBe(1);
    approved(60, '2026-10-05');
    expect($count())->toBe(1);
    // 90 and 100 percent at once are one notice.
    approved(120, '2026-10-06');
    expect($count())->toBe(2)->and(AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'projects.budget')->count())->toBe(0);
});

it('never reaches another tenant', function () {
    $entry = approved(60);
    $other = Tenant::factory()->create();
    [$package, $user] = app(TenantContext::class)->run($other, function () {
        [$project, $package] = timeProject();
        $user = User::factory()->create();

        return [$package, $user];
    });
    book($this->employee, 60, package: $package->id)->assertUnprocessable();
    app(TenantContext::class)->run($other, function () use ($entry) {
        expect(TimeEntry::query()->count())->toBe(0)->and(app(ApprovedTime::class)->between($entry->project_id, '2026-01-01', '2026-12-31'))->toBe([]);
    });
});

it('keeps one entry per cell when the submitted time comes back beside a new draft', function (int $minutes) {
    book($this->employee, 60)->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30)->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    // Nothing booked is lost: both are one entry now.
    expect((int) TimeEntry::query()->whereIn('status', TimeEntry::EDITABLE)->sole()->duration_minutes)->toBe(90);

    // Setting the cell sets it: nothing the owner may change stays beside the new value.
    book($this->employee, $minutes)->assertOk();
    expect((int) TimeEntry::query()->whereIn('status', TimeEntry::EDITABLE)->sum('duration_minutes'))->toBe($minutes);
})->with(['changed' => 45, 'emptied' => 0]);

it('keeps every word of both descriptions when entries of a cell are merged', function () {
    $first = str_repeat('a', 1500);
    $second = str_repeat('b', 1500);
    book($this->employee, 60, '2026-11-02', $first)->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-02', $second)->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    $merged = TimeEntry::query()->sole();
    expect($merged->description)->toContain($first)->toContain($second);

    // The owner can still change the cell with its whole text.
    book($this->employee, 45, '2026-11-02', $merged->description)->assertOk();
});

it('keeps a merged description within what a cell and every database take', function () {
    book($this->employee, 60, '2026-11-02', str_repeat('a', 6000))->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-02', str_repeat('b', 6000))->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    $merged = TimeEntry::query()->sole();
    // 10,000 characters of four bytes still fit a TEXT column of MySQL.
    expect(mb_strlen((string) $merged->description))->toBe(Timesheets::DESCRIPTION);
    book($this->employee, 45, '2026-11-02', $merged->description)->assertOk();
});

it('keeps a long description when a timer is stopped on the cell', function () {
    book($this->employee, 30, '2026-11-02', str_repeat('c', 5000))->assertOk();
    app(Timesheets::class)->addTo($this->employee, $this->package->id, '2026-11-02', 15, 'timer');

    expect(mb_strlen((string) TimeEntry::query()->sole()->description))->toBe(5000 + 2 + 5);
});

it('keeps a merged description of four-byte characters within a TEXT column', function () {
    // 80,008 bytes uncut: more than the 65,535 a TEXT column of MySQL and MariaDB takes.
    book($this->employee, 60, '2026-11-02', str_repeat('😀', Timesheets::DESCRIPTION))->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-02', str_repeat('🙂', Timesheets::DESCRIPTION))->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    $merged = TimeEntry::query()->sole();
    expect([$merged->status, $merged->duration_minutes, mb_strlen((string) $merged->description)])->toBe(['rejected', 90, Timesheets::DESCRIPTION])
        ->and(mb_check_encoding((string) $merged->description, 'UTF-8'))->toBeTrue();
});

it('tells the owner and the audit log when merging shortened a description', function () {
    book($this->employee, 60, '2026-11-02', str_repeat('a', 6000))->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-02', str_repeat('b', 6000))->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    $notice = AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'timesheets.rejected')->sole();
    expect([$notice->data['message'], $notice->data['args']['limit'] ?? null])->toBe(['timesheets:notice.rejected_shortened', Timesheets::DESCRIPTION])
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.rejected')->sole()->contextData())->toBe(['description_cut' => 2002]);
});

it('names the day of the shortened description when several entries come back', function () {
    book($this->employee, 60, '2026-11-02', 'short')->assertOk();
    book($this->employee, 60, '2026-11-04', str_repeat('a', 6000))->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-04', str_repeat('b', 6000))->assertOk();
    $ids = TimeEntry::query()->where('status', 'submitted')->orderBy('work_date')->pluck('id')->all();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => $ids, 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    $notice = AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'timesheets.rejected')->sole();
    expect([$notice->data['message'], $notice->data['args']['date'] ?? null, $notice->data['url'] ?? null])
        ->toBe(['timesheets:notice.rejected_shortened', '2026-11-04', '/timesheets?date=2026-11-04']);
});

it('books nothing of a timer across midnight when the note does not fit the second day', function () {
    $this->tenant->update(['timezone' => 'UTC']);
    $this->travelTo(CarbonImmutable::parse('2026-11-05 23:30:00', 'UTC'));
    book($this->employee, 20, '2026-11-06', str_repeat('c', Timesheets::DESCRIPTION))->assertOk();
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travel(60)->minutes();

    // The first day would fit, the second does not: neither is booked.
    $this->post('/timesheets/timer/stop', ['description' => 'Review'])->assertSessionHasErrors('description');
    expect(Timer::query()->count())->toBe(1)->and(TimeEntry::query()->sole()->duration_minutes)->toBe(20);

    $this->post('/timesheets/timer/stop')->assertSessionHasNoErrors();
    expect(Timer::query()->count())->toBe(0)
        ->and(TimeEntry::query()->orderBy('work_date')->get()->map(fn (TimeEntry $e): array => [$e->work_date->toDateString(), $e->duration_minutes])->all())->toBe([['2026-11-05', 30], ['2026-11-06', 50]]);
});

it('says nothing about shortening when the merged description fits', function () {
    book($this->employee, 60, '2026-11-02', 'first')->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-02', 'second')->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $this->actingAs(timeUser('controller'))->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasNoErrors();

    expect(AppNotification::query()->where('user_id', $this->employee->id)->where('type', 'timesheets.rejected')->sole()->data['message'])->toBe('timesheets:notice.rejected')
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.rejected')->sole()->contextData())->toBe([]);
});

it('keeps the timer running when its note no longer fits the cell', function () {
    book($this->employee, 20, '2026-11-05', str_repeat('c', Timesheets::DESCRIPTION))->assertOk();
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travel(30)->minutes();

    $this->post('/timesheets/timer/stop', ['description' => 'Review'])->assertSessionHasErrors('description');
    expect(Timer::query()->count())->toBe(1)->and(TimeEntry::query()->sole()->duration_minutes)->toBe(20);

    // Without the note the time is booked and the text of the cell stays whole.
    $this->post('/timesheets/timer/stop')->assertSessionHasNoErrors();
    $entry = TimeEntry::query()->sole();
    expect(Timer::query()->count())->toBe(0)->and([$entry->duration_minutes, mb_strlen((string) $entry->description)])->toBe([50, Timesheets::DESCRIPTION]);
});

it('refuses a timer note above 2,000 characters and keeps the timer', function () {
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travel(30)->minutes();

    $this->post('/timesheets/timer/stop', ['description' => str_repeat('d', 2001)])->assertSessionHasErrors('description');
    expect(Timer::query()->count())->toBe(1)->and(TimeEntry::query()->count())->toBe(0);
    $this->post('/timesheets/timer/stop', ['description' => str_repeat('d', 2000)])->assertSessionHasNoErrors();
    expect(mb_strlen((string) TimeEntry::query()->sole()->description))->toBe(2000);
});

it('refuses a rejection in a locked month and leaves the draft beside it alone', function () {
    book($this->employee, 60, '2026-11-02', 'first')->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    book($this->employee, 30, '2026-11-02', 'second')->assertOk();
    $submitted = TimeEntry::query()->where('status', 'submitted')->sole();
    $controller = timeUser('controller');
    app(Timesheets::class)->setLocked($controller, '2026-11', true, null);

    $this->actingAs($controller)->post('/timesheets/approvals', ['ids' => [$submitted->id], 'decision' => 'reject', 'reason' => 'wrong'])->assertSessionHasErrors('date');
    expect(TimeEntry::query()->orderBy('duration_minutes')->get()->map(fn (TimeEntry $e): array => [$e->status, $e->duration_minutes, $e->description])->all())
        ->toBe([['draft', 30, 'second'], ['submitted', 60, 'first']]);
});

it('refuses decisions in a locked month', function (array $decision) {
    book($this->employee, 60)->assertOk();
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    $entry = TimeEntry::query()->sole();
    $controller = timeUser('controller');
    app(Timesheets::class)->setLocked($controller, '2026-11', true, null);

    $this->actingAs($controller)->post('/timesheets/approvals', ['ids' => [$entry->id], ...$decision])->assertSessionHasErrors('date');
    expect($entry->refresh()->status)->toBe('submitted');
})->with(['approve' => [['decision' => 'approve']], 'reject' => [['decision' => 'reject', 'reason' => 'wrong']]]);

it('sends no budget notice to a lead who left the project', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0, 'budget_minutes' => 100]);
    $this->package->update(['contract_id' => $contract->id]);
    $former = timeUser('project_lead');
    timeJoin($this->project, $former, 'project_lead');
    ProjectMember::query()->where('user_id', $former->id)->update(['left_on' => '2026-10-31']);
    $lead = timeUser('project_lead');
    timeJoin($this->project, $lead, 'project_lead');

    approved(80);
    $count = fn (User $u): int => AppNotification::query()->where('user_id', $u->id)->where('type', 'projects.budget')->count();
    expect($count($lead))->toBe(1)->and($count($former))->toBe(0);
});

it('takes the limits of a day and the leap day', function (int $minutes, string $date, int $status) {
    book($this->employee, $minutes, $date)->assertStatus($status);
    expect(TimeEntry::query()->count())->toBe($status === 200 ? 1 : 0);
})->with([
    'a whole day' => [1440, '2026-11-03', 200], 'one minute' => [1, '2026-11-03', 200], 'leap day' => [60, '2028-02-29', 200],
    'no leap year' => [60, '2027-02-29', 422], 'before 2000' => [60, '2000-01-01', 422], 'after 2099' => [60, '2100-01-01', 422],
]);

it('does not count bookings against the limits of other pages', function () {
    // 240 cells a minute are allowed; saving the profile has its own limit of 30.
    foreach (range(1, 30) as $minutes) {
        book($this->employee, $minutes)->assertOk();
    }
    $this->patch('/settings/profile', ['name' => 'Renamed Person', 'email' => $this->employee->email])->assertRedirect();
    expect($this->employee->refresh()->name)->toBe('Renamed Person');
});

it('lets nobody correct the own time', function () {
    $controller = timeUser('controller');
    timeJoin($this->project, $controller, 'project_member');
    $entry = app(Timesheets::class)->book($controller, $this->package->id, '2026-11-03', 60, null);
    app(Timesheets::class)->submitWeek($controller, '2026-11-03');
    app(Timesheets::class)->approve(timeUser('admin'), [$entry->id]);

    $this->actingAs($controller)->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 600, 'reason' => 'more'])->assertForbidden();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(60);
});

it('allows no more than 24 hours on a day by correction', function () {
    $second = app(WorkBreakdown::class)->add($this->project, ['name' => 'B', 'billable' => true], null);
    $entry = approved(1000);
    book($this->employee, 400, package: $second->id)->assertOk();
    $correct = fn (int $minutes): TestResponse => $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => $minutes, 'reason' => 'x']);

    $correct(1041)->assertSessionHasErrors('minutes');
    $correct(1040)->assertSessionHasNoErrors();
    expect((int) TimeEntry::query()->sum('duration_minutes'))->toBe(1440);
});

it('measures whole days of 23 and 25 hours', function (string $from, string $to, array $parts) {
    expect(Timers::split(CarbonImmutable::parse($from), CarbonImmutable::parse($to), 'Europe/Sarajevo'))->toBe($parts);
})->with([
    'clocks forward' => ['2026-03-28 23:00:00Z', '2026-03-29 22:00:00Z', ['2026-03-29' => 1380]],
    'clocks back' => ['2026-10-24 22:00:00Z', '2026-10-25 23:00:00Z', ['2026-10-25' => 1500]],
    'over the leap day' => ['2028-02-28 22:30:00Z', '2028-02-29 23:30:00Z', ['2028-02-28' => 30, '2028-02-29' => 1440, '2028-03-01' => 30]],
]);

it('serves the API for the own time', function () {
    $admin = timeUser('admin');
    timeJoin($this->project, $admin, 'project_member');
    $secret = app(ApiTokens::class)->create($admin, 't', ['timesheets:read', 'timesheets:write'], 30)['secret'];
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);

    $this->withToken($secret)->putJson('/api/v1/timesheets/entries', ['work_package_id' => $this->package->id, 'date' => '2026-11-03', 'minutes' => 75])->assertOk()->assertJsonPath('entry.duration_minutes', 75);
    $this->getJson('/api/v1/timesheets/entries?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.duration_minutes', 75);
    $this->getJson('/api/v1/timesheets/entries?from=2026-01-01&to=2026-11-30')->assertUnprocessable();
});

it('refuses an entry without a duration', function (array $minutes) {
    $this->actingAs($this->employee)->putJson('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2026-11-03', ...$minutes, 'description' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('minutes');
    expect(TimeEntry::query()->count())->toBe(0);
})->with(['missing' => [[]], 'empty' => [['minutes' => null]], 'text' => [['minutes' => 'abc']]]);

it('tells the employee what to do when a booking is refused', function (Closure $prepare, string $field, string $message) {
    $user = $prepare->call($this);
    book($user instanceof User ? $user : $this->employee, 60)->assertUnprocessable()->assertJsonPath("errors.{$field}.0", $message);
    expect(TimeEntry::query()->count())->toBe(0);
})->with([
    'closed package' => [function () {
        $this->package->update(['status' => 'closed']);
    }, 'work_package_id', 'You cannot book on this work package on this day. Ask the project lead.'],
    'not in the team' => [fn () => timeUser('employee'), 'work_package_id', 'You cannot book on this work package on this day. Ask the project lead.'],
    'locked month' => [function () {
        app(Timesheets::class)->setLocked(timeUser('controller'), '2026-11', true, null);
    }, 'date', 'The month 2026-11 is locked.'],
]);

it('allows more than the warning hours of a day and gives the week the limit to warn from', function () {
    book($this->employee, 660)->assertOk()->assertJsonPath('entry.duration_minutes', 660);
    $this->get('/timesheets?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p->where('dayWarning', 600));

    app(Settings::class)->save('timesheets', ['description_from_minutes' => 0, 'day_warning_minutes' => 480, 'people_figures' => 'teams', 'people_least' => 3], timeUser('admin'));
    app()->forgetScopedInstances();
    book($this->employee, 500, '2026-11-04')->assertOk();
    $this->get('/timesheets?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p->where('dayWarning', 480));
    expect((int) TimeEntry::query()->sum('duration_minutes'))->toBe(1160);
});

it('opens the week of today in the time zone of the tenant', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // Sunday 23:30 in UTC is already Monday in Sarajevo.
    $this->travelTo(CarbonImmutable::parse('2026-11-08 23:30:00', 'UTC'));
    $this->actingAs($this->employee)->get('/timesheets')->assertInertia(fn (AssertableInertia $p) => $p->where('from', '2026-11-09'));
});

it('sums a week on three work packages in two projects', function () {
    $third = app(WorkBreakdown::class)->add($this->project, ['name' => 'Workshops', 'billable' => true], null);
    [$other, $otherPackage] = timeProject('P-00002');
    timeJoin($other, $this->employee, 'project_member');

    foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07', '2026-11-08'] as $day) {
        book($this->employee, 60, $day)->assertOk();
        book($this->employee, 45, $day, package: $third->id)->assertOk();
        book($this->employee, 30, $day, package: $otherPackage->id)->assertOk();
    }

    expect(app(BookedTime::class)->minutesByProject([$this->project->id, $other->id]))->toEqualCanonicalizing([$this->project->id => 735, $other->id => 210])
        ->and(app(BookedTime::class)->minutesByWorkPackage($this->project->id))->toEqualCanonicalizing([$this->package->id => 420, $third->id => 315])
        ->and(app(BookedTime::class)->minutesByWorkPackage($other->id))->toBe([$otherPackage->id => 210]);
    $this->get('/timesheets?date=2026-11-05')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 21)->has('packages', 3));
});

it('books a timer from 09:00 to 10:10 as a draft of 70 minutes with the rounding of the contract', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2026-03', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 15, 'minimum_minutes' => 15]);
    $this->package->update(['contract_id' => $contract->id]);
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 09:00 in Sarajevo.
    $this->travelTo(CarbonImmutable::parse('2026-11-05 08:00:00', 'UTC'));

    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2026-11-05 09:10:00', 'UTC'));
    $this->post('/timesheets/timer/stop')->assertSessionHasNoErrors();

    $entry = TimeEntry::query()->sole();
    expect($entry->status)->toBe('draft')->and($entry->duration_minutes)->toBe(70)->and($entry->billable_minutes)->toBe(75)
        ->and($entry->work_date->toDateString())->toBe('2026-11-05');
});

it('keeps a running timer after a reload and on another device of the same user', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 08:00:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travel(30)->minutes();

    $this->get('/timesheets')->assertInertia(fn (AssertableInertia $p) => $p->where('timer.work_package_id', $this->package->id)->where('timer.started_at', '2026-11-05T08:00:00Z'));
    // Another device: a new session of the same person.
    $this->flushSession();
    $this->actingAs($this->employee)->get('/timesheets')->assertInertia(fn (AssertableInertia $p) => $p->where('timer.started_at', '2026-11-05T08:00:00Z'));
    $this->actingAs(timeUser('employee'))->get('/timesheets')->assertInertia(fn (AssertableInertia $p) => $p->where('timer', null));
});

it('has the own time of a project lead approved by another approver', function () {
    $lead = timeUser('project_lead');
    timeJoin($this->project, $lead, 'project_lead');
    $second = timeUser('project_lead');
    timeJoin($this->project, $second, 'project_lead');
    $own = app(Timesheets::class)->book($lead, $this->package->id, '2026-11-03', 60, null);
    app(Timesheets::class)->submitWeek($lead, '2026-11-03');

    $this->actingAs($lead)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 0));
    $this->actingAs($second)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 1)->where('entries.0.user', $lead->name));
    $this->post('/timesheets/approvals', ['ids' => [$own?->id], 'decision' => 'approve'])->assertSessionHasNoErrors();
    expect($own?->refresh()->status)->toBe('approved')->and($own?->approved_by)->toBe($second->id);
});

it('shows the approved entry and its correction side by side in the history', function () {
    $entry = approved(240);
    $controller = timeUser('controller');
    $this->actingAs($controller)->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 180, 'reason' => 'wrong work package'])->assertSessionHasNoErrors();
    $correction = TimeEntry::query()->whereNotNull('corrects_id')->sole();

    expect($correction->duration_minutes)->toBe(-60)->and($correction->correction_reason)->toBe('wrong work package')
        ->and($correction->corrects_id)->toBe($entry->id)->and($correction->approved_by)->toBe($controller->id)
        ->and($entry->refresh()->duration_minutes)->toBe(240)->and($entry->status)->toBe('approved')->and($entry->correction_reason)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.corrected')->sole()->actor_id)->toBe($controller->id);

    $row = fn (Collection $rows, string $id): array => (array) $rows->firstWhere('id', $id);
    $this->get('/timesheets/periods?month=2026-11')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 2)
        ->where('entries', fn (Collection $rows): bool => (int) $row($rows, $entry->id)['duration_minutes'] === 240 && $row($rows, $entry->id)['corrects_id'] === null
            && (int) $row($rows, $correction->id)['duration_minutes'] === -60 && $row($rows, $correction->id)['corrects_id'] === $entry->id
            && $row($rows, $correction->id)['correction_reason'] === 'wrong work package'));

    // The employee sees both in the week as well.
    $this->actingAs($this->employee)->get('/timesheets?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 2)
        ->where('entries', fn (Collection $rows): bool => $rows->where('correction', true)->count() === 1 && $rows->where('correction', false)->count() === 1));
});

/** A contract with a rounding rule on the package of the test. */
function timeRule(int $rounding, int $minimum): Contract
{
    $contract = Contract::query()->firstOrCreate(['number' => 'SOW-RULE'], ['project_id' => test()->project->id, 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => $rounding, 'minimum_minutes' => $minimum]);
    $contract->update(['rounding_minutes' => $rounding, 'minimum_minutes' => $minimum]);
    test()->package->update(['contract_id' => $contract->id]);

    return $contract;
}

it('corrects by the rounding frozen at the approval, not by the rule of today (BL-032)', function () {
    timeRule(60, 0);
    $entry = approved(230);
    expect($entry->billable_minutes)->toBe(240)->and($entry->billable)->toBeTrue()->and($entry->rounding_minutes)->toBe(60)->and($entry->minimum_minutes)->toBe(0);

    timeRule(1, 0);
    $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 170, 'reason' => 'typing error'])->assertSessionHasNoErrors();
    $correction = TimeEntry::query()->whereNotNull('corrects_id')->sole();
    // 170 minutes by the frozen rule are 180: 60 less than billed.
    expect($correction->billable_minutes)->toBe(-60)->and($correction->rounding_minutes)->toBe(60);
});

it('applies the minimum once per cell, also to time approved later on the same cell (BL-032)', function () {
    timeRule(1, 60);
    $first = approved(30);
    expect($first->billable_minutes)->toBe(60);

    // Booked on the same cell after the approval: a second entry.
    $second = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 20, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve(timeUser('controller'), [$second?->id]);

    // 50 minutes on the cell are still billed as the minimum of 60.
    expect($second?->refresh()->billable_minutes)->toBe(0)->and(TimeEntry::query()->sum('billable_minutes'))->toEqual(60);
});

it('keeps the billable flag of the cell when the approved entry billed nothing (BL-032)', function () {
    timeRule(1, 60);
    approved(30);
    $second = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 20, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve(timeUser('controller'), [$second?->id]);

    $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$second?->id}/corrections", ['minutes' => 40, 'reason' => 'longer call'])->assertSessionHasNoErrors();
    // The cell holds 70 minutes now: 10 more than the minimum billed before.
    expect(TimeEntry::query()->whereNotNull('corrects_id')->sole()->billable_minutes)->toBe(10)
        ->and(TimeEntry::query()->sum('billable_minutes'))->toEqual(70);
});

it('takes the rule of a cell from its first approval (BL-032)', function () {
    timeRule(15, 0);
    approved(10);
    timeRule(60, 0);
    $second = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 10, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve(timeUser('controller'), [$second?->id]);

    // 20 minutes by steps of 15 are 30, of which 15 were billed.
    expect($second?->refresh()->billable_minutes)->toBe(15)->and($second?->rounding_minutes)->toBe(15);
});

it('shows on a draft what its approval will bill, the minimum once per cell (BL-032)', function () {
    timeRule(1, 60);
    approved(30);
    $second = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 20, null);
    // The minimum was billed with the first entry of the cell.
    expect($second?->billable_minutes)->toBe(0);

    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 45, null);
    expect($second?->refresh()->billable_minutes)->toBe(15);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve(timeUser('controller'), [$second?->id]);
    expect($second?->refresh()->billable_minutes)->toBe(15);
});

it('names the frozen rule of the cell in the audit of an approval (BL-032)', function () {
    timeRule(15, 30);
    $entry = approved(20);

    expect(AuditEntry::query()->where('action', 'timesheets.entry.approved')->sole()->contextData())
        ->toMatchArray(['minutes' => 20, 'billable_minutes' => 30, 'billable' => true, 'rounding_minutes' => 15, 'minimum_minutes' => 30])
        ->and($entry->billable_minutes)->toBe(30);
});

it('approves on a cell approved before the rule was frozen by its billable flag and the rounding of today (BL-032)', function () {
    timeRule(15, 0);
    $first = approved(10);
    // A cell approved before the columns existed.
    DB::table('time_entries')->where('id', $first->id)->update(['billable' => null, 'rounding_minutes' => null, 'minimum_minutes' => null]);
    timeRule(60, 0);
    $second = app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 10, null);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    app(Timesheets::class)->approve(timeUser('controller'), [$second?->id]);

    // 20 minutes by steps of 60 are 60, of which 15 were billed.
    expect($second?->refresh()->billable_minutes)->toBe(45)->and($second?->billable)->toBeTrue()->and($second?->rounding_minutes)->toBe(60);
});

it('corrects by the frozen billable flag when the work package is no longer billable (BL-032)', function () {
    timeRule(1, 0);
    $entry = approved(60);
    $this->package->update(['billable' => false]);

    $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 90, 'reason' => 'longer call'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->whereNotNull('corrects_id')->sole()->billable_minutes)->toBe(30);
});

it('stops a forgotten timer at the end the person names, in the local time of the person (BL-035)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 08:00 in Sarajevo.
    $this->travelTo(CarbonImmutable::parse('2026-11-05 07:00:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    // Noticed at 19:00.
    $this->travelTo(CarbonImmutable::parse('2026-11-05 18:00:00', 'UTC'));

    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-11-05T07:59'])->assertSessionHasErrors('ended_at');
    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-11-05T19:01'])->assertSessionHasErrors('ended_at');
    $this->post('/timesheets/timer/stop', ['ended_at' => 'yesterday'])->assertSessionHasErrors('ended_at');
    expect(Timer::query()->count())->toBe(1);

    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-11-05T10:30', 'description' => 'Workshop'])->assertSessionHasNoErrors();
    expect(Timer::query()->count())->toBe(0)
        ->and(TimeEntry::query()->get()->map(fn (TimeEntry $e): array => [$e->work_date->toDateString(), $e->duration_minutes, $e->description])->all())
        ->toBe([['2026-11-05', 150, 'Workshop']])
        ->and(AuditEntry::query()->where('action', 'timesheets.timer.ended_earlier')->sole()->contextData())->toMatchArray(['minutes' => 150]);
});

it('stops a forgotten timer over midnight and the clock change at the named end (BL-035)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 23:00 on 24.10. in Sarajevo; the clocks go back at 03:00 on 25.10.
    $this->travelTo(CarbonImmutable::parse('2026-10-24 21:00:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'UTC'));
    // Signed in again after the night.
    $this->flushSession();

    $this->actingAs($this->employee)->post('/timesheets/timer/stop', ['ended_at' => '2026-10-25T04:00'])->assertSessionHasNoErrors();
    // 60 minutes before midnight, five real hours after it.
    expect(TimeEntry::query()->orderBy('work_date')->get()->map(fn (TimeEntry $e): array => [$e->work_date->toDateString(), $e->duration_minutes])->all())
        ->toBe([['2026-10-24', 60], ['2026-10-25', 300]]);
});

it('takes the later of the two readings of a doubled hour when the earlier one lies before the start (BL-035)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 02:10 in Sarajevo after the clocks went back at 03:00 to 02:00 on 25.10.
    $this->travelTo(CarbonImmutable::parse('2026-10-25 01:10:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2026-10-25 02:00:00', 'UTC'));

    // 02:30 comes twice; the first one was before the start.
    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-10-25T02:30'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(20);
});

it('takes the earlier of the two readings of a doubled hour when it lies after the start (BL-035)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 02:10 in Sarajevo, before the clocks go back at 03:00 to 02:00 on 25.10.
    $this->travelTo(CarbonImmutable::parse('2026-10-25 00:10:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    // 02:50, still the first pass.
    $this->travelTo(CarbonImmutable::parse('2026-10-25 00:50:00', 'UTC'));

    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-10-25T02:30'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(20);
});

it('names a local time the clock skipped as such (BL-035)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 01:30 in Sarajevo; at 02:00 on 29.03. the clocks jump to 03:00.
    $this->travelTo(CarbonImmutable::parse('2026-03-29 00:30:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2026-03-29 03:00:00', 'UTC'));

    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-03-29T02:30'])->assertSessionHasErrors(['ended_at' => __('timesheets:errors.timer_end_skipped')]);
    expect(Timer::query()->count())->toBe(1);
});

it('reads the named end in the time zone of the person, not of the tenant (BL-035)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->employee->forceFill(['timezone' => 'America/New_York'])->save();
    // 09:00 in New York, 15:00 in Sarajevo.
    $this->travelTo(CarbonImmutable::parse('2026-11-05 14:00:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2026-11-05 20:00:00', 'UTC'));

    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-11-05T10:30'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(90);
});

it('keeps a timer running when its named end lies in a locked month (BL-035)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-31 10:00:00', 'UTC'));
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00:00', 'UTC'));
    app(Timesheets::class)->setLocked(timeUser('controller'), '2026-10', true, null);

    // Signed in again after the weekend.
    $this->flushSession();

    $this->actingAs($this->employee)->post('/timesheets/timer/stop', ['ended_at' => '2026-10-31T12:00'])->assertSessionHasErrors('date');
    expect(Timer::query()->count())->toBe(1)->and(TimeEntry::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'timesheets.timer.ended_earlier')->count())->toBe(0);
});

it('stops the timer by the API only with the right to write time (BL-035)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 08:00:00', 'UTC'));
    $admin = timeUser('admin');
    timeJoin($this->project, $admin, 'project_member');
    $secret = app(ApiTokens::class)->create($admin, 't', ['timesheets:read'], 30)['secret'];
    app(Timers::class)->start($admin, $this->package->id);
    $this->travel(2)->hours();

    $this->withToken($secret)->postJson('/api/v1/timesheets/timer/stop', ['ended_at' => '2026-11-05T09:00'])->assertForbidden();
    expect(Timer::query()->count())->toBe(1)->and(TimeEntry::query()->count())->toBe(0);
});

it('stops the timer of the token user by the API, also at a named end (BL-035)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 08:00:00', 'UTC'));
    $admin = timeUser('admin');
    timeJoin($this->project, $admin, 'project_member');
    $secret = app(ApiTokens::class)->create($admin, 't', ['timesheets:read', 'timesheets:write'], 30)['secret'];
    app(Timers::class)->start($admin, $this->package->id);
    $this->travel(5)->hours();

    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    // 10:15 in Sarajevo is 09:15 UTC.
    $this->withToken($secret)->postJson('/api/v1/timesheets/timer/stop', ['ended_at' => '2026-11-05T10:15'])->assertOk()->assertJsonPath('minutes', 75);
    $this->withToken($secret)->postJson('/api/v1/timesheets/timer/stop', [])->assertOk()->assertJsonPath('minutes', 0);
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(75);
});

it('reads the month with its row when approving, so a month close waits for the approval (BL-032)', function () {
    expect(TimePeriod::query()->count())->toBe(0);
    approved(60);

    // The row a close takes for itself; an approval holds it until its end.
    expect(TimePeriod::query()->where('month', '2026-11')->sole()->locked)->toBeFalse();
    app(Timesheets::class)->setLocked(timeUser('controller'), '2026-11', true, null);
    expect(TimePeriod::query()->where('month', '2026-11')->sole()->locked)->toBeTrue();
});

it('opens the day of today in the time zone of the person (S-0946)', function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->employee->update(['timezone' => 'America/New_York']);
    // 03:30 in UTC is already the 6th in Sarajevo, still the 5th in New York.
    $this->travelTo(CarbonImmutable::parse('2026-11-06 03:30:00', 'UTC'));

    $this->actingAs($this->employee)->get('/timesheets/day')->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->component('Timesheets::Day', false)->where('date', '2026-11-05')->where('today', '2026-11-05')->where('locked', false)
            ->where('bookable', [$this->package->id])->where('canBook', true)->where('timer', null)->where('dayWarning', 600));
});

it('shows the entries of one day only and a real day only (S-0946)', function () {
    book($this->employee, 60, '2026-11-03', 'Analysis')->assertOk();
    book($this->employee, 45, '2026-11-04')->assertOk();

    $this->get('/timesheets/day?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p->where('date', '2026-11-03')
        ->has('entries', 1)->where('entries.0.duration_minutes', 60)->where('entries.0.description', 'Analysis')->where('entries.0.status', 'draft')->has('packages', 1));
    foreach (['2026-02-31', '2026-13-01', 'yesterday', '1999-12-31', '2026-11-3'] as $wrong) {
        $this->get("/timesheets/day?date={$wrong}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('date', '2026-11-05'));
    }
    // Only the own time: another person sees an empty day.
    $other = timeUser('employee');
    $this->actingAs($other)->get('/timesheets/day?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p->has('entries', 0)->has('packages', 0));
});

it('shows a day of a locked month as locked and books nothing on it (S-0946)', function () {
    app(Timesheets::class)->setLocked(timeUser('controller'), '2026-10', true, null);

    $this->actingAs($this->employee)->get('/timesheets/day?date=2026-10-30')->assertInertia(fn (AssertableInertia $p) => $p->where('locked', true));
    $this->get('/timesheets/day?date=2026-11-02')->assertInertia(fn (AssertableInertia $p) => $p->where('locked', false));
    book($this->employee, 60, '2026-10-30')->assertUnprocessable();
});

it('opens the day view only with the right to see time (S-0946)', function () {
    $this->actingAs(User::factory()->withTwoFactor()->create(['locale' => 'en']))->get('/timesheets/day')->assertForbidden();
});

it('returns from the timer to the day that was shown, else to the week (S-0946)', function () {
    $this->actingAs($this->employee)->post('/timesheets/timer', ['work_package_id' => $this->package->id, 'day' => '2026-11-04'])
        ->assertSessionHasNoErrors()->assertRedirect('/timesheets/day?date=2026-11-04');
    $this->travel(30)->minutes();
    $this->get('/timesheets/day')->assertInertia(fn (AssertableInertia $p) => $p->where('timer.work_package_id', $this->package->id));
    $this->post('/timesheets/timer/stop', ['day' => '2026-11-05'])->assertRedirect('/timesheets/day?date=2026-11-05');
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(30);

    $this->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertRedirect('/timesheets');
    $this->delete('/timesheets/timer?day=2026-11-05')->assertRedirect('/timesheets/day?date=2026-11-05');
    expect(Timer::query()->count())->toBe(0);
    // A day that is none leads to the week.
    $this->post('/timesheets/timer', ['work_package_id' => $this->package->id, 'day' => 'https://example.test'])->assertRedirect('/timesheets');
    $this->delete('/timesheets/timer', ['day' => '2026-02-30'])->assertRedirect('/timesheets');
});

it('starts and discards the timer of the token user by the API (S-0946)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 08:00:00', 'UTC'));
    $admin = timeUser('admin');
    timeJoin($this->project, $admin, 'project_member');
    $reader = app(ApiTokens::class)->create($admin, 'r', ['timesheets:read'], 30)['secret'];
    $writer = app(ApiTokens::class)->create($admin, 'w', ['timesheets:read', 'timesheets:write'], 30)['secret'];

    $this->withToken($reader)->postJson('/api/v1/timesheets/timer', ['work_package_id' => $this->package->id])->assertForbidden();
    $this->withToken($reader)->deleteJson('/api/v1/timesheets/timer')->assertForbidden();
    expect(Timer::query()->count())->toBe(0);
    auth()->forgetGuards();

    [, $closed] = timeProject('P-00009');
    $this->withToken($writer)->postJson('/api/v1/timesheets/timer', ['work_package_id' => $closed->id])->assertUnprocessable()->assertJsonValidationErrors('work_package_id');
    $this->postJson('/api/v1/timesheets/timer', ['work_package_id' => $this->package->id])->assertOk()
        ->assertExactJson(['timer' => ['work_package_id' => $this->package->id, 'started_at' => '2026-11-05T08:00:00Z']]);
    expect(Timer::query()->count())->toBe(1);

    $this->travel(20)->minutes();
    $this->deleteJson('/api/v1/timesheets/timer')->assertOk()->assertExactJson(['discarded' => true]);
    $this->withToken($writer)->deleteJson('/api/v1/timesheets/timer')->assertOk()->assertExactJson(['discarded' => false]);
    expect(Timer::query()->count())->toBe(0)->and(TimeEntry::query()->count())->toBe(0);
});

it('charts the hours of the last 12 weeks, billable apart, own or of the team (dashboard)', function () {
    $idle = app(WorkBreakdown::class)->add($this->project, ['name' => 'Internal', 'billable' => false], null);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 120, null);
    app(Timesheets::class)->book($this->employee, $idle->id, '2026-11-04', 30, null);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-08-10', 60, null);
    $boss = timeUser('controller');
    timeJoin($this->project, $boss, 'project_member');
    app(Timesheets::class)->book($boss, $this->package->id, '2026-11-02', 45, null);

    $chart = fn (User $u) => collect($this->actingAs($u)->get('/dashboard')->assertOk()->inertiaProps('charts'))->firstWhere('key', 'timesheets.weeks');

    $own = $chart($this->employee);
    expect($own['title'])->toBe('timesheets:dashboard.chart_own')
        ->and($own['unit'])->toBe('minutes')
        ->and($own['labels'])->toHaveCount(12)
        ->and($own['labels'][11])->toBe('2026-11-02')
        ->and($own['labels'][0])->toBe('2026-08-17')
        ->and($own['series'][0]['values'][11])->toBe(120)
        ->and($own['series'][1]['values'][11])->toBe(30)
        ->and(array_sum($own['series'][0]['values']))->toBe(120);

    // An approver of the whole company sees the team; the week of 10 August is outside.
    $team = $chart($boss);
    expect($team['title'])->toBe('timesheets:dashboard.chart_team')
        ->and($team['series'][0]['values'][11])->toBe(165)
        ->and($team['series'][1]['values'][11])->toBe(30);
});

it('keeps a person with booked time: Admin > Users refuses to delete them (QA-61)', function () {
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, null);

    $this->actingAs(timeUser('admin'))->withSession(['auth.password_confirmed_at' => time()])
        ->delete("/admin/users/{$this->employee->id}")->assertSessionHasErrors('user');

    expect(User::query()->whereKey($this->employee->id)->exists())->toBeTrue()
        ->and(TimeEntry::query()->where('user_id', $this->employee->id)->count())->toBe(1);
});

/** @return list<string> dates proposed to the employee */
function proposedDays(): array
{
    return array_column(app(RecurringBookings::class)->proposals(test()->employee->refresh()), 'date');
}

it('proposes recurring time on working days and books it only after a yes (PRD-TIME-07)', function () {
    // Thursday 5 November 2026; Monday to Friday from the 2nd on.
    $this->actingAs($this->employee)->post('/timesheets/recurring', ['work_package_id' => $this->package->id, 'days' => [1, 2, 3, 4, 5], 'minutes' => 15, 'description' => 'Stand-up', 'valid_from' => '2026-11-02'])->assertSessionHasNoErrors();
    expect(proposedDays())->toBe(['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'])->and(TimeEntry::query()->count())->toBe(0);

    // What is in the cell stays; the proposal comes on top.
    book($this->employee, 60, '2026-11-03', 'Work');
    $rule = RecurringBooking::query()->sole();
    $yes = ['items' => [['rule_id' => $rule->id, 'date' => '2026-11-02'], ['rule_id' => $rule->id, 'date' => '2026-11-03']], 'book' => true];
    $this->post('/timesheets/recurring/answers', $yes)->assertSessionHasNoErrors();
    $this->post('/timesheets/recurring/answers', $yes)->assertSessionHasNoErrors();
    $entries = TimeEntry::query()->orderBy('work_date')->get();
    expect($entries->map(fn (TimeEntry $e): array => [$e->work_date->toDateString(), $e->duration_minutes, $e->description, $e->status])->all())
        ->toBe([['2026-11-02', 15, 'Stand-up', 'draft'], ['2026-11-03', 75, 'Work; Stand-up', 'draft']]);

    $this->post('/timesheets/recurring/answers', ['items' => [['rule_id' => $rule->id, 'date' => '2026-11-04']], 'book' => false])->assertSessionHasNoErrors();
    expect(proposedDays())->toBe(['2026-11-05'])->and(TimeEntry::query()->count())->toBe(2);
    // A day that is not proposed is not booked, whatever is sent.
    $this->post('/timesheets/recurring/answers', ['items' => [['rule_id' => $rule->id, 'date' => '2026-11-07'], ['rule_id' => $rule->id, 'date' => '2026-11-06']], 'book' => true]);
    expect(TimeEntry::query()->count())->toBe(2);

    $this->delete("/timesheets/recurring/{$rule->id}")->assertSessionHasNoErrors();
    expect(proposedDays())->toBe([])->and(TimeEntry::query()->count())->toBe(2);
});

it('leaves days off, locked months and old days out of the proposals', function () {
    app()->bind(DaysOff::class, fn () => new class implements DaysOff
    {
        public function between(string $userId, string $from, string $to): array
        {
            return ['2026-11-03' => ['label' => 'Holiday', 'away' => false, 'works' => false], '2026-11-05' => ['label' => 'Remote', 'away' => false, 'works' => true]];
        }

        public function workingDays(string $userId, string $from, string $to): array
        {
            return [];
        }
    });
    app()->forgetScopedInstances();
    app(RecurringBookings::class)->add($this->employee, ['work_package_id' => $this->package->id, 'days' => [2, 4], 'minutes' => 15, 'description' => null, 'valid_from' => '2026-01-01', 'valid_to' => null]);
    expect(proposedDays())->toBe(['2026-10-27', '2026-10-29', '2026-11-05'])->and(app(RecurringBookings::class)->proposals($this->employee)[0]['minutes'])->toBe(15);
    app(Timesheets::class)->setLocked(timeUser('controller'), '2026-10', true, null);
    expect(proposedDays())->toBe(['2026-11-05']);
});

it('keeps recurring bookings with their person', function () {
    $rule = app(RecurringBookings::class)->add($this->employee, ['work_package_id' => $this->package->id, 'days' => [4], 'minutes' => 15, 'description' => null, 'valid_from' => '2026-11-01', 'valid_to' => null]);
    $other = timeUser('employee');
    $this->actingAs($other)->delete("/timesheets/recurring/{$rule->id}")->assertNotFound();
    $this->post('/timesheets/recurring/answers', ['items' => [['rule_id' => $rule->id, 'date' => '2026-11-05']], 'book' => true]);
    expect(TimeEntry::query()->count())->toBe(0);
    // Somebody outside the project cannot plan time on it.
    $this->post('/timesheets/recurring', ['work_package_id' => $this->package->id, 'days' => [1], 'minutes' => 15, 'valid_from' => '2026-11-02'])->assertSessionHasErrors('work_package_id');
    $this->actingAs($this->employee)->get('/timesheets/recurring')->assertOk();
});

it('names the proposal that cannot be booked, and refuses a rule that never could be', function () {
    $rule = ['work_package_id' => $this->package->id, 'days' => [4], 'minutes' => 60, 'description' => null, 'valid_from' => '2026-11-02', 'valid_to' => null];
    $made = app(RecurringBookings::class)->add($this->employee, $rule);
    app(Settings::class)->save('timesheets', ['description_from_minutes' => 30, 'day_warning_minutes' => 600, 'people_figures' => 'teams', 'people_least' => 3], timeUser('admin'));
    app()->forgetScopedInstances();
    expect(fn () => app(RecurringBookings::class)->add($this->employee, $rule))->toThrow(ValidationException::class)
        ->and(fn () => app(RecurringBookings::class)->answer($this->employee, [['rule_id' => $made->id, 'date' => '2026-11-05']], true))->toThrow(ValidationException::class, $this->package->name);
});

it('shows the own month as a calendar', function () {
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 90, 'A');
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-10-30', 60, 'B');
    $other = timeUser('employee');
    timeJoin($this->project, $other, 'project_member');
    app(Timesheets::class)->book($other, $this->package->id, '2026-11-03', 45, 'C');

    $this->actingAs($this->employee)->get('/timesheets/calendar?month=2026-11')->assertOk()->assertInertia(fn ($page) => $page->component('Timesheets::Calendar', false)
        ->where('month', '2026-11')->where('total', 90)->has('days', 42)->where('days.0.date', '2026-10-26')->where('days.4.minutes', 60)
        ->where('days.8.minutes', 90)->has('days.8.entries', 1)->where('days.8.entries.0.status', 'draft'));
    $this->get('/timesheets/calendar?month=2026-99')->assertInertia(fn ($page) => $page->where('month', '2026-11'));
});

it('books time entered without a network once, beside what is there', function () {
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-04', 60, 'Office');
    $entry = ['key' => (string) Str::uuid(), 'work_package_id' => $this->package->id, 'date' => '2026-11-04', 'minutes' => 30, 'description' => 'On the way'];
    $this->actingAs($this->employee)->postJson('/timesheets/offline', $entry)->assertOk()->assertJson(['booked' => true]);
    $this->postJson('/timesheets/offline', $entry)->assertOk();
    $booked = TimeEntry::query()->sole();
    expect($booked->duration_minutes)->toBe(90)->and($booked->description)->toBe('Office; On the way');

    // Refused time can be sent again later: its key is free.
    $late = [...$entry, 'key' => (string) Str::uuid(), 'minutes' => 1500];
    $this->postJson('/timesheets/offline', $late)->assertUnprocessable();
    $this->postJson('/timesheets/offline', [...$late, 'minutes' => 15])->assertOk();
    expect($booked->refresh()->duration_minutes)->toBe(105);

    $this->get('/timesheets/offline')->assertOk()->assertInertia(fn ($page) => $page->component('Timesheets::Offline', false)->where('packages.0.value', $this->package->id));
    $this->get('/timesheets/offline/worker')->assertOk()->assertHeader('Service-Worker-Allowed', '/');
    $this->get('/timesheets/offline/manifest')->assertOk()->assertJsonPath('scope', '/');
    auth()->logout();
    $this->flushSession()->get('/timesheets/offline/worker')->assertRedirect('/login');
    $this->get('/timesheets/offline/manifest')->assertRedirect('/login');
});

it('tells the approver that a rate was entered by hand, not what it is (BL-065)', function () {
    app(TenantModules::class)->enable('rates');
    $lead = timeUser('project_lead');
    timeJoin($this->project, $lead, 'project_lead');
    book($this->employee, 60);
    $this->post('/timesheets/submit', ['date' => '2026-11-05'])->assertSessionHasNoErrors();
    $id = TimeEntry::query()->sole()->id;
    $seen = fn (bool $byHand) => $this->actingAs($lead)->get('/timesheets/approvals')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.rate_by_hand', $byHand)->missing('entries.0.rate'));

    $seen(false);
    EntryRate::query()->create(['time_entry_id' => $id, 'rate' => '90', 'currency' => 'EUR', 'reason' => 'Night work', 'set_by' => $this->employee->id]);
    $seen(true);
    app(TenantModules::class)->disable('rates');
    $seen(false);
});

/** An entry written directly, in any state, for the sums of a period. */
function periodEntry(string $day, int $minutes, string $status = 'approved', ?Project $project = null, ?WorkPackage $package = null, ?User $by = null, ?string $corrects = null): TimeEntry
{
    return TimeEntry::query()->create([
        'user_id' => ($by ?? test()->employee)->id, 'project_id' => ($project ?? test()->project)->id, 'work_package_id' => ($package ?? test()->package)->id,
        'work_date' => $day, 'duration_minutes' => $minutes, 'billable_minutes' => $minutes, 'status' => $status, 'corrects_id' => $corrects,
    ]);
}

it('sums booked and approved minutes of a period, first and last day included', function () {
    foreach ([['2026-10-31', 1, 'approved'], ['2026-11-01', 2, 'approved'], ['2026-11-02', 4, 'draft'], ['2026-11-03', 8, 'submitted'], ['2026-11-04', 16, 'rejected'], ['2026-11-30', 32, 'approved'], ['2026-12-01', 64, 'approved']] as [$day, $minutes, $status]) {
        periodEntry($day, $minutes, $status);
    }
    $totals = app(EntryTotals::class);

    // Booked: whatever the state. Approved: only approved.
    expect($totals->minutesByProjectInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(2 + 4 + 8 + 16 + 32)
        ->and($totals->approvedInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(2 + 32)
        // One day is a period; the first and the last day alone.
        ->and($totals->minutesByProjectInPeriod($this->project->id, '2026-11-01', '2026-11-01'))->toBe(2)
        ->and($totals->approvedInPeriod($this->project->id, '2026-11-30', '2026-11-30'))->toBe(32)
        // Nothing in the period is 0, not null.
        ->and($totals->minutesByProjectInPeriod($this->project->id, '2027-01-01', '2027-01-31'))->toBe(0)
        ->and($totals->approvedInPeriod($this->project->id, '2027-01-01', '2027-01-31'))->toBe(0)
        // Everything in one period is the total of the project.
        ->and($totals->minutesByProjectInPeriod($this->project->id, '2026-01-01', '2026-12-31'))->toBe($totals->minutesByProject([$this->project->id])[$this->project->id])
        ->and($totals->approvedInPeriod($this->project->id, '2026-01-01', '2026-12-31'))->toBe(array_sum(array_column($totals->byWorkPackage($this->project->id), 'minutes')));
});

it('counts a correction on the day of the entry it corrects, like the total of the project', function () {
    $entry = approved(230);
    $this->actingAs(timeUser('controller'))->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 170, 'reason' => 'typing error'])->assertSessionHasNoErrors();
    $correction = TimeEntry::query()->whereNotNull('corrects_id')->sole();
    // Booked on the 3rd and corrected later (today is the 5th): the day stays.
    expect($correction->work_date->toDateString())->toBe('2026-11-03');
    $totals = app(EntryTotals::class);

    expect($totals->approvedInPeriod($this->project->id, '2026-11-03', '2026-11-03'))->toBe(170)
        ->and($totals->minutesByProjectInPeriod($this->project->id, '2026-11-03', '2026-11-03'))->toBe(170)
        ->and($totals->approvedInPeriod($this->project->id, '2026-11-04', '2026-11-30'))->toBe(0)
        ->and($totals->approvedInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(array_sum(array_column($totals->byWorkPackage($this->project->id), 'minutes')));
});

it('keeps projects and tenants apart in the sums of a period', function () {
    [$other, $otherPackage] = timeProject('P-00002');
    periodEntry('2026-11-10', 30);
    periodEntry('2026-11-10', 999, project: $other, package: $otherPackage);
    $totals = app(EntryTotals::class);

    expect($totals->minutesByProjectInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(30)->and($totals->approvedInPeriod($other->id, '2026-11-01', '2026-11-30'))->toBe(999);

    // Another tenant does not see the entries of this one, even with the id of the project.
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, function () use ($totals) {
        expect($totals->minutesByProjectInPeriod($this->project->id, '2026-01-01', '2026-12-31'))->toBe(0)->and($totals->approvedInPeriod($this->project->id, '2026-01-01', '2026-12-31'))->toBe(0);
    });
});

/** The work dates as MySQL, MariaDB and PostgreSQL keep a date; SQLite keeps "2026-11-01 00:00:00" for a date cast, where ">" and "<=" cannot fail. */
function periodPlainDates(): void
{
    foreach (DB::table('time_entries')->get(['id', 'work_date']) as $row) {
        DB::table('time_entries')->where('id', $row->id)->update(['work_date' => substr((string) $row->work_date, 0, 10)]);
    }
}

it('counts the first and the last day of a period on a database that keeps a plain date', function () {
    foreach ([['2026-10-31', 1], ['2026-11-01', 2], ['2026-11-30', 4], ['2026-12-01', 8]] as [$day, $minutes]) {
        periodEntry($day, $minutes);
    }
    periodPlainDates();
    $totals = app(EntryTotals::class);

    expect($totals->minutesByProjectInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(2 + 4)
        ->and($totals->approvedInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(2 + 4)
        ->and($totals->minutesByProjectInPeriod($this->project->id, '2026-11-01', '2026-11-01'))->toBe(2)
        ->and($totals->approvedInPeriod($this->project->id, '2026-11-30', '2026-11-30'))->toBe(4);
});

it('sums the duration of the entries, not the billable minutes', function () {
    // Rounded up for billing: 100 worked, 120 billable.
    TimeEntry::query()->create(['user_id' => $this->employee->id, 'project_id' => $this->project->id, 'work_package_id' => $this->package->id, 'work_date' => '2026-11-10', 'duration_minutes' => 100, 'billable_minutes' => 120, 'status' => 'approved']);
    $totals = app(EntryTotals::class);

    expect($totals->minutesByProjectInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(100)->and($totals->approvedInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(100);
});

it('ends a period on its last day in the zone of the tenant, where the clock changes and on the leap day', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Sarajevo');
    try {
        // The clock changes on 2026-10-25 and 2027-03-28; a work date is a calendar day, whatever its length.
        foreach (['2026-10-23' => 1, '2026-10-24' => 2, '2026-10-25' => 4, '2026-10-26' => 8, '2026-10-27' => 16, '2027-03-27' => 32, '2027-03-28' => 64, '2027-03-29' => 128] as $day => $minutes) {
            periodEntry($day, $minutes);
        }
        foreach (['2028-02-28' => 1, '2028-02-29' => 2, '2028-03-01' => 4, '2027-02-28' => 8, '2027-03-01' => 16] as $day => $minutes) {
            periodEntry($day, $minutes, 'draft');
        }
        periodPlainDates();
        $totals = app(EntryTotals::class);
        $in = fn (string $from, string $to): array => [$totals->minutesByProjectInPeriod($this->project->id, $from, $to), $totals->approvedInPeriod($this->project->id, $from, $to)];

        // The week of the change in autumn, Monday to Sunday.
        expect($in('2026-10-19', '2026-10-25'))->toBe([1 + 2 + 4, 1 + 2 + 4])
            ->and($in('2026-10-25', '2026-10-25'))->toBe([4, 4])
            ->and($in('2026-10-26', '2026-11-01'))->toBe([8 + 16, 8 + 16])
            // The week of the change in spring.
            ->and($in('2027-03-22', '2027-03-28'))->toBe([32 + 64, 32 + 64])
            ->and($in('2027-03-28', '2027-03-29'))->toBe([64 + 128, 64 + 128])
            // The leap day alone, as the last day and as the first day of a period.
            ->and($in('2028-02-29', '2028-02-29'))->toBe([2, 0])
            ->and($in('2028-02-01', '2028-02-29'))->toBe([1 + 2, 0])
            ->and($in('2028-02-29', '2028-03-31'))->toBe([2 + 4, 0])
            // The day after the last day of February in a year without a leap day.
            ->and($in('2027-02-01', '2027-02-28'))->toBe([8, 0])
            ->and($in('2027-03-01', '2027-03-01'))->toBe([16, 0]);
    } finally {
        date_default_timezone_set($zone);
    }
});

it('counts the entries of a period that are not approved, as the service reports do', function () {
    foreach ([['2026-10-31', 'draft'], ['2026-11-01', 'draft'], ['2026-11-10', 'submitted'], ['2026-11-20', 'rejected'], ['2026-11-30', 'draft'], ['2026-11-15', 'approved'], ['2026-12-01', 'submitted']] as [$day, $status]) {
        periodEntry($day, 30, $status);
    }
    [$other, $otherPackage] = timeProject('P-00002');
    periodEntry('2026-11-10', 30, 'draft', project: $other, package: $otherPackage);
    periodPlainDates();
    $totals = app(EntryTotals::class);

    expect($totals->openInPeriod($this->project->id, '2026-11-01', '2026-11-30'))->toBe(4)
        // The same count as the one of the service reports.
        ->and(app(ApprovedTime::class)->openCount($this->project->id, '2026-11-01', '2026-11-30'))->toBe(4)
        ->and($totals->openInPeriod($this->project->id, '2026-11-01', '2026-11-01'))->toBe(1)
        ->and($totals->openInPeriod($this->project->id, '2026-11-30', '2026-11-30'))->toBe(1)
        ->and($totals->openInPeriod($this->project->id, '2026-11-15', '2026-11-15'))->toBe(0)
        ->and($totals->openInPeriod($this->project->id, '2027-01-01', '2027-01-31'))->toBe(0);

    // Another tenant does not see them, even with the id of the project.
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, function () use ($totals) {
        expect($totals->openInPeriod($this->project->id, '2026-01-01', '2026-12-31'))->toBe(0);
    });
});
