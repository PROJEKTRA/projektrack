<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Branding\Brand;
use App\Http\Middleware\GuardApiRequest;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * S-1870: settings, brand and languages by API, with the checks of their pages.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->emir = User::factory()->withTwoFactor()->create(['name' => 'Emir', 'locale' => 'en']);
    app(RoleManager::class)->assign($this->emir, Role::query()->where('key', 'admin')->firstOrFail());
});

/** @param list<string> $scopes */
function suToken(User $by, array $scopes = ['core:admin']): array
{
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($by, 'setup', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

function suSetting(string $key): mixed
{
    app()->forgetScopedInstances();

    return app(Settings::class)->get($key);
}

it('changes one setting and leaves the others (S-1870)', function () {
    app(Settings::class)->save('core', ['external_share_domains' => 'example.com'], $this->emir, only: true);
    $before = suSetting('core.timezone');
    $answer = $this->putJson('/api/v1/settings/core', ['external_share_domains' => 'example.org'], suToken($this->emir))->assertOk()->assertJsonPath('values.external_share_domains', 'example.org');
    expect($answer->json('changed'))->toBe(['external_share_domains'])->and(suSetting('core.external_share_domains'))->toBe('example.org')->and(suSetting('core.timezone'))->toBe($before);
    $said = AuditEntry::query()->where('action', 'settings.changed')->orderByDesc('seq')->firstOrFail()->contextData();
    expect($said['keys'])->toBe(['external_share_domains'])->and($said)->toHaveKey('api_token');
});

it('refuses a key that does not exist and a value that cannot be, and keeps nothing (S-1870)', function () {
    $token = suToken($this->emir);
    $this->putJson('/api/v1/settings/core', ['external_share_domains' => 'example.org', 'made_up' => 1], $token)->assertUnprocessable()->assertJsonValidationErrors('made_up');
    $this->putJson('/api/v1/settings/core', ['external_share_domains' => 'example.org', 'confirmation_minutes' => 'soon'], $token)->assertUnprocessable()->assertJsonValidationErrors('confirmation_minutes');
    $this->putJson('/api/v1/settings/core', [], $token)->assertUnprocessable();
    $this->putJson('/api/v1/settings/nothing', ['a' => 1], $token)->assertNotFound();
    expect(suSetting('core.external_share_domains'))->not->toBe('example.org')->and(AuditEntry::query()->where('action', 'settings.changed')->count())->toBe(0);
});

it('leaves to the page what the page asks a confirmation for (S-1870)', function () {
    app(TenantModules::class)->enable('invoices');
    app()->forgetScopedInstances();
    $all = app(Settings::class)->definitions();
    $secrets = [];
    foreach ($all as $component => $definitions) {
        foreach ($definitions as $definition) {
            if ($definition->secret) {
                $secrets[] = [$component, $definition->name, 'a new secret'];
            }
        }
    }
    $token = suToken($this->emir);
    foreach ([['core', 'own_approval', true], ['core', 'confirmation_minutes', 60], ['invoices', 'iban', 'DE89 3704 0044 0532 0130 00'], ...$secrets] as [$component, $key, $value]) {
        $answer = $this->putJson("/api/v1/settings/{$component}", [$key => $value], $token)->assertUnprocessable()->assertJsonValidationErrors($key);
        expect($answer->json("errors.{$key}.0"))->toContain('/admin/settings');
    }
    expect(suSetting('invoices.iban'))->toBeNull();
    // The other way they can be changed.
    app(Settings::class)->save('core', ['own_approval' => true], $this->emir, only: true);
    $this->putJson('/api/v1/settings/core', ['own_approval' => false, 'confirmation_minutes' => 5], $token)->assertOk();
    expect(suSetting('core.own_approval'))->toBeFalse();
});

it('shows and changes the brand, one thing at a time (S-1870)', function () {
    $token = suToken($this->emir);
    $this->putJson('/api/v1/brand', ['product_name' => 'Acme Work', 'primary_color' => '#AA3300'], $token)->assertOk();
    $this->putJson('/api/v1/brand', ['primary_color' => '#003366'], $token)->assertOk()->assertJson(['product_name' => 'Acme Work', 'primary_color' => '#003366', 'logo' => false, 'icon' => false]);
    $this->getJson('/api/v1/brand', $token)->assertOk()->assertJson(['product_name' => 'Acme Work', 'email_sender_name' => null]);
    $this->putJson('/api/v1/brand', ['product_name' => '<b>x</b>'], $token)->assertUnprocessable();
    $this->putJson('/api/v1/brand', ['product_name' => null], $token)->assertOk()->assertJson(['product_name' => null, 'primary_color' => '#003366']);
});

it('takes a logo and an icon with the checks of the page, and lets them go (S-1870)', function () {
    $token = suToken($this->emir);
    $send = fn (string $what, UploadedFile $file) => $this->post("/api/v1/brand/{$what}", ['file' => $file], [...$token, 'Accept' => 'application/json']);
    $send('logo', UploadedFile::fake()->createWithContent('logo.png', '<script>'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $send('icon', UploadedFile::fake()->image('wide.png', 64, 32))->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->postJson('/api/v1/brand/logo', [], $token)->assertUnprocessable();
    expect(StoredFile::query()->count())->toBe(0);

    $send('logo', UploadedFile::fake()->image('logo.png', 200, 50))->assertOk()->assertJson(['logo' => true, 'icon' => false]);
    $send('icon', UploadedFile::fake()->image('icon.png', 64, 64))->assertOk()->assertJson(['logo' => true, 'icon' => true]);
    // A new one takes the place of the old one.
    $send('logo', UploadedFile::fake()->image('other.png', 200, 50))->assertOk();
    expect(StoredFile::query()->count())->toBe(2);
    $this->deleteJson('/api/v1/brand/logo', [], $token)->assertOk()->assertJson(['logo' => false, 'icon' => true]);
    $this->deleteJson('/api/v1/brand/icon', [], $token)->assertOk()->assertJson(['logo' => false, 'icon' => false]);
    app()->forgetScopedInstances();
    expect(StoredFile::query()->count())->toBe(0)->and(app(Brand::class)->profile()?->logo_file_id)->toBeNull();
});

it('copies a language, takes its words as a file and offers it (S-1870)', function () {
    $token = suToken($this->emir);
    $this->postJson('/api/v1/languages', ['from' => 'en', 'locale' => 'en-ac', 'name' => 'Acme English', 'direction' => 'ltr'], $token)->assertCreated();
    $rows = $this->getJson('/api/v1/languages', $token)->assertOk()->json('data');
    $own = array_find($rows, fn (array $row): bool => $row['name'] === 'Acme English');
    expect($own['kind'])->toBe('custom');
    $locale = $own['locale'];
    $file = UploadedFile::fake()->createWithContent('words.json', (string) json_encode(['core:common.save' => 'Keep it']));
    $this->post("/api/v1/languages/{$locale}/import", ['file' => $file], [...$token, 'Accept' => 'application/json'])->assertOk()->assertExactJson(['imported' => 1]);
    expect($this->getJson("/api/v1/languages/{$locale}/export", $token)->assertOk()->json('messages')['core:common.save'])->toBe('Keep it');
    $this->post("/api/v1/languages/{$locale}/import", ['file' => UploadedFile::fake()->createWithContent('words.json', 'no')], [...$token, 'Accept' => 'application/json'])->assertUnprocessable();
    $this->patchJson("/api/v1/languages/{$locale}", ['active' => false], $token)->assertOk();
    expect(array_find($this->getJson('/api/v1/languages', $token)->json('data'), fn (array $row): bool => $row['locale'] === $locale)['active'])->toBeFalse();
    $this->patchJson('/api/v1/languages/zz', ['active' => true], $token)->assertUnprocessable();
});

it('keeps an own text for one string and gives the shipped one back (S-1870)', function () {
    $token = suToken($this->emir);
    $this->putJson('/api/v1/languages/en/strings', ['identifier' => 'core:common.save', 'value' => 'Keep'], $token)->assertOk();
    $this->getJson('/api/v1/languages/en/strings?filter=customized', $token)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.override', 'Keep');
    $this->putJson('/api/v1/languages/en/strings', ['identifier' => 'core:made.up', 'value' => 'x'], $token)->assertUnprocessable();
    $this->deleteJson('/api/v1/languages/en/strings', ['identifier' => 'core:common.save'], $token)->assertOk();
    $this->getJson('/api/v1/languages/en/strings?filter=customized', $token)->assertJsonPath('total', 0);
});

it('asks for the scope and the right of each page, and follows their pages for apps (S-1870)', function () {
    $amra = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    $role = Role::query()->create(['key' => 'su_own', 'name' => 'Own', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($role, ['core.api_tokens.manage'], $this->emir);
    app(RoleManager::class)->assign($amra, $role);
    $calls = [['PUT', 'settings/core'], ['GET', 'brand'], ['PUT', 'brand'], ['POST', 'brand/logo'], ['DELETE', 'brand/icon'], ['GET', 'languages'], ['POST', 'languages'], ['PATCH', 'languages/en'], ['GET', 'languages/en/export'], ['POST', 'languages/en/import'], ['GET', 'languages/en/strings'], ['PUT', 'languages/en/strings'], ['DELETE', 'languages/en/strings']];
    foreach ([suToken($amra->fresh()), suToken($this->emir, ['core:read', 'core:write'])] as $token) {
        app('auth')->forgetGuards();
        foreach ($calls as [$method, $path]) {
            expect([$method, $path, $this->json($method, "/api/v1/{$path}", [], $token)->status()])->toBe([$method, $path, 403]);
        }
    }
    $needs = fn (string $name): bool => GuardApiRequest::needsPerson(Route::getRoutes()->getByName("api.v1.{$name}") ?? throw new Exception($name));
    expect($needs('settings.update'))->toBeTrue()->and($needs('brand.update'))->toBeFalse()->and($needs('languages.store'))->toBeFalse();
});
