<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvitationLink;
use App\Users\PeopleList;
use App\Users\SendInvitation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * S-1801: many people invited from one file, looked at first.
 */

beforeEach(function () {
    Notification::fake();
    $this->admin = listPerson('admin');
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin);
});

function listPerson(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user->fresh();
}

function peopleFile(string ...$lines): UploadedFile
{
    return UploadedFile::fake()->createWithContent('people.csv', implode("\n", ['name;email;role', ...$lines]));
}

it('shows what would happen and sends nothing', function () {
    User::factory()->create(['email' => 'there@example.test']);
    $this->post('/admin/users/list/check', ['file' => peopleFile('Ana;ANA@example.test;employee', 'There;there@example.test;employee', 'Ben;ben@example.test;captain', 'Ana again;ana@example.test;employee', 'Cid;no address;employee', 'Dora;dora@example.test;')])
        ->assertRedirect()->assertSessionHasNoErrors();

    $result = session('inertia.flash_data')['peopleList'];
    expect($result)->toMatchArray(['rows' => 6, 'new' => 1, 'known' => 1, 'failed' => 4, 'missing' => 0])
        ->and(array_column($result['items'], 'status', 'row'))->toBe([2 => 'new', 3 => 'known', 4 => 'error', 5 => 'error', 6 => 'error', 7 => 'error'])
        ->and($result['items'][2]['messages'])->toBe([__('core:users.list_role_unknown', ['role' => 'captain'])])
        ->and($result['items'][3]['messages'])->toBe([__('core:users.list_twice', ['row' => 2])])
        ->and(User::query()->where('email', 'ana@example.test')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('invites everybody new with the mail of a single invitation, one after the other', function () {
    Queue::fake();
    $this->post('/admin/users/list', ['file' => peopleFile('Ana;ana@example.test;Employee, project_lead', 'Ben;ben@example.test;zaposlenik')])->assertRedirect('/admin/users')->assertSessionHasNoErrors();

    $ana = User::query()->where('email', 'ana@example.test')->sole();
    expect($ana->name)->toBe('Ana')->and($ana->asks_profile)->toBeTrue()
        ->and($ana->roles()->pluck('key')->sort()->values()->all())->toBe(['employee', 'project_lead']);
    Queue::assertPushed(SendInvitation::class, 2);
    Notification::assertNothingSent();

    Queue::pushed(SendInvitation::class)->each(fn (SendInvitation $job) => app()->call([$job, 'handle']));
    Notification::assertSentTo($ana, InvitationLink::class);
    // The same file again: everybody is there, nobody gets a second mail.
    $this->post('/admin/users/list', ['file' => peopleFile('Ana;ana@example.test;employee')])->assertSessionHasErrors(['file' => __('core:users.list_none')]);
    Queue::assertPushed(SendInvitation::class, 2);
});

it('takes the same list as a spreadsheet (S-1795, S-1801)', function () {
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([['name', 'email', 'role'], ['Ana', 'ana@example.test', 'employee'], ['Ben', 'no address', 'employee']]);
    ob_start();
    (new Xlsx($book))->save('php://output');
    $this->post('/admin/users/list/check', ['file' => UploadedFile::fake()->createWithContent('people.xlsx', (string) ob_get_clean())])->assertRedirect()->assertSessionHasNoErrors();

    expect(session('inertia.flash_data')['peopleList'])->toMatchArray(['rows' => 2, 'new' => 1, 'failed' => 1]);
});

it('sends no mail to somebody who left before their turn', function () {
    Queue::fake();
    $this->post('/admin/users/list', ['file' => peopleFile('Ana;ana@example.test;employee')])->assertSessionHasNoErrors();
    User::query()->where('email', 'ana@example.test')->sole()->forceFill(['deactivated_at' => now()])->save();
    Queue::pushed(SendInvitation::class)->each(fn (SendInvitation $job) => app()->call([$job, 'handle']));
    Notification::assertNothingSent();
});

it('invites nobody when the plan has too few places, and says how many are missing', function () {
    $this->tenant->forceFill(['max_users' => User::query()->count() + 1])->save();
    $file = fn () => peopleFile('Ana;ana@example.test;employee', 'Ben;ben@example.test;employee', 'Cid;cid@example.test;employee');
    $this->post('/admin/users/list/check', ['file' => $file()])->assertSessionHasNoErrors();
    expect(session('inertia.flash_data')['peopleList']['missing'])->toBe(2);
    $this->post('/admin/users/list', ['file' => $file()])->assertSessionHasErrors(['file' => __('core:users.plan_short', ['count' => 2])]);
    expect(User::query()->where('email', 'like', '%@example.test')->whereIn('name', ['Ana', 'Ben', 'Cid'])->count())->toBe(0);
});

it('takes no role that holds more than the person who invites', function () {
    $role = Role::query()->create(['key' => 'office', 'name' => 'Office, small'])->refresh();
    app(RoleManager::class)->grant($role, ['core.users.manage'], $this->admin);
    $office = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($office, $role);
    auth()->logout();
    $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($office->fresh());

    $this->post('/admin/users/list/check', ['file' => peopleFile('Ana;ana@example.test;admin', 'Ben;ben@example.test;Office, small')])->assertSessionHasNoErrors();
    $items = session('inertia.flash_data')['peopleList']['items'];
    expect($items[0]['status'])->toBe('error')->and($items[0]['messages'])->toHaveCount(1)
        // A name with a comma in it is one role.
        ->and($items[1]['status'])->toBe('new');
});

it('refuses a file without the headings, with too many rows and people without the right', function () {
    $this->post('/admin/users/list/check', ['file' => UploadedFile::fake()->createWithContent('p.csv', "name;phone\nAna;1")])->assertSessionHasErrors('file');
    $this->post('/admin/users/list/check', ['file' => peopleFile(...array_map(fn (int $i): string => "P{$i};p{$i}@example.test;employee", range(1, PeopleList::MAX_ROWS + 1)))])
        ->assertSessionHasErrors(['file' => __('core:table.too_many', ['max' => PeopleList::MAX_ROWS])]);
    auth()->logout();
    $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs(listPerson('employee'));
    $this->post('/admin/users/list/check', ['file' => peopleFile('Ana;ana@example.test;employee')])->assertForbidden();
    $this->post('/admin/users/list', ['file' => peopleFile('Ana;ana@example.test;employee')])->assertForbidden();
});

it('asks again for the invitations, not for the look', function () {
    $this->answersConfirmations = false;
    $this->post('/admin/users/list/check', ['file' => peopleFile('Ana;ana@example.test;employee')])->assertSessionHasNoErrors();
    $this->post('/admin/users/list', ['file' => peopleFile('Ana;ana@example.test;employee')]);
    expect(User::query()->where('email', 'ana@example.test')->exists())->toBeFalse();
});

it('does the same by the API, with a trial run', function () {
    Queue::fake();
    $token = app(ApiTokens::class)->create($this->admin, 'People', ['core:people'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->post('/api/v1/users/list', ['file' => peopleFile('Ana;ana@example.test;employee'), 'preview' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJson(['new' => 1, 'missing' => 0]);
    expect(User::query()->where('email', 'ana@example.test')->exists())->toBeFalse();
    $this->withToken($token)->post('/api/v1/users/list', ['file' => peopleFile('Ana;ana@example.test;employee')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('items.0.status', 'new');
    Queue::assertPushed(SendInvitation::class, 1);
});

it('locks the company before it looks who is there', function () {
    DB::enableQueryLog();
    app(PeopleList::class)->invite("name;email;role\nAna;ana@example.test;employee", $this->admin);
    $tables = array_values(array_filter(array_map(fn (array $q): string => preg_match('/from ["`](tenants|users)["`]/', $q['query'], $m) === 1 ? $m[1] : '', DB::getQueryLog())));
    expect($tables[0])->toBe('tenants');
});

it('takes ten lists in an hour, by the page and the API together (security review)', function () {
    Queue::fake();
    foreach (range(1, 10) as $i) {
        app(PeopleList::class)->invite("name;email;role\nP;p{$i}@example.test;employee", $this->admin);
    }
    $this->post('/admin/users/list', ['file' => peopleFile('Ana;ana@example.test;employee')])->assertStatus(429);
    expect(User::query()->where('email', 'ana@example.test')->exists())->toBeFalse();
    $this->travel(61)->minutes();
    app(PeopleList::class)->invite("name;email;role\nAna;ana@example.test;employee", $this->admin);
    expect(User::query()->where('email', 'ana@example.test')->exists())->toBeTrue();
});

it('changes the address by the API only while the invitation is unused (security review)', function () {
    $token = app(ApiTokens::class)->create($this->admin, 'People', ['core:people'], 30)['secret'];
    $there = User::factory()->create(['email' => 'there@example.test']);
    app('auth')->forgetGuards();
    $this->withToken($token)->patchJson("/api/v1/users/{$there->id}", ['email' => 'other@example.test'])->assertUnprocessable()->assertJsonValidationErrors(['email' => __('core:users.email_page')]);
    $this->patchJson('/api/v1/users/'.strtoupper($there->id), ['email' => 'other@example.test'])->assertUnprocessable();
    $this->patchJson("/api/v1/users/{$there->id}", ['name' => 'New Name'])->assertOk()->assertJsonPath('email', 'there@example.test');
    $new = $this->postJson('/api/v1/users', ['name' => 'Ana', 'email' => 'anna@example.test', 'roles' => [Role::query()->where('key', 'employee')->sole()->id]])->assertCreated()->json('id');
    $this->patchJson("/api/v1/users/{$new}", ['email' => 'ana@example.test'])->assertOk()->assertJsonPath('email', 'ana@example.test');
});

it('keeps the last administrator and the places of the plan by the API, and ends what a leaver had open', function () {
    $second = listPerson('admin');
    $token = app(ApiTokens::class)->create($second, 'People', ['core:people'], 30)['secret'];
    $open = app(ApiTokens::class)->create($this->admin, 'Mine', ['core:people'], 30);
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertOk()->assertJsonPath('active', false);
    expect($open['token']->fresh())->toBeNull()->and(AuditEntry::query()->where('action', 'users.deactivated')->sole()->actor_id)->toBe($second->id);

    $this->tenant->forceFill(['max_users' => User::query()->whereNull('deactivated_at')->count()])->save();
    $this->postJson("/api/v1/users/{$this->admin->id}/reactivate")->assertUnprocessable();
    $this->postJson('/api/v1/users', ['name' => 'Ana', 'email' => 'ana@example.test', 'roles' => []])->assertUnprocessable();
    expect(User::query()->where('email', 'ana@example.test')->exists())->toBeFalse();
});
