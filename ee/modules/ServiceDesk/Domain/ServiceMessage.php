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
use LogicException;

/**
 * What customer or company wrote in a request. It does not change; only its text can be removed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_request_id
 * @property string $side customer or staff
 * @property string|null $author_id
 * @property string|null $author_name only of somebody without an account
 * @property string|null $author_email of who wrote by mail
 * @property string|null $body
 * @property bool $by_mail its sender is a claim, nobody signed in
 * @property string|null $quoted earlier mails below the words, and what is beyond the length of a message
 * @property list<array{name: string, why: string}>|null $held_back files that did not come through
 * @property string|null $mail_id
 * @property CarbonInterface|null $removed_at
 * @property string|null $removed_by
 * @property string|null $sent_key
 * @property string|null $rule its name, when a rule wrote it as its author (S-2003)
 * @property CarbonInterface $written_at
 */
#[Fillable(['service_request_id', 'side', 'author_id', 'author_name', 'author_email', 'by_mail', 'quoted', 'held_back', 'mail_id', 'body', 'removed_at', 'removed_by', 'sent_key', 'written_at', 'rule'])]
class ServiceMessage extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return BelongsToMany<StoredFile, $this, ServiceMessageFile> */
    public function files(): BelongsToMany
    {
        return $this->belongsToMany(StoredFile::class, 'service_message_files', 'service_message_id', 'file_id')->using(ServiceMessageFile::class)->orderBy('service_message_files.id');
    }

    protected static function booted(): void
    {
        static::updating(function (ServiceMessage $message): void {
            // The name of somebody without an account goes with the text, and never changes to another one.
            $free = $message->author_name === null ? ['author_name'] : [];
            if (array_diff(array_keys($message->getDirty()), ['body', 'quoted', 'held_back', 'author_email', 'mail_id', 'removed_at', 'removed_by', 'updated_at', ...$free]) !== [] || $message->body !== null || $message->quoted !== null) {
                throw new LogicException('A message does not change after it was sent.');
            }
        });
        static::deleting(fn () => throw new LogicException('A message is not deleted, only its text.'));
    }

    protected function casts(): array
    {
        return ['by_mail' => 'boolean', 'held_back' => 'encrypted:array', 'removed_at' => 'datetime', 'written_at' => 'datetime'];
    }
}
