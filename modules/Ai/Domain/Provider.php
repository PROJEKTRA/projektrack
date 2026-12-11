<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A model the company uses, with its own key.
 *
 * @property string $id
 * @property string $name
 * @property 'chat'|'messages' $kind the interface it speaks
 * @property string $url
 * @property string|null $api_key encrypted
 * @property string|null $key_print
 * @property string $model
 * @property int $input_price minor units of the base currency for a million tokens
 * @property int $output_price
 */
#[Fillable(['name', 'kind', 'url', 'api_key', 'key_print', 'model', 'input_price', 'output_price'])]
#[Hidden(['api_key'])]
class Provider extends Model
{
    use BelongsToTenant, HasUlids;

    public const array KINDS = ['chat', 'messages'];

    protected $table = 'ai_providers';

    protected function casts(): array
    {
        return ['api_key' => 'encrypted', 'input_price' => 'integer', 'output_price' => 'integer'];
    }
}
