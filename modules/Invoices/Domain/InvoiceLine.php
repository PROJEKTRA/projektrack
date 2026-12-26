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
use LogicException;

/**
 * A line of an invoice. Lines change only while it is a draft.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $invoice_id
 * @property int $position
 * @property string $description
 * @property int|null $minutes
 * @property string|null $quantity
 * @property string $unit
 * @property string $unit_price
 * @property string $rate_class
 * @property int $net_minor
 * @property int $discount_ppm discount of the line, in millionths
 * @property string|null $expense_id a line of an expense; it is added and removed, not edited
 * @property string|null $prior_price the price before the draft was converted, until this one is changed (S-1830)
 * @property string|null $prior_currency
 * @property int|null $billed_minutes the minutes behind the hours of a copied time line, until its hours, price or discount are changed (S-1857)
 */
#[Fillable(['invoice_id', 'position', 'description', 'minutes', 'quantity', 'unit', 'unit_price', 'rate_class', 'net_minor', 'expense_id', 'discount_ppm', 'prior_price', 'prior_currency', 'billed_minutes'])]
class InvoiceLine extends Model
{
    use BelongsToTenant, HasUlids;

    protected $attributes = ['discount_ppm' => 0];

    protected static function booted(): void
    {
        $draftOnly = function (InvoiceLine $line): void {
            if (Invoice::query()->whereKey($line->invoice_id)->value('status') !== 'draft') {
                throw new LogicException('Lines of finalized invoices do not change.');
            }
        };
        static::creating($draftOnly);
        static::updating($draftOnly);
        static::deleting($draftOnly);
    }

    /** @return array<string, mixed> how the line stands on the document: copied time as the time it was, so hours, amount and e-invoice are those of the first invoice (S-1857) */
    public function printed(): array
    {
        return [...$this->only(['position', 'description', 'minutes', 'quantity', 'unit', 'unit_price']), ...($this->billed_minutes === null ? [] : ['minutes' => $this->billed_minutes, 'quantity' => null]), 'net_minor' => $this->net_minor];
    }

    protected function casts(): array
    {
        return ['position' => 'integer', 'minutes' => 'integer', 'billed_minutes' => 'integer', 'quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'prior_price' => 'decimal:4', 'net_minor' => 'integer', 'discount_ppm' => 'integer'];
    }
}
