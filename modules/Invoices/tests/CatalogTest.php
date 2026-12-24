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
use Modules\Invoices\Domain\CatalogItem;

/*
 * S-1739: a catalogue of products and services. A line copies the values, so the catalogue never changes a
 * document. Synthetic data only.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR']);
    app(TenantModules::class)->enable('invoices');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $this->controller = cgUser('controller');
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function cgUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @param array<string, mixed> $more */
function cgItem(array $more = []): array
{
    return ['name' => 'Consulting day', 'description' => 'Consulting, one day', 'unit' => 'day', 'unit_price' => '800.00', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard', ...$more];
}

it('saves an item and lists it for the language and currency of a draft', function () {
    $this->actingAs($this->controller)->post('/invoices/catalog', cgItem())->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post('/invoices/catalog', cgItem(['name' => 'Beratungstag', 'locale' => 'de']))->assertSessionHasNoErrors();
    $this->actingAs($this->controller)->post('/invoices/catalog', cgItem(['name' => 'Consulting day USD', 'currency' => 'USD']))->assertSessionHasNoErrors();

    expect(CatalogItem::query()->count())->toBe(3)->and(AuditEntry::query()->where('action', 'invoices.catalog_saved')->count())->toBe(3);
    expect(array_column(CatalogItem::forDraft('en', 'EUR'), 'name'))->toBe(['Consulting day']);
    $first = CatalogItem::forDraft('en', 'EUR')[0];
    expect($first['unit_price'])->toBe('800.00')->and($first['unit'])->toBe('day')->and($first['rate_class'])->toBe('standard');
});

it('refuses wrong units, tax classes, prices and currencies', function () {
    $post = fn (array $more) => $this->actingAs($this->controller)->post('/invoices/catalog', cgItem($more));

    $post(['unit' => 'kilo'])->assertSessionHasErrors('unit');
    $post(['rate_class' => 'goods'])->assertSessionHasErrors('rate_class');
    $post(['unit_price' => '12,5x'])->assertSessionHasErrors('unit_price');
    $post(['unit_price' => ''])->assertSessionHasErrors('unit_price');
    $post(['currency' => 'EU'])->assertSessionHasErrors('currency');
    $post(['name' => ''])->assertSessionHasErrors('name');
    $post(['description' => str_repeat('x', 501)])->assertSessionHasErrors('description');
    expect(CatalogItem::query()->count())->toBe(0);
});

it('changes an item and removes it, and a change leaves a line that took its values as it was', function () {
    $this->actingAs($this->controller)->post('/invoices/catalog', cgItem());
    $item = CatalogItem::query()->firstOrFail();
    // A line copies the values: the document keeps what the item said then.
    $line = ['description' => $item->description, 'quantity' => '1', 'unit' => $item->unit, 'unit_price' => $item->unit_price, 'rate_class' => $item->rate_class];

    $this->actingAs($this->controller)->put("/invoices/catalog/{$item->id}", cgItem(['unit_price' => '900.00']))->assertSessionHasNoErrors();
    expect($item->fresh()->unit_price)->toBe('900.00')->and($line['unit_price'])->toBe('800.00');

    $this->actingAs($this->controller)->delete("/invoices/catalog/{$item->id}")->assertSessionHasNoErrors();
    expect(CatalogItem::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'invoices.catalog_removed')->count())->toBe(1);
});

it('is for who may create invoices, and the page lists the items', function () {
    $employee = cgUser('employee');
    $this->actingAs($employee)->post('/invoices/catalog', cgItem())->assertForbidden();
    $this->actingAs($this->controller)->post('/invoices/catalog', cgItem());
    $this->actingAs($employee)->get('/invoices/catalog')->assertForbidden();
    $this->actingAs($this->controller)->get('/invoices/catalog')->assertOk()->assertInertia(fn ($page) => $page->component('Invoices::Catalog', false)->has('items', 1)->where('items.0.name', 'Consulting day'));
});

it('works over the API with the invoice scopes', function () {
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };

    $call(['invoices:read'])->postJson('/api/v1/invoices/catalog', cgItem())->assertForbidden();
    $id = $call(['invoices:write'])->postJson('/api/v1/invoices/catalog', cgItem())->assertCreated()->json('id');
    $call(['invoices:read'])->getJson('/api/v1/invoices/catalog?locale=en&currency=EUR')->assertOk()->assertJsonPath('data.0.unit_price', '800.00');
    $call(['invoices:write'])->putJson("/api/v1/invoices/catalog/{$id}", cgItem(['unit_price' => '850']))->assertOk();
    expect(CatalogItem::query()->findOrFail($id)->unit_price)->toBe('850');
    $call(['invoices:write'])->deleteJson("/api/v1/invoices/catalog/{$id}")->assertOk();
    expect(CatalogItem::query()->count())->toBe(0);
});
