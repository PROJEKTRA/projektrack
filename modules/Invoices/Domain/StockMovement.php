<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One movement of the stock of an item (S-1741). Never changed and never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $item_id
 * @property string $kind
 * @property int $quantity whole ten-thousandths, signed
 * @property string|null $reason
 * @property string|null $source_id the delivery note
 * @property string|null $source_number
 * @property string $created_by
 * @property CarbonInterface $created_at
 */
#[Fillable(['item_id', 'kind', 'quantity', 'reason', 'source_id', 'source_number', 'created_by'])]
class StockMovement extends Model
{
    use BelongsToTenant, HasUlids;

    /** What a person can record. */
    public const array MANUAL = ['receipt', 'correction'];

    protected $table = 'invoice_stock_movements';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A stock movement does not change: another movement takes it back.'));
        static::deleting(fn () => throw new LogicException('A stock movement is never deleted.'));
    }

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }
}
