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
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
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
    expect(ProjectJobRole::query()->count())->toBe(0);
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
