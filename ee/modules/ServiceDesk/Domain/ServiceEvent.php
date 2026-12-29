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
use LogicException;

/**
 * One step in the history of a request for staff (S-1993). It is only ever added.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_request_id
 * @property string $kind
 * @property string|null $actor_id
 * @property array<string, string|int|bool|null>|null $data
 * @property CarbonInterface $happened_at
 */
#[Fillable(['service_request_id', 'kind', 'actor_id', 'data', 'happened_at'])]
class ServiceEvent extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The history of a request does not change.'));
        static::deleting(fn () => throw new LogicException('The history of a request is not deleted.'));
    }

    protected function casts(): array
    {
        return ['data' => 'array', 'happened_at' => 'datetime'];
    }
}
