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
use App\Models\Setting;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\OwnApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\Expenses;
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

it('ends for good when another person who could approve comes, and tells the person', function () {
    ownSwitch();
    $before = ownHandIn(60);
    $second = ownPerson('controller');

    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse()
        ->and(AppNotification::query()->where('user_id', $this->owner->id)->where('type', 'core.own_approval_ended')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'settings.changed')->orderByDesc('seq')->firstOrFail()->contextData())->toMatchArray(['changes' => ['own_approval' => ['from' => true, 'to' => false]]]);

    // What was approved stays, what comes now waits for the other person.
    expect(ownHandIn(30, '2026-11-04')->status)->toBe('submitted')->and($before->refresh()->status)->toBe('approved');
    $this->post("/timesheets/entries/{$before->id}/corrections", ['minutes' => 45, 'reason' => 'Typo'])->assertForbidden();

    // It does not come back by itself when the other person leaves.
    $second->forceFill(['deactivated_at' => now()])->save();
    app()->forgetScopedInstances();
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('ends when such a person comes back', function () {
    $second = ownPerson('controller');
    $second->forceFill(['deactivated_at' => now()->subMonth()])->save();
    ownSwitch();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$second->id}/reactivate")->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();

    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('does not mind people who cannot approve', function () {
    ownSwitch();
    ownPerson('employee');

    expect(app(Settings::class)->get('core.own_approval'))->toBeTrue()->and(ownHandIn()->status)->toBe('approved');
});

it('is refused while another person could approve', function () {
    ownPerson('controller');
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get('/admin/settings')->assertInertia(fn (AssertableInertia $page) => $page->component('admin/Settings')
        ->where('groups.0.fields', fn ($fields): bool => collect($fields)->firstWhere('name', 'own_approval')['blocked'] === 'Not possible now: another person in the company could approve.'));
    $this->put('/admin/settings/core', [...app(Settings::class)->values('core'), 'own_approval' => true])->assertSessionHasErrors('own_approval');

    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('is switched on by the person on the page only, and off over the API as well', function () {
    $token = app(ApiTokens::class)->create($this->owner, 'Basics', ['core:admin'], 30)['secret'];
    $this->withToken($token)->patchJson('/api/v1/company', ['own_approval' => true])->assertUnprocessable()->assertJsonValidationErrors('own_approval');
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
    ownSwitch();
    $this->patchJson('/api/v1/company', ['own_approval' => false])->assertOk()->assertJsonPath('values.own_approval', false)->assertJsonPath('values.country', app(TenantContext::class)->current()->country_code);
});

/** A role of the company's own, without a right that needs a full license. */
function ownRole(string ...$rights): Role
{
    $role = Role::query()->create(['key' => 'own-'.count($rights), 'name' => 'Own'])->refresh();
    app(RoleManager::class)->grant($role, $rights);

    return $role;
}

it('goes by who may approve, not by the kind of license', function () {
    // The accountant reads invoices with a full license and approves nothing: Amra is still the only one who can.
    app(TenantModules::class)->enable('invoices');
    ownSwitch();
    $accountant = ownPerson('tax_adviser');
    expect($accountant->user_type->value)->toBe('full')->and(app(Settings::class)->get('core.own_approval'))->toBeTrue()->and(ownHandIn()->status)->toBe('approved');

    // Somebody with a light license who gets the right to approve ends it.
    $light = ownPerson('employee');
    expect(app(Settings::class)->get('core.own_approval'))->toBeTrue();
    app(RoleManager::class)->assign($light, ownRole('timesheets.view', 'timesheets.approve'));
    app()->forgetScopedInstances();
    expect($light->fresh()->user_type->value)->toBe('light')->and(app(Settings::class)->get('core.own_approval'))->toBeFalse()
        ->and(ownHandIn(30, '2026-11-04')->status)->toBe('submitted')
        ->and(fn () => ownSwitch())->toThrow(ValidationException::class);
});

it('ends when a role that others hold gets the right to approve', function () {
    ownSwitch();
    $role = ownRole('expenses.view');
    app(RoleManager::class)->assign(ownPerson('employee'), $role);
    app(RoleManager::class)->grant($role, ['expenses.approve']);
    app()->forgetScopedInstances();
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('tells the right people when a role brings the right to somebody who is there already', function () {
    // Ceca is in the company longer than the setting; an employee has nothing to do with it.
    $ceca = ownPerson('employee');
    $other = ownPerson('employee');
    $role = ownRole('expenses.view');
    app(RoleManager::class)->assign($ceca, $role);
    ownSwitch();
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_viewer')->firstOrFail(), ['timesheets.approve']);
    app()->forgetScopedInstances();
    expect(app(Settings::class)->get('core.own_approval'))->toBeTrue();
    app(RoleManager::class)->assign($this->owner, $role);
    app(RoleManager::class)->grant($role, ['expenses.approve']);

    $told = fn (User $user): array => AppNotification::query()->where('user_id', $user->id)->where('type', 'core.own_approval_ended')->get()->map(fn (AppNotification $n): string => (string) json_encode($n->getAttributes()))->all();
    expect($told($this->owner))->toHaveCount(1)->and($told($this->owner)[0])->toContain('own_approval.ended')->toContain($ceca->name)
        ->and($told($ceca))->toHaveCount(1)->and($told($ceca)[0])->toContain('own_approval.before')->toContain($this->owner->name)
        ->and($told($other))->toBe([])
        ->and(AuditEntry::query()->where('action', 'settings.changed')->orderByDesc('seq')->firstOrFail()->contextData())->toMatchArray(['because_of' => [$ceca->id]]);
});

it('counts for the person who switched it on, nobody else', function () {
    ownSwitch();
    $second = ownPerson('employee');
    // Amra loses the right, somebody else gets it later: that person never confirmed anything.
    DB::table('user_roles')->where('user_id', $this->owner->id)->delete();
    app(RoleManager::class)->assign($second, ownRole('timesheets.view', 'timesheets.approve'));
    app()->forgetScopedInstances();
    expect(app(OwnApproval::class)->on($second->fresh()))->toBeFalse();
});

it('does not come back when the right of the second person is taken away', function (Closure $take) {
    $role = ownRole('timesheets.view', 'timesheets.approve');
    $second = ownPerson('employee');
    app(RoleManager::class)->assign($second, $role);
    // As two requests at the same moment can leave it.
    Setting::query()->create(['scope_type' => 'tenant', 'scope_id' => '', 'key' => 'core.own_approval', 'value' => true, 'updated_by' => $this->owner->id]);
    app()->forgetScopedInstances();
    $take($second, $role);
    app()->forgetScopedInstances();
    expect(app(Settings::class)->get('core.own_approval'))->toBeFalse();
})->with([
    'the role' => [fn (User $u, Role $r) => app(RoleManager::class)->revoke($u, $r)],
    'the right of the role' => [fn (User $u, Role $r) => app(RoleManager::class)->revokePermissions($r, ['timesheets.approve'])],
]);

it('tells who was sent away for a while what happened meanwhile', function () {
    $second = ownPerson('controller');
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$second->id}/deactivate")->assertRedirect();
    app()->forgetScopedInstances();
    ownSwitch();
    ownHandIn();
    ownSwitch(false);
    $this->actingAs($this->owner)->post("/admin/users/{$second->id}/reactivate")->assertSessionHasNoErrors()->assertRedirect();
    $notice = AppNotification::query()->where('user_id', $second->id)->where('type', 'core.own_approval_ended')->sole();
    expect(json_encode($notice->getAttributes()))->toContain('own_approval.before')->toContain($this->owner->name);
});

it('tells the person who comes that the time before was approved without a second person', function () {
    ownSwitch();
    $second = ownPerson('controller');
    $notice = AppNotification::query()->where('user_id', $second->id)->where('type', 'core.own_approval_ended')->sole();
    expect(json_encode($notice->getAttributes()))->toContain($this->owner->name)->toContain('own_approval.before');
});

it('lets a second person come when the mail about it cannot be sent', function () {
    ownSwitch();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('No mail server'));
    $second = ownPerson('controller');
    expect($second->user_type->value)->toBe('full')->and(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('is cleared when a person who could approve leaves, so it never comes back by itself', function () {
    $second = ownPerson('controller');
    // As two requests at the same moment can leave it: stored although somebody else is there.
    Setting::query()->create(['scope_type' => 'tenant', 'scope_id' => '', 'key' => 'core.own_approval', 'value' => true, 'updated_by' => $this->owner->id]);
    app()->forgetScopedInstances();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post("/admin/users/{$second->id}/deactivate")->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();
    expect($second->fresh()->deactivated_at)->not->toBeNull()->and(app(Settings::class)->get('core.own_approval'))->toBeFalse();
});

it('marks also the own payback, its undo and the own return in the audit log', function () {
    ownSwitch();
    $expense = ownExpense();
    $this->withSession(['auth.password_confirmed_at' => time()]);
    app(Expenses::class)->payBack($this->owner, [$expense->id], '2026-11-05');
    app(Expenses::class)->undoPayBack($this->owner, [$expense->id], 'Wrong day');
    app(Expenses::class)->giveBack($this->owner, [$expense->id], 'Wrong amount');
    foreach (['paid_back', 'paid_back_undone', 'rejected'] as $what) {
        expect(AuditEntry::query()->where('action', "expenses.{$what}")->sole()->contextData()['approved_without_second_person'] ?? false)->toBeTrue($what);
    }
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
