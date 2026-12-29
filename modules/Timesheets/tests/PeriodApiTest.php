<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;

/*
 * S-1869: corrections of approved time and the month close by API, with the checks of the page.
 */
beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    $this->travelTo('2027-02-03 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Consulting', 'billable' => true], null);
    $this->selma = pdPerson('Selma', 'controller');
    $this->emir = pdPerson('Emir', 'employee');
});

function pdPerson(string $name, string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    $tokens = Role::query()->where('key', 'pd_tokens')->first() ?? Role::query()->create(['key' => 'pd_tokens', 'name' => 'Tokens', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($tokens, ['core.api_tokens.manage'], $user);
    app(RoleManager::class)->assign($user, $tokens);
    ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();

    return $user->fresh() ?? $user;
}

function pdEntry(User $of, string $date = '2027-01-12', int $minutes = 480): TimeEntry
{
    return TimeEntry::query()->create(['user_id' => $of->id, 'project_id' => test()->project->id, 'work_package_id' => test()->package->id, 'work_date' => $date, 'duration_minutes' => $minutes, 'billable_minutes' => $minutes, 'rounding_minutes' => 1, 'minimum_minutes' => 0, 'billable' => true, 'status' => 'approved', 'approved_by' => test()->selma->id, 'approved_at' => now()]);
}

/** @param list<string> $scopes */
function pdToken(User $by, array $scopes = ['timesheets:approve']): array
{
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($by, 'payroll', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

it('corrects approved time of somebody else by an entry of its own (S-1869)', function () {
    $entry = pdEntry($this->emir);
    $made = $this->postJson("/api/v1/timesheets/entries/{$entry->id}/corrections", ['minutes' => 450, 'reason' => 'Left earlier'], pdToken($this->selma))->assertCreated()->assertJsonPath('minutes', -30)->assertJsonPath('billable_minutes', -30);
    $correction = TimeEntry::query()->findOrFail($made->json('id'));

    expect([$correction->duration_minutes, $correction->corrects_id, $correction->correction_reason])->toBe([-30, $entry->id, 'Left earlier'])->and($entry->refresh()->duration_minutes)->toBe(480)
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.corrected')->sole()->actor_id)->toBe($this->selma->id)
        ->and(AuditEntry::query()->where('action', 'timesheets.entry.corrected')->sole()->contextData()['api_token'] ?? null)->toBe(ApiToken::query()->sole()->id);
    // The same again changes nothing.
    $this->postJson("/api/v1/timesheets/entries/{$entry->id}/corrections", ['minutes' => 450, 'reason' => 'x'], pdToken($this->selma))->assertUnprocessable()->assertJsonValidationErrors('minutes');
});

it('refuses the own time, a person without the right and a token without the scope (S-1869)', function () {
    $own = pdEntry($this->selma);
    $entry = pdEntry($this->emir);
    $ask = fn (TimeEntry $of, array $token) => $this->postJson("/api/v1/timesheets/entries/{$of->id}/corrections", ['minutes' => 60, 'reason' => 'x'], $token);
    $ask($own, pdToken($this->selma))->assertForbidden();
    $ask($entry, pdToken($this->emir))->assertForbidden();
    $ask($entry, pdToken($this->selma, ['timesheets:read', 'timesheets:write']))->assertForbidden();
    $this->getJson('/api/v1/timesheets/periods', pdToken($this->emir))->assertForbidden();
    $this->postJson('/api/v1/timesheets/periods', ['month' => '2027-01', 'locked' => true], pdToken($this->emir))->assertForbidden();
    expect(TimeEntry::query()->whereNotNull('corrects_id')->count())->toBe(0)->and(TimePeriod::query()->count())->toBe(0);
});

it('shows a month, closes it and opens it with a reason (S-1869)', function () {
    pdEntry($this->emir);
    pdEntry($this->emir, '2027-02-01');
    $token = pdToken($this->selma);
    $month = $this->getJson('/api/v1/timesheets/periods?month=2027-01', $token)->assertOk()->assertJson(['month' => '2027-01', 'locked' => false, 'unapproved' => 0, 'page' => 1, 'pages' => 1]);
    expect($month->json('data'))->toHaveCount(1)->and($month->json('data.0'))->toMatchArray(['date' => '2027-01-12', 'person' => 'Emir', 'project_id' => $this->project->id, 'duration_minutes' => 480, 'status' => 'approved']);

    $this->postJson('/api/v1/timesheets/periods', ['month' => '2027-01', 'locked' => true], $token)->assertOk()->assertExactJson(['month' => '2027-01', 'locked' => true, 'unapproved' => 0]);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->withoutToken()->actingAs($this->emir)->putJson('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2027-01-13', 'minutes' => 60, 'description' => null])->assertUnprocessable();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/timesheets/periods', ['month' => '2027-01', 'locked' => false], $token)->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson('/api/v1/timesheets/periods', ['month' => '2027-01', 'locked' => false, 'reason' => 'One day was missing'], $token)->assertOk()->assertJsonPath('locked', false);
    expect(TimePeriod::isLocked('2027-01-13'))->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'timesheets.period.reopened')->sole()->contextData())->toMatchArray(['month' => '2027-01', 'reason' => 'One day was missing'])
        ->and(AuditEntry::query()->where('action', 'like', 'timesheets.period.%')->get()->map(fn (AuditEntry $e): mixed => $e->contextData()['api_token'] ?? null)->all())->toBe(array_fill(0, 2, ApiToken::query()->sole()->id));
});

it('refuses a month that is written wrong instead of showing this one (finance review of 0.31, M2)', function (string $month) {
    $this->getJson("/api/v1/timesheets/periods?month={$month}", pdToken($this->selma))->assertUnprocessable()->assertJsonValidationErrors('month');
})->with(['2027-1', '2027-13', '2027', '1027-01']);

it('tells what stays open in a month that is closed, and refuses a correction in it (finance review of 0.31, L5)', function () {
    $entry = pdEntry($this->emir);
    TimeEntry::query()->create([...$entry->only(['user_id', 'project_id', 'work_package_id', 'duration_minutes', 'billable_minutes', 'rounding_minutes', 'minimum_minutes', 'billable']), 'work_date' => '2027-01-13', 'status' => 'submitted']);
    $token = pdToken($this->selma);
    $this->postJson('/api/v1/timesheets/periods', ['month' => '2027-01', 'locked' => true], $token)->assertOk()->assertJsonPath('unapproved', 1);
    $this->postJson("/api/v1/timesheets/entries/{$entry->id}/corrections", ['minutes' => 60, 'reason' => 'x'], $token)->assertUnprocessable();
    expect(TimeEntry::query()->whereNotNull('corrects_id')->count())->toBe(0);
});
