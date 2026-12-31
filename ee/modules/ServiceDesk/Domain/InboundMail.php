<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\StoredFile;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A mail that came in, and what became of it (S-1901, S-1977). Its words and files are here only while it waits for a
 * person; afterwards they stand in the request, or are gone.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $mailbox_id
 * @property int $uid
 * @property string|null $mail_key
 * @property string $status one of STATUSES
 * @property string|null $reason why it waits: a key of servicedesk:mail.reason
 * @property string $kind of WholeMail
 * @property string|null $email the address it claims to be from
 * @property string|null $sender the name beside it
 * @property string|null $subject
 * @property string|null $body
 * @property list<array{name: string, why: string}>|null $held_back
 * @property string|null $sender_check what the mail server says about the sender
 * @property string|null $mail_id
 * @property int $bytes of its files
 * @property int $text_bytes of its text, while it stands here
 * @property string|null $service_request_id
 * @property string|null $decided_by
 * @property CarbonInterface $arrived_at
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['mailbox_id', 'uid', 'mail_key', 'status', 'reason', 'kind', 'email', 'sender', 'subject', 'body', 'held_back', 'sender_check', 'mail_id', 'bytes', 'text_bytes', 'service_request_id', 'decided_by', 'arrived_at'])]
class InboundMail extends Model
{
    use BelongsToTenant, HasUlids;

    /** unreadable: it broke while it was read, and stands in the mailbox. gone: its time was over, or its data was erased. */
    public const array STATUSES = ['unreadable', 'waiting', 'spam', 'request', 'message', 'machine', 'returned', 'gone'];

    protected $table = 'service_inbound_mails';

    /** @return BelongsToMany<StoredFile, $this, InboundFile> */
    public function files(): BelongsToMany
    {
        return $this->belongsToMany(StoredFile::class, 'service_inbound_files', 'service_inbound_mail_id', 'file_id')->using(InboundFile::class)->orderBy('service_inbound_files.id');
    }

    /** Whether somebody still has to decide, or may decide again. */
    public function undecided(): bool
    {
        return in_array($this->status, ['waiting', 'spam'], true);
    }

    protected function casts(): array
    {
        return ['uid' => 'integer', 'sender' => 'encrypted', 'subject' => 'encrypted', 'body' => 'encrypted', 'held_back' => 'encrypted:array', 'bytes' => 'integer', 'arrived_at' => 'datetime'];
    }
}
