<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Absences\Domain\CompanyDay;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1825: a month is handed in and approved as a whole.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    $this->travelTo('2026-06-30 15:00:00');
    [$this->project, $this->package] = monthProject('P-00001');
    $this->employee = monthUser('employee');
    monthJoin($this->project, $this->employee, 'project_member');
    $this->controller = monthUser('controller');
});

function monthUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function monthProject(string $number): array
{
    $company = Company::query()->firstOrCreate(['number' => 'C-00001'], ['name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => $number, 'name' => "Project {$number}", 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

    return [$project, app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null)];
}

function monthJoin(Project $project, User $user, string $role): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

function monthBook(string $date, int $minutes = 480, ?string $note = null, ?User $who = null, ?string $package = null): TimeEntry
{
    return app(Timesheets::class)->book($who ?? test()->employee, $package ?? test()->package->id, $date, $minutes, $note) ?? throw new LogicException;
}

/** @return array<string, string> status of each day */
function monthStates(?User $who = null): array
{
    return TimeEntry::query()->where('user_id', ($who ?? test()->employee)->id)->orderBy('work_date')->get()->mapWithKeys(fn (TimeEntry $e): array => [$e->work_date->toDateString() => $e->status])->all();
}

it('hands in the drafts and returned entries of the month, and nothing of the days beside it in the same weeks', function () {
    foreach (['2026-05-31', '2026-06-01', '2026-06-10', '2026-06-30', '2026-07-01'] as $day) {
        monthBook($day);
    }
    app(Timesheets::class)->submitWeek($this->employee, '2026-06-10');
    app(Timesheets::class)->reject($this->controller, [TimeEntry::query()->whereDate('work_date', '2026-06-10')->sole()->id], 'Which client?');
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-01');
    app(Timesheets::class)->approve($this->controller, [TimeEntry::query()->whereDate('work_date', '2026-06-01')->sole()->id]);

    $this->actingAs($this->employee)->post('/timesheets/submit', ['month' => '2026-06'])->assertSessionHasNoErrors()->assertRedirect('/timesheets/calendar?month=2026-06');
    expect(monthStates())->toBe(['2026-05-31' => 'draft', '2026-06-01' => 'approved', '2026-06-10' => 'submitted', '2026-06-30' => 'submitted', '2026-07-01' => 'draft'])
        ->and(session('inertia.flash_data')['toast']['message'])->toBe('2 entries submitted.');
});

it('says before what goes in and which working days have no time', function () {
    monthBook('2026-06-01');
    monthBook('2026-06-02', 300);
    monthBook('2026-07-01');
    $this->travelTo('2026-06-04 09:00:00');
    $submit = fn (string $month): ?array => $this->actingAs($this->employee)->get("/timesheets/calendar?month={$month}")->inertiaProps('submit');

    expect($submit('2026-06'))->toEqual(['locked' => false, 'minutes' => 780, 'days' => 2, 'missing' => ['2026-06-03', '2026-06-04']])
        // Nothing is missing of days to come.
        ->and($submit('2026-07'))->toEqual(['locked' => false, 'minutes' => 480, 'days' => 1, 'missing' => []]);
    // Weekends are not missing, and what was handed in is there.
    $this->travelTo('2026-06-09 09:00:00');
    auth()->logout();
    $this->flushSession();
    app(Timesheets::class)->submitWeek($this->employee, '2026-06-01');
    expect($submit('2026-06'))->toEqual(['locked' => false, 'minutes' => 0, 'days' => 0, 'missing' => ['2026-06-03', '2026-06-04', '2026-06-05', '2026-06-08', '2026-06-09']]);

    // Days off of the company are not missing either.
    app(TenantModules::class)->enable('absences');
    app()->forgetScopedInstances();
    CompanyDay::query()->create(['day' => '2026-06-05', 'name' => 'Company day']);
    expect($submit('2026-06')['missing'])->toBe(['2026-06-03', '2026-06-04', '2026-06-08', '2026-06-09']);
});

it('hands in nothing while an entry has no text the company asks for, and names its days', function () {
    monthBook('2026-06-01', 480, 'Workshop');
    monthBook('2026-06-02', 480);
    monthBook('2026-06-03', 15);
    monthBook('2026-06-04', 30);
    app(Settings::class)->save('timesheets', ['description_from_minutes' => 30, 'day_warning_minutes' => 600, 'people_figures' => 'teams', 'people_least' => 3], monthUser('admin'));
    app()->forgetScopedInstances();

    $message = fn (array $data): string => $this->actingAs($this->employee)->post('/timesheets/submit', $data)->assertSessionHasErrors('description')->getSession()->get('errors')->first('description');
    expect($message(['month' => '2026-06']))->toContain('30 minutes')->toContain('02/06/2026, 04/06/2026')->not->toContain('01/06/2026')->not->toContain('03/06/2026')
        // A week is asked the same.
        ->and($message(['date' => '2026-06-02']))->toContain('02/06/2026')
        ->and(array_unique(array_values(monthStates())))->toBe(['draft']);
});

it('refuses a closed month as a whole and says so on the page', function () {
    monthBook('2026-06-01');
    app(Timesheets::class)->setLocked($this->controller, '2026-06', true, null);
    app()->forgetScopedInstances();

    $this->actingAs($this->employee)->post('/timesheets/submit', ['month' => '2026-06'])->assertSessionHasErrors('date');
    expect(monthStates())->toBe(['2026-06-01' => 'draft'])
        ->and($this->get('/timesheets/calendar?month=2026-06')->inertiaProps('submit.locked'))->toBeTrue()
        ->and(fn () => app(Timesheets::class)->submitBetween($this->employee, '2026-05-20', '2026-06-10'))->toThrow(ValidationException::class);
});

it('tells the rules of the company once, with the hours of the whole month', function () {
    foreach (['2026-06-01', '2026-06-09', '2026-06-17'] as $day) {
        monthBook($day, 60);
    }
    app(Timesheets::class)->submitWeek($this->employee, '2026-06-01');
    Event::fake([Happened::class]);
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-30');

    Event::assertDispatchedTimes(Happened::class, 1);
    // Three hours stand for June, one of them handed in before.
    Event::assertDispatched(fn (Happened $e): bool => $e->values['week.hours'] === '3:00' && $e->data['hours'] === 180);
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-30');
    Event::assertDispatchedTimes(Happened::class, 1);
});

it('takes the days of a month as they were booked, also where the clock changes', function () {
    app(TenantContext::class)->current()->update(['timezone' => 'Europe/Sarajevo']);
    $this->travelTo('2026-10-31 23:30:00');
    foreach (['2026-10-01', '2026-10-25', '2026-10-31', '2026-11-01'] as $day) {
        monthBook($day, $day === '2026-10-25' ? 1500 : 60);
    }
    // 23:30 UTC is the first of November in Sarajevo.
    expect($this->actingAs($this->employee)->get('/timesheets/calendar')->inertiaProps('month'))->toBe('2026-11');
    $this->post('/timesheets/submit', ['month' => '2026-10'])->assertSessionHasNoErrors()->assertRedirect();
    expect(monthStates())->toBe(['2026-10-01' => 'submitted', '2026-10-25' => 'submitted', '2026-10-31' => 'submitted', '2026-11-01' => 'draft']);
});

it('needs the right to book and a real month', function () {
    $this->actingAs($this->employee)->post('/timesheets/submit', ['month' => '2026-13'])->assertSessionHasErrors('month');
    $this->post('/timesheets/submit', [])->assertSessionHasErrors('date');
    $reader = User::factory()->withTwoFactor()->create();
    $role = Role::query()->create(['key' => 'reader', 'name' => 'Reader'])->refresh();
    app(RoleManager::class)->grant($role, ['timesheets.view'], monthUser('admin'));
    app(RoleManager::class)->assign($reader, $role);
    $this->actingAs($reader)->post('/timesheets/submit', ['month' => '2026-06'])->assertForbidden();
    expect($this->get('/timesheets/calendar?month=2026-06')->inertiaProps('submit'))->toBeNull();
});

it('lists one person and one month with their entries, and stays there after the decision', function () {
    $other = monthUser('employee');
    monthJoin($this->project, $other, 'project_member');
    foreach ([[$this->employee, '2026-05-29'], [$this->employee, '2026-06-01'], [$this->employee, '2026-06-30'], [$other, '2026-06-02']] as [$who, $day]) {
        monthBook($day, 60, null, $who);
        app(Timesheets::class)->submitWeek($who, $day);
    }
    $page = fn (array $query = []): array => $this->actingAs($this->controller)->get('/timesheets/approvals?'.http_build_query($query))->inertiaProps();
    $dates = fn (array $props): array => array_column($props['entries'], 'date');

    $all = $page();
    expect($all['months'])->toBe(['2026-05', '2026-06'])->and(array_column($all['people'], 'value'))->toEqualCanonicalizing([$this->employee->id, $other->id])->and($all['entries'])->toHaveCount(4)->and($all['left'])->toBe(0);
    $june = $page(['person' => $this->employee->id, 'month' => '2026-06']);
    expect($dates($june))->toBe(['2026-06-01', '2026-06-30'])->and($june['filters'])->toBe(['person' => $this->employee->id, 'month' => '2026-06']);

    $this->post("/timesheets/approvals?person={$this->employee->id}&month=2026-06", ['ids' => array_column($june['entries'], 'id'), 'decision' => 'approve'])->assertSessionHasNoErrors()
        ->assertRedirect("/timesheets/approvals?person={$this->employee->id}&month=2026-06");
    expect(monthStates())->toBe(['2026-05-29' => 'submitted', '2026-06-01' => 'approved', '2026-06-30' => 'approved'])
        ->and($dates($page(['person' => $this->employee->id, 'month' => '2026-06'])))->toBe([])
        // A choice nothing waits for any more is dropped, and the page says so.
        ->and($page(['person' => $this->controller->id, 'month' => '2020-01'])['filters'])->toBe(['person' => '', 'month' => '']);
});

it('says how many entries are left beyond those shown', function () {
    $row = monthBook('2026-06-01', 1)->getAttributes();
    DB::table('time_entries')->insert(array_map(fn (int $i): array => [...$row, 'id' => strtolower((string) Str::ulid()), 'work_date' => '2026-06-'.sprintf('%02d', $i % 28 + 1), 'status' => 'submitted'], range(1, 502)));
    $page = $this->actingAs($this->controller)->get('/timesheets/approvals')->inertiaProps();
    expect($page['entries'])->toHaveCount(500)->and($page['left'])->toBe(2);
    $this->post('/timesheets/approvals', ['ids' => array_fill(0, 501, $row['id']), 'decision' => 'approve'])->assertSessionHasErrors('ids');
});

it('does not approve what was changed and handed in again since the list was read', function () {
    $entry = monthBook('2026-06-01', 60);
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-30');
    $seen = $this->actingAs($this->controller)->get('/timesheets/approvals')->inertiaProps('seen');
    $this->travel(5)->minutes();
    app(Timesheets::class)->reject($this->controller, [$entry->id], 'Too short');
    $entry->refresh()->update(['duration_minutes' => 480]);
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-30');
    $this->post('/timesheets/approvals', ['ids' => [$entry->id], 'decision' => 'approve', 'seen' => $seen])->assertSessionHasNoErrors()->assertRedirect();
    // The same moment said with the clock of another place.
    $this->post('/timesheets/approvals', ['ids' => [$entry->id], 'decision' => 'approve', 'seen' => CarbonImmutable::parse($seen)->setTimezone('+05:00')->toIso8601String()])->assertSessionHasNoErrors()->assertRedirect();
    expect($entry->refresh()->status)->toBe('submitted');
    $this->post('/timesheets/approvals', ['ids' => [$entry->id], 'decision' => 'approve', 'seen' => now()->toIso8601String()])->assertRedirect();
    expect($entry->refresh()->status)->toBe('approved');
});

it('reads the time of a contract once for a whole approval, not once for each entry', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-9', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minutes' => 100]);
    foreach (range(1, 5) as $day) {
        monthBook("2026-06-0{$day}", 30)->update(['contract_id' => $contract->id]);
    }
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-30');
    $reads = 0;
    DB::listen(function ($q) use (&$reads): void {
        // MySQL and MariaDB quote names with backticks.
        $sql = str_replace('`', '"', $q->sql);
        $reads += (int) (str_contains($sql, 'from "time_entries"') && str_contains($sql, '"contract_id" = ?') && in_array('approved', $q->bindings, true) && ! str_contains($sql, '"user_id"'));
    });
    expect(app(Timesheets::class)->approve($this->controller, TimeEntry::query()->pluck('id')->all()))->toBe(5)->and($reads)->toBe(1)
        ->and(DB::table('contract_budget_alerts')->where('contract_id', $contract->id)->where('budget', 'hours')->count())->toBe(3);
});

it('asks for the jobs once for each person, not for each of their projects', function () {
    app(TenantModules::class)->enable('rates');
    foreach (['P-00002', 'P-00003', 'P-00004'] as $n => $number) {
        [$project, $package] = monthProject($number);
        monthJoin($project, $this->employee, 'project_member');
        monthBook('2026-06-1'.($n + 1), 60, null, null, $package->id);
    }
    monthBook('2026-06-10', 60);
    app(Timesheets::class)->submitBetween($this->employee, '2026-06-01', '2026-06-30');
    app()->forgetScopedInstances();
    DB::enableQueryLog();
    $this->actingAs($this->controller)->get('/timesheets/approvals')->assertInertia(fn ($p) => $p->has('entries', 4)->etc());
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains(str_replace('`', '"', $sql), 'from "project_job_roles"')))->toHaveCount(1);
});

it('hands in and approves over the API with the scopes and rights of the page', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->sole(), ['core.api_tokens.manage'], monthUser('admin'));
    app()->forgetScopedInstances();
    monthBook('2026-06-01', 60);
    monthBook('2026-07-01', 60);
    Sanctum::actingAs($this->employee->fresh(), ['timesheets:read']);
    $this->postJson('/api/v1/timesheets/submissions', ['from' => '2026-06-01', 'to' => '2026-06-30'])->assertForbidden();
    $this->getJson('/api/v1/timesheets/approvals')->assertForbidden();
    Sanctum::actingAs($this->employee->fresh(), ['timesheets:read', 'timesheets:write']);
    $this->postJson('/api/v1/timesheets/submissions', ['from' => '2026-06-01', 'to' => '2026-12-31'])->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->postJson('/api/v1/timesheets/submissions', ['from' => '2026-06-01', 'to' => '2026-06-30'])->assertOk()->assertExactJson(['submitted' => 1]);
    $id = TimeEntry::query()->whereDate('work_date', '2026-06-01')->sole()->id;
    $this->postJson('/api/v1/timesheets/approvals', ['ids' => [$id], 'decision' => 'approve'])->assertForbidden();

    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->sole(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    // A token given for the own time neither lists nor decides on that of others.
    Sanctum::actingAs($this->controller->fresh(), ['timesheets:read', 'timesheets:write']);
    $this->getJson('/api/v1/timesheets/approvals')->assertForbidden();
    $this->postJson('/api/v1/timesheets/approvals', ['ids' => [$id], 'decision' => 'approve'])->assertForbidden();
    Sanctum::actingAs($this->controller->fresh(), ['timesheets:approve']);
    $this->getJson('/api/v1/timesheets/approvals?month=2026-05')->assertOk()->assertJsonPath('data', [])->assertJsonPath('left', 0);
    $this->getJson("/api/v1/timesheets/approvals?month=2026-06&user_id={$this->employee->id}")->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.person', $this->employee->name)->assertJsonPath('data.0.date', '2026-06-01')->assertJsonPath('left', 0);
    $this->postJson('/api/v1/timesheets/approvals', ['ids' => [$id], 'decision' => 'reject'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson('/api/v1/timesheets/approvals', ['ids' => [$id], 'decision' => 'approve'])->assertOk()->assertExactJson(['decided' => 1]);
    expect(monthStates())->toBe(['2026-06-01' => 'approved', '2026-07-01' => 'draft']);
});

it('shows a project lead over the API and in the filters only what the own projects hold', function () {
    [$second, $package] = monthProject('P-00002');
    monthJoin($second, $this->employee, 'project_member');
    $lead = monthUser('employee');
    monthJoin($this->project, $lead, 'project_lead');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->sole(), ['core.api_tokens.manage'], monthUser('admin'));
    app()->forgetScopedInstances();
    monthBook('2026-05-05', 60);
    monthBook('2026-06-02', 60, null, null, $package->id);
    app(Timesheets::class)->submitBetween($this->employee, '2026-05-01', '2026-06-30');

    expect($this->actingAs($lead->fresh())->get('/timesheets/approvals')->inertiaProps('months'))->toBe(['2026-05']);
    Sanctum::actingAs($lead->fresh(), ['timesheets:approve']);
    $this->getJson('/api/v1/timesheets/approvals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.project_id', $this->project->id);
    $this->postJson('/api/v1/timesheets/approvals', ['ids' => [TimeEntry::query()->whereDate('work_date', '2026-06-02')->sole()->id], 'decision' => 'approve'])->assertOk()->assertExactJson(['decided' => 0]);
});
