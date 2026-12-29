<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Documents\NumberSequence;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Invoices\Domain\StockMovement;
use Modules\Quotes\Domain\DeliveryNote;
use Modules\Quotes\Domain\Quote;

/*
 * S-1741: a delivery note lowers the stock of the kept catalogue items its lines name, and taking the
 * note back adds the reversing movements. Synthetic data only.
 */

beforeEach(function () {
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = qsUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->admin);
    $this->actingAs($this->admin);
});

function qsUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** An item with stock kept and this much received. */
function qsItem(string $name, int $pieces, array $more = []): CatalogItem
{
    $item = CatalogItem::query()->create(['name' => $name, 'description' => $name, 'unit' => 'piece', 'unit_price' => '10.00', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard', 'created_by' => test()->admin->id, 'stock_kept' => true, ...$more]);
    if ($pieces > 0) {
        test()->post("/invoices/catalog/{$item->id}/movements", ['kind' => 'receipt', 'quantity' => (string) $pieces])->assertSessionHasNoErrors();
    }

    return $item;
}

/** @param list<array{0: CatalogItem|null, 1: string}> $lines item and quantity of each line */
function qsAccepted(array $lines): Quote
{
    test()->post('/quotes', ['company_id' => test()->company->id, 'title' => 'Rollout'])->assertSessionHasNoErrors();
    $quote = Quote::query()->orderByDesc('number')->firstOrFail();
    $data = array_map(fn (array $line): array => ['id' => null, 'kind' => 'material', 'job_role_id' => null, 'catalog_item_id' => $line[0]?->id, 'description' => $line[0]->name ?? 'Typed line', 'quantity' => $line[1], 'unit' => 'piece', 'unit_price' => '10', 'unit_cost' => null, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included'], $lines);
    test()->put("/quotes/{$quote->id}", ['title' => 'Rollout', 'valid_until' => '2026-12-05', 'discount' => '0', 'intro' => '', 'closing' => '', 'lines' => $data])->assertSessionHasNoErrors();
    test()->post("/quotes/{$quote->id}/send", ['seen' => test()->get("/quotes/{$quote->id}")->inertiaProps('version.seen')])->assertSessionHasNoErrors();
    test()->post("/quotes/{$quote->id}/decision", ['decision' => 'accept', 'decided_on' => '2026-11-05', 'name' => 'Buyer', 'note' => null])->assertSessionHasNoErrors();

    return $quote->refresh();
}

/** @param array<int, string> $quantities */
function qsDeliver(Quote $quote, array $quantities)
{
    return test()->post("/quotes/{$quote->id}/delivery-notes", ['quantities' => $quantities]);
}

function qsStock(CatalogItem $item): int
{
    return $item->refresh()->stock_quantity;
}

it('lowers the stock when a note is issued, and the movement names the note', function () {
    $cable = qsItem('Cable', 10);
    $quote = qsAccepted([[$cable, '3']]);

    qsDeliver($quote, [1 => '3'])->assertSessionHasNoErrors();

    $note = DeliveryNote::query()->sole();
    $movement = StockMovement::query()->where('kind', 'delivery')->sole();
    expect(qsStock($cable))->toBe(70_000)->and($movement->quantity)->toBe(-30_000)->and($movement->source_id)->toBe($note->id)->and($movement->source_number)->toBe($note->number)
        ->and(AuditEntry::query()->where('action', 'invoices.stock_moved')->count())->toBe(2);
});

it('moves one sum per item, and nothing for a typed line or an item without stock', function () {
    $cable = qsItem('Cable', 10);
    $service = qsItem('Setup', 0, ['stock_kept' => false]);
    $quote = qsAccepted([[$cable, '2'], [null, '5'], [$cable, '1.5'], [$service, '1']]);

    qsDeliver($quote, [1 => '2', 2 => '5', 3 => '1,5', 4 => '1'])->assertSessionHasNoErrors();

    expect(StockMovement::query()->where('kind', 'delivery')->sole()->quantity)->toBe(-35_000)->and(qsStock($cable))->toBe(65_000)->and(qsStock($service))->toBe(0);
});

it('refuses the whole note when one item would go below zero, and uses no number', function () {
    $cable = qsItem('Cable', 10);
    $box = qsItem('Box', 1);
    $quote = qsAccepted([[$cable, '2'], [$box, '2']]);

    qsDeliver($quote, [1 => '2', 2 => '2'])->assertSessionHasErrors(['quantities' => 'The stock of Box is not enough.']);

    expect(DeliveryNote::query()->count())->toBe(0)->and(StockMovement::query()->where('kind', 'delivery')->count())->toBe(0)
        ->and(qsStock($cable))->toBe(100_000)->and(qsStock($box))->toBe(10_000)
        ->and(NumberSequence::query()->where('document_type', 'delivery_note')->count())->toBe(0);

    $box->forceFill(['stock_negative' => true])->save();
    qsDeliver($quote, [1 => '2', 2 => '2'])->assertSessionHasNoErrors();
    expect(DeliveryNote::query()->sole()->number)->toBe('DN-2026-0001')->and(qsStock($box))->toBe(-10_000);
});

it('adds the reversing movements when a note is taken back, also after the item stopped keeping stock', function () {
    $cable = qsItem('Cable', 10);
    $quote = qsAccepted([[$cable, '8']]);
    qsDeliver($quote, [1 => '3'])->assertSessionHasNoErrors();
    qsDeliver($quote, [1 => '5'])->assertSessionHasNoErrors();
    [$first, $second] = DeliveryNote::query()->orderBy('number')->get()->all();
    $cancel = fn (DeliveryNote $note) => $this->post("/quotes/{$quote->id}/delivery-notes/{$note->id}/cancel", ['reason' => 'Wrong']);

    $cancel($first)->assertSessionHasNoErrors();
    $reversal = StockMovement::query()->where('kind', 'delivery_reversal')->sole();
    expect(qsStock($cable))->toBe(50_000)->and($reversal->quantity)->toBe(30_000)->and($reversal->source_id)->toBe($first->id)->and($reversal->source_number)->toBe($first->number)
        ->and(StockMovement::query()->where('kind', 'delivery')->count())->toBe(2);
    $cancel($first)->assertSessionHasErrors('quote');

    $cable->forceFill(['stock_kept' => false])->save();
    $cancel($second)->assertSessionHasNoErrors();
    expect(qsStock($cable))->toBe(100_000)->and(StockMovement::query()->where('kind', 'delivery_reversal')->count())->toBe(2);
});

it('moves the stock for who may make delivery notes, without the right to the catalogue', function () {
    $cable = qsItem('Cable', 10);
    $quote = qsAccepted([[$cable, '2']]);

    $this->actingAs(qsUser('project_lead'));
    qsDeliver($quote, [1 => '2'])->assertSessionHasNoErrors();

    expect(qsStock($cable))->toBe(80_000);
});

it('refuses with the reason over the API too', function () {
    $cable = qsItem('Cable', 1);
    $quote = qsAccepted([[$cable, '2']]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['quotes:write'], 30)['secret'];
    app('auth')->forgetGuards();

    $this->withToken($secret)->postJson("/api/v1/quotes/{$quote->id}/delivery-notes", ['quantities' => [1 => '2']])
        ->assertUnprocessable()->assertJsonValidationErrors(['quantities' => 'The stock of Cable is not enough.']);
    expect(qsStock($cable))->toBe(10_000);
});

// A line that keeps the item of the catalogue but says hours is no goods: nothing leaves the store.
it('moves nothing for a line in another unit than the item (S-1741, review)', function () {
    $course = qsItem('Course', 10, ['unit' => 'hour']);
    $quote = qsAccepted([[$course, '8']]);

    qsDeliver($quote, [1 => '8'])->assertSessionHasNoErrors();

    expect(StockMovement::query()->where('kind', 'delivery')->count())->toBe(0)->and(qsStock($course))->toBe(100_000);
});
