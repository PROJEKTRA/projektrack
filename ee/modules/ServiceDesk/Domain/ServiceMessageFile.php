<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** A file of a message between customer and company; files of the task are never here. */
class ServiceMessageFile extends Pivot
{
    use BelongsToTenant, HasUlids;

    public $incrementing = false;

    protected $table = 'service_message_files';
}
