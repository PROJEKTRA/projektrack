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
 * The incoming webhook address of the chat tool of a company (BL-064).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $url the whole address, encrypted: it holds the key to the room
 * @property string $host the only part that is shown
 */
#[Fillable(['url', 'host'])]
#[Hidden(['url'])]
class ChatWebhook extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['url' => 'encrypted'];
    }
}
