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
 * Somebody stands in for a person who is away (S-1914). Only until when, never why.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id who is away
 * @property string $deputy_id
 * @property CarbonInterface $until the last day away
 * @property CarbonInterface|null $ended_at null while it lasts
 */
#[Fillable(['user_id', 'deputy_id', 'until', 'ended_at'])]
class ServiceCover extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['until' => 'date', 'ended_at' => 'datetime'];
    }
}
