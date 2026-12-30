<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One call of a webhook; kept for a month.
 *
 * @property string $id
 * @property string $webhook_id
 * @property string $event
 * @property string $body encrypted: it can carry what was written to a customer
 * @property 'waiting'|'sent'|'failed' $status
 * @property int $attempts
 * @property int|null $answer HTTP status
 * @property CarbonInterface $created_at
 */
#[Fillable(['webhook_id', 'event', 'body', 'status', 'attempts', 'answer'])]
class WebhookCall extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'attempts' => 'integer', 'answer' => 'integer'];
    }
}
