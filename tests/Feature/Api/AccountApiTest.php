<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Doctor\Doctor;
use App\Http\Middleware\GuardApiRequest;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\NotificationPreferences;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/*
 * S-1871: the own account, the notices, the system check and the license by API.
 */
beforeEach(function () {
    $this->emir = acPerson('admin', 'Emir');
});

function acPerson(string $role, string $name): User
{
    $person = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en']);
    app(RoleManager::class)->assign($person, Role::query()->where('key', $role)->firstOrFail());

    return $person;
}

/**
 * @param  list<string>  $scopes
 * @return array<string, string>
 */
function acToken(User $by, array $scopes): array
{
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($by, 'account', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

it('gives the last system check and asks for a new one, for the company of the operator (S-1871)', function () {
    $token = acToken($this->emir, ['core:admin']);
    $this->getJson('/api/v1/doctor', $token)->assertOk()->assertExactJson(['checked_at' => null, 'findings' => []]);
    $this->postJson('/api/v1/doctor', [], $token)->assertStatus(202)->assertExactJson(['requested' => true]);
    expect(Cache::get(Doctor::REQUESTED_KEY))->toBeTrue()->and(AuditEntry::query()->where('action', 'doctor.requested')->sole()->contextData())->toHaveKey('api_token');

    app(Doctor::class)->run(store: true);
    $this->postJson('/api/v1/doctor/mail', [], $token)->assertOk()->assertExactJson(['sent' => true]);
    expect(AuditEntry::query()->where('action', 'doctor.test_mail')->sole()->contextData())->toMatchArray(['sent' => true]);
    $found = $this->getJson('/api/v1/doctor', $token)->assertOk();
    expect($found->json('checked_at'))->toBeString()->and($found->json('findings.0'))->toHaveKeys(['check', 'severity', 'ok', 'title', 'detail', 'fix']);

    // With a second company and none named as the operator nobody sees it.
    Tenant::factory()->create();
    Cache::forget(Doctor::REQUESTED_KEY);
    foreach ([['get', 'doctor'], ['post', 'doctor'], ['post', 'doctor/mail'], ['get', 'license']] as [$method, $path]) {
        $this->{"{$method}Json"}("/api/v1/{$path}", ...($method === 'get' ? [$token] : [[], $token]))->assertNotFound();
    }
    expect(Cache::has(Doctor::REQUESTED_KEY))->toBeFalse();
});

it('says what the license allows, never the license itself (S-1871)', function () {
    $answer = $this->getJson('/api/v1/license', acToken($this->emir, ['core:admin']))->assertOk()
        ->assertJson(['edition' => 'community', 'status' => null, 'expires_at' => null, 'allowed' => ['full' => null, 'light' => null]]);
    expect($answer->json('used.full'))->toBeGreaterThan(0)->and(array_keys($answer->json()))->not->toContain('license', 'token', 'instance_id');
    // As the page, which asks for the password: not for an app.
    expect(GuardApiRequest::needsPerson(Route::getRoutes()->getByName('api.v1.license.show')))->toBeTrue();
});

it('changes language, format, zone and look of the person themselves and of nobody else (S-1871)', function () {
    $amra = acPerson('admin', 'Amra');
    $token = acToken($amra, ['core:read', 'core:write']);
    $this->patchJson('/api/v1/me', ['locale' => 'bs', 'timezone' => 'Europe/Berlin', 'compact' => true], $token)->assertOk()
        ->assertJson(['id' => $amra->id, 'locale' => 'bs', 'compact' => true, 'format' => ['timeZone' => 'Europe/Berlin']]);
    expect($amra->refresh()->only(['locale', 'timezone', 'compact']))->toBe(['locale' => 'bs', 'timezone' => 'Europe/Berlin', 'compact' => true])
        ->and($this->emir->refresh()->locale)->toBe('en')
        ->and(AuditEntry::query()->where('action', 'users.profile_updated')->sole()->contextData()['fields'])->toEqualCanonicalizing(['locale', 'timezone', 'compact']);
    // What is left out stays, and null is what the company has.
    $this->patchJson('/api/v1/me', ['timezone' => null], $token)->assertOk()->assertJsonPath('locale', 'bs')->assertJsonPath('compact', true);
    expect($amra->refresh()->timezone)->toBeNull();

    $before = $amra->only(['name', 'email', 'password', 'user_type']);
    foreach ([['email' => 'other@example.com'], ['password' => 'x'], ['name' => 'X'], ['locale' => 'bs', 'user_type' => 'full']] as $body) {
        $this->patchJson('/api/v1/me', $body, $token)->assertUnprocessable()->assertJsonValidationErrors([array_key_last($body)]);
    }
    $this->patchJson('/api/v1/me', [], $token)->assertUnprocessable();
    $this->patchJson('/api/v1/me', ['locale' => 'tlh'], $token)->assertUnprocessable();
    $this->patchJson('/api/v1/me', ['compact' => null], $token)->assertUnprocessable();
    expect($amra->refresh()->only(['name', 'email', 'password', 'user_type']))->toEqual($before);
    $this->patchJson('/api/v1/me', ['compact' => false], acToken($amra, ['core:read']))->assertForbidden();
});

it('lets the person choose what comes by mail, and never without the mandatory kinds (S-1871)', function () {
    $token = acToken($this->emir, ['core:read', 'core:write']);
    $kinds = $this->getJson('/api/v1/me/notifications', $token)->assertOk()->assertJsonPath('mail', true)->json('types');
    $free = array_values(array_filter($kinds, fn (array $k): bool => ! $k['mandatory']));
    $must = array_values(array_filter($kinds, fn (array $k): bool => $k['mandatory']));
    expect($free)->not->toBe([])->and($must)->not->toBe([]);

    $now = collect($this->putJson('/api/v1/me/notifications', ['frequency' => [$free[0]['type'] => 'off', $must[0]['type'] => 'off']], $token)->assertOk()->json('types'))->pluck('frequency', 'type');
    expect($now[$free[0]['type']])->toBe('off')->and($now[$must[0]['type']])->toBe('instant');
    foreach (array_slice($free, 1) as $other) {
        expect($now[$other['type']])->toBe($other['frequency']);
    }
    $this->putJson('/api/v1/me/notifications', ['frequency' => ['no_such_kind' => 'off']], $token)->assertUnprocessable();
    $this->putJson('/api/v1/me/notifications', ['frequency' => [$free[0]['type'] => 'weekly']], $token)->assertUnprocessable();
    // Another person keeps theirs.
    $other = collect(app(NotificationPreferences::class)->of(acPerson('employee', 'Selma')))->pluck('frequency', 'type');
    expect($other[$free[0]['type']])->toBe($free[0]['frequency']);
});

it('marks one notice as read, only an own one (S-1871)', function () {
    $selma = acPerson('employee', 'Selma');
    [$mine, $theirs] = array_map(fn (User $u): AppNotification => AppNotification::query()->create(['user_id' => $u->id, 'type' => 'users.x', 'data' => ['message' => 'core:users.deleted']]), [$this->emir, $selma]);
    $token = acToken($this->emir, ['core:write']);
    $this->postJson("/api/v1/notifications/{$mine->id}/read", [], $token)->assertNoContent();
    $at = $mine->refresh()->read_at;
    $this->travel(5)->minutes();
    $this->postJson("/api/v1/notifications/{$mine->id}/read", [], $token)->assertNoContent();
    expect($at)->not->toBeNull()->and($mine->refresh()->read_at->equalTo($at))->toBeTrue();
    $this->postJson("/api/v1/notifications/{$theirs->id}/read", [], $token)->assertNotFound();
    expect($theirs->refresh()->read_at)->toBeNull();
});

it('deletes a person nothing hangs on, and says to deactivate the others (S-1871)', function () {
    $token = acToken($this->emir, ['core:people']);
    $wrong = acPerson('employee', 'Wrong Address');
    $this->deleteJson("/api/v1/users/{$wrong->id}", [], $token)->assertNoContent();
    expect(User::query()->find($wrong->id))->toBeNull()->and(AuditEntry::query()->where('action', 'users.deleted')->count())->toBe(1);
    $this->deleteJson("/api/v1/users/{$wrong->id}", [], $token)->assertNotFound();
    // The person themselves is nobody to change here, and a token without the scope does nothing.
    $this->deleteJson("/api/v1/users/{$this->emir->id}", [], $token)->assertForbidden();
    $selma = acPerson('employee', 'Selma');
    $this->deleteJson("/api/v1/users/{$selma->id}", [], acToken($this->emir, ['core:admin']))->assertForbidden();
    expect(User::query()->find($selma->id))->not->toBeNull()
        ->and(GuardApiRequest::needsPerson(Route::getRoutes()->getByName('api.v1.users.destroy')))->toBeTrue();
});
