<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * That an incoming invoice was paid, and on which day (S-1749, S-1754). Only the taking back may be written afterwards.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $incoming_invoice_id
 * @property string|null $active_key the invoice while the payment counts, null once it is taken back
 * @property int $amount_minor
 * @property CarbonInterface $paid_on
 * @property string $source bank or manual
 * @property string|null $note of who marked it by hand
 * @property string $recorded_by
 * @property CarbonInterface|null $reversed_at
 * @property string|null $reversed_by
 */
#[Fillable(['incoming_invoice_id', 'active_key', 'amount_minor', 'paid_on', 'source', 'note', 'recorded_by', 'reversed_at', 'reversed_by'])]
class IncomingPayment extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'incoming_invoice_payments';

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            if (array_diff(array_keys($payment->getDirty()), ['active_key', 'reversed_at', 'reversed_by', 'updated_at']) !== [] || $payment->getOriginal('reversed_at') !== null) {
                throw new LogicException('A payment is only taken back, never changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('A payment is never deleted.'));
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'paid_on' => 'date', 'note' => 'encrypted', 'reversed_at' => 'datetime'];
    }
}
