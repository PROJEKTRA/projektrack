<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Privacy\AccountRecords;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Support\Facades\DB;

/** A person of the company with a role (S-1855). */
function dptUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user->refresh();
}

/** @param list<User> $people */
function dptNew(string $name, array $people, ?User $lead = null): Department
{
    return app(Departments::class)->save(test()->admin, null, ['name' => $name, 'lead_id' => $lead?->id, 'people' => array_map(fn (User $u): string => $u->id, $people)]);
}

beforeEach(function () {
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $this->admin = dptUser('admin', 'Selma Admin');
    $this->amra = dptUser('employee', 'Amra Demo');
    $this->emir = dptUser('employee', 'Emir Demo');
    $this->actingAs($this->admin);
});

it('adds a department with a lead and people, moves somebody and changes nothing else', function () {
    $this->post('/admin/departments', ['name' => '  Design   and print ', 'lead_id' => strtoupper($this->amra->id), 'people' => [$this->amra->id, $this->emir->id]])->assertSessionHasNoErrors()->assertRedirect('/admin/departments');
    $design = Department::query()->sole();
    expect($design->name)->toBe('Design and print')->and($design->lead_id)->toBe($this->amra->id)->and($this->emir->refresh()->department_id)->toBe($design->id);

    $this->post('/admin/departments', ['name' => 'Sales', 'people' => [$this->emir->id]])->assertSessionHasNoErrors()->assertRedirect();
    expect(collect(app(Departments::class)->all())->map(fn (array $d): array => [$d['name'], $d['people']])->all())
        ->toBe([['Design and print', [$this->amra->id]], ['Sales', [$this->emir->id]]]);

    $this->put("/admin/departments/{$design->id}", ['name' => 'Design', 'lead_id' => null, 'people' => []])->assertSessionHasNoErrors()->assertRedirect();
    expect($design->refresh()->only(['name', 'lead_id']))->toBe(['name' => 'Design', 'lead_id' => null])->and($this->amra->refresh()->department_id)->toBeNull();
    $entry = AuditEntry::query()->where('action', 'departments.updated')->firstOrFail();
    expect($entry->contextData())->toEqual(['name' => 'Design', 'lead_id' => null, 'in' => [], 'out' => [$this->amra->id]]);
});

it('leaves the people when a department is deleted', function () {
    $design = dptNew('Design', [$this->amra], $this->amra);
    $before = $this->amra->refresh()->only(['name', 'email', 'user_type', 'deactivated_at']);
    $this->delete("/admin/departments/{$design->id}")->assertRedirect('/admin/departments');
    expect(Department::query()->count())->toBe(0)->and($this->amra->refresh()->department_id)->toBeNull()
        ->and($this->amra->only(['name', 'email', 'user_type', 'deactivated_at']))->toEqual($before);
});

it('refuses a name used twice, people who left, customers and people of another company', function () {
    dptNew('Design', []);
    $this->post('/admin/departments', ['name' => 'Design ', 'people' => []])->assertSessionHasErrors('name');
    $this->post('/admin/departments', ['name' => ' ', 'people' => []])->assertSessionHasErrors('name');
    $this->post('/admin/departments', ['name' => ['x'], 'people' => 'x', 'lead_id' => ['x']])->assertSessionHasErrors(['name', 'people', 'lead_id']);
    $left = User::factory()->create(['deactivated_at' => now()]);
    $customer = User::factory()->create();
    $customer->forceFill(['user_type' => 'portal'])->save();
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(['slug' => 'other']), fn () => User::factory()->create());
    foreach ([$left, $customer, $foreign] as $wrong) {
        $this->post('/admin/departments', ['name' => 'New', 'people' => [$wrong->id]])->assertSessionHasErrors('people');
        $this->post('/admin/departments', ['name' => 'New', 'people' => [], 'lead_id' => $wrong->id])->assertSessionHasErrors('lead_id');
    }
    expect(Department::query()->count())->toBe(1);
});

it('keeps somebody who left where they are', function () {
    $design = dptNew('Design', [$this->amra, $this->emir], $this->emir);
    $this->emir->forceFill(['deactivated_at' => now()])->save();
    $this->put("/admin/departments/{$design->id}", ['name' => 'Design 2', 'lead_id' => $this->emir->id, 'people' => [$this->amra->id, $this->emir->id]])->assertSessionHasNoErrors();
    expect($this->emir->refresh()->department_id)->toBe($design->id);
});

it('gives no right to who leads one or is in one', function () {
    $before = app(Permissions::class)->of($this->amra);
    dptNew('Design', [$this->amra, $this->emir], $this->amra);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    expect(app(Permissions::class)->of($this->amra->fresh()))->toEqual($before);
    $this->actingAs($this->amra)->get('/admin/departments')->assertForbidden();
});

it('shows the users of a department', function () {
    $design = dptNew('Design', [$this->amra]);
    $props = $this->get('/admin/users?department_id='.strtoupper($design->id))->assertOk()->inertiaProps();
    expect(array_column($props['users']['data'], 'name'))->toBe(['Amra Demo'])->and($props['department'])->toBe($design->id)->and($props['departments'])->toBe([['id' => $design->id, 'name' => 'Design']]);
    // One that is gone shows everybody and says so by the choice.
    expect($this->get('/admin/users?department_id=01ARZ3NDEKTSV4RRFFQ69G5FAV')->inertiaProps('department'))->toBeNull();
});

it('does the same over the API', function () {
    $this->withToken(app(ApiTokens::class)->create($this->admin, 't', ['core:people'], 30)['secret']);
    app('auth')->forgetGuards();
    $id = $this->postJson('/api/v1/departments', ['name' => 'Design', 'lead_id' => $this->amra->id, 'people' => [$this->amra->id]])->assertCreated()->json('id');
    $this->getJson('/api/v1/departments')->assertOk()->assertExactJson(['data' => [['id' => $id, 'name' => 'Design', 'lead_id' => $this->amra->id, 'people' => [$this->amra->id]]]]);
    $this->getJson("/api/v1/users?department_id={$id}")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.department_id', $id);
    $this->getJson('/api/v1/users?department_id=01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    $this->putJson("/api/v1/departments/{$id}", ['name' => 'Design', 'people' => []])->assertOk()->assertJsonPath('people', []);
    $this->deleteJson("/api/v1/departments/{$id}")->assertNoContent();
    $this->deleteJson("/api/v1/departments/{$id}")->assertNotFound();
});

it('is in the data of a person and goes with the name', function () {
    $design = dptNew('Design', [$this->amra], $this->amra);
    expect(app(AccountRecords::class)->export($this->amra->refresh())['account'][0])->toMatchArray(['department' => 'Design', 'leads_departments' => ['Design']]);
    $this->amra->forceFill(['deactivated_at' => now()->subYears(20)])->save();
    $this->post("/admin/users/{$this->amra->id}/anonymize", ['name' => 'Amra Demo', 'reason' => 'asked for'])->assertSessionHasNoErrors();
    expect($this->amra->refresh()->anonymized_at)->not->toBeNull()->and($this->amra->department_id)->toBeNull()->and($design->refresh()->lead_id)->toBeNull();
});

it('asks once for many people', function () {
    $people = User::factory()->count(60)->create()->all();
    dptNew('Design', $people);
    DB::enableQueryLog();
    expect(count(app(Departments::class)->all()[0]['people']))->toBe(60)->and(count(DB::getQueryLog()))->toBeLessThan(4);
});
