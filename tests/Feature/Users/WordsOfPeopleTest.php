<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Privacy\PeopleData;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;

/* S-1813: skills and languages of a person. */

beforeEach(function () {
    $this->admin = wordsPerson('admin', 'Emir Admin');
    $this->amra = wordsPerson('employee', 'Amra Hodžić');
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function wordsPerson(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user->fresh();
}

/** @return list<string> names of the people the search finds */
function wordsFind(string $text): array
{
    return array_column(test()->get('/admin/users?q='.urlencode($text))->assertOk()->viewData('page')['props']['users']['data'], 'name');
}

it('notes skills and languages of a person, each once, and tells the audit log only that they changed (S-1813)', function () {
    $this->put("/admin/users/{$this->amra->id}/words", ['skills' => ['PHP', ' Laravel ', 'php'], 'languages' => ['Deutsch', 'Bosanski, ijekavica']])->assertSessionHasNoErrors()->assertRedirect();
    expect($this->amra->refresh()->skills)->toBe(['PHP', 'Laravel'])->and($this->amra->languages)->toBe(['Deutsch', 'Bosanski, ijekavica']);
    $entry = AuditEntry::query()->where('action', 'users.updated')->sole();
    expect($entry->contextData())->toEqual(['fields' => ['skills', 'languages']])->and((string) $entry->context)->not->toContain('PHP');

    // What is not sent stays, an empty list clears, and the same again is no change.
    $this->put("/admin/users/{$this->amra->id}/words", ['languages' => []])->assertSessionHasNoErrors();
    $this->put("/admin/users/{$this->amra->id}/words", ['languages' => []])->assertSessionHasNoErrors();
    expect($this->amra->refresh()->skills)->toBe(['PHP', 'Laravel'])->and($this->amra->languages)->toBe([])
        ->and(AuditEntry::query()->where('action', 'users.updated')->count())->toBe(2);

    $this->put("/admin/users/{$this->amra->id}/words", ['skills' => ["two\nlines"]])->assertSessionHasErrors('skills.0');
    $this->put("/admin/users/{$this->amra->id}/words", ['skills' => array_map(strval(...), range(1, 31))])->assertSessionHasErrors('skills');
    $this->put("/admin/users/{$this->amra->id}/words", ['skills' => [str_repeat('x', 61)]])->assertSessionHasErrors('skills.0');
});

it('finds people by name, address, skill and language, and suggests what is already used (S-1813)', function () {
    $this->amra->update(['email' => 'amra.h@example.test']);
    $this->put("/admin/users/{$this->amra->id}/words", ['skills' => ['Laravel'], 'languages' => ['German']])->assertSessionHasNoErrors();
    // Also the own account: a company of one notes its own.
    $this->put("/admin/users/{$this->admin->id}/words", ['skills' => ['laravel', 'Design 100%']])->assertSessionHasNoErrors()->assertRedirect();

    expect(wordsFind('german'))->toBe(['Amra Hodžić'])->and(wordsFind('Laravel'))->toBe(['Amra Hodžić', 'Emir Admin'])
        ->and(wordsFind('100%'))->toBe(['Emir Admin'])->and(wordsFind('%'))->toBe(['Emir Admin'])
        ->and(wordsFind('amra.h@'))->toBe(['Amra Hodžić'])->and(wordsFind('Emir'))->toBe(['Emir Admin'])->and(wordsFind('French'))->toBe([]);

    $this->get('/admin/users')->assertInertia(fn (AssertableInertia $page) => $page->missing('words')
        ->reloadOnly('words', fn (AssertableInertia $again) => $again->has('words.skills', 2)->where('words.skills.0', 'Design 100%')->where('words.languages', ['German'])->etc()));
});

it('lets only who manages people note them, in the own company (S-1813)', function () {
    $this->actingAs($this->amra)->put("/admin/users/{$this->amra->id}/words", ['skills' => ['Boss']])->assertForbidden();
    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn () => User::factory()->create());
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->put("/admin/users/{$foreign->id}/words", ['skills' => ['x']])->assertNotFound();
    expect(User::query()->whereNotNull('skills')->count())->toBe(0);
});

it('shows a person their own entries, exports them and takes them away with the name (S-1813)', function () {
    $this->put("/admin/users/{$this->amra->id}/words", ['skills' => ['Laravel'], 'languages' => ['German']])->assertSessionHasNoErrors();
    $this->actingAs($this->amra->fresh())->get('/settings/profile')->assertInertia(fn (AssertableInertia $page) => $page->where('skills', ['Laravel'])->where('languages', ['German']));

    $path = tempnam(sys_get_temp_dir(), 'words');
    file_put_contents($path, app(PeopleData::class)->export($this->amra->fresh(), $this->admin));
    $zip = new ZipArchive;
    $zip->open($path);
    $account = json_decode((string) $zip->getFromName('account.json'), true)['account'][0];
    $zip->close();
    unlink($path);
    expect($account['skills'])->toBe(['Laravel'])->and($account['languages'])->toBe(['German']);

    $this->amra->fresh()->forceFill(['deactivated_at' => now()])->save();
    app(PeopleData::class)->anonymize($this->amra->fresh(), 'Amra Hodžić', 'Asked for it', $this->admin);
    expect($this->amra->fresh()->skills)->toBe([])->and($this->amra->fresh()->languages)->toBe([]);
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->put("/admin/users/{$this->amra->id}/words", ['skills' => ['back']])->assertForbidden();
});

it('does the same over the API (S-1813)', function () {
    $token = app(ApiTokens::class)->create($this->admin, 't', ['core:people', 'core:read'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->patchJson("/api/v1/users/{$this->amra->id}", ['skills' => ['Laravel'], 'name' => 'Amra H.'])->assertOk()->assertJson(['name' => 'Amra H.', 'skills' => ['Laravel'], 'languages' => []]);
    // One refusal and nothing is changed.
    $this->patchJson("/api/v1/users/{$this->amra->id}", ['skills' => ['Lost'], 'name' => ''])->assertUnprocessable();
    expect($this->amra->fresh()->skills)->toBe(['Laravel']);
    $this->patchJson("/api/v1/users/{$this->admin->id}", ['languages' => ['Bosanski']])->assertOk();
    $this->getJson('/api/v1/users?q=lara')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $this->amra->id);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/me')->assertOk()->assertJson(['skills' => [], 'languages' => ['Bosanski']]);
});
