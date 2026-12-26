<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\SavedViews\MovingMonth;
use App\SavedViews\SavedView;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\ServiceReports\Domain\ServiceReport;

// S-1852: expenses, service reports and the team calendar under a name, also of "last month".

beforeEach(function () {
    $this->travelTo('2026-07-08 09:00:00');
    foreach (['expenses', 'service_reports', 'absences'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = slUser('admin', 'Amra Demo');
    $this->emir = slUser('employee', 'Emir Demo');
    $this->lejla = slUser('employee', 'Lejla Demo');
    $this->one = slProject('P-00001', 'Alpha');
    $this->two = slProject('P-00002', 'Beta', slCompany('C-00002', 'Second'));
    $this->actingAs($this->admin);
});

function slUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function slCompany(string $number = 'C-00001', string $name = 'First'): Company
{
    return Company::query()->firstOrCreate(['number' => $number], ['name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function slProject(string $number, string $name, ?Company $company = null): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => ($company ?? slCompany())->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

function slExpense(User $who, Project $project, string $day, string $text, string $status = 'submitted'): Expense
{
    return Expense::query()->create(['user_id' => $who->id, 'project_id' => $project->id, 'type' => 'hotel', 'spent_on' => $day, 'description' => $text, 'amount_minor' => 10000, 'tax_minor' => 0, 'currency' => 'EUR', 'rebillable' => false, 'status' => $status, 'submitted_at' => now(), 'approved_at' => $status === 'approved' ? now() : null]);
}

/** @param array<string, mixed> $more */
function slReport(string $number, ?Project $project, string $from, string $to, array $more = []): ServiceReport
{
    return ServiceReport::query()->create(['number' => $number, 'version' => 1, 'project_id' => $project?->id, 'scope' => 'project', 'period_from' => $from, 'period_to' => $to, 'locale' => 'en', 'with_amounts' => false, 'snapshot' => '{}', 'content_hash' => str_repeat('a', 64), 'created_by' => test()->admin->id, ...$more]);
}

/** @param array<string, string> $address */
function slSave(string $list, array $address, string $name = 'Monday'): SavedView
{
    test()->post('/views', ['list' => $list, 'name' => $name, 'address' => $address, 'shared' => true])->assertSessionHasNoErrors()->assertRedirect();

    return SavedView::query()->where('name', $name)->sole();
}

/** @return list<string> */
function slTexts(string $path, string $list): array
{
    return array_column(test()->get($path)->assertOk()->inertiaProps($list), 'description');
}

it('says which month is meant, also over a new year', function (mixed $value, string $today, ?string $month) {
    expect(MovingMonth::of($value, $today))->toBe($month);
})->with([
    ['last', '2026-01-31', '2025-12'], ['last', '2026-03-31', '2026-02'], ['this', '2026-03-31', '2026-03'], ['2026-06', '2026-01-01', '2026-06'],
    ['2026-13', '2026-01-01', null], [['last'], '2026-01-01', null], [null, '2026-01-01', null], ["last\n", '2026-01-01', null],
]);

it('narrows expenses by person, project and month, and brings them back under a name', function () {
    slExpense($this->emir, $this->one, '2026-06-03', 'June one');
    slExpense($this->emir, $this->two, '2026-06-04', 'June two');
    slExpense($this->emir, $this->one, '2026-07-02', 'July');
    slExpense($this->lejla, $this->one, '2026-06-05', 'Of Lejla');
    slExpense($this->emir, $this->one, '2026-06-06', 'Approved June', 'approved');
    slExpense($this->lejla, $this->one, '2026-07-01', 'Approved July', 'approved');

    // Without a choice as before: everything that waits, and what was approved of this month.
    expect(slTexts('/expenses/approvals', 'waiting'))->toHaveCount(4)->and(slTexts('/expenses/approvals', 'decided'))->toBe(['Approved July']);
    // The month stands for the approved ones; the waiting ones stay in sight.
    $of = "user_id={$this->emir->id}&project_id={$this->one->id}";
    expect(slTexts("/expenses/approvals?{$of}&month=last", 'waiting'))->toBe(['June one', 'July'])->and(slTexts("/expenses/approvals?{$of}&month=last", 'decided'))->toBe(['Approved June']);

    $view = slSave('expenses', $address = ['state' => 'waiting', 'user_id' => $this->emir->id, 'project_id' => $this->one->id, 'month' => 'last']);
    $target = (string) $this->get("/views/{$view->id}")->assertRedirect()->headers->get('Location');
    $page = $this->get($target)->assertOk();
    expect($page->inertiaProps('address'))->toEqual($address)->and(array_column($page->inertiaProps('waiting'), 'description'))->toBe(['June one'])->and($page->inertiaProps('decided'))->toBe([])
        ->and($page->inertiaProps('saved.opened'))->toBe($view->id)->and(array_column($page->inertiaProps('choices.people'), 'text'))->toBe(['Emir Demo', 'Lejla Demo'])->and(array_column($page->inertiaProps('choices.projects'), 'text'))->toBe(['Alpha', 'Beta']);

    // Next month it is July that is last month, and the number on the dashboard moves with it.
    $this->put("/views/{$view->id}/tile", ['tile' => true])->assertSessionHasNoErrors();
    slExpense($this->emir, $this->one, '2026-07-05', 'July again');
    $this->travelTo('2026-08-03 09:00:00');
    $this->flushSession();
    $this->actingAs($this->admin);
    expect(slTexts($target, 'waiting'))->toBe(['July', 'July again']);
    $cards = collect($this->get('/dashboard')->assertOk()->inertiaProps('cards') ?? [])->where('name', 'Monday');
    expect($cards->pluck('value')->all())->toBe(['2']);
});

it('leaves out of an address of expenses what the person may not see, and closes the list to who decides nothing', function () {
    slExpense($this->emir, $this->one, '2026-06-03', 'June');
    slExpense($this->emir, $this->two, '2026-06-03', 'Secret');
    $view = slSave('expenses', ['project_id' => $this->two->id, 'payment' => 'open'], 'Shared');
    // A lead of Alpha sees neither the project Beta nor its people by a view somebody shared.
    $lead = slUser('employee', 'Lead Demo');
    ProjectMember::query()->create(['project_id' => $this->one->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->sole()->id]);
    app(RoleManager::class)->refreshUserType($lead);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $this->actingAs($lead->fresh());
    $page = $this->followingRedirects()->get("/views/{$view->id}")->assertOk();
    expect($page->inertiaProps('address'))->toEqual(['payment' => 'open'])->and(array_column($page->inertiaProps('choices.projects'), 'text'))->toBe(['Alpha'])->and(array_column($page->inertiaProps('waiting'), 'description'))->toBe(['June']);

    app()->forgetScopedInstances();
    $this->actingAs($this->lejla);
    $this->get("/views/{$view->id}")->assertNotFound();
});

it('exports and lists over the API what the filters show', function () {
    slExpense($this->emir, $this->one, '2026-06-06', 'Mine', 'approved');
    slExpense($this->lejla, $this->one, '2026-06-07', 'Other', 'approved');
    slExpense($this->lejla, $this->one, '2026-06-08', 'Waits');
    $csv = $this->get("/expenses/approvals/export?month=2026-06&user_id={$this->emir->id}")->assertOk()->getContent();
    expect($csv)->toContain('Mine')->not->toContain('Other')
        ->and(AuditEntry::query()->where('action', 'expenses.exported')->sole()->contextData())->toMatchArray(['count' => 1, 'user_id' => $this->emir->id]);

    $token = app(ApiTokens::class)->create($this->admin, 't', ['expenses:read', 'service_reports:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token);
    $names = fn (string $path): array => array_column($this->getJson("/api/v1/expenses/{$path}")->assertOk()->json('data'), 'description');
    expect($names("approved?month=last&user_id={$this->lejla->id}"))->toBe(['Other'])->and($names('approvals?month=this'))->toBe([])->and($names('approvals?month=last'))->toBe(['Waits'])->and($names("approvals?user_id={$this->emir->id}"))->toBe([]);
    $this->getJson('/api/v1/expenses/approvals?user_id=nobody')->assertUnprocessable();
});

it('narrows service reports by customer, project, state and month', function () {
    $second = $this->two->company_id;
    slReport('SR-1', $this->one, '2026-06-01', '2026-06-30');
    slReport('SR-2', $this->one, '2026-05-01', '2026-05-31', ['approved_at' => now()]);
    slReport('SR-3', $this->two, '2026-04-01', '2026-06-30', ['approved_at' => now(), 'outdated_at' => now()]);
    slReport('SR-4', null, '2026-07-01', '2026-07-31', ['scope' => 'company', 'scope_id' => $second, 'project_ids' => [$this->two->id]]);
    $numbers = function (string $query): array {
        $found = array_column($this->get("/service-reports?{$query}")->assertOk()->inertiaProps('reports'), 'number');
        sort($found);

        return $found;
    };
    expect($numbers(''))->toHaveCount(4)->and($numbers('status=draft'))->toBe(['SR-1', 'SR-4'])->and($numbers('status=approved'))->toBe(['SR-2'])->and($numbers('status=outdated'))->toBe(['SR-3'])
        ->and($numbers("company_id={$second}"))->toBe(['SR-3', 'SR-4'])->and($numbers("project_id={$this->two->id}"))->toBe(['SR-3', 'SR-4'])
        // One of a quarter belongs to each of its months.
        ->and($numbers('month=last'))->toBe(['SR-1', 'SR-3'])->and($numbers('month=2026-04'))->toBe(['SR-3'])->and($numbers('month=this'))->toBe(['SR-4'])->and($numbers('month=2026-08'))->toBe([]);

    $view = slSave('service_reports', ['status' => 'draft', 'month' => 'last']);
    $page = $this->followingRedirects()->get("/views/{$view->id}")->assertOk();
    expect($page->inertiaProps('filters'))->toEqual(['status' => 'draft', 'month' => 'last'])->and(array_column($page->inertiaProps('reports'), 'number'))->toBe(['SR-1'])
        ->and(array_column($page->inertiaProps('choices.companies'), 'text'))->toBe(['First', 'Second'])->and(array_column($page->inertiaProps('choices.projects'), 'text'))->toBe(['P-00001 Alpha', 'P-00002 Beta']);

    $token = app(ApiTokens::class)->create($this->admin, 't', ['service_reports:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token);
    expect(array_column($this->getJson("/api/v1/service-reports?status=draft&company_id={$second}")->assertOk()->json('data'), 'number'))->toBe(['SR-4']);
    $this->getJson('/api/v1/service-reports?month=soon')->assertUnprocessable();
});

it('keeps the team calendar with its project and view, but gives it no number', function () {
    ProjectMember::query()->create(['project_id' => $this->one->id, 'user_id' => $this->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->sole()->id]);
    $view = slSave('team_calendar', $address = ['view' => 'quarter', 'project_id' => $this->one->id, 'month' => 'last']);
    $page = $this->followingRedirects()->get("/views/{$view->id}")->assertOk();
    expect($page->inertiaProps('address'))->toEqual($address)->and($page->inertiaProps('month'))->toBe('2026-06')->and($page->inertiaProps('view'))->toBe('quarter')->and($page->inertiaProps('project'))->toBe($this->one->id)->and($page->inertiaProps('saved.tiles'))->toBeFalse();
    $this->put("/views/{$view->id}/tile", ['tile' => true])->assertSessionHasErrors('tile');
    // Somebody who may not choose the project opens the same view without it, not an error.
    app()->forgetScopedInstances();
    $this->actingAs($this->lejla);
    expect($this->followingRedirects()->get("/views/{$view->id}")->assertOk()->inertiaProps('address'))->toEqual(['view' => 'quarter', 'month' => 'last']);
});

it('counts on the dashboard what the list of expenses shows, also without a state (QA of 0.28, M1)', function () {
    slExpense($this->emir, $this->one, '2026-06-03', 'June');
    slExpense($this->emir, $this->one, '2026-07-02', 'July');
    slExpense($this->emir, $this->one, '2026-07-03', 'Approved July', 'approved');
    slExpense($this->emir, $this->two, '2026-07-03', 'Other');
    $value = function (array $address, string $name): string {
        $view = slSave('expenses', $address, $name);
        $this->put("/views/{$view->id}/tile", ['tile' => true])->assertSessionHasNoErrors();
        app()->forgetScopedInstances();

        return (string) collect($this->get('/dashboard')->assertOk()->inertiaProps('cards') ?? [])->where('name', $name)->value('value');
    };
    $page = $this->get("/expenses/approvals?project_id={$this->one->id}")->assertOk();
    expect($value(['project_id' => $this->one->id], 'All'))->toBe((string) (count($page->inertiaProps('waiting')) + count($page->inertiaProps('decided'))))->toBe('3');
    $page = $this->get("/expenses/approvals?project_id={$this->one->id}&payment=open")->assertOk();
    expect($value(['project_id' => $this->one->id, 'payment' => 'open'], 'Open'))->toBe((string) count($page->inertiaProps('decided')))->toBe('1');
});

it('refuses a month of expenses over the API that is none (QA of 0.28, L4)', function () {
    slExpense($this->emir, $this->one, '2026-06-03', 'June');
    $token = app(ApiTokens::class)->create($this->admin, 't', ['expenses:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token);
    $this->getJson('/api/v1/expenses/approvals?month=2026-6')->assertUnprocessable()->assertJsonValidationErrors('month');
    $this->getJson('/api/v1/expenses/approvals?month=2026-06')->assertOk()->assertJsonCount(1, 'data');
});
