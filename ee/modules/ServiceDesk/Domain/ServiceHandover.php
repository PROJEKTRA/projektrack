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
 * A request that went to a deputy, or could not (S-1914).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_cover_id
 * @property string $service_request_id
 * @property bool $taken false: the deputy may not open it
 * @property CarbonInterface|null $settled_at taken back, or left with the deputy
 */
#[Fillable(['service_cover_id', 'service_request_id', 'taken', 'settled_at'])]
class ServiceHandover extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['taken' => 'boolean', 'settled_at' => 'datetime'];
    }
}
