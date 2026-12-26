<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Authorization\ProjectScoped;
use App\Domain\Money\Amount;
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
 * @property string|null $project_id null for a report over several projects (S-1827)
 * @property list<string>|null $project_ids the projects of such a report
 * @property int $left_out how many projects with time it leaves out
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
 * @property string $scope project, work_package, contract or user (S-0953), company or person (S-1827)
 * @property string|null $scope_id
 */
#[Fillable(['number', 'version', 'project_id', 'period_from', 'period_to', 'locale', 'with_amounts', 'snapshot', 'content_hash', 'entries', 'created_by', 'approved_at', 'approved_by', 'outdated_at', 'scope', 'scope_id', 'project_ids', 'left_out'])]
class ServiceReport extends Model implements ProjectScoped
{
    use BelongsToTenant, HasUlids;

    /** What may be set later, once each. */
    private const array MARKS = ['approved_at', 'approved_by', 'outdated_at'];

    public function scopedProjectId(): ?string
    {
        return $this->project_id;
    }

    /** @return list<string> the project of the report, or all of one over several */
    public function projectIds(): array
    {
        return $this->project_id === null ? $this->project_ids ?? [] : [$this->project_id];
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

    /**
     * The basis of the amount: the valued rows per work package and rate, in the order
     * they first appear, each rounded once, as the amount of the report and the invoice.
     *
     * @return list<array{package: string, rate: string, currency: string, minutes: int, amount_minor: int}>
     */
    public function rateGroups(): array
    {
        $groups = [];
        $content = $this->content();
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
            if (is_array($line) && is_int($line['amount_minor'] ?? null) && is_string($line['rate'] ?? null) && is_string($line['currency'] ?? null) && is_int($line['minutes'] ?? null)) {
                $package = is_string($line['package'] ?? null) ? $line['package'] : '';
                $key = "{$package}|{$line['rate']}|{$line['currency']}";
                $groups[$key] ??= ['package' => $package, 'rate' => $line['rate'], 'currency' => $line['currency'], 'minutes' => 0, 'amount_minor' => 0];
                $groups[$key]['minutes'] += $line['minutes'];
            }
        }
        foreach ($groups as $key => $group) {
            $groups[$key]['amount_minor'] = Amount::time($group['minutes'], $group['rate'], $group['currency']);
        }

        return array_values($groups);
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

    /**
     * Billed minutes in total, per person and per work package, from the frozen
     * content; most minutes first, then by name.
     *
     * @return array{minutes: int, people: list<array{label: string, minutes: int}>, packages: list<array{label: string, minutes: int}>}
     */
    public function figures(): array
    {
        $content = $this->content();
        $totals = is_array($content['totals'] ?? null) ? $content['totals'] : [];
        $ranked = function (mixed $sums): array {
            $rows = [];
            foreach (is_array($sums) ? $sums : [] as $label => $minutes) {
                $rows[] = ['label' => (string) $label, 'minutes' => is_int($minutes) ? $minutes : 0];
            }
            usort($rows, fn (array $a, array $b): int => [$b['minutes'], $a['label']] <=> [$a['minutes'], $b['label']]);

            return $rows;
        };

        return [
            'minutes' => is_int($content['minutes'] ?? null) ? $content['minutes'] : 0,
            'people' => $ranked($totals['user'] ?? []),
            'packages' => $ranked($totals['package'] ?? []),
        ];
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
        return ['period_from' => 'date', 'period_to' => 'date', 'with_amounts' => 'boolean', 'project_ids' => 'array', 'left_out' => 'integer', 'version' => 'integer', 'approved_at' => 'datetime', 'outdated_at' => 'datetime'];
    }
}
