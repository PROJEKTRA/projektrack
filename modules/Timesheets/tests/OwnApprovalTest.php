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
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Domain\TimeEntry;

/*
 * S-1822: a company of one person approves its own time and expenses, and only while it is one.
 */

beforeEach(function () {
    foreach (['timesheets', 'expenses'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2026-11-05 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Alone', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR', 'budget_minutes' => 6000]);
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 15, 'minimum_minutes' => 30]);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true], null);
    $this->package->update(['contract_id' => $contract->id]);
    $this->owner = ownPerson('admin', 'controller', 'employee');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
});

function ownPerson(string ...$roles): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    foreach ($roles as $role) {
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    }
    app()->forgetScopedInstances();

    return $user->fresh() ?? $user;
}

function ownSwitch(bool $on = true): void
{
    app(Settings::class)->save('core', ['own_approval' => $on], test()->owner, only: true);
    app()->forgetScopedInstances();
}

function ownHandIn(int $minutes = 22, string $date = '2026-11-03'): TimeEntry
{
    test()->actingAs(test()->owner)->putJson('/timesheets/cells', ['work_package_id' => test()->package->id, 'date' => $date, 'minutes' => $minutes, 'description' => null])->assertOk();
    test()->post('/timesheets/submit', ['date' => $date])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();

    return TimeEntry::query()->whereDate('work_date', $date)->whereNull('corrects_id')->sole();
}

function ownExpense(): Expense
{
    test()->actingAs(test()->owner)->post('/expenses', ['project_id' => test()->project->id, 'type' => 'hotel', 'spent_on' => '2026-11-03', 'description' => 'Two nights', 'amount' => '120.00', 'rebillable' => true])->assertSessionHasNoErrors()->assertRedirect();
    $expense = Expense::query()->orderByDesc('id')->firstOrFail();
    test()->post('/expenses/submit', ['ids' => [$expense->id]])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();

    return $expense->refresh();
}

it('leaves the own time waiting while nobody switched it on, and shows the way', function () {
    expect(ownHandIn()->status)->toBe('submitted')->and(ownExpense()->status)->toBe('submitted');
    $this->get('/timesheets')->assertInertia(fn (AssertableInertia $page) => $page->component('Timesheets::Week', false)->where('ownApproval', '/admin/settings#settings-core'));
    $this->get('/timesheets/approvals')->assertInertia(fn (AssertableInertia $page) => $page->component('Timesheets::Approvals', false)->has('entries', 0));
});

it('approves the own time when it is handed in, by the same rules, and says so in the audit log', function () {
    ownSwitch();
    $entry = ownHandIn(22);

    expect($entry->status)->toBe('approved')->and($entry->approved_by)->toBe($this->owner->id)
        // Rounding and minimum as at any approval.
        ->and([$entry->billable_minutes, $entry->rounding_minutes, $entry->minimum_minutes])->toBe([30, 15, 30])
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.approved')->sole()->contextData())->toMatchArray(['approved_without_second_person' => true])
        ->and(session('inertia.flash_data')['toast']['message'])->toBe('1 entry handed in and approved.')
        // What an invoice takes.
        ->and(app(ApprovedTime::class)->between($this->project->id, '2026-11-01', '2026-11-30'))->toHaveCount(1);
    $this->get('/timesheets')->assertInertia(fn (AssertableInertia $page) => $page->where('ownApproval', null));
});

it('decides on what was waiting before', function () {
    $entry = ownHandIn();
    ownSwitch();
    $this->post('/timesheets/approvals', ['ids' => [$entry->id], 'decision' => 'approve'])->assertSessionHasNoErrors()->assertRedirect();

    expect($entry->refresh()->status)->toBe('approved');
});

it('corrects the own approved time by a correction entry', function () {
    ownSwitch();
    $entry = ownHandIn(60);
    $this->get('/timesheets/periods')->assertInertia(fn (AssertableInertia $page) => $page->where('me', null));
    $this->post("/timesheets/entries/{$entry->id}/corrections", ['minutes' => 45, 'reason' => 'Typo'])->assertSessionHasNoErrors()->assertRedirect();

    expect(TimeEntry::query()->where('corrects_id', $entry->id)->sole()->duration_minutes)->toBe(-15)->and($entry->refresh()->duration_minutes)->toBe(60)
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.corrected')->sole()->contextData())->toMatchArray(['approved_without_second_person' => true]);
});

it('approves the own expenses and records that they were paid back', function () {
    ownSwitch();
    $expense = ownExpense();
    expect($expense->status)->toBe('approved')->and($expense->decided_by)->toBe($this->owner->id)
        ->and(AuditEntry::query()->where('action', 'expenses.approved')->sole()->contextData())->toMatchArray(['approved_without_second_person' => true]);

    $this->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-11-05'])->assertSessionHasNoErrors()->assertRedirect();
    expect($expense->payment()->exists())->toBeTrue();
});

it('needs the right to approve besides', function () {
    ownSwitch();
    foreach (['admin', 'controller'] as $key) {
        app(RoleManager::class)->revokePermissions(Role::query()->where('key', $key)->firstOrFail(), ['timesheets.approve', 'expenses.approve']);
    }
    app()->forgetScopedInstances();
    $this->owner = $this->owner->fresh();

    expect($this->owner->can('timesheets.approve'))->toBeFalse()->and(app(Settings::class)->get('core.own_approval'))->toBeTrue()
        ->and(ownHandIn()->status)->toBe('submitted')->and(ownExpense()->status)->toBe('submitted');
});

it('ends for good when another full user comes, and tells the person', function () {
    ownSwitch();
    $before = ownHandIn(60);
    $second = ownPerson('controller');

    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse()
        ->and(AppNotification::query()->where('user_id', $this->owner->id)->where('type', 'core.own_approval_ended')->count())->toBe(1)
        ->and(AppNotification::query()->where('user_id', $second->id)->where('type', 'core.own_approval_ended')->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'settings.changed')->orderByDesc('seq')->firstOrFail()->contextData())->toMatchArray(['changes' => ['own_approval' => ['from' => true, 'to' => false]]]);

    // What was approved stays, what comes now waits for the other person.
    expect(ownHandIn(30, '2026-11-04')->status)->toBe('submitted')->and($before->refresh()->status)->toBe('approved');
    $this->post("/timesheets/entries/{$before->id}/corrections", ['minutes' => 45, 'reason' => 'Typo'])->assertForbidden();

    // It does not come back by itself when the other person leaves.
    $second->forceFill(['deactivated_at' => now()])->save();
    app()->forgetScopedInstances();
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('ends when a full user comes back', function () {
    $second = ownPerson('controller');
    $second->forceFill(['deactivated_at' => now()->subMonth()])->save();
    ownSwitch();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$second->id}/reactivate")->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();

    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('does not mind guests and light users', function () {
    ownSwitch();
    ownPerson('employee');

    expect(app(Settings::class)->get('core.own_approval'))->toBeTrue()->and(ownHandIn()->status)->toBe('approved');
});

it('is refused while another person could approve, on the page and over the API', function () {
    ownPerson('controller');
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get('/admin/settings')->assertInertia(fn (AssertableInertia $page) => $page->component('admin/Settings')
        ->where('groups.0.fields', fn ($fields): bool => collect($fields)->firstWhere('name', 'own_approval')['blocked'] === 'Not possible now: another person in the company could approve.'));
    $this->put('/admin/settings/core', [...app(Settings::class)->values('core'), 'own_approval' => true])->assertSessionHasErrors('own_approval');

    $token = app(ApiTokens::class)->create($this->owner, 'Basics', ['core:admin'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->patchJson('/api/v1/company', ['own_approval' => true])->assertUnprocessable()->assertJsonValidationErrors('own_approval');
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('is switched over the API by the only person, and the rest of the basics stays', function () {
    $token = app(ApiTokens::class)->create($this->owner, 'Basics', ['core:admin'], 30)['secret'];
    $this->withToken($token)->patchJson('/api/v1/company', ['own_approval' => true])->assertOk()->assertJsonPath('values.own_approval', true)->assertJsonPath('values.country', app(TenantContext::class)->current()->country_code);
    $this->patchJson('/api/v1/company', ['own_approval' => false])->assertOk()->assertJsonPath('values.own_approval', false);
});

it('asks for a confirmation of its own when it is switched on', function () {
    $this->answersConfirmations = false;
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->put('/admin/settings/core', [...app(Settings::class)->values('core'), 'own_approval' => true]);

    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
    // Switching it off weakens nothing.
    ownSwitch();
    $this->put('/admin/settings/core', [...app(Settings::class)->values('core'), 'own_approval' => false])->assertSessionHasNoErrors();
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});
