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
 * Somebody a rule gives requests of a queue to (S-1910).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_queue_id
 * @property string $user_id
 * @property int $position in the list of the queue
 * @property int $turn the lowest is next
 */
#[Fillable(['service_queue_id', 'user_id', 'position', 'turn'])]
class QueuePerson extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_queue_people';

    protected function casts(): array
    {
        return ['position' => 'integer', 'turn' => 'integer'];
    }
}
