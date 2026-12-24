<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteLine;

/*
 * S-1739: a quote line can be taken from the catalogue. It copies the values and keeps the id of the item;
 * the catalogue never changes a quote. Synthetic data only.
 */

beforeEach(function () {
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = qcUser('admin');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->admin);
    $this->item = qcItem(['name' => 'Licence', 'description' => 'Licence, one seat', 'unit' => 'piece', 'unit_price' => '49.5000']);
    $this->actingAs($this->admin);
});

function qcUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @param array<string, mixed> $more */
function qcItem(array $more = []): CatalogItem
{
    return CatalogItem::query()->create(['name' => 'Item', 'description' => 'Item line', 'unit' => 'piece', 'unit_price' => '10.00', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard', 'created_by' => User::query()->orderBy('id')->firstOrFail()->id, ...$more]);
}

/** @param array<string, mixed> $more */
function qcLine(array $more = []): array
{
    return ['id' => null, 'kind' => 'material', 'job_role_id' => null, 'catalog_item_id' => test()->item->id, 'description' => 'Licence, one seat', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => '49.5000', 'unit_cost' => null, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included', ...$more];
}

/** @param list<array<string, mixed>> $lines */
function qcData(array $lines): array
{
    return ['title' => 'Rollout', 'valid_until' => '2026-12-05', 'discount' => '0', 'intro' => '', 'closing' => '', 'lines' => $lines];
}

function qcQuote(): Quote
{
    test()->post('/quotes', ['company_id' => test()->company->id, 'title' => 'Rollout'])->assertSessionHasNoErrors();

    return Quote::query()->orderByDesc('number')->firstOrFail();
}

/** @return list<string|null> the catalogue ids of the lines of the latest version */
function qcIds(Quote $quote): array
{
    return $quote->refresh()->latest()->lines()->get()->map(fn (QuoteLine $l): ?string => $l->catalog_item_id)->all();
}

it('offers the items of the currency and the language of the quote to who may create invoices', function () {
    qcItem(['name' => 'Dollar item', 'currency' => 'USD']);
    qcItem(['name' => 'German item', 'locale' => 'de']);
    $quote = qcQuote();

    $this->get("/quotes/{$quote->id}")->assertInertia(fn (AssertableInertia $page) => $page->has('catalog', 1)->where('catalog.0.id', $this->item->id)->where('catalog.0.unit_price', '49.5000'));

    // A project lead writes quotes but has no right to the catalogue.
    $this->actingAs(qcUser('project_lead'))->get("/quotes/{$quote->id}")->assertInertia(fn (AssertableInertia $page) => $page->has('catalog', 0));
});

it('keeps the item of a line, and changing or deleting the item never changes the quote', function () {
    $quote = qcQuote();
    $this->put("/quotes/{$quote->id}", qcData([qcLine(), qcLine(['catalog_item_id' => null, 'description' => 'Typed'])]))->assertSessionHasNoErrors();
    expect(qcIds($quote))->toBe([$this->item->id, null]);
    $net = $quote->latest()->net_minor;

    $this->item->update(['unit_price' => '99.00', 'description' => 'Another text']);
    $line = $quote->latest()->lines()->firstOrFail();
    expect($line->description)->toBe('Licence, one seat')->and((string) $line->unit_price)->toBe('49.5000')->and($net)->toBe(19800);

    $this->item->delete();
    expect(qcIds($quote))->toBe([$this->item->id, null])->and($quote->latest()->net_minor)->toBe($net);
    // The draft is saved again with the line that came from the removed item: the id stays.
    $old = $quote->latest()->lines()->firstOrFail();
    $this->put("/quotes/{$quote->id}", qcData([qcLine(['id' => $old->id])]))->assertSessionHasNoErrors();
    expect(qcIds($quote))->toBe([$this->item->id]);
    $this->get("/quotes/{$quote->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('version.lines.0.catalog_item_id', $this->item->id));
});

it('refuses an item that does not exist or belongs to another tenant', function () {
    $other = Tenant::factory()->withDomain('other.test')->create();
    $foreign = app(TenantContext::class)->run($other, function (): string {
        $user = User::factory()->create();

        return qcItem(['created_by' => $user->id])->id;
    });
    app()->forgetScopedInstances();
    $quote = qcQuote();

    foreach ([$foreign, '01jzzzzzzzzzzzzzzzzzzzzzzz', 'x'] as $id) {
        $this->put("/quotes/{$quote->id}", qcData([qcLine(['catalog_item_id' => $id])]))->assertSessionHasErrors('lines.0.catalog_item_id');
    }
    expect($quote->latest()->lines()->count())->toBe(0);
});

it('carries the item into the next version and into a copy', function () {
    $quote = qcQuote();
    $this->put("/quotes/{$quote->id}", qcData([qcLine()]))->assertSessionHasNoErrors();

    $this->post("/quotes/{$quote->id}/duplicate")->assertSessionHasNoErrors();
    $copy = Quote::query()->orderByDesc('number')->firstOrFail();
    expect($copy->id)->not->toBe($quote->id)->and(qcIds($copy))->toBe([$this->item->id]);
});

it('takes and gives the item over the API', function () {
    $quote = qcQuote();
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['quotes:read', 'quotes:write'], 30)['secret'];
    app('auth')->forgetGuards();

    $this->withToken($secret)->putJson("/api/v1/quotes/{$quote->id}", qcData([qcLine(['catalog_item_id' => strtoupper($this->item->id)])]))->assertOk()->assertJsonPath('lines.0.catalog_item_id', $this->item->id);
});

it('offers no items to who may not see the invoices', function () {
    $role = Role::query()->where('key', 'controller')->firstOrFail();
    app(RoleManager::class)->revokePermissions($role, ['invoices.view']);
    app()->forgetScopedInstances();
    $quote = qcQuote();

    expect($this->actingAs(qcUser('controller'))->get("/quotes/{$quote->id}")->assertOk()->inertiaProps('catalog'))->toBe([]);
});
