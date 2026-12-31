<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A mail to somebody of the customer about a request.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_request_id
 * @property string|null $service_message_id
 * @property string $kind receipt, answer or solved
 * @property string $recipient
 * @property string $locale
 * @property string $status queued, sent, failed or bounced
 * @property string|null $reply_hash of the key its answer names
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['service_request_id', 'service_message_id', 'kind', 'recipient', 'locale', 'status', 'reply_hash'])]
class ServiceMail extends Model
{
    use BelongsToTenant, HasUlids;
}
