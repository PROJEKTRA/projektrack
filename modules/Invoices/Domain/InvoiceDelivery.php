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

/**
 * One mail of an invoice to one address, or its handover in a portal of the client or on paper (S-1803).
 *
 * @property string $id
 * @property string $invoice_id
 * @property string $recipient
 * @property string $status
 * @property string $sent_by
 * @property string $kind to, cc or bcc; portal or paper without a recipient
 * @property CarbonInterface|null $delivered_on the day a person handed it over
 * @property string|null $reference what the portal answered, or the number of the letter
 * @property string|null $subject own subject
 * @property string|null $message own message
 * @property string|null $attachment_file_id an extra file, never part of the sealed document
 * @property CarbonInterface|null $cleared_at when words and extra file were deleted (S-1845)
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at by when it went out, or last failed
 */
#[Fillable(['invoice_id', 'recipient', 'status', 'sent_by', 'kind', 'subject', 'message', 'attachment_file_id', 'delivered_on', 'reference', 'cleared_at'])]
class InvoiceDelivery extends Model
{
    use BelongsToTenant, HasUlids;

    /** Handed over by a person, not mailed by the program. */
    public const array BY_HAND = ['portal', 'paper'];

    /** @var array<string, string> */
    protected $casts = ['delivered_on' => 'date', 'cleared_at' => 'datetime'];
}
