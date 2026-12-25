<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Evidence: who did what with a request and when. It never changes.
 *
 * @property string $id
 * @property string $signoff_request_id
 * @property string $kind requested, withdrawn, commented or approved
 * @property string $name
 * @property string|null $user_id who asked or withdrew; for an answer of the customer whoever made the link
 * @property string|null $comment
 * @property string|null $ip_address of the customer
 * @property string|null $browser
 * @property string|null $shared_link_id
 * @property string $content_hash of the report
 * @property CarbonInterface $occurred_at
 */
#[Fillable(['signoff_request_id', 'kind', 'name', 'user_id', 'comment', 'ip_address', 'browser', 'shared_link_id', 'content_hash', 'occurred_at'])]
class SignoffEvent extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Evidence of an approval does not change.'));
        static::deleting(fn () => throw new LogicException('Evidence of an approval is not deleted.'));
    }

    protected function casts(): array
    {
        return ['ip_address' => 'encrypted', 'comment' => 'encrypted', 'occurred_at' => 'datetime'];
    }
}
