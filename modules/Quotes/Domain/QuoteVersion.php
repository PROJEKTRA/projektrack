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
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One version of a quote. Only a draft changes; after sending, only the
 * decision of the customer is added.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $quote_id
 * @property int $version
 * @property string $status draft, sent, accepted or declined
 * @property CarbonInterface $valid_until
 * @property int $discount_ppm
 * @property string|null $intro
 * @property string|null $closing
 * @property int $net_minor
 * @property CarbonInterface|null $reminded_on
 * @property CarbonInterface|null $ending_told_on when rules heard that it ends soon without an answer
 * @property CarbonInterface|null $ended_told_on when rules heard that it ended without one
 * @property string|null $snapshot
 * @property string|null $content_hash
 * @property CarbonInterface|null $sent_at
 * @property string|null $sent_by
 * @property CarbonInterface|null $decided_on
 * @property string|null $decided_by
 * @property string|null $decided_name
 * @property string|null $decision_note
 * @property string|null $decided_link_id the link the customer used; null when a user entered the decision
 * @property-read Quote $quote
 */
#[Fillable(['quote_id', 'version', 'status', 'valid_until', 'discount_ppm', 'intro', 'closing', 'net_minor', 'snapshot', 'content_hash', 'sent_at', 'sent_by', 'decided_on', 'decided_by', 'decided_name', 'decision_note', 'decided_link_id'])]
class QuoteVersion extends Model
{
    use BelongsToTenant, HasUlids;

    private const array AFTER_SENDING = ['status', 'net_minor', 'decided_on', 'decided_by', 'decided_name', 'decision_note', 'decided_link_id', 'updated_at', 'reminded_on', 'ending_told_on', 'ended_told_on'];

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** As people see it: an open offer past its day has expired. */
    public function shownStatus(string $today): string
    {
        return $this->status === 'sent' && $this->valid_until->toDateString() < $today ? 'expired' : $this->status;
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** @return HasMany<QuoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(QuoteLine::class)->orderBy('position');
    }

    /** @return array<mixed> the quote as sent, checked against its hash */
    public function content(): array
    {
        if ($this->snapshot === null || $this->content_hash === null || ! hash_equals($this->content_hash, hash('sha256', $this->snapshot))) {
            throw new LogicException('The content of the quote was changed.');
        }
        $content = json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return is_array($content) ? $content : [];
    }

    protected static function booted(): void
    {
        static::updating(function (QuoteVersion $version): void {
            if ($version->getOriginal('status') === 'draft') {
                return;
            }
            if ($version->getOriginal('status') !== 'sent' || $version->status === 'draft' || array_diff(array_keys($version->getDirty()), self::AFTER_SENDING) !== []
                // The total follows the choice of the customer, never anything else.
                || ($version->isDirty('net_minor') && $version->status !== 'accepted')) {
                throw new LogicException('A sent quote does not change; a new version does.');
            }
        });
        static::deleting(function (QuoteVersion $version): void {
            if ($version->getOriginal('status') !== 'draft') {
                throw new LogicException('Sent quotes are not deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'valid_until' => 'date', 'discount_ppm' => 'integer', 'net_minor' => 'integer', 'sent_at' => 'datetime', 'decided_on' => 'date', 'reminded_on' => 'date', 'ending_told_on' => 'date', 'ended_told_on' => 'date'];
    }
}
