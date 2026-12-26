<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\AppNotification;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\CompanyBasics;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Definition;
use Modules\Crm\Domain\Companies;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\Expenses;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1826: a budget of money for a contract, and warnings of its own for hours and money.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    app(TenantModules::class)->enable('expenses');
    app()->forgetScopedInstances();
    $this->controller = mbUser('controller');
    $this->employee = mbUser('employee');
    $this->lead = mbUser('project_lead');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ([[$this->employee, 'project_member'], [$this->lead, 'project_lead']] as [$user, $role]) {
        ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    }
    $this->contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $this->contract->id], null);
    $this->rates = fn (string $rate, string $currency = 'EUR') => app(Rates::class)->add('tenant', null, $rate, $currency, '2026-01-01', $this->controller);
    $this->url = "/projects/{$this->project->id}/contracts/{$this->contract->id}";
});

function mbUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function mbApproved(string $date, int $minutes): TimeEntry
{
    $entry = app(Timesheets::class)->book(test()->employee, test()->package->id, $date, $minutes, 'Analysis') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);

    return $entry->refresh();
}

/** @param array<string, mixed> $values */
function mbExpense(array $values = []): Expense
{
    $expense = Expense::query()->create(['user_id' => test()->employee->id, 'project_id' => test()->project->id, 'type' => 'other', 'spent_on' => '2026-11-03', 'description' => 'Licence', 'amount_minor' => 11900, 'tax_minor' => 1900, 'currency' => 'EUR', 'rebillable' => true, 'status' => 'submitted', 'submitted_at' => now(), ...$values]);
    app(Expenses::class)->approve(test()->controller, [$expense->id]);

    return $expense->refresh();
}

/** @param array<string, mixed> $changes */
function mbInput(array $changes = []): array
{
    return array_replace(['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0], $changes);
}

/** @return array<string, mixed> */
function mbContract(User $user): array
{
    return test()->actingAs($user->fresh())->get('/projects/'.test()->project->id)->assertOk()->inertiaProps('project.contracts.0');
}

/** @return list<string> */
function mbTold(User $user): array
{
    return AppNotification::query()->where('user_id', $user->id)->where('type', 'projects.budget')->orderBy('id')->get()
        ->map(fn (AppNotification $n): string => $n->data['message'].' '.($n->data['args']['percent'] ?? ''))->all();
}

it('shows how much of the money of a contract is used and left', function () {
    ($this->rates)('100');
    $this->actingAs($this->controller)->put($this->url, mbInput(['budget_minor' => 1_200_000]))->assertSessionHasNoErrors()->assertRedirect();
    mbApproved('2026-11-03', 90);
    mbExpense();
    // Not billed to the customer, and not approved: neither counts.
    mbExpense(['rebillable' => false]);
    Expense::query()->create(['user_id' => $this->employee->id, 'project_id' => $this->project->id, 'type' => 'other', 'spent_on' => '2026-11-03', 'description' => 'Later', 'amount_minor' => 5000, 'tax_minor' => 0, 'currency' => 'EUR', 'rebillable' => true, 'status' => 'draft']);

    // 1.5 h at 100.00, and the receipt as it goes on the invoice: without the tax the company gets back.
    $totals = mbContract($this->controller)['totals'];
    expect($totals)->toMatchArray(['budget_minor' => 1_200_000, 'expenses_minor' => 10_000, 'used_minor' => 25_000, 'left_minor' => 1_175_000, 'expenses_not_counted' => 0, 'without_sales' => 0]);
});

it('names what it cannot count and never guesses', function () {
    $this->contract->update(['budget_minor' => 100_000]);
    // No rate: an entry without a value.
    mbApproved('2026-11-03', 60);
    ($this->rates)('200', 'USD');
    mbApproved('2026-11-10', 60);
    mbExpense(['currency' => 'USD']);
    expect(mbContract($this->controller)['totals'])->toMatchArray(['used_minor' => 0, 'left_minor' => 100_000, 'without_sales' => 2, 'expenses_not_counted' => 1]);

    // An expense belongs to the project: with a second contract nobody knows whose it is.
    mbExpense();
    expect(mbContract($this->controller)['totals'])->toMatchArray(['used_minor' => 10_000, 'expenses_not_counted' => 1]);
    Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-2', 'contract_type' => 'retainer', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    expect(mbContract($this->controller)['totals'])->toMatchArray(['used_minor' => 0, 'expenses_minor' => 0, 'expenses_not_counted' => 2]);
});

it('warns once about money, only the people who may see it', function () {
    ($this->rates)('100');
    $this->contract->update(['budget_minor' => 100_000]);
    $seer = mbUser('employee');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $seer->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    $role = Role::query()->create(['key' => 'values', 'name' => 'Values', 'is_system' => false])->refresh();
    app(RoleManager::class)->grant($role, ['projects.view', 'projects.budget.view', 'rates.view_sales']);
    app(RoleManager::class)->assign($seer, $role);
    app()->forgetScopedInstances();

    mbApproved('2026-11-03', 419);
    expect(mbTold($this->controller))->toBe([]);
    mbApproved('2026-11-04', 1);
    expect(mbTold($this->controller))->toBe(['projects:notice.budget_money 70'])->and(mbTold($seer))->toBe(['projects:notice.budget_money 70'])
        // The lead sees hours, not values.
        ->and(mbTold($this->lead))->toBe([])->and(mbTold($this->employee))->toBe([]);
    mbApproved('2026-11-05', 1);
    expect(mbTold($this->controller))->toHaveCount(1);
    // Expenses use it up as well: 701.67 and 199.00 are 90 percent.
    mbExpense(['amount_minor' => 19_900, 'tax_minor' => 0]);
    expect(mbTold($this->controller))->toBe(['projects:notice.budget_money 70', 'projects:notice.budget_money 90']);
});

it('warns when time gets its value later', function () {
    $this->contract->update(['budget_minor' => 10_000]);
    $entry = mbApproved('2026-11-03', 60);
    expect(mbTold($this->controller))->toBe([]);
    ($this->rates)('100');
    app(TimeValues::class)->valueMissing([['id' => $entry->id, 'user_id' => $entry->user_id, 'work_package_id' => $entry->work_package_id, 'project_id' => $entry->project_id, 'date' => '2026-11-03', 'billable_minutes' => 60, 'minutes' => 60, 'corrects' => null, 'contract_id' => $entry->contract_id]], $this->controller);
    expect(mbTold($this->controller))->toBe(['projects:notice.budget_money 100']);
});

it('counts hours and money each for itself, with warnings of the contract', function () {
    ($this->rates)('100');
    $this->actingAs($this->controller)->put($this->url, mbInput(['budget_minutes' => 600, 'budget_minor' => 200_000, 'budget_warnings' => [80, 50]]))->assertSessionHasNoErrors()->assertRedirect();
    expect($this->contract->refresh()->budget_warnings)->toBe([50, 80]);
    mbApproved('2026-11-03', 300);
    // 5 h of 10 h, and 500.00 of 2,000.00.
    expect(mbTold($this->controller))->toBe(['projects:notice.budget 50'])->and(mbTold($this->lead))->toBe(['projects:notice.budget 50']);
    mbApproved('2026-11-04', 600);
    expect(mbTold($this->controller))->toBe(['projects:notice.budget 50', 'projects:notice.budget 80', 'projects:notice.budget_money 50']);
});

it('does not send a warning again that was passed when they are changed', function () {
    $watch = fn (int $minutes) => app(BudgetWatch::class)->approved($this->contract->id, fn (): int => $minutes);
    $this->contract->update(['budget_minutes' => 1000]);
    $watch(750);
    $save = fn (?array $warnings) => $this->actingAs($this->controller)->put($this->url, mbInput(['budget_minutes' => 1000, 'budget_warnings' => $warnings]))->assertSessionHasNoErrors()->assertRedirect();
    $save([50, 80]);
    $watch(760);
    expect(mbTold($this->controller))->toBe(['projects:notice.budget 70']);
    $watch(800);
    expect(mbTold($this->controller))->toBe(['projects:notice.budget 70', 'projects:notice.budget 80']);
    // An empty list is no warning, none given are the usual three.
    $save([]);
    $watch(1000);
    expect(mbTold($this->controller))->toHaveCount(2)->and(mbContract($this->controller)['budget_warnings'])->toBe([]);
    $save(null);
    $watch(1000);
    expect(mbTold($this->controller))->toHaveCount(3)->and(mbContract($this->controller)['budget_warnings'])->toBe([70, 90, 100]);
});

it('takes up to five whole numbers from 1 to 200', function (mixed $warnings) {
    $this->actingAs($this->controller)->put($this->url, mbInput(['budget_warnings' => $warnings]))->assertSessionHasErrors('budget_warnings');
    expect($this->contract->refresh()->budget_warnings)->toBeNull();
})->with([[[0]], [[201]], [[50.5]], [['x']], [[10, 20, 30, 40, 50, 60]], [[50, 50]], ['70'], [['a' => 50]]]);

it('keeps the money from people who may not see values', function () {
    ($this->rates)('100');
    $this->contract->update(['budget_minutes' => 600, 'budget_minor' => 100_000]);
    // May manage contracts and see the budget of hours, but no values.
    $hours = mbUser('employee');
    $role = Role::query()->create(['key' => 'hours', 'name' => 'Hours', 'is_system' => false])->refresh();
    app(RoleManager::class)->grant($role, ['projects.view', 'projects.budget.view', 'projects.contracts.manage', 'core.api_tokens.manage']);
    app(RoleManager::class)->assign($hours, $role);
    app()->forgetScopedInstances();

    $shown = mbContract($hours);
    expect($shown)->toMatchArray(['budget_minutes' => 600])->not->toHaveKey('budget_minor')
        ->and($shown['totals'])->not->toHaveKeys(['budget_minor', 'used_minor', 'left_minor', 'expenses_minor', 'expenses_not_counted']);
    $this->put($this->url, mbInput(['budget_minutes' => 600, 'budget_minor' => 5]))->assertForbidden();
    $this->post("/projects/{$this->project->id}/contracts", mbInput(['number' => 'SOW-9', 'budget_minor' => 5]))->assertForbidden();
    $this->put($this->url, mbInput(['budget_minutes' => 660]))->assertSessionHasNoErrors()->assertRedirect();
    expect($this->contract->refresh()->budget_minor)->toBe(100_000);

    // The history names the field only to who may see it.
    $this->actingAs($this->controller)->put($this->url, mbInput(['budget_minutes' => 660, 'budget_minor' => 200_000, 'budget_warnings' => [50]]))->assertSessionHasNoErrors();
    $fields = fn (User $user): array => $this->actingAs($user->fresh())->get("/projects/{$this->project->id}/history")->assertOk()->inertiaProps('history.data.0.fields');
    expect($fields($this->controller))->toBe(['budget_minor', 'budget_warnings'])->and($fields($hours))->toBe([null, 'budget_warnings']);
});

it('holds the currency of the project while a contract has a budget of money', function () {
    $this->contract->update(['budget_minor' => 100_000]);
    $this->actingAs($this->controller)->put("/projects/{$this->project->id}", ['name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM'])->assertSessionHasErrors('currency');
});

it('adds and changes contracts over the API as the page does', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->sole(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $base = "/api/v1/projects/{$this->project->id}/contracts";
    Sanctum::actingAs($this->controller->fresh(), ['projects:read']);
    $this->postJson($base, mbInput(['number' => 'SOW-2']))->assertForbidden();
    // Values need the scope for rates as well, to be set and to be read.
    Sanctum::actingAs($this->controller->fresh(), ['projects:read', 'projects:write']);
    $this->postJson($base, mbInput(['number' => 'SOW-2', 'budget_minor' => 100]))->assertForbidden();
    $id = $this->postJson($base, mbInput(['number' => 'SOW-2', 'budget_minutes' => 600, 'budget_warnings' => [50]]))->assertCreated()->json('id');
    $this->postJson($base, mbInput(['number' => 'SOW-2']))->assertUnprocessable()->assertJsonValidationErrors('number');

    Sanctum::actingAs($this->controller->fresh(), ['projects:read', 'projects:write', 'rates:read']);
    $this->putJson("{$base}/{$id}", mbInput(['number' => 'SOW-2', 'budget_minor' => 50_000]))->assertOk()->assertJsonPath('id', $id);
    expect(Contract::query()->findOrFail($id)->only(['budget_minutes', 'budget_minor', 'budget_warnings']))->toBe(['budget_minutes' => 600, 'budget_minor' => 50_000, 'budget_warnings' => [50]]);
    $this->getJson("/api/v1/projects/{$this->project->id}")->assertOk()->assertJsonPath('contracts.1.totals.left_minor', 50_000)->assertJsonPath('contracts.1.budget_warnings', [50]);

    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->sole(), ['core.api_tokens.manage'], mbUser('admin'));
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->employee->fresh(), ['projects:read', 'projects:write', 'rates:read']);
    $this->putJson("{$base}/{$id}", mbInput(['number' => 'SOW-2']))->assertForbidden();
});

it('tells rules at 70, 90 and 100 percent whatever the contract warns at', function () {
    ($this->rates)('100');
    $told = [];
    Event::listen(function (Happened $event) use (&$told): void {
        if (str_starts_with($event->trigger, 'projects.budget')) {
            $told[] = [$event->trigger, $event->facts['reached']];
        }
    });
    $this->contract->update(['budget_minor' => 100_000, 'budget_minutes' => 600, 'budget_warnings' => []]);
    mbApproved('2026-11-03', 540);
    expect(mbTold($this->controller))->toBe([])->and($told)->toEqualCanonicalizing([['projects.budget', ['70', '90']], ['projects.budget_money', ['70', '90']]]);
    $told = [];
    mbApproved('2026-11-04', 1);
    expect($told)->toBe([]);
});

it('warns at once when a budget is entered that is used up already', function () {
    ($this->rates)('100');
    mbApproved('2026-11-03', 420);
    $this->actingAs($this->controller)->put($this->url, mbInput(['budget_minor' => 100_000]))->assertSessionHasNoErrors()->assertRedirect();
    expect(mbTold($this->controller))->toBe(['projects:notice.budget_money 70']);
    // Hours as well: seven of eight.
    $this->put($this->url, mbInput(['budget_minor' => 100_000, 'budget_minutes' => 480]))->assertSessionHasNoErrors()->assertRedirect();
    expect(mbTold($this->controller))->toContain('projects:notice.budget 70')->toHaveCount(2);
});

it('keeps the currency of the company while a contract has a budget of money', function () {
    $this->project->update(['budget_minor' => null]);
    expect(app(CompanyBasics::class)->locked()['currency'])->toBeNull();
    $this->contract->update(['budget_minor' => 1]);
    expect(app(CompanyBasics::class)->locked()['currency'])->not->toBeNull();
});

it('offers a rule about money only to who may see the budget and the values', function () {
    app(TenantModules::class)->enable('automation');
    $role = Role::query()->create(['key' => 'values', 'name' => 'Values', 'is_system' => false])->refresh();
    app(RoleManager::class)->grant($role, ['rates.view_sales', 'automation.manage']);
    $user = mbUser('employee');
    app(RoleManager::class)->assign($user, $role);
    $keys = function () use ($user): array {
        app(Permissions::class)->flush();
        app()->forgetScopedInstances();

        return array_column(app(Definition::class)->triggers($user->fresh(), null), 'key');
    };
    expect($keys())->not->toContain('projects.budget_money');
    app(RoleManager::class)->grant($role, ['projects.budget.view']);
    expect($keys())->toContain('projects.budget_money')->toContain('projects.budget');
});
