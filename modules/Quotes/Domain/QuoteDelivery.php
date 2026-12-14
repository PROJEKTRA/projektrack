<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One mail of a quote to one recipient.
 *
 * @property string $id
 * @property string $quote_version_id
 * @property string $recipient
 * @property string $kind to, cc or bcc; only "to" gets a link to accept
 * @property string|null $subject the sender's own, with placeholders
 * @property string|null $message the sender's own, with placeholders
 * @property string|null $shared_link_id
 * @property string $status
 * @property string $sent_by
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['quote_version_id', 'recipient', 'kind', 'subject', 'message', 'shared_link_id', 'status', 'sent_by'])]
class QuoteDelivery extends Model
{
    use BelongsToTenant, HasUlids;
}
