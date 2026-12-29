<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A mail somebody does not want (S-1974): of one request, of one kind, or none at all when both are empty.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $recipient
 * @property string $service_request_id
 * @property string $kind
 */
#[Fillable(['recipient', 'service_request_id', 'kind'])]
class MailStop extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_mail_stops';
}
