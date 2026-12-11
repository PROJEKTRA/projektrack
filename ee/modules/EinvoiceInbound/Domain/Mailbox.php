<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The mailbox suppliers send their e-invoices to, one per company.
 *
 * @property string $id
 * @property string $host
 * @property string $username
 * @property string $password encrypted, never shown again
 * @property int $uid_validity
 * @property int $last_uid the newest mail read
 * @property CarbonInterface|null $checked_at
 * @property string|null $error key of a string, null when the last check went well
 * @property string $set_up_by
 */
#[Fillable(['host', 'username', 'password', 'uid_validity', 'last_uid', 'checked_at', 'error', 'set_up_by'])]
#[Hidden(['password'])]
class Mailbox extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'incoming_mailboxes';

    protected function casts(): array
    {
        return ['password' => 'encrypted', 'uid_validity' => 'integer', 'last_uid' => 'integer', 'checked_at' => 'datetime'];
    }
}
