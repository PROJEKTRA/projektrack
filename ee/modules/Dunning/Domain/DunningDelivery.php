<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One mail of a reminder to one recipient.
 *
 * @property string $id
 * @property string $dunning_notice_id
 * @property string $recipient
 * @property string $status queued, sent or failed
 * @property string $sent_by
 */
#[Fillable(['dunning_notice_id', 'recipient', 'status', 'sent_by'])]
class DunningDelivery extends Model
{
    use BelongsToTenant, HasUlids;
}
