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
 * @property string|null $body
 * @property CarbonInterface|null $removed_at
 * @property string|null $removed_by
 * @property string|null $sent_key
 * @property CarbonInterface $written_at
 */
#[Fillable(['service_request_id', 'side', 'author_id', 'author_name', 'body', 'removed_at', 'removed_by', 'sent_key', 'written_at'])]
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
            if (array_diff(array_keys($message->getDirty()), ['body', 'removed_at', 'removed_by', 'updated_at', ...$free]) !== [] || $message->body !== null) {
                throw new LogicException('A message does not change after it was sent.');
            }
        });
        static::deleting(fn () => throw new LogicException('A message is not deleted, only its text.'));
    }

    protected function casts(): array
    {
        return ['removed_at' => 'datetime', 'written_at' => 'datetime'];
    }
}
