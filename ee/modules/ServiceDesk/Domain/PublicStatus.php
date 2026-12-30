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
 * What customers read instead of a status of the company, and whether it stops the clocks. Without a row it is the
 * usual word of its category and the clocks run.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $workflow_id
 * @property string $status
 * @property string $public_status
 * @property bool $pauses the clocks of a request stand still in it (S-1900)
 */
#[Fillable(['workflow_id', 'status', 'public_status', 'pauses'])]
class PublicStatus extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_public_statuses';

    protected function casts(): array
    {
        return ['pauses' => 'boolean'];
    }
}
