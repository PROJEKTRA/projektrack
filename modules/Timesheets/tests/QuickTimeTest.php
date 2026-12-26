<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\JobRole;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1847: time typed into the command palette. It is added to what is there, never set in its place.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    // 00:30 of 6 August in Sarajevo, still 5 August in UTC.
    $this->travelTo('2026-08-05 22:30:00');
    $this->boss = quickUser('admin');
    $this->emir = quickUser('employee');
    $company = Company::query()->create(['number' => 'C-1', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-1', 'name' => 'Relaunch', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $this->website = quickPackage('Website');
    $this->shop = quickPackage('Šop i website shop');
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
});

function quickUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'timezone' => 'Europe/Sarajevo']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function quickPackage(string $name): WorkPackage
{
    return app(WorkBreakdown::class)->add(test()->project, ['name' => $name, 'billable' => true], null);
}

/** @return list<array<string, mixed>> what the palette offers for a text */
function quickHits(string $typed, ?User $user = null): array
{
    $groups = test()->actingAs($user ?? test()->emir)->getJson('/search?q='.urlencode($typed))->assertOk()->json('groups');
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return array_values(collect($groups)->firstWhere('key', 'time')['hits'] ?? []);
}

/** @param array<string, mixed> $data */
function quickPut(array $data): TestResponse
{
    $answer = test()->putJson('/timesheets/cells', $data);
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return $answer;
}

it('offers the packages that fit, with the time, the day and the text that is left', function () {
    $hits = quickHits('0:30 website offline page');
    expect(array_column($hits, 'title'))->toBe(['Relaunch: 1 Website: offline page', 'Relaunch: 2 Šop i website shop: offline page'])
        ->and($hits[0]['code'])->toBe('0:30, today')
        ->and($hits[0]['action']['url'])->toBe('/timesheets/cells')
        // The day of the person, not of the server.
        ->and($hits[0]['action']['data'])->toBe(['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 30, 'description' => 'offline page', 'add' => true]);

    quickPut($hits[0]['action']['data'])->assertOk();
    expect(TimeEntry::query()->sole())->duration_minutes->toBe(30)->description->toBe('offline page')->user_id->toBe($this->emir->id)
        ->and(TimeEntry::query()->sole()->work_date->toDateString())->toBe('2026-08-06');
});

it('reads the time and the day as people type them', function (string $typed, int $minutes, string $date, ?string $text) {
    $data = quickHits($typed)[0]['action']['data'];
    expect([$data['minutes'], $data['date'], $data['description']])->toBe([$minutes, $date, $text]);
})->with([
    'clock' => ['1:15 website', 75, '2026-08-06', null],
    'point' => ['1.5 website fix', 90, '2026-08-06', 'fix'],
    'comma' => ['0,25 website', 15, '2026-08-06', null],
    'hours' => ['2h website', 120, '2026-08-06', null],
    'whole hours with words' => ['2 website', 120, '2026-08-06', null],
    'minutes' => ['45 min website', 45, '2026-08-06', null],
    'minutes, short' => ['45m website', 45, '2026-08-06', null],
    'yesterday' => ['yesterday 1.5', 90, '2026-08-05', null],
    'yesterday, behind' => ['1.5 Yesterday website call', 90, '2026-08-05', 'call'],
    'today' => ['today 1:00 website', 60, '2026-08-06', null],
    'letters without marks' => ['1:00 sop', 60, '2026-08-06', null],
    'digits of Persian' => ['۰:۳۰ website', 30, '2026-08-06', null],
]);

it('knows the word for yesterday in the language of the person', function () {
    $this->emir->update(['locale' => 'bs']);
    foreach (['jučer 1:00 website', 'juče 1:00 website', 'yesterday 1:00 website'] as $typed) {
        expect(quickHits($typed)[0]['action']['data']['date'])->toBe('2026-08-05');
    }
});

it('offers nothing for other words, and to nobody who may not book', function (string $typed) {
    expect(quickHits($typed))->toBe([]);
})->with(['website', '12', '0:00 website', '0:30 nothing', '25:00 website', '24.12.2026 website', '1:75 website', 'yesterday', 'P-1 0:30']);

it('offers a package only to who may book on it', function () {
    expect(quickHits('0:30 website', $this->boss))->toBe([]);
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'employee')->firstOrFail(), ['timesheets.book']);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    expect(quickHits('0:30 website'))->toBe([]);
});

it('puts the packages of the last weeks first', function () {
    app(Timesheets::class)->book($this->emir, $this->shop->id, '2026-08-04', 60, 'Work');
    expect(quickHits('1.5h')[0]['action']['data']['work_package_id'])->toBe($this->shop->id);
});

it('adds to what is there, and takes back only what it added', function () {
    app(Timesheets::class)->book($this->emir, $this->website->id, '2026-08-06', 120, 'call');
    $this->actingAs($this->emir);
    $answer = quickPut(['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 30, 'description' => 'offline page', 'add' => true])->assertOk();
    $entry = TimeEntry::query()->sole();
    expect($entry)->duration_minutes->toBe(150)->description->toBe('call; offline page')
        ->and($answer->json('undo'))->toBe(['take_from' => $entry->id, 'minutes' => 30, 'description' => 'offline page']);
    // Changed by hand meanwhile: that stays.
    app(Timesheets::class)->book($this->emir, $this->website->id, '2026-08-06', 180, 'call; offline page');
    quickPut($answer->json('undo'))->assertOk()->assertJsonPath('entry.duration_minutes', 150);
    expect($entry->refresh())->duration_minutes->toBe(150)->description->toBe('call');
});

it('leaves a text that was there before the time was added', function () {
    app(Timesheets::class)->book($this->emir, $this->website->id, '2026-08-06', 60, 'call');
    $this->actingAs($this->emir);
    $undo = quickPut(['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 30, 'description' => 'call', 'add' => true])->assertOk()->json('undo');
    expect($undo['description'])->toBeNull();
    quickPut($undo)->assertOk();
    expect(TimeEntry::query()->sole())->duration_minutes->toBe(60)->description->toBe('call');
});

it('takes back a new entry as a whole, once, and never what was handed in or is of somebody else', function () {
    $this->actingAs($this->emir);
    $add = ['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 30, 'add' => true];
    $undo = quickPut($add)->assertOk()->json('undo');
    $this->actingAs($this->boss);
    quickPut($undo)->assertUnprocessable();
    $this->actingAs($this->emir);
    quickPut($undo)->assertOk()->assertJsonPath('entry', null);
    expect(TimeEntry::query()->count())->toBe(0);
    quickPut($undo)->assertUnprocessable();

    $undo = quickPut($add)->assertOk()->json('undo');
    app(Timesheets::class)->submitWeek($this->emir, '2026-08-06');
    quickPut($undo)->assertUnprocessable();
    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(30);
});

it('says why nothing is booked: a locked month, a text that is missing', function () {
    app(Settings::class)->save('timesheets', ['description_from_minutes' => 30], $this->boss, only: true);
    app()->forgetScopedInstances();
    $this->actingAs($this->emir);
    $data = ['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 30, 'add' => true];
    quickPut($data)->assertUnprocessable()->assertJsonValidationErrors('description');
    app(Timesheets::class)->setLocked($this->boss, '2026-08', true, null);
    quickPut([...$data, 'description' => 'call'])->assertUnprocessable()->assertJsonValidationErrors('date');
    expect(TimeEntry::query()->count())->toBe(0);
});

it('offers a line for each job of the person in the project', function () {
    app(TenantModules::class)->enable('rates');
    [$dev, $lead] = array_map(fn (string $name): JobRole => JobRole::query()->create(['name' => $name]), ['Developer', 'Consultant']);
    foreach ([$dev, $lead] as $job) {
        $this->actingAs($this->boss)->post('/rates/project-roles', ['project_id' => $this->project->id, 'user_id' => $this->emir->id, 'job_role_id' => $job->id])->assertSessionHasNoErrors()->assertRedirect();
        app(TenantContext::class)->set($this->tenant);
    }
    app()->forgetScopedInstances();
    $hits = quickHits('0:30 website consultant workshop');
    expect($hits)->toHaveCount(2)->and($hits[0]['title'])->toContain('Consultant: workshop')->and($hits[0]['action']['data']['job_role_id'])->toBe($lead->id);
});

it('does the same over the API', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage'], $this->boss);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->emir->fresh(), ['core:read', 'timesheets:read', 'timesheets:write']);
    // What the page does with a hit is for the page.
    $group = collect($this->getJson('/api/v1/search?q='.urlencode('0:30 website'))->assertOk()->json('groups'))->firstWhere('key', 'time');
    expect($group['hits'][0])->not->toHaveKey('action');
    $undo = $this->putJson('/api/v1/timesheets/entries', ['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 30, 'add' => true])->assertOk()->json('undo');
    $this->putJson('/api/v1/timesheets/entries', $undo)->assertOk()->assertJsonPath('entry', null);
    $this->putJson('/api/v1/timesheets/entries', ['work_package_id' => $this->website->id, 'date' => '2026-08-06', 'minutes' => 0, 'add' => true])->assertUnprocessable();
});
