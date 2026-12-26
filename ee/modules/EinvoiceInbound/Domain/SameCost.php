<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An answer to the question whether an expense and an incoming invoice are the same cost (S-1833).
 *
 * @property string $id
 * @property string $incoming_invoice_id
 * @property string $expense_id
 * @property bool $same
 * @property string|null $active_key
 * @property string $decided_by
 * @property-read IncomingInvoice $invoice
 */
#[Fillable(['incoming_invoice_id', 'expense_id', 'same', 'active_key', 'decided_by'])]
class SameCost extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'incoming_same_costs';

    /** @return BelongsTo<IncomingInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(IncomingInvoice::class, 'incoming_invoice_id');
    }

    protected function casts(): array
    {
        return ['same' => 'boolean'];
    }
}
