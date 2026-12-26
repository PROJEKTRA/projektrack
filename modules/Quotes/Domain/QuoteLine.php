<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $quote_version_id
 * @property string|null $line_key stays when the quote is saved again, unlike the id (S-1849); see key()
 * @property int $position
 * @property string $kind
 * @property string|null $job_role_id
 * @property string|null $catalog_item_id the catalogue item the line was taken from; its values are copied
 * @property string $description
 * @property string $quantity
 * @property string $unit
 * @property string $unit_price
 * @property string|null $unit_cost only for who may see costs
 * @property int $discount_ppm
 * @property string $rate_class
 * @property string $choice
 * @property bool $chosen an optional or alternative line the customer took
 * @property int $net_minor
 * @property int|null $cost_minor
 */
#[Fillable(['quote_version_id', 'line_key', 'position', 'kind', 'job_role_id', 'catalog_item_id', 'description', 'quantity', 'unit', 'unit_price', 'unit_cost', 'discount_ppm', 'rate_class', 'choice', 'chosen', 'net_minor', 'cost_minor'])]
class QuoteLine extends Model
{
    use BelongsToTenant, HasUlids;

    public const array KINDS = ['hours', 'fixed', 'material', 'license'];

    /**
     * Only included lines count. An optional one is added when the customer takes it, an
     * alternative takes the place of the last included line above it.
     */
    public const array CHOICES = ['included', 'optional', 'alternative'];

    public const array UNITS = ['hour', 'day', 'piece', 'flat'];

    public const array RATE_CLASSES = ['standard', 'reduced', 'goods', 'exempt'];

    public function key(): string
    {
        return $this->line_key ?? $this->id;
    }

    protected static function booted(): void
    {
        $draftOnly = function (QuoteLine $line): void {
            $status = QuoteVersion::query()->whereKey($line->quote_version_id)->value('status');
            $choosing = $status === 'sent' && $line->exists && array_diff(array_keys($line->getDirty()), ['chosen', 'updated_at']) === [] && $line->isDirty('chosen');
            if ($status !== 'draft' && ! $choosing) {
                throw new LogicException('Lines of a sent quote do not change.');
            }
        };
        static::creating($draftOnly);
        static::updating($draftOnly);
        static::deleting($draftOnly);
    }

    protected function casts(): array
    {
        return ['position' => 'integer', 'quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'unit_cost' => 'decimal:4', 'discount_ppm' => 'integer', 'chosen' => 'boolean', 'net_minor' => 'integer', 'cost_minor' => 'integer'];
    }
}
