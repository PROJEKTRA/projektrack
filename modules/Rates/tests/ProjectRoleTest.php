<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Invoices\Domain\BilledTime;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackageRole;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\Rates\Domain\Valuation;
use Modules\ServiceReports\Domain\Reports;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\RecurringBookings;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/*
 * One person works in several jobs on one project, each at its own rate (BL-113).
 */

beforeEach(function () {
    app(TenantModules::class)->enable('rates');
    $this->travelTo('2026-11-05 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true], null);
    $this->employee = jobUser('employee');
    $this->controller = jobUser('controller');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);

    $this->lead = JobRole::query()->create(['name' => 'Project lead']);
    $this->developer = JobRole::query()->create(['name' => 'Developer']);
    foreach ([[$this->lead, '120'], [$this->developer, '80']] as [$job, $rate]) {
        app(Rates::class)->add('project', $this->project->id, $rate, 'EUR', '2026-01-01', $this->controller, 'sales', $job->id);
    }
});

function jobUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function works(JobRole $job): void
{
    test()->actingAs(test()->controller)->post('/rates/project-roles', ['project_id' => test()->project->id, 'user_id' => test()->employee->id, 'job_role_id' => $job->id])->assertSessionHasNoErrors()->assertRedirect();
}

function bookAs(?JobRole $job, int $minutes, string $date = '2026-11-03'): TimeEntry
{
    return app(Timesheets::class)->book(test()->employee, test()->package->id, $date, $minutes, null, $job?->id);
}

function approveWeek(TimeEntry ...$entries): void
{
    app(Timesheets::class)->submitWeek(test()->employee, $entries[0]->work_date->toDateString());
    app(Timesheets::class)->approve(test()->controller, array_map(fn (TimeEntry $e): string => $e->id, $entries));
}

/** @return list<int> */
function amounts(TimeEntry ...$entries): array
{
    $values = app(TimeValues::class)->of(array_map(fn (TimeEntry $e): string => $e->id, $entries));

    return array_map(fn (TimeEntry $e): int => $values[$e->id]['amount_minor'] ?? -1, $entries);
}

it('values one person at two rates on one package and day, by the job of the entry', function () {
    works($this->lead);
    works($this->developer);
    $managed = bookAs($this->lead, 60);
    $built = bookAs($this->developer, 120);

    expect(TimeEntry::query()->count())->toBe(2)
        ->and($managed->refresh()->job_role_id)->toBe($this->lead->id);
    // Booked again, each job changes its own entry only.
    bookAs($this->developer, 90);
    expect(TimeEntry::query()->count())->toBe(2)->and($built->refresh()->duration_minutes)->toBe(90)->and($managed->refresh()->duration_minutes)->toBe(60);

    approveWeek($managed, $built);
    expect(amounts($managed, $built))->toBe([12000, 12000]);
});

it('takes the first job of the project where none is said', function () {
    works($this->developer);
    works($this->lead);
    $entry = bookAs(null, 60);

    expect($entry->job_role_id)->toBe($this->developer->id);
    approveWeek($entry);
    expect(amounts($entry))->toBe([8000]);
});

it('values as before who has no job of their own in the project', function () {
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $this->lead->id, 'valid_from' => '2026-01-01']);
    $entry = bookAs(null, 60);

    expect($entry->job_role_id)->toBeNull();
    approveWeek($entry);
    expect(amounts($entry))->toBe([12000]);
});

it('refuses a job the person does not have in the project, also one of another company', function () {
    works($this->developer);
    expect(fn () => bookAs($this->lead, 60))->toThrow(ValidationException::class);

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): JobRole => JobRole::query()->create(['name' => 'Foreign']));
    expect(fn () => bookAs($foreign, 60))->toThrow(ValidationException::class);
    $this->actingAs($this->controller)->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $foreign->id])->assertNotFound();
    expect(TimeEntry::query()->count())->toBe(0)->and(ProjectJobRole::query()->count())->toBe(1);
});

it('gives jobs in a project only to who manages rates', function () {
    $this->actingAs($this->employee)->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->lead->id])->assertForbidden();
    works($this->lead);
    $this->actingAs($this->employee)->delete('/rates/project-roles/'.ProjectJobRole::query()->sole()->id)->assertForbidden();
    expect(ProjectJobRole::query()->count())->toBe(1);
});

it('keeps the job and the value of approved time when the job is taken away, also on a correction', function () {
    works($this->developer);
    works($this->lead);
    $entry = bookAs($this->lead, 60);
    approveWeek($entry);
    $this->actingAs($this->controller)->delete('/rates/project-roles/'.ProjectJobRole::query()->where('job_role_id', $this->lead->id)->sole()->id)->assertRedirect();

    app(Timesheets::class)->correct($this->controller, $entry->refresh(), 90, 'half an hour more');
    $correction = TimeEntry::query()->whereNotNull('corrects_id')->sole();

    expect($entry->refresh()->job_role_id)->toBe($this->lead->id)
        ->and($correction->job_role_id)->toBe($this->lead->id)
        ->and((int) Valuation::query()->where('kind', 'sales')->sum('amount_minor'))->toBe(18000);
});

it('shows a row for each job only to who has several in the project', function () {
    works($this->developer);
    $rows = fn (): array => test()->actingAs($this->employee)->get('/timesheets?date=2026-11-03')->inertiaProps('packages');
    expect($rows())->toHaveCount(1)->and($rows()[0]['role'])->toBeNull();

    works($this->lead);
    expect($rows())->toHaveCount(2)
        ->and(array_column($rows(), 'role'))->toBe(['Developer', 'Project lead']);
});

it('books by the job named in the request and tells the approver which it was', function () {
    works($this->developer);
    works($this->lead);
    $this->actingAs($this->employee)->putJson('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2026-11-03', 'minutes' => 30, 'job_role_id' => $this->lead->id])
        ->assertOk()->assertJsonPath('entry.job_role_id', $this->lead->id);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');

    $this->actingAs($this->controller)->get('/timesheets/approvals')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.role', 'Project lead'));
});

it('keeps the job of a timer, and books the main one where the job was taken away meanwhile', function () {
    works($this->developer);
    works($this->lead);
    $timers = app(Timers::class);
    $this->travelTo('2026-11-03 09:00:00');
    $timers->start($this->employee, $this->package->id, $this->lead->id);
    $this->travelTo('2026-11-03 10:00:00');
    $timers->stop($this->employee, null);
    expect(TimeEntry::query()->sole()->job_role_id)->toBe($this->lead->id);

    $timers->start($this->employee, $this->package->id, $this->lead->id);
    ProjectJobRole::query()->where('job_role_id', $this->lead->id)->delete();
    $this->travelTo('2026-11-03 10:30:00');
    expect($timers->stop($this->employee, null))->toBe(30)
        ->and(TimeEntry::query()->where('job_role_id', $this->developer->id)->sole()->duration_minutes)->toBe(30);
});

it('books the time of a timer in the job the person had on that day (S-1756)', function () {
    works($this->developer);
    $timers = app(Timers::class);
    $this->travelTo('2026-11-30 15:00:00');
    // Only one job, so none was asked for.
    $timers->start($this->employee, $this->package->id);
    $this->travelTo('2026-12-01 09:00:00');
    ProjectJobRole::query()->where('job_role_id', $this->developer->id)->update(['removed_at' => now()]);
    ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->lead->id]);
    $this->travelTo('2026-12-01 10:00:00');
    $timers->stop($this->employee, null, '2026-11-30T17:00');
    expect(TimeEntry::query()->sole()->only(['job_role_id', 'duration_minutes']))->toBe(['job_role_id' => $this->developer->id, 'duration_minutes' => 60]);
});

it('names the job of the entry in a service report and values late time at its rate', function () {
    app(TenantModules::class)->enable('service_reports');
    works($this->developer);
    works($this->lead);
    $managed = bookAs($this->lead, 60);
    $built = bookAs($this->developer, 60);
    approveWeek($managed, $built);
    Valuation::query()->toBase()->delete();
    app(TimeValues::class)->valueMissing(app(ApprovedTime::class)->between($this->project->id, '2026-11-01', '2026-11-30'), $this->controller);
    expect(amounts($managed, $built))->toBe([12000, 8000]);

    $report = app(Reports::class)->generate($this->project->id, '2026-11-01', '2026-11-30', false, $this->controller);
    expect(array_column(json_decode($report->snapshot, true)['lines'], 'role'))->toContain('Project lead', 'Developer');
});

it('values time booked before the jobs were given at the main job, as the week shows it', function () {
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $this->developer->id, 'valid_from' => '2026-01-01']);
    $entry = bookAs(null, 60);
    works($this->lead);
    works($this->developer);
    approveWeek($entry);

    expect($entry->refresh()->job_role_id)->toBe($this->lead->id)
        ->and(amounts($entry))->toBe([12000]);
});

it('charges the minimum once where approved time without a job and time in the main job share a day', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 60, 'minimum_minutes' => 60]);
    $this->package->update(['contract_id' => $contract->id]);
    $first = bookAs(null, 20);
    approveWeek($first);
    works($this->lead);
    $second = bookAs(null, 20);
    expect($second->job_role_id)->toBe($this->lead->id);
    approveWeek($second);

    expect($first->refresh()->billable_minutes + $second->refresh()->billable_minutes)->toBe(60);
});

it('gives and takes away a job in a project by the API only with scope and permission', function () {
    foreach (['controller', 'employee'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $url = '/api/v1/rates/project-roles';
    $data = ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->lead->id];

    $this->withToken($token($this->controller, ['rates:read']))->postJson($url, $data)->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($token($this->employee, ['rates:write']))->postJson($url, $data)->assertForbidden();
    expect(ProjectJobRole::query()->count())->toBe(0);

    app('auth')->forgetGuards();
    $write = $token($this->controller, ['rates:write', 'rates:read']);
    $id = $this->withToken($write)->postJson($url, $data)->assertCreated()->assertJsonPath('job_role_id', $this->lead->id)->json('id');
    $this->withToken($write)->getJson($url)->assertOk()->assertJsonPath('data.0.id', $id);
    $this->withToken($write)->deleteJson("{$url}/{$id}")->assertOk();
    $this->withToken($write)->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    $this->withToken($write)->deleteJson("{$url}/{$id}")->assertNotFound();
});

it('joins a rejected entry without a job with the draft in the main job, so a row has one entry to change', function () {
    $early = bookAs(null, 60);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    works($this->lead);
    bookAs(null, 30);
    app(Timesheets::class)->reject($this->controller, [$early->id], 'Please add what was done.');

    $left = TimeEntry::query()->sole();
    expect($left->duration_minutes)->toBe(90)->and($left->job_role_id)->toBe($this->lead->id)->and($left->status)->toBe('rejected');
});

function removeJob(JobRole $job): void
{
    $id = ProjectJobRole::query()->where('job_role_id', $job->id)->sole()->id;
    test()->actingAs(test()->controller)->delete("/rates/project-roles/{$id}")->assertRedirect();
}

function hourContract(): void
{
    $contract = Contract::query()->create(['project_id' => test()->project->id, 'number' => 'SOW', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 60, 'minimum_minutes' => 60]);
    test()->package->update(['contract_id' => $contract->id]);
}

function correctTo(TimeEntry $entry, int $minutes): TimeEntry
{
    return app(Timesheets::class)->correct(test()->controller, $entry, $minutes, 'Agreed with the client.');
}

it('keeps approved time without a job in the cell of the first job, also after that job is taken away', function () {
    hourContract();
    $early = bookAs(null, 20);
    approveWeek($early);
    works($this->lead);
    works($this->developer);
    $managed = bookAs($this->lead, 20);
    approveWeek($managed);
    $built = bookAs($this->developer, 20);
    approveWeek($built);
    removeJob($this->lead);

    // Nothing is charged twice and nothing is credited for time that was added.
    expect(correctTo($managed, 30)->billable_minutes)->toBe(0)
        ->and(correctTo($built, 30)->billable_minutes)->toBe(0);
});

it('bills nothing more for a second draft of a job taken away meanwhile', function () {
    hourContract();
    $early = bookAs(null, 20);
    approveWeek($early);
    works($this->lead);
    $first = bookAs($this->lead, 20);
    approveWeek($first);
    $second = bookAs($this->lead, 20);
    removeJob($this->lead);
    approveWeek($second);

    expect($second->refresh()->billable_minutes)->toBe(0);
});

it('gives a job back in its old place, so the main job does not change by taking it away and adding it again', function () {
    works($this->lead);
    works($this->developer);
    removeJob($this->lead);
    works($this->lead);

    expect(bookAs(null, 60)->job_role_id)->toBe($this->lead->id);
});

it('shows all time of the week after every job was taken away', function () {
    bookAs(null, 60, '2026-11-02');
    works($this->lead);
    bookAs($this->lead, 30, '2026-11-03');
    ProjectJobRole::query()->toBase()->update(['removed_at' => now()]);

    $this->actingAs($this->employee)->get('/timesheets?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p
        ->has('packages', 2)
        ->where('packages.0.role_id', null)->where('packages.1.role_id', $this->lead->id));
});

it('does not let time of a job taken away grow', function () {
    works($this->lead);
    works($this->developer);
    bookAs($this->developer, 5);
    removeJob($this->developer);

    expect(fn () => bookAs($this->developer, 480))->toThrow(ValidationException::class)
        ->and(bookAs($this->developer, 5)->duration_minutes)->toBe(5);
});

it('shows the approver the job time without one will be priced at', function () {
    bookAs(null, 60);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-03');
    works($this->lead);

    $this->actingAs($this->controller)->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.role', 'Project lead'));
});

it('costs time by the role of the person, whatever job it is booked in', function () {
    app(Rates::class)->add('job_role', $this->developer->id, '40', 'EUR', '2026-01-01', $this->controller, 'cost');
    app(Rates::class)->add('job_role', $this->lead->id, '70', 'EUR', '2026-01-01', $this->controller, 'cost');
    UserJobRole::query()->create(['user_id' => $this->employee->id, 'job_role_id' => $this->developer->id, 'valid_from' => '2026-01-01']);
    works($this->lead);
    $entry = bookAs($this->lead, 60);
    approveWeek($entry);

    expect(amounts($entry))->toBe([12000])
        ->and(Valuation::query()->where('time_entry_id', $entry->id)->where('kind', 'cost')->sole()->amount_minor)->toBe(4000);
});

it('books time captured without a network in the job it names', function () {
    works($this->lead);
    works($this->developer);
    $this->actingAs($this->employee)->postJson('/timesheets/offline', ['key' => (string) Str::uuid(), 'work_package_id' => $this->package->id, 'date' => '2026-11-03', 'minutes' => 30, 'job_role_id' => $this->developer->id])->assertOk();

    expect(TimeEntry::query()->sole()->job_role_id)->toBe($this->developer->id);
});

it('says which job has no rate of its own', function () {
    $tester = JobRole::query()->create(['name' => 'Tester']);
    works($this->lead);
    works($tester);

    $this->actingAs($this->controller)->get('/rates')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('projectRoles.0.priced', true)->where('projectRoles.1.priced', false));
});

it('names the job on the invoice line', function () {
    app(TenantModules::class)->enable('invoices');
    works($this->lead);
    works($this->developer);
    approveWeek(bookAs($this->lead, 60), bookAs($this->developer, 60));

    $invoice = app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-30', $this->controller);

    expect($invoice->lines()->orderBy('position')->pluck('description')->all())->toEqualCanonicalizing(['1 Consulting · Developer', '1 Consulting · Project lead']);
});

it('keeps a job and its audit entry together, both or neither', function () {
    works($this->lead);
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'audit_log')) {
            throw new RuntimeException('audit down');
        }
    });
    $id = ProjectJobRole::query()->sole()->id;

    $this->actingAs($this->controller)->delete("/rates/project-roles/{$id}")->assertServerError();
    $this->actingAs($this->controller)->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->developer->id])->assertServerError();

    expect(ProjectJobRole::query()->sole()->removed_at)->toBeNull();
});

it('asks no job of anybody while rates are switched off', function () {
    works($this->lead);
    app(TenantModules::class)->disable('rates');

    expect(bookAs(null, 60)->job_role_id)->toBeNull();
});

it('leaves a row without a job where every job was taken away', function () {
    works($this->lead);
    bookAs($this->lead, 30);
    removeJob($this->lead);

    $this->actingAs($this->employee)->get('/timesheets?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p
        ->has('packages', 2)
        ->where('packages.0.role_id', $this->lead->id)->where('packages.1.role_id', null));
});

it('answers missing for a project, person or assignment of another company', function () {
    works($this->lead);
    $own = ['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->lead->id];
    $token = app(ApiTokens::class);
    foreach (['controller'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
    $read = $token->create($this->controller, 't', ['rates:read'], 30)['secret'];
    $assignment = ProjectJobRole::query()->sole()->id;
    $foreign = (string) Str::ulid();

    $this->withToken($read)->deleteJson("/api/v1/rates/project-roles/{$assignment}")->assertForbidden();
    app('auth')->forgetGuards();
    foreach (['project_id', 'user_id', 'job_role_id'] as $field) {
        $this->actingAs($this->controller)->post('/rates/project-roles', [...$own, $field => strtolower($foreign)])->assertNotFound();
    }
    $this->actingAs($this->controller)->delete('/rates/project-roles/'.strtolower($foreign))->assertNotFound();
});

it('keeps one draft in a row when the main job changes after time was booked in a second one', function () {
    bookAs(null, 60);
    works($this->lead);
    works($this->developer);
    bookAs($this->developer, 30);
    removeJob($this->lead);
    bookAs($this->developer, 120);

    expect(TimeEntry::query()->where('job_role_id', $this->developer->id)->sole()->duration_minutes)->toBe(120)
        ->and(TimeEntry::query()->where('job_role_id', $this->lead->id)->sole()->duration_minutes)->toBe(60)
        ->and((int) TimeEntry::query()->sum('duration_minutes'))->toBe(180);
});

it('marks the row of a job taken away, so it is not offered for new time', function () {
    works($this->lead);
    bookAs($this->lead, 30);
    removeJob($this->lead);

    $this->actingAs($this->employee)->get('/timesheets/day?date=2026-11-03')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('packages.0.gone', true)->where('packages.1.gone', false));
});

it('says where a rate of the person comes before the general rate of the job', function () {
    $tester = JobRole::query()->create(['name' => 'Tester']);
    app(Rates::class)->add('job_role', $tester->id, '50', 'EUR', '2026-01-01', $this->controller);
    works($tester);
    $priced = fn (): bool => $this->actingAs($this->controller)->get('/rates')->viewData('page')['props']['projectRoles'][0]['priced'];
    expect($priced())->toBeTrue();

    app(Rates::class)->add('user', $this->employee->id, '70', 'EUR', '2026-01-01', $this->controller);
    expect($priced())->toBeFalse();
});

it('keeps one draft in a row also when the second job is booked by a timer', function () {
    bookAs(null, 60);
    works($this->lead);
    works($this->developer);
    app(Timesheets::class)->addTo($this->employee, $this->package->id, '2026-11-03', 30, null, $this->developer->id);
    removeJob($this->lead);
    bookAs($this->developer, 120);

    expect(TimeEntry::query()->pluck('duration_minutes', 'job_role_id')->all())->toBe([$this->lead->id => 60, $this->developer->id => 120]);
});

it('finds the rate of a job at every level the resolver looks at', function () {
    $tester = JobRole::query()->create(['name' => 'Tester']);
    works($tester);
    $priced = fn (): bool => $this->actingAs($this->controller)->get('/rates')->viewData('page')['props']['projectRoles'][0]['priced'];
    $add = fn (string $scope, ?string $id) => RateRule::query()->create(['kind' => 'sales', 'scope' => $scope, 'scope_id' => $id, 'rate' => '60', 'currency' => 'EUR', 'valid_from' => '2026-01-01', 'job_role_id' => $tester->id]);

    foreach ([['user', $this->employee->id], ['tenant', null]] as [$scope, $id]) {
        $rule = $add($scope, $id);
        expect($priced())->toBeTrue($scope);
        RateRule::query()->whereKey($rule->id)->delete();
        expect($priced())->toBeFalse($scope);
    }
});

it('changes the entry the row shows when a returned entry and a draft share it', function () {
    $returned = bookAs(null, 60);
    app(Timesheets::class)->submitWeek($this->employee, '2026-11-02');
    works($this->lead);
    bookAs($this->lead, 30);
    // Rejected while rates are switched off, the two do not join: no job is known then.
    app(TenantModules::class)->disable('rates');
    app(Timesheets::class)->reject($this->controller, [$returned->id], 'Zu lang');
    app(TenantModules::class)->enable('rates');
    bookAs($this->lead, 45);

    expect($returned->refresh()->duration_minutes)->toBe(45)->and((int) TimeEntry::query()->sum('duration_minutes'))->toBe(75);
});

it('looks only at rates in force today for the price note', function () {
    $tester = JobRole::query()->create(['name' => 'Tester']);
    works($tester);
    $priced = fn (): bool => $this->actingAs($this->controller)->get('/rates')->viewData('page')['props']['projectRoles'][0]['priced'];
    app(Rates::class)->add('project', $this->project->id, '60', 'EUR', now()->addMonth()->toDateString(), $this->controller, 'sales', $tester->id);

    expect($priced())->toBeFalse();
});

it('shows in the project the same amount the invoice of the jobs has, to the last cent', function () {
    app(TenantModules::class)->enable('invoices');
    // Two jobs at one rate: the invoice rounds each line, the project has to round the same way.
    $tester = JobRole::query()->create(['name' => 'Tester']);
    app(Rates::class)->add('project', $this->project->id, '80', 'EUR', '2026-01-01', $this->controller, 'sales', $tester->id);
    works($this->developer);
    works($tester);
    approveWeek(bookAs($this->developer, 1), bookAs($tester, 1));
    $invoice = app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-30', $this->controller);
    DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'finalized']);

    expect(app(BilledTime::class)->byWorkPackage($this->project->id, 'EUR')[$this->package->id]['sales_minor'])->toBe((int) $invoice->lines()->sum('net_minor'));
});

it('joins the two drafts of a row when the job is given back', function () {
    works($this->lead);
    bookAs($this->lead, 60);
    removeJob($this->lead);
    bookAs(null, 30);
    works($this->lead);

    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(90)->and(TimeEntry::query()->sole()->job_role_id)->toBe($this->lead->id);
});

it('joins them also when another job than the removed one is given back', function () {
    works($this->lead);
    works($this->developer);
    bookAs($this->developer, 60);
    removeJob($this->lead);
    removeJob($this->developer);
    bookAs(null, 30);
    works($this->developer);

    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(90)->and(TimeEntry::query()->sole()->job_role_id)->toBe($this->developer->id);
});

it('shows in the project the amount of an invoice made from a report, rounded as the report was', function () {
    app(TenantModules::class)->enable('invoices');
    app(TenantModules::class)->enable('service_reports');
    $tester = JobRole::query()->create(['name' => 'Tester']);
    app(Rates::class)->add('project', $this->project->id, '80', 'EUR', '2026-01-01', $this->controller, 'sales', $tester->id);
    works($this->developer);
    works($tester);
    approveWeek(bookAs($this->developer, 1), bookAs($tester, 1));
    $report = app(Reports::class)->generate($this->project->id, '2026-11-01', '2026-11-30', true, $this->controller);
    app(Reports::class)->approve($report, $this->controller);
    $invoice = app(Invoices::class)->draftFromReport($report->id, 'package', $this->controller);
    DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'finalized']);

    expect(app(BilledTime::class)->byWorkPackage($this->project->id, 'EUR')[$this->package->id]['sales_minor'])->toBe((int) $invoice->lines()->sum('net_minor'));
});

it('leaves two drafts apart when their notes do not fit one cell, so no text is lost', function () {
    works($this->lead);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 60, str_repeat('a', 6000), $this->lead->id);
    removeJob($this->lead);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-03', 30, str_repeat('b', 6000), null);
    works($this->lead);

    expect(TimeEntry::query()->orderBy('id')->get()->map(fn (TimeEntry $e): int => mb_strlen((string) $e->description))->all())->toBe([6000, 6000]);
});

it('keeps a corrected invoice of a report rounded as the report in the project view', function () {
    app(TenantModules::class)->enable('invoices');
    app(TenantModules::class)->enable('service_reports');
    $tester = JobRole::query()->create(['name' => 'Tester']);
    $coder = JobRole::query()->create(['name' => 'Coder']);
    foreach ([$tester, $coder] as $job) {
        app(Rates::class)->add('project', $this->project->id, '100', 'EUR', '2026-01-01', $this->controller, 'sales', $job->id);
        works($job);
    }
    approveWeek(bookAs($tester, 1), bookAs($coder, 1));
    $report = app(Reports::class)->generate($this->project->id, '2026-11-01', '2026-11-30', true, $this->controller);
    app(Reports::class)->approve($report, $this->controller);
    $invoice = app(Invoices::class)->draftFromReport($report->id, 'package', $this->controller);
    // As Invoices::correct() leaves the new draft: the report version held, no link to the report itself.
    DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'finalized', 'service_report_id' => null]);

    expect(app(BilledTime::class)->byWorkPackage($this->project->id, 'EUR')[$this->package->id]['sales_minor'])->toBe((int) $invoice->lines()->sum('net_minor'));
});

it('charges the minimum of the contract for each job on a day, not once for the person (BL-113)', function () {
    app(TenantModules::class)->enable('invoices');
    hourContract();
    works($this->lead);
    works($this->developer);
    $managed = bookAs($this->lead, 20);
    $built = bookAs($this->developer, 20);
    approveWeek($managed, $built);

    expect($managed->refresh()->billable_minutes)->toBe(60)
        ->and($built->refresh()->billable_minutes)->toBe(60);

    $invoice = app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-30', $this->controller);
    $lines = $invoice->lines()->orderBy('position')->get();
    expect($lines)->toHaveCount(2)
        ->and($lines->pluck('minutes')->all())->toBe([60, 60])
        ->and($lines->pluck('unit')->unique()->all())->toBe(['hour'])
        ->and($lines->mapWithKeys(fn ($l): array => [number_format((float) $l->unit_price, 2, '.', '') => (int) $l->net_minor])->all())->toEqual(['120.00' => 12000, '80.00' => 8000])
        ->and($lines->pluck('description')->implode('|'))->toContain('Project lead')->toContain('Developer');
});

it('values a project role by the work date when its rate changes in the middle of a month (BL-113)', function () {
    app(TenantModules::class)->enable('invoices');
    // The approval comes after the change: the day of the work decides, not the day of the approval.
    $this->travelTo('2026-11-20 09:00:00');
    app(Rates::class)->add('project', $this->project->id, '130', 'EUR', '2026-11-15', $this->controller, 'sales', $this->lead->id);
    works($this->lead);
    works($this->developer);
    $before = bookAs($this->lead, 50, '2026-11-14');
    $after = bookAs($this->lead, 50, '2026-11-17');
    $other = bookAs($this->developer, 45, '2026-11-17');
    approveWeek($before);
    approveWeek($after, $other);

    // 50 minutes at 120.00 and at 130.00, 45 minutes of the other job at 80.00 (unchanged).
    expect(amounts($before, $after, $other))->toBe([10000, 10833, 6000]);

    $invoice = app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-30', $this->controller);
    $lines = $invoice->lines()->get()->mapWithKeys(fn ($l): array => [number_format((float) $l->unit_price, 2, '.', '').'|'.$l->minutes => (int) $l->net_minor])->sortKeys()->all();
    expect($lines)->toBe(['120.00|50' => 10000, '130.00|50' => 10833, '80.00|45' => 6000])
        ->and((int) $invoice->lines()->sum('net_minor'))->toBe(26833);

    DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'finalized']);
    expect(app(BilledTime::class)->byWorkPackage($this->project->id, 'EUR')[$this->package->id]['sales_minor'])->toBe(26833);
});

it('keeps the value of approved time in a project role when its rate changes later (BL-113)', function () {
    $this->travelTo('2026-11-20 09:00:00');
    app(Rates::class)->add('project', $this->project->id, '130', 'EUR', '2026-11-15', $this->controller, 'sales', $this->lead->id);
    works($this->lead);
    $early = bookAs($this->lead, 60, '2026-11-14');
    $late = bookAs($this->lead, 60, '2026-11-17');
    approveWeek($early);
    approveWeek($late);
    expect(amounts($early, $late))->toBe([12000, 13000]);

    // A rate of the role added afterwards, and the standing rate changed in place: approved values stay.
    app(Rates::class)->add('project', $this->project->id, '150', 'EUR', '2026-11-21', $this->controller, 'sales', $this->lead->id);
    RateRule::query()->where('scope', 'project')->where('job_role_id', $this->lead->id)->whereDate('valid_from', '2026-01-01')->update(['rate' => '999']);
    RateRule::query()->where('scope', 'project')->where('job_role_id', $this->lead->id)->whereDate('valid_from', '2026-11-15')->update(['rate' => '777']);
    expect(amounts($early, $late))->toBe([12000, 13000]);

    // A correction is valued like the entry it corrects.
    $fixed = correctTo($late, 30);
    expect($fixed->billable_minutes)->toBe(-30)
        ->and(Valuation::query()->where('kind', 'sales')->sum('amount_minor'))->toEqual(12000 + 13000 - 6500)
        ->and(Valuation::query()->where('kind', 'sales')->where('time_entry_id', $fixed->id)->sole()->rate)->toBe('130.0000');
});

/** The work roles of the package, sent as the project lead's dialog does (S-1710). */
function packageRoles(array $roleIds, array $more = [])
{
    return test()->actingAs(test()->controller)->put('/projects/'.test()->project->id.'/work-packages/'.test()->package->id, ['name' => 'Consulting', 'billable' => true, 'role_ids' => array_map(fn (JobRole $r): string => $r->id, $roleIds), ...$more]);
}

it('assigns a package to work roles, keeps the roles as a field of the history, and refuses an unknown role (S-1710)', function () {
    packageRoles([$this->developer, $this->lead])->assertSessionHasNoErrors();

    expect(app(WorkBreakdown::class)->roleIds($this->package->id))->toEqualCanonicalizing([$this->developer->id, $this->lead->id])
        ->and(AuditEntry::query()->where('action', 'projects.work_package.updated')->latest('seq')->firstOrFail()->contextData()['fields'])->toContain('role_ids');

    packageRoles([$this->developer])->assertSessionHasNoErrors();
    expect(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([$this->developer->id]);

    $unknown = new JobRole;
    $unknown->id = (string) Str::ulid();
    packageRoles([$unknown])->assertSessionHasErrors('role_ids');
    packageRoles([])->assertSessionHasNoErrors();
    expect(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([]);
});

it('lets those book on a package who hold one of its roles, or are named, and everybody where it has no role (S-1710)', function () {
    $directory = fn (): bool => app(ProjectDirectory::class)->mayBook(test()->employee->id, test()->package->id, '2026-11-03');
    expect($directory())->toBeTrue();

    packageRoles([$this->developer])->assertSessionHasNoErrors();
    expect($directory())->toBeFalse()->and(array_column(app(ProjectDirectory::class)->bookable($this->employee->id, '2026-11-03'), 'id'))->not->toContain($this->package->id);
    expect(fn () => bookAs(null, 60))->toThrow(ValidationException::class);

    works($this->lead);
    expect($directory())->toBeFalse();
    works($this->developer);
    expect($directory())->toBeTrue();
    expect(bookAs(null, 60)->duration_minutes)->toBe(60);
});

it('takes no expense on a project whose packages are all for roles the person does not hold (S-1710)', function () {
    app(TenantModules::class)->enable('expenses');
    $enter = fn () => $this->actingAs($this->employee)->post('/expenses', ['project_id' => $this->project->id, 'type' => 'hotel', 'spent_on' => '2026-11-03', 'description' => 'Two nights', 'amount' => '120.00', 'rebillable' => true]);
    packageRoles([$this->developer])->assertSessionHasNoErrors();

    $enter()->assertSessionHasErrors('project_id');
    expect(Expense::query()->count())->toBe(0);

    // With the role, or with one package for everybody, the project takes expenses again.
    works($this->developer);
    $enter()->assertSessionHasNoErrors();
    ProjectJobRole::query()->delete();
    $enter()->assertSessionHasErrors('project_id');
    app(WorkBreakdown::class)->add($this->project, ['name' => 'Travel', 'billable' => true], null);
    $enter()->assertSessionHasNoErrors();
    expect(Expense::query()->count())->toBe(2);
});

it('keeps a named person on the package that is assigned to roles the person does not hold (S-1710)', function () {
    packageRoles([$this->developer], ['assignee_ids' => [$this->employee->id]])->assertSessionHasNoErrors();

    expect(app(ProjectDirectory::class)->mayBook($this->employee->id, $this->package->id, '2026-11-03'))->toBeTrue();
});

it('prices the time by the role of the package when the person holds it, and not by the first role (S-1710)', function () {
    works($this->lead);
    works($this->developer);
    packageRoles([$this->developer])->assertSessionHasNoErrors();

    $entry = bookAs(null, 60);
    expect($entry->job_role_id)->toBe($this->developer->id);
    approveWeek($entry);

    expect(amounts($entry->refresh()))->toBe([8_000]);
});

it('does not change approved time when the roles of the package change (S-1710)', function () {
    works($this->lead);
    works($this->developer);
    $entry = bookAs($this->lead, 60);
    approveWeek($entry);
    $before = [$entry->refresh()->job_role_id, $entry->duration_minutes, $entry->status, amounts($entry)];

    packageRoles([$this->developer])->assertSessionHasNoErrors();

    expect([$entry->refresh()->job_role_id, $entry->duration_minutes, $entry->status, amounts($entry)])->toBe($before);
});

it('refuses a work role of another company and leaves the roles when none are sent (S-1710, qa review)', function () {
    packageRoles([$this->developer])->assertSessionHasNoErrors();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): JobRole => JobRole::query()->create(['name' => 'Foreign']));
    packageRoles([$foreign])->assertSessionHasErrors('role_ids');
    expect(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([$this->developer->id]);

    // Sent without role_ids the roles stay as they are.
    $this->actingAs($this->controller)->put("/projects/{$this->project->id}/work-packages/{$this->package->id}", ['name' => 'Consulting renamed', 'billable' => true])->assertSessionHasNoErrors();
    expect(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([$this->developer->id]);
});

it('gives the roles of a package only to who manages the work breakdown (S-1710, qa review)', function () {
    $this->actingAs($this->employee)->put("/projects/{$this->project->id}/work-packages/{$this->package->id}", ['name' => 'Consulting', 'billable' => true, 'role_ids' => [$this->developer->id]])->assertForbidden();

    expect(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([]);
});

it('narrows nothing where the rates module is off, and keeps what is stored (S-1710, qa review)', function () {
    packageRoles([$this->developer])->assertSessionHasNoErrors();
    expect(app(ProjectDirectory::class)->mayBook($this->employee->id, $this->package->id, '2026-11-03'))->toBeFalse();

    app(TenantModules::class)->disable('rates');
    app()->forgetScopedInstances();

    expect(app(ProjectDirectory::class)->mayBook($this->employee->id, $this->package->id, '2026-11-03'))->toBeTrue()
        ->and(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([$this->developer->id]);
    expect(bookAs(null, 60)->job_role_id)->toBeNull();
});

it('refuses a timer on a package for roles the person does not hold, and keeps the draft of earlier time (S-1710, qa review)', function () {
    works($this->lead);
    $entry = bookAs($this->lead, 60);
    packageRoles([$this->developer])->assertSessionHasNoErrors();

    expect(fn () => app(Timers::class)->start($this->employee, $this->package->id))->toThrow(ValidationException::class);
    // The time booked before stays what it was; only more time is refused.
    expect($entry->refresh()->duration_minutes)->toBe(60)->and($entry->job_role_id)->toBe($this->lead->id);
    expect(fn () => bookAs($this->lead, 120))->toThrow(ValidationException::class);
});

it('removes the roles of pasted rows that are taken back (S-1710, qa review)', function () {
    $pasted = app(WorkBreakdown::class)->paste($this->project, [['name' => 'Pasted', 'planned_minutes' => null, 'parent_code' => null]], 'paste-1');
    app(WorkBreakdown::class)->people($pasted[0], null, [], [$this->developer->id]);
    packageRoles([$this->lead])->assertSessionHasNoErrors();

    app(WorkBreakdown::class)->undoPaste($this->project, 'paste-1');

    expect(WorkPackageRole::query()->where('work_package_id', $pasted[0]->id)->count())->toBe(0)->and(WorkPackageRole::query()->where('work_package_id', $this->package->id)->count())->toBe(1);
});

it('books a named person who holds none of the package roles by the rule that exists today: the main job (S-1710, finance review)', function () {
    works($this->lead);
    $tester = JobRole::query()->create(['name' => 'Tester']);
    packageRoles([$tester], ['assignee_ids' => [$this->employee->id]])->assertSessionHasNoErrors();

    $entry = bookAs(null, 60);
    approveWeek($entry);

    expect($entry->refresh()->job_role_id)->toBe($this->lead->id)->and(amounts($entry))->toBe([12_000]);
});

it('renames a work role and keeps what was booked and priced (S-1721)', function () {
    works($this->lead);
    $entry = bookAs($this->lead, 60);
    $put = fn (string $id, array $data) => $this->actingAs($this->controller)->put("/rates/job-roles/{$id}", $data);

    $put($this->lead->id, ['name' => 'Senior lead'])->assertSessionHasNoErrors();
    expect($this->lead->refresh()->name)->toBe('Senior lead')->and($entry->refresh()->job_role_id)->toBe($this->lead->id)
        ->and(AuditEntry::query()->where('action', 'rates.job_role.updated')->count())->toBe(1);
    $put($this->lead->id, ['name' => 'Developer'])->assertSessionHasErrors('name');
    // The same name for itself is no clash.
    $put($this->lead->id, ['name' => 'Senior lead'])->assertSessionHasNoErrors();
    $put($this->lead->id, ['name' => ''])->assertSessionHasErrors('name');
});

it('retires a work role: nothing new is given by it, nothing old is lost, and it can come back (S-1721)', function () {
    works($this->lead);
    $entry = bookAs($this->lead, 60);
    packageRoles([$this->lead])->assertSessionHasNoErrors();
    $put = fn (array $data) => $this->actingAs($this->controller)->put("/rates/job-roles/{$this->lead->id}", ['name' => 'Project lead', ...$data]);

    $put(['retired' => true])->assertSessionHasNoErrors();
    expect($this->lead->refresh()->retired_at)->not->toBeNull()->and(AuditEntry::query()->where('action', 'rates.job_role.retired')->count())->toBe(1);

    $this->actingAs($this->controller)->post('/rates/job-roles/assign', ['user_id' => $this->employee->id, 'job_role_id' => $this->lead->id, 'valid_from' => '2026-11-06'])->assertSessionHasErrors('job_role_id');
    $this->actingAs($this->controller)->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->controller->id, 'job_role_id' => $this->lead->id])->assertSessionHasErrors('job_role_id');
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'job_role', 'scope_id' => $this->lead->id, 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2026-11-06'])->assertSessionHasErrors('scope_id');
    $this->actingAs($this->controller)->post('/rates', ['scope' => 'project', 'scope_id' => $this->project->id, 'job_role_id' => $this->lead->id, 'rate' => '90', 'currency' => 'EUR', 'valid_from' => '2026-11-06'])->assertSessionHasErrors('job_role_id');

    // Offered nowhere: the lists of the page, the work roles of a package; held ones stay.
    $this->actingAs($this->controller)->get('/rates')->assertInertia(fn (AssertableInertia $p) => $p->where('choices.job_role', fn ($c) => ! in_array($this->lead->id, array_column($c->toArray(), 'value'), true)));
    // The overview of the roles lists it still (S-1746); its page is newer than the built assets.
    $this->withoutVite();
    expect(array_column($this->get('/rates/job-roles')->inertiaProps('roles'), 'id'))->toContain($this->lead->id);
    expect(array_column(app(JobRoleCatalog::class)->options(), 'id'))->not->toContain($this->lead->id)
        ->and(app(WorkBreakdown::class)->roleIds($this->package->id))->toBe([$this->lead->id])
        ->and($entry->refresh()->job_role_id)->toBe($this->lead->id)
        ->and(ProjectJobRole::query()->where('job_role_id', $this->lead->id)->count())->toBe(1);

    $put(['retired' => false])->assertSessionHasNoErrors();
    expect($this->lead->refresh()->retired_at)->toBeNull()->and(AuditEntry::query()->where('action', 'rates.job_role.restored')->count())->toBe(1);
    $this->actingAs($this->controller)->post('/rates/job-roles/assign', ['user_id' => $this->employee->id, 'job_role_id' => $this->lead->id, 'valid_from' => '2026-11-06'])->assertSessionHasNoErrors();
});

it('renames and retires a work role through the API with the scopes, and not another company\'s (S-1721)', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $write = app(ApiTokens::class)->create($this->controller, 't', ['rates:write'], 30)['secret'];
    $read = app(ApiTokens::class)->create($this->controller, 'r', ['rates:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $url = "/api/v1/rates/job-roles/{$this->developer->id}";

    $this->withToken($read)->putJson($url, ['name' => 'Engineer'])->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($write)->putJson($url, ['name' => 'Engineer', 'retired' => true])->assertOk()->assertJsonPath('name', 'Engineer')->assertJsonPath('retired', true);
    app('auth')->forgetGuards();
    expect($this->developer->refresh()->retired_at)->not->toBeNull();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): JobRole => JobRole::query()->create(['name' => 'Foreign']));
    $this->withToken($write)->putJson("/api/v1/rates/job-roles/{$foreign->id}", ['name' => 'Taken over'])->assertNotFound();
    expect(app(TenantContext::class)->run($other, fn (): string => JobRole::query()->findOrFail($foreign->id)->name))->toBe('Foreign');
});

it('shows the rates of a client and of a contract with where they come from, to who manages sales rates only (S-1721)', function () {
    app(Rates::class)->add('tenant', null, '70', 'EUR', '2026-01-01', $this->controller);
    app(Rates::class)->add('company', $this->project->company_id, '90', 'EUR', '2026-01-01', $this->controller, 'sales', $this->developer->id);
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'C-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    app(Rates::class)->add('contract', $contract->id, '150', 'EUR', '2026-01-01', $this->controller, 'sales', $this->lead->id);
    $short = fn (array $rows): array => array_map(fn (array $r): array => [$r['role'], (int) $r['rate'], $r['level']], $rows);

    $client = $this->actingAs($this->controller)->get("/crm/companies/{$this->project->company_id}")->inertiaProps('rates');
    expect($short($client['rows']))->toBe([['Developer', 90, 'company'], ['Project lead', 70, 'tenant']])
        ->and($client['add_url'])->toBe("/rates?company={$this->project->company_id}");

    // In the contract: its own, then the project's, before the client's.
    $agreed = $this->get("/projects/{$this->project->id}")->inertiaProps('project.contracts.0.rates');
    expect($short($agreed['rows']))->toBe([['Developer', 80, 'project'], ['Project lead', 150, 'contract']])
        ->and($agreed['add_url'])->toBe("/rates?contract={$contract->id}");

    expect($this->get("/rates?contract={$contract->id}")->inertiaProps('prefill'))->toBe(['scope' => 'contract', 'scope_id' => $contract->id])
        ->and($this->get('/rates?company='.Str::ulid())->inertiaProps('prefill'))->toBeNull();

    // Without the right to manage sales rates neither page carries any.
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['rates.manage']);
    app()->forgetScopedInstances();
    $this->get("/projects/{$this->project->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('project.contracts.0.rates', null));
    $this->get("/crm/companies/{$this->project->company_id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('rates', null));
});

it('gives the rates of a contract over the API only to a token that may read rates', function (array $scopes, bool $sees) {
    app(Rates::class)->add('tenant', null, '70', 'EUR', '2026-01-01', $this->controller);
    Contract::query()->create(['project_id' => $this->project->id, 'number' => 'C-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $secret = app(ApiTokens::class)->create(jobUser('admin'), 't', $scopes, 30)['secret'];
    app('auth')->forgetGuards();
    $contract = $this->withToken($secret)->getJson("/api/v1/projects/{$this->project->id}/figures")->assertOk()->json('contracts.0');
    expect($contract['rates'] !== null)->toBe($sees);
})->with(['projects alone' => [['projects:read'], false], 'projects and rates' => [['projects:read', 'rates:read'], true]]);

// S-1750 The role is chosen wherever time is booked.

/** @param array<string, mixed> $with */
function recurs(?JobRole $job, array $with = [])
{
    return test()->actingAs(test()->employee)->post('/timesheets/recurring', [...['work_package_id' => test()->package->id, 'days' => [1, 2, 3, 4, 5], 'minutes' => 30, 'valid_from' => '2026-11-04', 'job_role_id' => $job?->id], ...$with]);
}

/** @return array{items: list<array{rule_id: string, date: string}>, book: bool} */
function yesTo(RecurringBooking $rule, string $date): array
{
    return ['items' => [['rule_id' => $rule->id, 'date' => $date]], 'book' => true];
}

it('offers a work package once for each role without a network and for a recurring booking, else once (S-1750)', function () {
    works($this->lead);
    $row = 'GG: 1 Consulting';
    $offered = fn (string $url): array => array_column($this->actingAs($this->employee)->get($url)->assertOk()->inertiaProps('packages'), 'text', 'value');
    // One role: nothing was chosen, so nothing is kept that could be taken away before the time is booked.
    foreach (['/timesheets/offline', '/timesheets/recurring'] as $url) {
        expect($offered($url))->toBe([$this->package->id => $row]);
    }

    works($this->developer);
    foreach (['/timesheets/offline', '/timesheets/recurring'] as $url) {
        expect($offered($url))->toBe(["{$this->package->id}:{$this->lead->id}" => "{$row} · Project lead", "{$this->package->id}:{$this->developer->id}" => "{$row} · Developer"]);
    }

    app(TenantModules::class)->disable('rates');
    expect($offered('/timesheets/recurring'))->toBe([$this->package->id => $row]);
});

it('books a recurring booking in its role, at the price of that role (S-1750)', function () {
    works($this->lead);
    works($this->developer);
    recurs($this->developer)->assertSessionHasNoErrors();
    $rule = RecurringBooking::query()->sole();
    expect($rule->job_role_id)->toBe($this->developer->id);

    $this->get('/timesheets/recurring')->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.role', 'Developer')->where('rules.0.role_gone', false)->where('proposals.0.role', 'Developer')->where('proposals.0.role_gone', false));
    $this->post('/timesheets/recurring/answers', yesTo($rule, '2026-11-04'))->assertSessionHasNoErrors();
    $entry = TimeEntry::query()->sole();
    expect($entry->job_role_id)->toBe($this->developer->id);
    approveWeek($entry);
    expect(amounts($entry))->toBe([4000]);
});

it('keeps recurring bookings without a role as they were (S-1750)', function () {
    works($this->lead);
    works($this->developer);
    recurs(null)->assertSessionHasNoErrors();
    $rule = RecurringBooking::query()->sole();
    $this->get('/timesheets/recurring')->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.role', null)->where('proposals.0.role_gone', false));
    $this->post('/timesheets/recurring/answers', yesTo($rule, '2026-11-04'))->assertSessionHasNoErrors();

    expect($rule->job_role_id)->toBeNull()->and(TimeEntry::query()->sole()->job_role_id)->toBe($this->lead->id);
});

it('says when the role of a recurring booking was taken away, and books nothing without one (S-1750)', function () {
    works($this->lead);
    works($this->developer);
    recurs($this->developer)->assertSessionHasNoErrors();
    $rule = RecurringBooking::query()->sole();
    removeJob($this->developer);

    $this->actingAs($this->employee)->get('/timesheets/recurring')->assertInertia(fn (AssertableInertia $p) => $p->where('rules.0.role', 'Developer')->where('rules.0.role_gone', true)->where('proposals.0.role_gone', true));
    $this->post('/timesheets/recurring/answers', yesTo($rule, '2026-11-04'))->assertSessionHasErrors('items');
    expect(session('errors')->first('items'))->toContain('Consulting')->toContain('You do not have this job role in the project.')
        ->and(TimeEntry::query()->count())->toBe(0);
    // The day is still there to be dropped.
    $this->post('/timesheets/recurring/answers', [...yesTo($rule, '2026-11-04'), 'book' => false])->assertSessionHasNoErrors();
    expect(array_column(app(RecurringBookings::class)->proposals($this->employee), 'date'))->toBe(['2026-11-05']);
});

it('takes time entered without a network in the role held on that day, also when it was taken away since (S-1750, review)', function () {
    works($this->lead);
    works($this->developer);
    // Days later: the sign-in of before has run out.
    $this->travelTo('2026-11-05 10:00:00');
    $this->flushSession();
    removeJob($this->developer);
    $this->travelTo('2026-11-06 10:00:00');
    $this->flushSession();
    $send = fn (string $date) => $this->actingAs($this->employee)->postJson('/timesheets/offline', ['key' => (string) Str::uuid(), 'work_package_id' => $this->package->id, 'date' => $date, 'minutes' => 30, 'job_role_id' => $this->developer->id]);

    $send('2026-11-06')->assertUnprocessable()->assertJsonValidationErrors('job_role_id');
    $send('2026-11-04')->assertOk();
    expect(TimeEntry::query()->sole()->job_role_id)->toBe($this->developer->id);

    // The same day on the time page keeps the rule of the time pages.
    $this->put('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2026-11-03', 'minutes' => 30, 'job_role_id' => $this->developer->id]);
    expect(TimeEntry::query()->whereDate('work_date', '2026-11-03')->exists())->toBeFalse();
});

it('does not call a role taken away while the hourly rates are switched off (S-1750, review)', function () {
    works($this->lead);
    works($this->developer);
    recurs($this->developer)->assertSessionHasNoErrors();
    app(TenantModules::class)->disable('rates');
    $state = fn (): array => array_intersect_key($this->actingAs($this->employee)->get('/timesheets/recurring')->inertiaProps('rules')[0], ['role_gone' => 1, 'role_off' => 1]);

    expect($state())->toEqual(['role_gone' => true, 'role_off' => true]);
    app(TenantModules::class)->enable('rates');
    expect($state())->toEqual(['role_gone' => false, 'role_off' => false]);
});

it('refuses a role the person does not hold, wherever it is sent (S-1750)', function () {
    works($this->lead);
    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn (): JobRole => JobRole::query()->create(['name' => 'Foreign']));
    foreach ([$this->developer, $foreign] as $job) {
        recurs($job)->assertSessionHasErrors('job_role_id');
        $this->postJson('/timesheets/offline', ['key' => (string) Str::uuid(), 'work_package_id' => $this->package->id, 'date' => '2026-11-03', 'minutes' => 30, 'job_role_id' => $job->id])->assertUnprocessable()->assertJsonValidationErrors('job_role_id');
    }
    recurs(null, ['job_role_id' => 'x'])->assertSessionHasErrors('job_role_id');

    expect(RecurringBooking::query()->count())->toBe(0)->and(TimeEntry::query()->count())->toBe(0);
});

it('takes and names the role of a recurring booking in the API (S-1750)', function () {
    works($this->lead);
    works($this->developer);
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    $token = app(ApiTokens::class)->create($this->employee, 'Time', ['timesheets:read', 'timesheets:write'], 30)['secret'];
    $rule = ['work_package_id' => $this->package->id, 'days' => [3], 'minutes' => 30, 'valid_from' => '2026-11-04'];

    $this->withToken($token)->postJson('/api/v1/timesheets/recurring', [...$rule, 'job_role_id' => strtoupper($this->developer->id)])->assertCreated();
    $this->withToken($token)->getJson('/api/v1/timesheets/recurring')->assertOk()
        ->assertJsonPath('rules.0.job_role_id', $this->developer->id)->assertJsonPath('rules.0.role', 'Developer')
        ->assertJsonPath('proposals.0.job_role_id', $this->developer->id)->assertJsonPath('proposals.0.role_gone', false);
});

it('reads the jobs and packages of a week with the same number of queries for one project as for ten', function () {
    works($this->lead);
    works($this->developer);
    $count = function (): int {
        $queries = 0;
        app()->forgetScopedInstances();
        $listening = true;
        DB::listen(function () use (&$queries, &$listening): void {
            $queries += $listening ? 1 : 0;
        });
        $this->actingAs($this->employee->fresh())->get('/timesheets?date=2026-11-03')->assertOk();
        $listening = false;

        return $queries;
    };
    $count();
    $one = $count();
    foreach (range(2, 10) as $i) {
        $project = Project::query()->create(['number' => "P-0000{$i}", 'name' => "GG {$i}", 'company_id' => $this->project->company_id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
        app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null);
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
        ProjectJobRole::query()->create(['project_id' => $project->id, 'user_id' => $this->employee->id, 'job_role_id' => $this->lead->id]);
    }

    expect($count())->toBe($one)
        ->and($this->actingAs($this->employee)->get('/timesheets?date=2026-11-03')->inertiaProps('packages'))->toHaveCount(11);
});

it('offers in a week only what can be booked on one of its days', function () {
    $directory = app(ProjectDirectory::class);
    $ids = fn (string $from, string $to): array => array_column($directory->bookableBetween($this->employee->id, $from, $to), 'id');
    $member = ProjectMember::query()->where('user_id', $this->employee->id)->sole();
    $member->update(['left_on' => '2026-11-03']);
    expect($ids('2026-11-02', '2026-11-08'))->toBe([$this->package->id])->and($ids('2026-11-04', '2026-11-08'))->toBe([]);
    // The person leaves on Tuesday, the project begins on Wednesday: never both on one day.
    $this->project->update(['start_date' => '2026-11-04']);
    expect($ids('2026-11-02', '2026-11-08'))->toBe([]);
    // The same the other way round: the project ends on Tuesday, the person joins on Wednesday.
    $this->project->update(['start_date' => null, 'end_date' => '2026-11-03']);
    $member->update(['joined_on' => '2026-11-04', 'left_on' => null]);
    expect($ids('2026-11-02', '2026-11-08'))->toBe([]);
    $member->update(['joined_on' => '2026-11-03']);
    expect($ids('2026-11-02', '2026-11-08'))->toBe([$this->package->id])->and($ids('2026-11-04', '2026-11-08'))->toBe([]);
    // One question for the whole week, not one for each day.
    $asked = 0;
    DB::listen(function ($q) use (&$asked): void {
        $asked += (int) str_contains($q->sql, 'project_members');
    });
    $ids('2026-11-02', '2026-11-08');
    expect($asked)->toBe(1);
});
