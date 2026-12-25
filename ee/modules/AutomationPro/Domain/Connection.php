<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Another system that rules send to, or that calls us. Only who may manage
 * connections decides where data goes; rules choose from the list.
 *
 * @property string $id
 * @property string $name
 * @property 'in'|'out' $direction
 * @property string|null $url where rules send to; encrypted, many receivers put a key into it
 * @property string|null $secret signs what we send, or what a caller has to sign; encrypted
 * @property string|null $token SHA-256 of what a caller has in the address
 * @property CarbonInterface|null $used_at
 */
#[Fillable(['name', 'direction', 'url', 'secret', 'token', 'used_at'])]
#[Hidden(['secret', 'token'])]
class Connection extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_connections';

    public function host(): ?string
    {
        return $this->url === null ? null : (parse_url($this->url, PHP_URL_HOST) ?: null);
    }

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'url' => 'encrypted', 'used_at' => 'datetime'];
    }
}
