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
 * The part of an incoming invoice a work package bears.
 *
 * @property string $id
 * @property string $incoming_invoice_id
 * @property string $project_id
 * @property string $work_package_id
 * @property string $cost_category
 * @property int $amount_minor
 * @property int $project_amount_minor
 * @property string $project_currency
 */
#[Fillable(['incoming_invoice_id', 'project_id', 'work_package_id', 'cost_category', 'amount_minor', 'project_amount_minor', 'project_currency'])]
class IncomingAllocation extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'incoming_invoice_allocations';

    /** @return BelongsTo<IncomingInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(IncomingInvoice::class, 'incoming_invoice_id');
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'project_amount_minor' => 'integer'];
    }
}
