<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What became of a mail, so that none is lost unseen. Kept for 90 days.
 *
 * @property string $id
 * @property string $mailbox_id
 * @property int $uid
 * @property string $sender
 * @property string $subject
 * @property list<array{file: string, invoice: string|null, error: string|null}>|null $results null while or when the mail could not be read
 * @property CarbonInterface $created_at
 */
#[Fillable(['mailbox_id', 'uid', 'sender', 'subject', 'results'])]
class IncomingMail extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'incoming_mails';

    protected function casts(): array
    {
        return ['uid' => 'integer', 'sender' => 'encrypted', 'subject' => 'encrypted', 'results' => 'array'];
    }
}
