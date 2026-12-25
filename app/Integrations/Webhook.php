<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An address that hears what happens here.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property bool $active
 * @property int $failures calls in a row that were given up
 */
#[Fillable(['name', 'url', 'secret', 'events', 'active', 'failures'])]
#[Hidden(['secret'])]
class Webhook extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'url' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'failures' => 'integer'];
    }
}
