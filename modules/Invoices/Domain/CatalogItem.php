<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A product or service of the catalogue (S-1739).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $description
 * @property string $unit
 * @property string $unit_price
 * @property string $currency
 * @property string $locale
 * @property string $rate_class
 * @property string $created_by
 * @property bool $stock_kept
 * @property bool $stock_negative whether the stock may go below zero
 * @property int $stock_quantity whole ten-thousandths, changed by movements only (S-1741)
 *
 * @phpstan-type Item array{id: string, name: string, description: string, unit: string, unit_price: string, currency: string, locale: string, rate_class: string}
 */
#[Fillable(['name', 'description', 'unit', 'unit_price', 'currency', 'locale', 'rate_class', 'created_by', 'stock_kept', 'stock_negative'])]
class CatalogItem extends Model
{
    use BelongsToTenant, HasUlids;

    protected $attributes = ['stock_kept' => false, 'stock_negative' => false, 'stock_quantity' => 0];

    public const array UNITS = ['piece', 'hour', 'day', 'flat'];

    /** The most the page lists; more could not be edited or removed there. */
    public const int MAX = 1000;

    protected $table = 'invoice_catalog_items';

    protected function casts(): array
    {
        return ['stock_kept' => 'boolean', 'stock_negative' => 'boolean', 'stock_quantity' => 'integer'];
    }

    /** @return Item */
    public function row(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'description' => $this->description, 'unit' => $this->unit, 'unit_price' => $this->unit_price, 'currency' => $this->currency, 'locale' => $this->locale, 'rate_class' => $this->rate_class];
    }

    /**
     * The items for a draft: its language and its currency, by name; at most 300.
     *
     * @return list<Item>
     */
    public static function forDraft(string $locale, string $currency): array
    {
        $out = [];
        foreach (self::query()->where('locale', $locale)->where('currency', $currency)->orderBy('name')->limit(300)->get() as $item) {
            $out[] = $item->row();
        }

        return $out;
    }

    /**
     * All items, by name; at most 1000.
     *
     * @return list<Item>
     */
    public static function all1000(): array
    {
        $out = [];
        foreach (self::query()->orderBy('name')->limit(1000)->get() as $item) {
            $out[] = $item->row();
        }

        return $out;
    }
}
