<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One mail of a request to one recipient.
 *
 * @property string $id
 * @property string $signoff_request_id
 * @property string $recipient
 * @property string|null $shared_link_id
 * @property string $status queued, sent or failed
 * @property string $sent_by
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['signoff_request_id', 'recipient', 'shared_link_id', 'status', 'sent_by'])]
class SignoffDelivery extends Model
{
    use BelongsToTenant, HasUlids;
}
