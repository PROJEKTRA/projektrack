<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\Approvers;
use Modules\Absences\Domain\ChosenApprover;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\Expenses;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * S-1844: Amra leads the project and is away from 3 to 14 August; Emir is her deputy. Sara works in the project.
 */
beforeEach(function () {
    foreach (['absences', 'timesheets', 'expenses'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->travelTo('2026-08-05 09:00:00');
    $this->amra = depUser('Amra');
    $this->emir = depUser('Emir');
    $this->sara = depUser('Sara');
    $this->boss = depUser('Boss', 'admin');
    $company = Company::query()->create(['number' => 'C-1', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->company = $company;
    $this->project = depProject('P-1', ['amra' => 'project_lead', 'emir' => 'project_member', 'sara' => 'project_member']);
    $this->other = depProject('P-2', ['emir' => 'project_member', 'sara' => 'project_member']);
    depSwitch(true);
});

function depUser(string $name, string $role = 'employee'): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @param array<string, string> $people */
function depProject(string $number, array $people): Project
{
    $project = Project::query()->create(['number' => $number, 'name' => "Project {$number}", 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ($people as $name => $role) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => test()->{$name}->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    }
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();

    return $project;
}

function depSwitch(bool $on): void
{
    app(Settings::class)->save('absences', ['deputies_decide' => $on], test()->boss, only: true);
    app()->forgetScopedInstances();
}

/** @param array<string, mixed> $more */
function depAway(array $more = []): AbsenceRequest
{
    return AbsenceRequest::query()->create(['user_id' => test()->amra->id, 'type' => 'vacation', 'start_date' => '2026-08-03', 'end_date' => '2026-08-14', 'half_start' => false, 'half_end' => false, 'halves' => 20, 'status' => 'approved', 'deputy_id' => test()->emir->id, ...$more]);
}

function depTime(User $user, ?Project $project = null, string $day = '2026-08-04'): TimeEntry
{
    $project ??= test()->project;
    $package = app(WorkBreakdown::class)->add($project, ['name' => "Work {$user->name}", 'billable' => true], null);
    $entry = app(Timesheets::class)->book($user, $package->id, $day, 60, 'Work');
    app(Timesheets::class)->submitBetween($user, $day, $day);

    return TimeEntry::query()->findOrFail($entry?->id);
}

function depExpense(User $user, ?Project $project = null): Expense
{
    return Expense::query()->create(['user_id' => $user->id, 'project_id' => ($project ?? test()->project)->id, 'type' => 'hotel', 'spent_on' => '2026-08-04', 'description' => 'Hotel', 'amount_minor' => 10000, 'tax_minor' => 0, 'currency' => 'EUR', 'rebillable' => false, 'status' => 'submitted', 'submitted_at' => now()]);
}

/** @return list<string> */
function depPending(User $user): array
{
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
    app()->forgetScopedInstances();

    return array_values(app(Timesheets::class)->pendingFor($user)->pluck('id')->all());
}

/** @return list<string> */
function depWaiting(User $user): array
{
    app()->forgetScopedInstances();

    return array_values(app(Expenses::class)->waitingFor($user)->pluck('id')->all());
}

it('lets the deputy approve time and expenses while the approver is away, and says for whom', function () {
    depAway();
    [$time, $expense] = [depTime($this->sara), depExpense($this->sara)];

    $this->actingAs($this->emir)->get('/timesheets/approvals')->assertOk()->assertInertia(fn ($page) => $page->where('entries.0.id', $time->id)->where('entries.0.for', 'Amra')->where('standsFor.0.name', 'Amra')->where('standsFor.0.until', '2026-08-14'));
    $this->get('/expenses/approvals')->assertOk()->assertInertia(fn ($page) => $page->where('waiting.0.id', $expense->id)->where('waiting.0.for', 'Amra')->where('standsFor.0.name', 'Amra'));
    $this->post('/timesheets/approvals', ['ids' => [$time->id], 'decision' => 'approve'])->assertRedirect()->assertSessionHasNoErrors();
    $this->post('/expenses/approvals', ['ids' => [$expense->id], 'decision' => 'approve'])->assertRedirect()->assertSessionHasNoErrors();

    app(TenantContext::class)->set($this->tenant);
    expect($time->refresh())->status->toBe('approved')->approved_by->toBe($this->emir->id)->approved_for->toBe($this->amra->id)
        ->and($expense->refresh())->status->toBe('approved')->decided_by->toBe($this->emir->id)->decided_for->toBe($this->amra->id)
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.approved')->firstOrFail()->contextData()['stands_in_for'])->toBe($this->amra->id)
        ->and(AuditEntry::query()->where('action', 'expenses.approved')->firstOrFail()->contextData()['stands_in_for'])->toBe($this->amra->id);
    // On the page: for the person in the week, for the approver in the approved expenses.
    $this->flushSession();
    $this->actingAs($this->sara)->get('/timesheets?date=2026-08-04')->assertInertia(fn ($page) => $page->where('entries.0.approved', ['by' => 'Emir', 'for' => 'Amra']));
    $this->actingAs($this->amra)->get('/expenses/approvals?month=2026-08')->assertInertia(fn ($page) => $page->where('decided.0.decided', ['by' => 'Emir', 'for' => 'Amra']));
});

it('lets the deputy send back as well', function () {
    depAway();
    [$time, $expense] = [depTime($this->sara), depExpense($this->sara)];
    $this->actingAs($this->emir)->post('/timesheets/approvals', ['ids' => [$time->id], 'decision' => 'reject', 'reason' => 'Which task?'])->assertSessionHasNoErrors();
    $this->post('/expenses/approvals', ['ids' => [$expense->id], 'decision' => 'reject', 'reason' => 'Receipt'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($time->refresh()->status)->toBe('rejected')->and($expense->refresh())->status->toBe('rejected')->decided_for->toBe($this->amra->id)
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.rejected')->firstOrFail()->contextData()['stands_in_for'])->toBe($this->amra->id);
    // Handed in again, the old decision is gone.
    app(Expenses::class)->submit($this->sara, [$expense->id]);
    expect($expense->refresh())->decided_for->toBeNull();
});

it('lends the right only while the absence runs', function (Closure $given, string $now) {
    $given();
    $this->travelTo($now);
    [$time, $expense] = [depTime($this->sara, day: '2026-07-30'), depExpense($this->sara)];
    expect(depPending($this->emir))->toBe([])->and(depWaiting($this->emir))->toBe([]);
    $this->actingAs($this->emir)->get('/timesheets/approvals')->assertForbidden();
    $this->get('/expenses/approvals')->assertForbidden();
    $this->post('/timesheets/approvals', ['ids' => [$time->id], 'decision' => 'approve'])->assertForbidden();
})->with([
    'before' => [fn () => depAway(), '2026-08-02 09:00:00'],
    'after' => [fn () => depAway(), '2026-08-15 09:00:00'],
    'after midnight of the company' => [fn () => depAway(), '2026-08-14 22:30:00'],
    'cancelled' => [fn () => depAway(['status' => 'cancelled']), '2026-08-05 09:00:00'],
    'only asked for' => [fn () => depAway(['status' => 'requested']), '2026-08-05 09:00:00'],
    'works away' => [fn () => depAway(['type' => 'remote']), '2026-08-05 09:00:00'],
    'switched off' => [function (): void {
        depAway();
        depSwitch(false);
    }, '2026-08-05 09:00:00'],
]);

it('counts the first and the last day', function (string $now) {
    depAway();
    $this->travelTo($now);
    $time = depTime($this->sara, day: '2026-07-30');
    expect(depPending($this->emir))->toBe([$time->id]);
    // Midnight is that of the company, two hours before the one of UTC.
})->with(['2026-08-03 09:00:00', '2026-08-02 22:30:00', '2026-08-14 20:00:00']);

it('never lets the deputy decide on the own time and expenses, nor on what the approver may not', function () {
    depAway();
    $may = [depTime($this->sara), depExpense($this->sara)];
    $mine = [depTime($this->emir), depExpense($this->emir)];
    $hers = [depTime($this->amra), depExpense($this->amra)];
    $elsewhere = [depTime($this->sara, $this->other), depExpense($this->sara, $this->other)];

    expect(depPending($this->emir))->toBe([$may[0]->id])->and(depWaiting($this->emir))->toBe([$may[1]->id]);
    // One entry among them may be approved, so it is not the whole request that is refused.
    $this->actingAs($this->emir)->post('/timesheets/approvals', ['ids' => [$mine[0]->id, $may[0]->id, $hers[0]->id, $elsewhere[0]->id], 'decision' => 'approve'])->assertRedirect()->assertSessionHasNoErrors();
    $this->post('/expenses/approvals', ['ids' => [$mine[1]->id, $may[1]->id, $hers[1]->id, $elsewhere[1]->id], 'decision' => 'approve'])->assertRedirect()->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(TimeEntry::query()->where('status', 'approved')->pluck('id')->all())->toBe([$may[0]->id])->and(Expense::query()->where('status', 'approved')->pluck('id')->all())->toBe([$may[1]->id]);
});

it('lends no other right: no paying back, no approved expenses, no accounts, no absences', function () {
    depAway(['user_id' => $this->boss->id]);
    $expense = depExpense($this->sara);
    $expense->update(['status' => 'approved', 'decided_by' => $this->boss->id, 'approved_at' => now()]);
    $asked = AbsenceRequest::query()->create(['user_id' => $this->sara->id, 'type' => 'vacation', 'start_date' => '2026-09-01', 'end_date' => '2026-09-01', 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'requested']);

    $this->actingAs($this->emir)->get('/expenses/approvals?month=2026-08')->assertOk()->assertInertia(fn ($page) => $page->where('decided', [])->where('canPay', false));
    $this->post('/expenses/approvals/paid-back', ['ids' => [$expense->id], 'paid_back_on' => '2026-08-05'])->assertForbidden();
    $this->post('/expenses/approvals', ['ids' => [$expense->id], 'decision' => 'reject', 'reason' => 'No']);
    $this->get('/expenses/approvals/export?month=2026-08')->assertForbidden();
    $this->post("/projects/{$this->other->id}/contracts", ['name' => 'No'])->assertForbidden();
    $this->post('/absences/approvals', ['ids' => [$asked->id], 'decision' => 'approve'])->assertForbidden();
    // Approved time is corrected by who holds that right, never by a deputy.
    $time = depTime($this->sara);
    $this->post('/timesheets/approvals', ['ids' => [$time->id], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post("/timesheets/entries/{$time->id}/corrections", ['minutes' => -30, 'reason' => 'Less'])->assertForbidden();
    app(TenantContext::class)->set($this->tenant);
    expect($expense->refresh()->status)->toBe('approved')->and($asked->refresh()->status)->toBe('requested')
        ->and(app(Expenses::class)->decidableBy($this->emir)->count())->toBe(0);
});

it('asks the deputy for a second factor where the approver needs one', function () {
    depAway(['user_id' => $this->boss->id]);
    $this->emir->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    depTime($this->sara);
    expect(depPending($this->emir->fresh()))->toBe([]);
    $this->actingAs($this->emir->fresh())->get('/absences')->assertInertia(fn ($page) => $page->where('standsFor.0.name', 'Boss')->where('standsFor.0.secondFactor', true));
    // A lead of a project needs none, and neither does the deputy.
    depAway();
    expect(depPending($this->emir->fresh()))->toHaveCount(1);
});

it('does not hand the right on to the deputy of a deputy', function () {
    depAway();
    AbsenceRequest::query()->create(['user_id' => $this->emir->id, 'type' => 'vacation', 'start_date' => '2026-08-04', 'end_date' => '2026-08-06', 'half_start' => false, 'half_end' => false, 'halves' => 6, 'status' => 'approved', 'deputy_id' => $this->sara->id]);
    $third = depUser('Third');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $third->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    depTime($third);
    expect(depPending($this->sara))->toBe([])->and(depPending($this->emir))->toHaveCount(1);
});

it('keeps what the deputy may decide anyway as the own decision', function () {
    depAway();
    $time = depTime($this->sara, $this->other);
    DB::table('project_members')->where('project_id', $this->other->id)->where('user_id', $this->emir->id)->update(['project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    depPending($this->emir);
    app(Timesheets::class)->approve($this->emir, [$time->id]);
    expect($time->refresh())->status->toBe('approved')->approved_for->toBeNull();
});

it('names over the API for whom a person decides', function () {
    // Tokens are for who may manage them.
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage'], $this->boss);
    depAway();
    depTime($this->sara);
    depExpense($this->sara);
    $secret = app(ApiTokens::class)->create($this->emir->fresh(), 't', ['timesheets:approve', 'expenses:read'], 30)['secret'];
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    $this->withToken($secret)->getJson('/api/v1/timesheets/approvals')->assertOk()->assertJsonPath('data.0.for', ['id' => $this->amra->id, 'name' => 'Amra']);
    $this->getJson('/api/v1/expenses/approvals')->assertOk()->assertJsonPath('data.0.for', 'Amra');
});

it('lets the leads of the projects decide on absences where that was chosen (S-1844)', function () {
    $ask = fn (User $who): AbsenceRequest => AbsenceRequest::query()->create(['user_id' => $who->id, 'type' => 'vacation', 'start_date' => '2026-09-01', 'end_date' => '2026-09-01', 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'requested']);
    $this->actingAs($this->boss)->put("/absences/people/{$this->sara->id}", ['year' => 2026, 'halves' => 40, 'carried_halves' => 0, 'approver_id' => 'project_lead'])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $second = depUser('Second');
    ProjectMember::query()->create(['project_id' => $this->other->id, 'user_id' => $second->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();

    expect(ChosenApprover::query()->firstOrFail())->by_lead->toBeTrue()->approver_id->toBeNull()
        ->and(app(Approvers::class)->of($this->sara->id))->toEqualCanonicalizing([$this->amra->id, $second->id])
        ->and(app(Approvers::class)->peopleOf($this->amra->id))->toBe([$this->sara->id])
        ->and(app(Approvers::class)->peopleOf($this->emir->id))->toBe([]);
    // One of them is enough.
    $asked = $ask($this->sara);
    expect(app(Absences::class)->decide($second, [$asked->id], true, null))->toBe(1)->and($asked->refresh()->status)->toBe('approved');
    $people = $this->actingAs($this->boss)->get('/absences/manage?year=2026')->inertiaProps('people');
    expect(collect($people)->firstWhere('id', $this->sara->id)['approver_id'])->toBe('project_lead');
});

it('asks whoever holds the right when a person has no project or leads it alone', function () {
    $free = depUser('Free');
    foreach ([$free, $this->amra] as $person) {
        ChosenApprover::query()->create(['user_id' => $person->id, 'approver_id' => null, 'by_lead' => true]);
        expect(app(Approvers::class)->of($person->id))->toBe([]);
    }
    expect(app(Absences::class)->mayDecideOn($this->boss, $free->id))->toBeTrue();
});

it('gives a deputy no part in an expense that was approved in the same moment', function () {
    depAway();
    $expense = depExpense($this->sara);
    DB::enableQueryLog();
    app(Expenses::class)->giveBack($this->emir, [$expense->id], 'Receipt');
    // The status stands with the row that is locked, not only in what was read before the lock.
    $sql = array_values(array_filter(array_map(fn (array $q): string => str_replace('`', '"', $q['query']), DB::getQueryLog()), fn (string $q): bool => str_starts_with($q, 'select * from "expenses"')))[0];
    // Every list in brackets goes, also with lists inside it.
    while (($from = strpos($sql, '(select ')) !== false) {
        for ($i = $from, $open = 0; $i < strlen($sql); $i++) {
            $open += ['(' => 1, ')' => -1][$sql[$i]] ?? 0;
            if ($open === 0) {
                break;
            }
        }
        $sql = substr($sql, 0, $from).'?'.substr($sql, $i + 1);
    }
    expect(substr_count($sql, '"status" = ?'))->toBe(2, $sql);
});

it('shows the person who approved an expense, and for whom', function () {
    depAway();
    $expense = depExpense($this->sara);
    app(Expenses::class)->approve($this->emir, [$expense->id]);
    $this->actingAs($this->sara)->get('/expenses?month=2026-08')->assertOk()->assertInertia(fn ($page) => $page->where('expenses.0.decided', ['by' => 'Emir', 'for' => 'Amra']));
    $csv = $this->actingAs($this->boss)->get('/expenses/approvals/export?month=2026-08')->assertOk();
    expect($csv->baseResponse instanceof StreamedResponse ? $csv->streamedContent() : $csv->getContent())->toContain('Emir for Amra');
});

it('says in the log for whom a deputy decided on an absence', function () {
    ChosenApprover::query()->create(['user_id' => $this->sara->id, 'approver_id' => $this->amra->id]);
    depAway();
    $ask = fn (string $day): AbsenceRequest => AbsenceRequest::query()->create(['user_id' => $this->sara->id, 'type' => 'vacation', 'start_date' => $day, 'end_date' => $day, 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'requested']);
    [$first, $second] = [$ask('2026-09-01'), $ask('2026-09-02')];
    app(Absences::class)->decide($this->emir, [$first->id], true, null);
    app(Absences::class)->decide($this->amra, [$second->id], true, null);
    $said = AuditEntry::query()->where('action', 'absences.approved')->orderBy('seq')->get();
    expect($said[0]?->contextData()['stands_in_for'])->toBe($this->amra->id)->and($said[1]?->contextData())->not->toHaveKey('stands_in_for');
    // The same for what a deputy takes back.
    app(Absences::class)->cancel($this->emir, $first->refresh(), 'Too many');
    app(Absences::class)->cancel($this->amra, $second->refresh(), 'Too many');
    $said = AuditEntry::query()->where('action', 'absences.cancelled')->orderBy('seq')->get();
    expect($said[0]?->contextData()['stands_in_for'])->toBe($this->amra->id)->and($said[1]?->contextData())->not->toHaveKey('stands_in_for');
});

it('freezes the rate of the person, whoever approves, and stops at a closed month', function () {
    app(Rates::class)->add('tenant', null, '80', 'EUR', '2026-01-01', $this->boss);
    depAway();
    $time = depTime($this->sara);
    app(Timesheets::class)->approve($this->emir, [$time->id]);
    expect(DB::table('time_entry_valuations')->where('time_entry_id', $time->id)->value('amount_minor'))->toEqual(8000);

    $late = depTime($this->sara, day: '2026-07-30');
    app(Timesheets::class)->setLocked($this->boss, '2026-07', true, null);
    expect(fn () => app(Timesheets::class)->approve($this->emir, [$late->id]))->toThrow(ValidationException::class);
});

it('does not leave the decision to the leads for somebody who chooses them (E-01)', function () {
    ChosenApprover::query()->create(['user_id' => $this->amra->id, 'approver_id' => null, 'by_lead' => true]);
    // Amra leads P-1 and may put anybody in it: her friend as a second lead decides nothing about her.
    ProjectMember::query()->create(['project_id' => $this->other->id, 'user_id' => $this->amra->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    DB::table('project_members')->where('user_id', $this->sara->id)->update(['project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($this->amra);
    app(RoleManager::class)->refreshUserType($this->sara);
    app()->forgetScopedInstances();
    $asked = AbsenceRequest::query()->create(['user_id' => $this->amra->id, 'type' => 'vacation', 'start_date' => '2026-09-01', 'end_date' => '2026-09-01', 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'requested']);
    expect(app(Approvers::class)->of($this->amra->id))->toBe([])->and(app(Approvers::class)->peopleOf($this->sara->id))->toBe([]);
    $this->actingAs($this->sara)->post('/absences/approvals', ['ids' => [$asked->id], 'decision' => 'approve'])->assertForbidden();
    $this->post("/absences/{$asked->id}/cancel", ['reason' => 'x'])->assertNotFound();
    app(TenantContext::class)->set($this->tenant);
    expect($asked->refresh()->status)->toBe('requested')->and(app(Absences::class)->mayDecideOn($this->boss, $this->amra->id))->toBeTrue();
});

it('does not let a lead decide on people a lead has put into the project (E-01)', function () {
    app(RoleManager::class)->refreshUserType($this->amra);
    $role = fn (string $key): string => ProjectRole::query()->where('key', $key)->firstOrFail()->id;
    $new = depUser('New');
    ChosenApprover::query()->create(['user_id' => $new->id, 'approver_id' => null, 'by_lead' => true]);
    $asked = AbsenceRequest::query()->create(['user_id' => $new->id, 'type' => 'vacation', 'start_date' => '2026-09-01', 'end_date' => '2026-09-01', 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'requested']);
    $add = function (User $actor, User $person, string $key) use ($role): void {
        $this->flushSession();
        $this->actingAs($actor)->post("/projects/{$this->project->id}/members", ['user_id' => $person->id, 'project_role_id' => $role($key)])->assertRedirect()->assertSessionHasNoErrors();
        app(TenantContext::class)->set($this->tenant);
        app()->forgetScopedInstances();
    };
    $decides = fn (User $who): array => [app(Approvers::class)->peopleOf($who->id), in_array($who->id, app(Approvers::class)->of($new->id), true)];

    $add($this->amra, $new, 'project_member');
    expect($decides($this->amra))->toBe([[], false]);
    $this->actingAs($this->amra)->post('/absences/approvals', ['ids' => [$asked->id], 'decision' => 'approve'])->assertForbidden();
    app(TenantContext::class)->set($this->tenant);
    expect($asked->refresh()->status)->toBe('requested')->and(app(Absences::class)->mayDecideOn($this->boss, $new->id))->toBeTrue();

    // Whoever chooses members in the whole company adds the person once more, and that counts.
    $add($this->boss, $new, 'project_member');
    expect($decides($this->amra))->toBe([[$new->id], true])
        ->and(ProjectMember::query()->where('project_id', $this->project->id)->where('user_id', $new->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'projects.member.added')->count())->toBe(2);
    // Once is enough.
    $this->actingAs($this->boss)->post("/projects/{$this->project->id}/members", ['user_id' => $new->id, 'project_role_id' => $role('project_member')])->assertSessionHasErrors('user_id');

    // Neither does a friend whom the lead has made a second lead.
    app(TenantContext::class)->set($this->tenant);
    $add($this->amra, $this->emir, 'project_lead');
    expect($decides($this->emir))->toBe([[], false])->and($decides($this->amra))->toBe([[$new->id], true]);

    // Places from before the update: nobody knows who gave them, so the person and the lead are added once more.
    DB::table('project_members')->update(['added_in_project' => true]);
    app()->forgetScopedInstances();
    expect($decides($this->amra))->toBe([[], false]);
    $add($this->boss, $new, 'project_member');
    expect($decides($this->amra))->toBe([[], false]);
    $add($this->boss, $this->amra, 'project_lead');
    expect($decides($this->amra))->toBe([[$new->id], true])
        ->and(AuditEntry::query()->where('action', 'projects.member.added')->orderBy('seq')->get()->map(fn (AuditEntry $e): bool => $e->contextData()['added_in_project'])->all())->toBe([true, false, true, false, false]);
});

it('lets the person who is back early end the deputy, and keeps the absence', function (Closure $who) {
    $absence = depAway();
    $time = depTime($this->sara);
    $this->actingAs($this->emir)->post("/absences/{$absence->id}/end-deputy")->assertNotFound();
    $this->actingAs($who())->post("/absences/{$absence->id}/end-deputy")->assertRedirect()->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($absence->refresh())->deputy_id->toBeNull()->status->toBe('approved')->halves->toBe(20)
        ->and(depPending($this->emir))->toBe([])->and(depWaiting($this->emir))->toBe([])
        ->and(AuditEntry::query()->where('action', 'absences.deputy_ended')->sole()->contextData())->toEqual(['from' => '2026-08-03', 'to' => '2026-08-14', 'deputy_id' => $this->emir->id])
        ->and(AppNotification::query()->where('user_id', $this->emir->id)->count())->toBe(1)
        // Somebody else did it: the person has to know that nobody decides for them now.
        ->and(AppNotification::query()->where('user_id', $this->amra->id)->count())->toBe($who()->is($this->amra) ? 0 : 1);
    $this->flushSession();
    $this->actingAs($this->emir)->post('/timesheets/approvals', ['ids' => [$time->id], 'decision' => 'approve'])->assertForbidden();
    // There is none left to end.
    $this->actingAs($this->amra)->post("/absences/{$absence->id}/end-deputy")->assertStatus(422);
})->with(['the person' => [fn () => test()->amra], 'who decides on them' => [fn () => test()->boss]]);

it('offers to end a deputy only while there is one, also over the API', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage'], $this->boss);
    $absence = depAway();
    $over = depAway(['start_date' => '2026-07-01', 'end_date' => '2026-07-02', 'halves' => 4]);
    $shown = $this->actingAs($this->amra)->get('/absences?year=2026')->assertOk()->inertiaProps('absences');
    expect(array_column($shown, 'can_end_deputy', 'id'))->toEqual([$absence->id => true, $over->id => false]);
    app(RoleManager::class)->refreshUserType($this->amra);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->amra->fresh(), 't', ['absences:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson("/api/v1/absences/{$over->id}/end-deputy")->assertUnprocessable();
    $this->postJson("/api/v1/absences/{$absence->id}/end-deputy")->assertOk()->assertExactJson(['id' => $absence->id, 'deputy_id' => null]);
});
