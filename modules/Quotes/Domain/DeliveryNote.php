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
 * A delivery note of an accepted quote (S-1731), sealed when it is made.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $quote_id
 * @property string $number
 * @property CarbonInterface $issued_on
 * @property string $snapshot
 * @property string $content_hash
 * @property string $created_by
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 */
#[Fillable(['quote_id', 'number', 'issued_on', 'snapshot', 'content_hash', 'created_by', 'cancelled_at', 'cancelled_by', 'cancel_reason'])]
class DeliveryNote extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return array<array-key, mixed> */
    public function content(): array
    {
        if (! hash_equals($this->content_hash, hash('sha256', $this->snapshot))) {
            throw new LogicException('The content of the delivery note was changed.');
        }
        $content = json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return is_array($content) ? $content : [];
    }

    /** @return list<array{position: int, description: string, quantity: string, unit: string}> */
    public function lines(): array
    {
        $lines = [];
        foreach ((array) ($this->content()['lines'] ?? []) as $l) {
            if (is_array($l) && is_int($l['position'] ?? null) && is_string($l['description'] ?? null) && is_string($l['quantity'] ?? null) && is_string($l['unit'] ?? null)) {
                $lines[] = ['position' => $l['position'], 'description' => $l['description'], 'quantity' => $l['quantity'], 'unit' => $l['unit']];
            }
        }

        return $lines;
    }

    protected static function booted(): void
    {
        // Only the taking back, once: the sealed content never changes.
        static::updating(function (DeliveryNote $note): void {
            if ($note->getOriginal('cancelled_at') !== null || array_diff(array_keys($note->getDirty()), ['cancelled_at', 'cancelled_by', 'cancel_reason', 'updated_at']) !== []) {
                throw new LogicException('A delivery note does not change.');
            }
        });
        static::deleting(fn () => throw new LogicException('A delivery note is not deleted.'));
    }

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'cancelled_at' => 'datetime'];
    }
}
