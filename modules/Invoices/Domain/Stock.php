<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Contracts\DeliveryStock;

/**
 * The stock of catalogue items (S-1741), counted in whole ten-thousandths. Every movement is made under
 * the lock of its item, so the stock read is the latest one and two movements cannot both take the last piece.
 */
final class Stock implements DeliveryStock
{
    /** Decimal places of a quantity, as on quote lines and delivery notes. */
    private const int PLACES = 4;

    /** The most an item can hold either way, far from the end of a 64 bit number. */
    private const int MAX = 1_000_000_000_000_000;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly TenantModules $modules,
        private readonly TenantContext $tenant,
    ) {}

    /** The units of a decimal text with at most four places. */
    public static function units(string $quantity): int
    {
        return BigDecimal::of($quantity)->withPointMovedRight(self::PLACES)->toBigInteger()->toInt();
    }

    public static function text(int $units): string
    {
        return (string) BigDecimal::ofUnscaledValue($units, self::PLACES)->strippedOfTrailingZeros();
    }

    /**
     * A movement a person records: goods received, or a correction with its reason.
     *
     * @param  int  $units  signed
     *
     * @throws ValidationException
     */
    public function record(string $itemId, string $kind, int $units, ?string $reason, User $actor): void
    {
        DB::transaction(function () use ($itemId, $kind, $units, $reason, $actor): void {
            $this->lockCompany();
            $item = CatalogItem::query()->lockForUpdate()->findOrFail($itemId);
            if (! $item->stock_kept) {
                throw ValidationException::withMessages(['kind' => __('invoices:stock.errors.not_kept')]);
            }
            $this->move($item, $kind, $units, $actor, 'quantity', ['reason' => $reason]);
        }, 3);
    }

    /**
     * The company first, then the items, as a delivery note does (its number locks the company):
     * changes of the same item then wait for each other instead of blocking one another.
     */
    public function lockCompany(): void
    {
        Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
    }

    public function deliver(string $noteId, string $noteNumber, array $lines, User $actor): void
    {
        if (! $this->modules->isEnabled('invoices')) {
            return;
        }
        $sums = [];
        foreach ($lines as $line) {
            $sums[$line['item']][$line['unit']] = ($sums[$line['item']][$line['unit']] ?? 0) + self::units($line['quantity']);
        }
        DB::transaction(function () use ($sums, $noteId, $noteNumber, $actor): void {
            foreach (self::lock(array_keys($sums)) as $item) {
                $taken = $sums[$item->id][$item->unit] ?? 0;
                if ($item->stock_kept && $taken !== 0) {
                    $this->move($item, 'delivery', -$taken, $actor, 'quantities', ['source_id' => $noteId, 'source_number' => $noteNumber]);
                }
            }
        });
    }

    public function takeBack(string $noteId, User $actor): void
    {
        // Also with invoicing switched off meanwhile: only what the note took is put back.
        DB::transaction(function () use ($noteId, $actor): void {
            $this->lockCompany();
            // Only what the note moved: an item that stopped keeping stock gets its goods back too.
            $moved = [];
            foreach (StockMovement::query()->where('source_id', $noteId)->where('kind', 'delivery')->get() as $out) {
                $moved[$out->item_id] = $out;
            }
            foreach (self::lock(array_keys($moved)) as $item) {
                $out = $moved[$item->id];
                $this->move($item, 'delivery_reversal', -$out->quantity, $actor, 'quantities', ['source_id' => $noteId, 'source_number' => $out->source_number]);
            }
        });
    }

    /**
     * The items, all locked before the first movement and always in the same order: the audit trail takes
     * a lock of its own with every entry, and two movements must not wait for each other.
     *
     * @param  list<string>  $ids
     * @return iterable<CatalogItem>
     */
    private static function lock(array $ids): iterable
    {
        return CatalogItem::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * @param  CatalogItem  $item  locked
     * @param  string  $field  where a refusal is shown
     * @param  array<string, string|null>  $more
     */
    private function move(CatalogItem $item, string $kind, int $units, User $actor, string $field, array $more): void
    {
        $stock = $item->stock_quantity + $units;
        // Goods coming in are never refused, also when the stock stays below zero.
        if ($units < 0 && $stock < 0 && ! $item->stock_negative) {
            throw ValidationException::withMessages([$field => __('invoices:stock.errors.not_enough', ['item' => $item->name])]);
        }
        if (abs($stock) > self::MAX) {
            throw ValidationException::withMessages([$field => __('invoices:stock.errors.too_large', ['item' => $item->name])]);
        }
        $item->forceFill(['stock_quantity' => $stock])->save();
        $movement = StockMovement::query()->create([...$more, 'item_id' => $item->id, 'kind' => $kind, 'quantity' => $units, 'created_by' => $actor->id]);
        $this->audit->record('invoices.stock_moved', $item, ['item' => $item->id, 'movement' => $movement->id, 'kind' => $kind, 'quantity' => self::text($units), 'note' => $movement->source_id], $actor);
    }

    /**
     * The movements of an item, the latest first; at most 200.
     *
     * @return list<array{id: string, kind: string, quantity: string, reason: string|null, note: string|null, at: string}>
     */
    public static function history(CatalogItem $item): array
    {
        $out = [];
        foreach (StockMovement::query()->where('item_id', $item->id)->orderByDesc('id')->limit(200)->get() as $movement) {
            $out[] = ['id' => $movement->id, 'kind' => $movement->kind, 'quantity' => self::text($movement->quantity), 'reason' => $movement->reason, 'note' => $movement->source_number, 'at' => $movement->created_at->toIso8601String()];
        }

        return $out;
    }
}
