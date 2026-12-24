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
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;
use Modules\Invoices\Contracts\DeliveryStock;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Invoices\Domain\StockMovement;

/*
 * S-1741: stock of catalogue items. Movements are only added, the stock is counted in ten-thousandths
 * (the precision of delivery quantities) and never a float. Synthetic data only.
 */

beforeEach(function () {
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR']);
    app(TenantModules::class)->enable('invoices');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $this->controller = skUser('controller');
    $this->actingAs($this->controller);
});

function skUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @param array<string, mixed> $more */
function skData(array $more = []): array
{
    return ['name' => 'Cable', 'description' => 'Cable, one piece', 'unit' => 'piece', 'unit_price' => '5.00', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard', ...$more];
}

/** A new item with stock kept, saved by the screen. */
function skItem(array $more = []): CatalogItem
{
    test()->post('/invoices/catalog', skData(['stock_kept' => true, ...$more]))->assertSessionHasNoErrors();

    return CatalogItem::query()->orderByDesc('id')->firstOrFail();
}

/** @param array<string, mixed> $more */
function skMove(CatalogItem $item, string $kind, string $quantity, array $more = [])
{
    return test()->post("/invoices/catalog/{$item->id}/movements", ['kind' => $kind, 'quantity' => $quantity, 'reason' => $kind === 'correction' ? 'Counted again' : null, ...$more]);
}

function skStock(CatalogItem $item): int
{
    return $item->refresh()->stock_quantity;
}

it('keeps no stock and does not go below zero unless the item says so', function () {
    $this->post('/invoices/catalog', skData())->assertSessionHasNoErrors();
    $item = CatalogItem::query()->sole();
    expect($item->stock_kept)->toBeFalse()->and($item->stock_negative)->toBeFalse()->and($item->stock_quantity)->toBe(0);

    $this->put("/invoices/catalog/{$item->id}", skData(['stock_kept' => true, 'stock_negative' => true]))->assertSessionHasNoErrors();
    expect($item->refresh()->stock_kept)->toBeTrue()->and($item->stock_negative)->toBeTrue();

    // A change that does not name the flags leaves them.
    $this->put("/invoices/catalog/{$item->id}", skData(['name' => 'Cable 2']))->assertSessionHasNoErrors();
    expect($item->refresh()->stock_kept)->toBeTrue()->and($item->stock_negative)->toBeTrue();
});

it('adds a receipt and a correction with a reason, and shows stock and movements on the page', function () {
    $item = skItem();
    skMove($item, 'receipt', '10')->assertSessionHasNoErrors();
    skMove($item, 'correction', '-2,5')->assertSessionHasNoErrors();

    expect(skStock($item))->toBe(75_000);
    $this->get("/invoices/catalog?stock={$item->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('items.0.stock', '7.5')->where('items.0.stock_kept', true)->where('history.item_id', $item->id)->has('history.movements', 2)
        ->where('history.movements.0.kind', 'correction')->where('history.movements.0.quantity', '-2.5')->where('history.movements.0.reason', 'Counted again')->where('history.movements.0.note', null)
        ->where('history.movements.1.kind', 'receipt')->where('history.movements.1.quantity', '10'));
    $this->get('/invoices/catalog')->assertInertia(fn (AssertableInertia $page) => $page->where('history', null));

    $audit = AuditEntry::query()->where('action', 'invoices.stock_moved')->orderBy('id')->get();
    expect($audit)->toHaveCount(2)->and(json_decode((string) $audit->last()->context, true))->toEqual(['item' => $item->id, 'movement' => StockMovement::query()->where('kind', 'correction')->sole()->id, 'kind' => 'correction', 'quantity' => '-2.5', 'note' => null]);
});

it('adds in whole ten-thousandths, without any rounding', function () {
    $item = skItem();
    skMove($item, 'receipt', '0.1')->assertSessionHasNoErrors();
    skMove($item, 'receipt', '0.2')->assertSessionHasNoErrors();
    skMove($item, 'receipt', '0.0001')->assertSessionHasNoErrors();

    expect(skStock($item))->toBe(3001);
});

it('refuses what is no movement', function () {
    $item = skItem();
    skMove($item, 'receipt', '-1')->assertSessionHasErrors('quantity');
    skMove($item, 'receipt', '0')->assertSessionHasErrors('quantity');
    skMove($item, 'correction', '0.0000')->assertSessionHasErrors('quantity');
    skMove($item, 'receipt', '1.00001')->assertSessionHasErrors('quantity');
    skMove($item, 'receipt', '1e3')->assertSessionHasErrors('quantity');
    skMove($item, 'correction', '1', ['reason' => ''])->assertSessionHasErrors('reason');
    skMove($item, 'delivery', '1')->assertSessionHasErrors('kind');

    $plain = skItem(['name' => 'Service', 'stock_kept' => false]);
    skMove($plain, 'receipt', '1')->assertSessionHasErrors('kind');

    expect(StockMovement::query()->count())->toBe(0);
});

it('goes below zero only where the item allows it', function () {
    $item = skItem();
    skMove($item, 'receipt', '2')->assertSessionHasNoErrors();
    skMove($item, 'correction', '-2.0001')->assertSessionHasErrors('quantity');
    expect(skStock($item))->toBe(20_000);

    $this->put("/invoices/catalog/{$item->id}", skData(['stock_negative' => true]))->assertSessionHasNoErrors();
    skMove($item, 'correction', '-5')->assertSessionHasNoErrors();
    expect(skStock($item))->toBe(-30_000);

    // No longer allowed: goods may still come in, nothing may go out.
    $this->put("/invoices/catalog/{$item->id}", skData(['stock_negative' => false]))->assertSessionHasNoErrors();
    skMove($item, 'correction', '-1')->assertSessionHasErrors('quantity');
    skMove($item, 'receipt', '1')->assertSessionHasNoErrors();
    expect(skStock($item))->toBe(-20_000);
});

it('never changes or deletes a movement, and keeps an item that has movements', function () {
    $item = skItem();
    skMove($item, 'receipt', '1')->assertSessionHasNoErrors();
    $movement = StockMovement::query()->sole();

    expect(fn () => $movement->update(['quantity' => 5]))->toThrow(LogicException::class)
        ->and(fn () => $movement->delete())->toThrow(LogicException::class);

    $this->delete("/invoices/catalog/{$item->id}")->assertSessionHasErrors('item');
    expect(CatalogItem::query()->count())->toBe(1)->and(AuditEntry::query()->where('action', 'invoices.catalog_removed')->count())->toBe(0);
});

it('is for who may edit the catalogue', function () {
    $item = skItem();
    $employee = skUser('employee');

    $this->actingAs($employee);
    skMove($item, 'receipt', '1')->assertForbidden();
    $this->get("/invoices/catalog?stock={$item->id}")->assertForbidden();

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['invoices.create']);
    app()->forgetScopedInstances();
    $this->actingAs(skUser('controller'));
    skMove($item, 'receipt', '1')->assertForbidden();

    expect(StockMovement::query()->count())->toBe(0);
});

it('works over the API with the invoice scopes', function () {
    $call = function (array $scopes) {
        $secret = app(ApiTokens::class)->create($this->controller, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $id = $call(['invoices:write'])->postJson('/api/v1/invoices/catalog', skData(['stock_kept' => true]))->assertCreated()->json('id');

    $call(['invoices:read'])->postJson("/api/v1/invoices/catalog/{$id}/movements", ['kind' => 'receipt', 'quantity' => '4'])->assertForbidden();
    $call(['invoices:write'])->postJson("/api/v1/invoices/catalog/{$id}/movements", ['kind' => 'receipt', 'quantity' => '4'])->assertCreated()->assertJsonPath('quantity', '4');
    $call(['invoices:write'])->postJson("/api/v1/invoices/catalog/{$id}/movements", ['kind' => 'correction', 'quantity' => '-5', 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('quantity');
    $call(['invoices:read'])->getJson("/api/v1/invoices/catalog/{$id}/stock")->assertOk()
        ->assertJsonPath('stock_kept', true)->assertJsonPath('stock_negative', false)->assertJsonPath('quantity', '4')->assertJsonPath('movements.0.kind', 'receipt')->assertJsonCount(1, 'movements');
    $call(['invoices:write'])->deleteJson("/api/v1/invoices/catalog/{$id}")->assertUnprocessable()->assertJsonValidationErrors('item');
});

it('answers an item of another tenant as missing', function () {
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): CatalogItem {
        $user = User::factory()->create();

        return CatalogItem::query()->create([...skData(), 'stock_kept' => true, 'created_by' => $user->id]);
    });
    app()->forgetScopedInstances();

    skMove($foreign, 'receipt', '1')->assertNotFound();
    // The page shows nothing of it, as for an item that was removed.
    $this->get("/invoices/catalog?stock={$foreign->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('history', null)->where('items', []));
    expect(app(TenantContext::class)->run($other, fn (): int => StockMovement::query()->count() + CatalogItem::query()->sole()->stock_quantity))->toBe(0);
});

it('moves nothing while invoicing is switched off', function () {
    $item = skItem();
    app(TenantModules::class)->disable('invoices');
    app()->forgetScopedInstances();

    app(DeliveryStock::class)->deliver(strtolower((string) Str::ulid()), 'DN-2026-0001', [['item' => $item->id, 'quantity' => '1', 'unit' => $item->unit]], $this->controller);

    expect(StockMovement::query()->count())->toBe(0)->and(skStock($item))->toBe(0);
});

// A delivery note takes the company (for its number) and then the items: every other change does the same.
it('locks the company before the item, so it never blocks a delivery note that waits the other way round', function () {
    $item = skItem(['stock_kept' => true]);
    $outer = DB::transactionLevel();
    $inside = [];
    DB::listen(function ($query) use (&$inside, $outer): void {
        // Only the two tables in question: a cache kept in the database opens transactions of its own.
        if (DB::transactionLevel() > $outer && preg_match('/from .(tenants|invoice_catalog_items)\b/', $query->sql) === 1) {
            $inside[] = $query->sql;
        }
    });
    skMove($item, 'receipt', '1')->assertSessionHasNoErrors();

    expect($inside[0] ?? '')->toContain('tenants');
});

// A note taken back after invoicing was switched off would otherwise keep its goods out for good.
it('returns what a delivery note took even when invoicing is switched off meanwhile', function () {
    $item = skItem(['stock_kept' => true]);
    skMove($item, 'receipt', '5')->assertSessionHasNoErrors();
    $note = strtolower((string) Str::ulid());
    DB::transaction(fn () => app(DeliveryStock::class)->deliver($note, 'DN-2026-0009', [['item' => $item->id, 'quantity' => '2', 'unit' => $item->unit]], $this->controller));
    app(TenantModules::class)->disable('invoices');
    app()->forgetScopedInstances();

    DB::transaction(fn () => app(DeliveryStock::class)->takeBack($note, $this->controller));

    expect(skStock($item))->toBe(50000);
});
