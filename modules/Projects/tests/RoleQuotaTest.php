<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Domain\Companies;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ContractRoleQuota;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\RoleQuotas;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\WorkRoles;
use Modules\Timesheets\Contracts\BookingRoleGiven;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1841: hours of a job role in a contract, for each month, each quarter or its whole term.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    $this->controller = rqUser('controller');
    $this->employee = rqUser('employee');
    $this->lead = rqUser('project_lead');
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ([[$this->employee, 'project_member'], [$this->lead, 'project_lead']] as [$user, $role]) {
        ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    }
    $this->contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 15, 'minimum_minutes' => 60]);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $this->contract->id], null);
    $this->senior = JobRole::query()->create(['name' => 'Senior Project Lead']);
    $this->junior = JobRole::query()->create(['name' => 'Junior']);
    $this->url = "/projects/{$this->project->id}/contracts/{$this->contract->id}/quotas";
});

function rqUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function rqHolds(JobRole ...$roles): void
{
    foreach ($roles as $role) {
        ProjectJobRole::query()->create(['project_id' => test()->project->id, 'user_id' => test()->employee->id, 'job_role_id' => $role->id]);
    }
}

function rqApproved(string $date, int $minutes, ?JobRole $role = null): TimeEntry
{
    $entry = app(Timesheets::class)->book(test()->employee, test()->package->id, $date, $minutes, 'Analysis '.$date, jobRoleId: $role?->id) ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);

    return $entry->refresh();
}

/** @return array{job_role_id: string, period: string, minutes: int} */
function rqQuota(JobRole $role, int $hours, string $period = 'month'): array
{
    return ['job_role_id' => $role->id, 'period' => $period, 'minutes' => $hours * 60];
}

/** @param list<array{job_role_id: string, period: string, minutes: int}> $quotas */
function rqSet(array $quotas): void
{
    app(RoleQuotas::class)->put(test()->contract, $quotas, test()->controller);
}

/** @return array<string, array{int, int}> role and period => used and left */
function rqUsed(): array
{
    $out = [];
    foreach (app(RoleQuotas::class)->of([test()->contract->refresh()])[test()->contract->id] as $q) {
        $out["{$q['role']} {$q['period']}"] = [$q['used_minutes'], $q['left_minutes']];
    }

    return $out;
}

/** @return list<string> */
function rqTold(User $user): array
{
    return AppNotification::query()->where('user_id', $user->id)->where('type', 'projects.budget')->orderBy('id')->get()
        ->map(fn (AppNotification $n): string => implode(' ', [$n->data['args']['role'] ?? 'budget', $n->data['args']['percent'], $n->data['args']['from'] ?? '']))->all();
}

it('shows used and left hours of a role of this month on the page of the project', function () {
    rqHolds($this->senior);
    $this->actingAs($this->controller)->put($this->url, ['quotas' => [rqQuota($this->senior, 40)]])->assertSessionHasNoErrors()->assertRedirect("/projects/{$this->project->id}");
    // Before rounding: the contract rounds to a quarter of an hour, with an hour at least.
    rqApproved('2026-11-03', 20);
    rqApproved('2026-10-28', 300);
    $row = $this->get("/projects/{$this->project->id}")->assertOk()->inertiaProps('project.contracts.0');
    expect($row['quotas'])->toHaveCount(1)
        ->and($row['quotas'][0])->toMatchArray(['role' => 'Senior Project Lead', 'period' => 'month', 'from' => '2026-11-01', 'to' => '2026-11-30', 'minutes' => 2400, 'used_minutes' => 20, 'left_minutes' => 2380, 'part' => false]);
});

it('counts each role by itself, approved time only, corrections included', function () {
    rqHolds($this->senior, $this->junior);
    rqSet([rqQuota($this->senior, 10), rqQuota($this->junior, 5)]);
    $entry = rqApproved('2026-11-03', 120, $this->senior);
    rqApproved('2026-11-04', 60, $this->junior);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-05', 200, 'Not approved', jobRoleId: $this->senior->id);
    expect(rqUsed())->toBe(['Junior month' => [60, 240], 'Senior Project Lead month' => [120, 480]]);
    app(Timesheets::class)->correct($this->controller, $entry, 90, 'Too much');
    expect(rqUsed()['Senior Project Lead month'])->toBe([90, 510]);
});

it('counts time without a role for the main role of the person, and for none without one', function () {
    rqHolds($this->senior, $this->junior);
    rqSet([rqQuota($this->senior, 10), rqQuota($this->junior, 5)]);
    // As approved before a time had a role: it stays without one.
    $entry = rqApproved('2026-11-03', 120, $this->junior);
    DB::table('time_entries')->where('id', $entry->id)->update(['job_role_id' => null]);
    expect(rqUsed())->toBe(['Junior month' => [0, 300], 'Senior Project Lead month' => [120, 480]]);
    ProjectJobRole::query()->delete();
    expect(rqUsed())->toBe(['Junior month' => [0, 300], 'Senior Project Lead month' => [0, 600]]);
});

it('keeps month, quarter and the whole contract apart and carries nothing over', function () {
    rqHolds($this->senior);
    rqSet([rqQuota($this->senior, 10), rqQuota($this->senior, 25, 'quarter'), rqQuota($this->senior, 100, 'term')]);
    foreach (['2026-09-30' => 60, '2026-10-01' => 120, '2026-10-31' => 30, '2026-11-01' => 240, '2026-11-30' => 15] as $day => $minutes) {
        $this->travelTo("{$day} 12:00:00");
        rqApproved($day, $minutes);
    }
    $this->travelTo('2026-11-30 22:30:00');
    expect(rqUsed())->toBe(['Senior Project Lead month' => [255, 345], 'Senior Project Lead quarter' => [405, 1095], 'Senior Project Lead term' => [465, 5535]]);
    // Midnight of the company, not of the server.
    $this->travelTo('2026-11-30 23:30:00');
    expect(rqUsed()['Senior Project Lead month'])->toBe([0, 600]);
    $this->travelTo('2027-01-01 12:00:00');
    expect(rqUsed()['Senior Project Lead quarter'])->toBe([0, 1500]);
});

it('gives the first month the full hours and says so', function () {
    $this->contract->update(['start_date' => '2026-11-16']);
    rqSet([rqQuota($this->senior, 40), rqQuota($this->senior, 400, 'term')]);
    $rows = app(RoleQuotas::class)->of([$this->contract->refresh()])[$this->contract->id];
    expect(array_column($rows, 'part', 'period'))->toBe(['month' => true, 'term' => false])->and($rows[0]['minutes'])->toBe(2400);
    $this->travelTo('2026-12-01 09:00:00');
    expect(array_column(app(RoleQuotas::class)->of([$this->contract])[$this->contract->id], 'part', 'period'))->toBe(['month' => false, 'term' => false]);
});

it('warns the people of the budget once for each period, by the warnings of the contract', function () {
    $this->contract->update(['budget_warnings' => [90, 100]]);
    rqHolds($this->senior);
    rqSet([rqQuota($this->senior, 10)]);
    rqApproved('2026-11-02', 480);
    expect(rqTold($this->lead))->toBe([]);
    rqApproved('2026-11-03', 60);
    expect(rqTold($this->lead))->toBe(['Senior Project Lead 90 2026-11-01'])->and(rqTold($this->controller))->toBe(['Senior Project Lead 90 2026-11-01'])->and(rqTold($this->employee))->toBe([]);
    rqApproved('2026-11-04', 6);
    expect(rqTold($this->lead))->toHaveCount(1);
    // Time of the month before is approved late: that month warns for itself.
    rqApproved('2026-10-29', 600);
    expect(rqTold($this->lead))->toBe(['Senior Project Lead 90 2026-11-01', 'Senior Project Lead 100 2026-10-01']);
    // More hours: warned again when they are used, not before.
    rqSet([rqQuota($this->senior, 20)]);
    expect(rqTold($this->lead))->toHaveCount(2);
    rqSet([rqQuota($this->senior, 9)]);
    expect(rqTold($this->lead))->toHaveCount(3)->and(rqTold($this->lead)[2])->toBe('Senior Project Lead 100 2026-11-01');
});

it('takes time when the hours are used up', function () {
    rqHolds($this->senior);
    rqSet([rqQuota($this->senior, 1)]);
    rqApproved('2026-11-03', 180);
    expect(rqUsed()['Senior Project Lead month'])->toBe([180, -120]);
});

it('refuses what makes no sense and keeps what was there', function (Closure $quotas, string $field) {
    rqSet([rqQuota($this->senior, 40)]);
    $this->actingAs($this->controller)->put($this->url, ['quotas' => $quotas()])->assertSessionHasErrors($field);
    app(TenantContext::class)->set($this->tenant);
    expect(ContractRoleQuota::query()->sole()->quota_minutes)->toBe(2400);
})->with([
    'the same twice' => [fn (): array => [rqQuota(test()->senior, 1), rqQuota(test()->senior, 2)], 'quotas'],
    'a role that does not exist' => [fn (): array => [['job_role_id' => str_repeat('0', 26), 'period' => 'month', 'minutes' => 60]], 'quotas'],
    'no hours' => [fn (): array => [rqQuota(test()->senior, 0)], 'quotas.0.minutes'],
    'another period' => [fn (): array => [rqQuota(test()->senior, 1, 'week')], 'quotas.0.period'],
]);

it('keeps a role that is no longer offered, and offers it to no other contract', function () {
    rqSet([rqQuota($this->senior, 40)]);
    $this->senior->forceFill(['retired_at' => now()])->save();
    rqSet([rqQuota($this->senior, 30)]);
    expect(ContractRoleQuota::query()->sole()->quota_minutes)->toBe(1800);
    rqSet([]);
    expect(ContractRoleQuota::query()->count())->toBe(0)
        ->and(fn () => rqSet([rqQuota($this->senior, 30)]))->toThrow(ValidationException::class);
});

it('does not delete a role with hours in a contract, and says where', function () {
    app()->setLocale('en');
    rqSet([rqQuota($this->senior, 40)]);
    expect(fn () => app(WorkRoles::class)->delete($this->senior->id, $this->controller))->toThrow(ValidationException::class, 'hours in 1 contract');
    rqSet([]);
    app(WorkRoles::class)->delete($this->senior->id, $this->controller);
    expect(JobRole::query()->whereKey($this->senior->id)->exists())->toBeFalse();
});

it('writes the change down once and shows it in the history of the project', function () {
    rqSet([rqQuota($this->senior, 40)]);
    rqSet([rqQuota($this->senior, 40)]);
    $entry = AuditEntry::query()->where('action', 'projects.contract.updated')->sole();
    expect($entry->contextData())->toMatchArray(['fields' => ['role_quotas'], 'before' => []]);
    $this->actingAs($this->controller)->get("/projects/{$this->project->id}/history")->assertOk()->assertSee('role_quotas');
});

it('reads and sets the hours over the API', function () {
    rqHolds($this->senior);
    $admin = rqUser('admin');
    $secret = fn (array $scopes): string => app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
    [$read, $write] = [$secret(['projects:read']), $secret(['projects:read', 'projects:write'])];
    app('auth')->forgetGuards();
    $url = "/api/v1{$this->url}";
    $this->withToken($read)->getJson($url)->assertOk()->assertExactJson(['quotas' => [], 'not_running' => null]);
    $this->withToken($read)->putJson($url, ['quotas' => []])->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($write)->putJson($url, ['quotas' => [rqQuota($this->senior, 40, 'term')]])->assertOk()
        ->assertJsonPath('quotas.0', ['job_role_id' => $this->senior->id, 'role' => 'Senior Project Lead', 'period' => 'term', 'from' => null, 'to' => null, 'minutes' => 2400, 'used_minutes' => 0, 'waiting_minutes' => null, 'left_minutes' => 2400, 'part' => false]);
    $this->putJson($url, [])->assertUnprocessable();
    app(TenantContext::class)->set($this->tenant);
    app(TenantModules::class)->disable('rates');
    app()->forgetScopedInstances();
    // Those of the whole contract stay (S-1908).
    $this->getJson($url)->assertOk()->assertExactJson(['quotas' => [], 'not_running' => null]);
});

it('shows the hours only to who may see the budget', function () {
    rqSet([rqQuota($this->senior, 40)]);
    $this->actingAs($this->employee)->put($this->url, ['quotas' => []])->assertForbidden();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['projects.budget.view']);
    app()->forgetScopedInstances();
    $this->actingAs($this->controller->fresh())->put($this->url, ['quotas' => []])->assertForbidden();
    expect($this->get("/projects/{$this->project->id}")->assertOk()->inertiaProps('project.contracts.0'))->not->toHaveKey('quotas');
    app(TenantContext::class)->set($this->tenant);
    expect(ContractRoleQuota::query()->count())->toBe(1);
});

it('keeps what was told for a month that is over when the hours change', function () {
    rqHolds($this->senior);
    $this->travelTo('2026-10-30 09:00:00');
    rqSet([rqQuota($this->senior, 10)]);
    $entry = rqApproved('2026-10-29', 600);
    expect(rqTold($this->lead))->toBe(['Senior Project Lead 100 2026-10-01']);
    $this->travelTo('2026-11-20 09:00:00');
    rqSet([rqQuota($this->senior, 8)]);
    app(Timesheets::class)->correct($this->controller, $entry, 540, 'Too much');
    expect(rqTold($this->lead))->toHaveCount(1);
});

it('warns when the first job of a person brings their earlier time into the hours of a role', function () {
    rqSet([rqQuota($this->senior, 10)]);
    rqApproved('2026-11-03', 570);
    expect(rqTold($this->lead))->toBe([])->and(rqUsed()['Senior Project Lead month'])->toBe([0, 600]);
    rqHolds($this->senior);
    event(new BookingRoleGiven($this->employee->id, $this->project->id));
    expect(rqUsed()['Senior Project Lead month'])->toBe([570, 30])->and(rqTold($this->lead))->toHaveCount(1);
});

it('counts at the contract the time was booked on, as the budget of hours does', function () {
    rqHolds($this->senior);
    rqSet([rqQuota($this->senior, 10)]);
    rqApproved('2026-11-03', 120);
    $other = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 0, 'minimum_minutes' => 0]);
    $this->package->update(['contract_id' => $other->id]);
    expect(rqUsed()['Senior Project Lead month'])->toBe([120, 480]);
});

it('tells each period of one approval once, also across a quarter', function () {
    $this->travelTo('2026-10-02 09:00:00');
    rqHolds($this->senior);
    rqSet([rqQuota($this->senior, 1), rqQuota($this->senior, 1, 'quarter')]);
    $entries = [];
    foreach (['2026-09-30', '2026-10-01'] as $day) {
        $entries[] = app(Timesheets::class)->book($this->employee, $this->package->id, $day, 60, 'Work')->id;
    }
    app(Timesheets::class)->submitWeek($this->employee, '2026-10-01');
    app(Timesheets::class)->approve($this->controller, $entries);
    expect(rqTold($this->lead))->toEqualCanonicalizing(['Senior Project Lead 100 2026-09-01', 'Senior Project Lead 100 2026-10-01', 'Senior Project Lead 100 2026-07-01', 'Senior Project Lead 100 2026-10-01']);
});

/* S-1908: hours for each month or quarter of a whole contract. */

/** @return array{int, int, int} used, waiting and left of the whole contract, as the page of the project says them */
function rqWhole(int $row = 0): array
{
    $q = array_values(array_filter(app(RoleQuotas::class)->of([test()->contract->refresh()])[test()->contract->id], fn (array $q): bool => $q['job_role_id'] === null))[$row];

    return [$q['used_minutes'], $q['waiting_minutes'], $q['left_minutes']];
}

it('counts the hours of a whole contract from the same time as those of its roles, also while job roles are off', function () {
    rqHolds($this->senior, $this->junior);
    $this->actingAs($this->controller)->put($this->url, ['quotas' => [['job_role_id' => null, 'period' => 'month', 'minutes' => 600], ['job_role_id' => null, 'period' => 'quarter', 'minutes' => 1800], rqQuota($this->senior, 5)]])->assertSessionHasNoErrors();
    // Before rounding: the contract rounds to a quarter of an hour, with an hour at least.
    rqApproved('2026-11-03', 470, $this->senior);
    rqApproved('2026-11-04', 10, $this->junior);
    rqApproved('2026-10-30', 60, $this->junior);
    // Drafts of the month wait, one of October does not count for November.
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-11-30', 90, 'Not approved', jobRoleId: $this->senior->id);
    app(Timesheets::class)->book($this->employee, $this->package->id, '2026-10-28', 30, 'Not approved', jobRoleId: $this->senior->id);
    expect(rqWhole())->toBe([480, 90, 120])->and(rqWhole(1))->toBe([540, 120, 1260])
        ->and(rqUsed()['Senior Project Lead month'])->toBe([470, -170])
        ->and(array_sum(array_map(fn (array $c): int => $c['minutes'], array_merge(...array_values(array_column(app(ApprovedMinutes::class)->byWorkPackage($this->project->id), 'contracts'))))))->toBe(540);

    app(TenantModules::class)->disable('rates');
    app()->forgetScopedInstances();
    expect(rqWhole())->toBe([480, 90, 120]);
    // Saving what is seen now leaves the hours of roles as they are.
    rqSet([['job_role_id' => null, 'period' => 'month', 'minutes' => 660]]);
    expect(ContractRoleQuota::query()->orderBy('quota_minutes')->pluck('quota_minutes')->all())->toBe([300, 660]);
});

it('begins anew at midnight in the time of the company, and a later correction counts for the month of its entry', function () {
    rqSet([['job_role_id' => null, 'period' => 'month', 'minutes' => 600]]);
    $entry = rqApproved('2026-11-20', 480);
    // 23:59 in Berlin on 30 November, then midnight.
    $this->travelTo('2026-11-30 22:59:00');
    expect(rqWhole())->toBe([480, 0, 120]);
    $this->travelTo('2026-11-30 23:00:00');
    expect(rqWhole())->toBe([0, 0, 600]);
    app(Timesheets::class)->correct($this->controller, $entry, 450, 'Too much');
    expect(rqWhole())->toBe([0, 0, 600]);
    $this->travelTo('2026-11-30 22:59:00');
    expect(rqWhole())->toBe([450, 0, 150]);
});

it('warns once for each month and tells rules once, and stops nobody', function () {
    Event::fake([Happened::class]);
    $raised = fn (): array => Event::dispatched(Happened::class, fn (Happened $h): bool => $h->trigger === 'projects.quota')->map(fn (array $e): array => $e[0]->facts['reached'])->values()->all();
    rqSet([['job_role_id' => null, 'period' => 'month', 'minutes' => 600]]);
    rqApproved('2026-11-02', 480);
    rqApproved('2026-11-03', 60);
    rqApproved('2026-11-04', 10);
    expect(rqTold($this->lead))->toBe(['budget 70 2026-11-01', 'budget 90 2026-11-01'])->and($raised())->toBe([['70'], ['90']]);
    rqApproved('2026-11-05', 120);
    expect(rqTold($this->lead))->toHaveCount(3)->and($raised())->toBe([['70'], ['90'], ['100']])->and(rqWhole())->toBe([670, 0, -70]);
    $this->travelTo('2026-12-02 09:00:00');
    rqApproved('2026-12-01', 450);
    expect(rqTold($this->lead)[3])->toBe('budget 70 2026-12-01')->and($raised())->toHaveCount(4);
});

it('takes one number of hours for each month, and none for the whole term, which is the budget', function () {
    $whole = fn (string $period): array => ['job_role_id' => null, 'period' => $period, 'minutes' => 600];
    $this->actingAs($this->controller)->put($this->url, ['quotas' => [$whole('month'), $whole('month')]])->assertSessionHasErrors('quotas');
    $this->put($this->url, ['quotas' => [$whole('term')]])->assertSessionHasErrors('quotas');
    expect(ContractRoleQuota::query()->count())->toBe(0);
});
