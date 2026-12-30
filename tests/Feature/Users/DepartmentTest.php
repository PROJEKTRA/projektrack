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
use App\Modules\TenantModules;
use App\Privacy\AccountRecords;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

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
    // Read without Emir, so he stays; without what was read the list is the whole one.
    $this->putJson("/api/v1/departments/{$id}", ['name' => 'Design', 'people' => [$this->amra->id, $this->emir->id]])->assertOk();
    $this->putJson("/api/v1/departments/{$id}", ['name' => 'Design', 'people' => [], 'people_before' => [$this->amra->id]])->assertOk()->assertJsonPath('people', [$this->emir->id]);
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

it('knows a name in any letters in every database, also when somebody was faster (review of 0.29, L4)', function () {
    $taken = ['name' => __('validation.unique', ['attribute' => __('validation.attributes.name', [], 'bs')], 'bs')];
    $design = dptNew('Čista Design', []);
    $this->post('/admin/departments', ['name' => 'čista DESIGN', 'people' => []])->assertSessionHasErrors($taken);
    // Its own name in other letters is no second one.
    $this->put("/admin/departments/{$design->id}", ['name' => 'čista design', 'people' => []])->assertSessionHasNoErrors();
    Department::creating(fn (Department $d) => DB::table('departments')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id, 'name' => $d->name]));
    $this->post('/admin/departments', ['name' => 'Sales', 'people' => []])->assertSessionHasErrors($taken);
    expect(Department::query()->pluck('name')->all())->toBe(['čista design']);
});

it('keeps what somebody else saved while the window was open (review of 0.29, L5)', function () {
    [$lena, $dina] = [dptUser('employee', 'Lena Demo'), dptUser('employee', 'Dina Demo')];
    $design = dptNew('Design', [$this->amra, $lena, $dina]);
    $seen = collect($this->get('/admin/departments')->assertOk()->inertiaProps('departments'))->firstWhere('id', $design->id)['people'];
    // Meanwhile Emir comes in and Dina goes to another one.
    app(Departments::class)->save($this->admin, $design->id, ['name' => 'Design', 'people' => [$this->amra->id, $lena->id, $dina->id, $this->emir->id]]);
    dptNew('Sales', [$dina]);

    $this->put("/admin/departments/{$design->id}", ['name' => 'Design 2', 'lead_id' => null, 'people' => array_values(array_diff($seen, [$lena->id])), 'people_before' => array_map(strtoupper(...), $seen)])->assertSessionHasNoErrors();
    expect(collect(app(Departments::class)->all())->map(fn (array $d): array => [$d['name'], $d['people']])->all())
        ->toBe([['Design 2', [$this->amra->id, $this->emir->id]], ['Sales', [$dina->id]]])
        ->and($lena->refresh()->department_id)->toBeNull();
    $entry = AuditEntry::query()->where('action', 'departments.updated')->orderByDesc('seq')->firstOrFail();
    expect($entry->contextData())->toEqual(['name' => 'Design 2', 'lead_id' => null, 'in' => [], 'out' => [$lena->id]]);
    $this->put("/admin/departments/{$design->id}", ['name' => 'Design 2', 'people' => [], 'people_before' => 'x'])->assertSessionHasErrors('people_before');
});

it('writes nothing to a department that somebody deleted meanwhile (retest of 0.29, S4)', function (Closure $do, string $action) {
    $design = dptNew('Design', [$this->emir]);
    // Deleted by somebody else after it was read, before anything is written.
    $gone = false;
    Event::listen(TransactionBeginning::class, function () use ($design, &$gone): void {
        if (! $gone) {
            $gone = true;
            DB::table('departments')->where('id', $design->id)->delete();
        }
    });
    expect(fn () => $do($design))->toThrow(ModelNotFoundException::class)
        ->and($gone)->toBeTrue()
        ->and($this->amra->refresh()->department_id)->toBeNull()
        ->and(AuditEntry::query()->where('action', $action)->count())->toBe(0);
})->with([
    'saved' => [fn (Department $d) => app(Departments::class)->save(test()->admin, $d->id, ['name' => 'Design 2', 'people' => [test()->amra->id, test()->emir->id]]), 'departments.updated'],
    'deleted again' => [fn (Department $d) => app(Departments::class)->delete(test()->admin, $d->id), 'departments.deleted'],
]);

it('takes all people of a new department, whatever is said to have been in it before (retest of 0.29, S7)', function () {
    $this->post('/admin/departments', ['name' => 'Design', 'people' => [$this->amra->id], 'people_before' => [$this->amra->id]])->assertSessionHasNoErrors();
    expect($this->amra->refresh()->department_id)->toBe(Department::query()->sole()->id);
    $this->withToken(app(ApiTokens::class)->create($this->admin, 't', ['core:people'], 30)['secret']);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/departments', ['name' => 'Sales', 'people' => [$this->emir->id], 'people_before' => [$this->emir->id]])->assertCreated()->assertJsonPath('people', [$this->emir->id]);
});

it('comes back to the same department, search and page after an action (review of 0.29, L6)', function () {
    $design = dptNew('Design', [$this->amra, $this->emir]);
    $list = url("/admin/users?department_id={$design->id}&q=Demo");
    $this->get($list)->assertOk();
    $role = Role::query()->where('key', 'employee')->sole()->id;
    $this->put("/admin/users/{$this->amra->id}", ['roles' => [$role]])->assertSessionHasNoErrors()->assertRedirect($list);
    $this->post("/admin/users/{$this->amra->id}/deactivate")->assertRedirect($list);
    $this->post("/admin/users/{$this->amra->id}/reactivate")->assertRedirect($list);
    $this->post('/admin/users', ['name' => 'New Demo', 'email' => 'new@example.test', 'roles' => [$role]])->assertSessionHasNoErrors()->assertRedirect($list);
    // From another page the whole list opens.
    $this->get('/admin/departments')->assertOk();
    $this->post("/admin/users/{$this->amra->id}/deactivate")->assertRedirect(url('/admin/users'));
});

it('shows the page before when the last person of a page is gone (review of 0.29, L6)', function () {
    $people = User::factory()->count(100)->create(['name' => 'Demo'])->all();
    $last = User::factory()->create(['name' => 'Zzz']);
    $design = dptNew('Design', [...$people, $last]);
    $list = url("/admin/users?department_id={$design->id}&page=2");
    expect(array_column($this->get($list)->assertOk()->inertiaProps('users.data'), 'id'))->toBe([$last->id]);
    $this->delete("/admin/users/{$last->id}")->assertSessionHasNoErrors()->assertRedirect($list);
    $this->get($list)->assertRedirect("/admin/users?department_id={$design->id}&page=1");
});

it('makes nobody the head of a department by their own hand without the right to see what the head sees', function () {
    app(TenantModules::class)->enable('timesheets');
    $refused = __('core:departments.not_yourself');
    $this->post('/admin/departments', ['name' => 'Design', 'lead_id' => $this->admin->id, 'people' => [$this->amra->id]])->assertSessionHasErrors(['lead_id' => $refused]);
    // Somebody else as head is a choice for others.
    $this->post('/admin/departments', ['name' => 'Design', 'lead_id' => $this->emir->id, 'people' => [$this->amra->id]])->assertSessionHasNoErrors();
    $design = Department::query()->sole();
    $this->put("/admin/departments/{$design->id}", ['name' => 'Design', 'lead_id' => $this->admin->id, 'people' => [$this->amra->id]])->assertSessionHasErrors('lead_id');
    // Made head by another person: the name may change, but nobody comes in by the own hand.
    $design->forceFill(['lead_id' => $this->admin->id])->save();
    $this->put("/admin/departments/{$design->id}", ['name' => 'Studio', 'lead_id' => $this->admin->id, 'people' => [$this->amra->id]])->assertSessionHasNoErrors();
    $this->put("/admin/departments/{$design->id}", ['name' => 'Studio', 'lead_id' => $this->admin->id, 'people' => [$this->amra->id, $this->emir->id]])->assertSessionHasErrors(['people' => $refused]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['timesheets.view_utilization']);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin->fresh())->put("/admin/departments/{$design->id}", ['name' => 'Studio', 'lead_id' => $this->admin->id, 'people' => [$this->amra->id, $this->emir->id]])->assertSessionHasNoErrors();
});

it('keeps since when somebody is in a department, one entry a day, and begins with those of today', function () {
    $this->travelTo('2027-03-31 23:30:00');
    $design = dptNew('Design', [$this->amra, $this->emir]);
    $stays = fn (): array => DB::table('department_stays')->where('user_id', $this->amra->id)->orderBy('valid_from')->get(['department_id', 'valid_from'])->map(fn (object $s): array => [$s->department_id, substr($s->valid_from, 0, 10)])->all();
    $today = now($this->tenant->timezone)->toDateString();
    expect($stays())->toBe([[$design->id, $today]]);
    // A change on the same day is not a second one.
    app(Departments::class)->save($this->admin, $design->id, ['name' => 'Design', 'lead_id' => null, 'people' => [$this->emir->id]]);
    expect($stays())->toBe([[null, $today]]);
    $this->travelTo('2027-05-05 09:00:00');
    $sales = dptNew('Sales', [$this->amra]);
    app(Departments::class)->delete($this->admin, $sales->id);
    expect($stays())->toBe([[null, $today], [null, '2027-05-05']]);
    expect(app(AccountRecords::class)->export($this->emir->fresh())['departments'])->toBe([['department' => 'Design', 'from' => $today]]);

    // The update takes over who is where, for all the time before.
    $migration = require database_path('migrations/2027_03_02_090000_create_department_stays_table.php');
    $migration->down();
    $migration->up();
    expect(DB::table('department_stays')->get(['tenant_id', 'user_id', 'department_id', 'valid_from'])->map(fn (object $s): array => [...(array) $s, 'valid_from' => substr($s->valid_from, 0, 10)])->all())
        ->toEqual([['tenant_id' => $this->tenant->id, 'user_id' => $this->emir->id, 'department_id' => $design->id, 'valid_from' => '1970-01-01']]);
});
