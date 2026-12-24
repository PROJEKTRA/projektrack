<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The order confirmation of an accepted quote (S-1731), sealed when it is made.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $quote_id
 * @property string $quote_version_id
 * @property string $number
 * @property CarbonInterface $issued_on
 * @property string $snapshot
 * @property string $content_hash
 * @property string $created_by
 */
#[Fillable(['quote_id', 'quote_version_id', 'number', 'issued_on', 'snapshot', 'content_hash', 'created_by'])]
class OrderConfirmation extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return array<array-key, mixed> */
    public function content(): array
    {
        if (! hash_equals($this->content_hash, hash('sha256', $this->snapshot))) {
            throw new LogicException('The content of the order confirmation was changed.');
        }
        $content = json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return is_array($content) ? $content : [];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An order confirmation does not change.'));
        static::deleting(fn () => throw new LogicException('An order confirmation is not deleted.'));
    }

    protected function casts(): array
    {
        return ['issued_on' => 'date'];
    }
}
