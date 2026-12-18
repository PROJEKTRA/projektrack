<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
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
use Modules\Invoices\Domain\BilledTime;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\Rates\Domain\Valuation;
use Modules\ServiceReports\Domain\Reports;
use Modules\Timesheets\Contracts\ApprovedTime;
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
    $rows = fn (): array => test()->actingAs($this->employee)->get('/timesheets?date=2026-11-03')->viewData('page')['props']['packages'];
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
