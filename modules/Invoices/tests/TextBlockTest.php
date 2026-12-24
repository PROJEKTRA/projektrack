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
use App\Modules\TenantModules;
use Modules\Invoices\Domain\TextBlock;

/*
 * S-1740: saved text blocks for the opening and the closing text of a draft. Inserting copies the text,
 * so a block that changes or goes never changes a document. Synthetic text only.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('invoices');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $this->controller = tbUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function tbUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

it('saves a block for a kind and a language and lists it with the others of that kind and language', function () {
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Thanks', 'kind' => 'closing', 'locale' => 'en', 'body' => 'Thank you for your business.'])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Danke', 'kind' => 'closing', 'locale' => 'de', 'body' => 'Vielen Dank.'])->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Welcome', 'kind' => 'intro', 'locale' => 'en', 'body' => 'Welcome.'])->assertSessionHasNoErrors();

    expect(TextBlock::query()->count())->toBe(3)->and(AuditEntry::query()->where('action', 'invoices.text_block_saved')->count())->toBe(3);
    $listed = TextBlock::forDraft('en');
    expect(array_column($listed, 'name'))->toBe(['Thanks', 'Welcome'])->and(array_column($listed, 'kind'))->toBe(['closing', 'intro']);
});

it('refuses an unknown kind, an empty name or text, and a text that is too long', function () {
    $post = fn (array $more) => $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'N', 'kind' => 'intro', 'locale' => 'en', 'body' => 'Text', ...$more]);

    $post(['kind' => 'footer'])->assertSessionHasErrors('kind');
    $post(['name' => ''])->assertSessionHasErrors('name');
    $post(['body' => ''])->assertSessionHasErrors('body');
    $post(['body' => str_repeat('x', 5001)])->assertSessionHasErrors('body');
    $post(['locale' => 'xx!'])->assertSessionHasErrors('locale');
    expect(TextBlock::query()->count())->toBe(0);
});

it('removes a block and leaves a stranger with no right to save or remove one', function () {
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Thanks', 'kind' => 'closing', 'locale' => 'en', 'body' => 'Thank you.']);
    $block = TextBlock::query()->firstOrFail();

    $employee = tbUser('employee');
    $this->actingAs($employee)->post('/invoices/text-blocks', ['name' => 'X', 'kind' => 'intro', 'locale' => 'en', 'body' => 'x'])->assertForbidden();
    $this->actingAs($employee)->delete("/invoices/text-blocks/{$block->id}")->assertForbidden();
    expect(TextBlock::query()->count())->toBe(1);

    $this->actingAs($this->controller)->delete("/invoices/text-blocks/{$block->id}")->assertSessionHasNoErrors();
    expect(TextBlock::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'invoices.text_block_removed')->count())->toBe(1);
});

it('works over the API with the invoice scopes', function () {
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $call(['invoices:read'])->postJson('/api/v1/invoices/text-blocks', ['name' => 'Thanks', 'kind' => 'closing', 'locale' => 'en', 'body' => 'Thanks.'])->assertForbidden();
    $id = $call(['invoices:write'])->postJson('/api/v1/invoices/text-blocks', ['name' => 'Thanks', 'kind' => 'closing', 'locale' => 'en', 'body' => 'Thanks.'])->assertCreated()->json('id');
    $call(['invoices:read'])->getJson('/api/v1/invoices/text-blocks?locale=en')->assertOk()->assertJsonPath('data.0.name', 'Thanks')->assertJsonPath('data.0.body', 'Thanks.');
    $call(['invoices:write'])->deleteJson("/api/v1/invoices/text-blocks/{$id}")->assertOk();
    expect(TextBlock::query()->count())->toBe(0);
});

it('renames and edits a block, keeps its kind and language, and audits it', function () {
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Thanks', 'kind' => 'closing', 'locale' => 'en', 'body' => 'Thank you.']);
    $block = TextBlock::query()->firstOrFail();

    $this->actingAs($this->controller)->put("/invoices/text-blocks/{$block->id}", ['name' => '', 'body' => ''])->assertSessionHasErrors(['name', 'body']);
    $this->actingAs($this->controller)->put("/invoices/text-blocks/{$block->id}", ['name' => 'Many thanks', 'body' => 'Many thanks.', 'kind' => 'intro', 'locale' => 'de'])->assertSessionHasNoErrors();

    expect($block->refresh()->only(['name', 'body', 'kind', 'locale']))->toEqual(['name' => 'Many thanks', 'body' => 'Many thanks.', 'kind' => 'closing', 'locale' => 'en'])
        ->and(AuditEntry::query()->where('action', 'invoices.text_block_changed')->count())->toBe(1);

    $this->actingAs(tbUser('employee'))->put("/invoices/text-blocks/{$block->id}", ['name' => 'X', 'body' => 'x'])->assertForbidden();
    expect($block->refresh()->name)->toBe('Many thanks');
});

it('edits a block over the API with the write scope', function () {
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Thanks', 'kind' => 'closing', 'locale' => 'en', 'body' => 'Thank you.']);
    $block = TextBlock::query()->firstOrFail();
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $call(['invoices:read'])->putJson("/api/v1/invoices/text-blocks/{$block->id}", ['name' => 'N', 'body' => 'B'])->assertForbidden();
    $call(['invoices:write'])->putJson("/api/v1/invoices/text-blocks/{$block->id}", ['name' => 'N', 'body' => 'B'])->assertOk();
    expect($block->refresh()->body)->toBe('B');
});

it('keeps blocks for the note of a draft', function () {
    $this->actingAs($this->controller)->post('/invoices/text-blocks', ['name' => 'Check', 'kind' => 'note', 'locale' => 'en', 'body' => 'Check the period.'])->assertSessionHasNoErrors();
    expect(array_column(TextBlock::forDraft('en'), 'kind'))->toBe(['note']);
});
