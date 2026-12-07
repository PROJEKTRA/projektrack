<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Authorization\ProjectScoped;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A generated service report. Its content never changes; a new one is generated instead.
 * Approval and the outdated mark are set once each (S-0957).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $number
 * @property int $version
 * @property string $project_id
 * @property CarbonInterface $period_from
 * @property CarbonInterface $period_to
 * @property string $locale
 * @property bool $with_amounts
 * @property string $snapshot
 * @property string $content_hash
 * @property string|null $entries
 * @property string $created_by
 * @property CarbonInterface|null $approved_at
 * @property string|null $approved_by
 * @property CarbonInterface|null $outdated_at
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['number', 'version', 'project_id', 'period_from', 'period_to', 'locale', 'with_amounts', 'snapshot', 'content_hash', 'entries', 'created_by', 'approved_at', 'approved_by', 'outdated_at'])]
class ServiceReport extends Model implements ProjectScoped
{
    use BelongsToTenant, HasUlids;

    /** What may be set later, once each. */
    private const array MARKS = ['approved_at', 'approved_by', 'outdated_at'];

    public function scopedProjectId(): string
    {
        return $this->project_id;
    }

    public function status(): string
    {
        return $this->outdated_at !== null ? 'outdated' : ($this->approved_at !== null ? 'approved' : 'draft');
    }

    /** The number with its version from the second one on, for example "SR-2026-0012 v2". */
    public function label(): string
    {
        return $this->version > 1 ? "{$this->number} v{$this->version}" : $this->number;
    }

    public function fileName(string $format): string
    {
        return ($this->version > 1 ? "{$this->number}-v{$this->version}" : $this->number).".{$format}";
    }

    /** @return list<string>|null ids of the billable entries of the report; null for reports generated before they were kept */
    public function entryIds(): ?array
    {
        if ($this->entries === null) {
            return null;
        }
        $ids = json_decode($this->entries, true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_filter(is_array($ids) ? $ids : [], is_string(...)));
    }

    /** @return array<mixed> the content, checked against its hash */
    public function content(): array
    {
        if (! hash_equals($this->content_hash, hash('sha256', $this->snapshot))) {
            throw new LogicException("The content of {$this->number} was changed.");
        }
        $content = json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return is_array($content) ? $content : [];
    }

    protected static function booted(): void
    {
        static::updating(function (ServiceReport $report): void {
            foreach (array_keys($report->getDirty()) as $key) {
                if ($key !== 'updated_at' && (! in_array($key, self::MARKS, true) || $report->getOriginal($key) !== null)) {
                    throw new LogicException('Service reports do not change.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('Service reports are not deleted.'));
    }

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'with_amounts' => 'boolean', 'version' => 'integer', 'approved_at' => 'datetime', 'outdated_at' => 'datetime'];
    }
}
