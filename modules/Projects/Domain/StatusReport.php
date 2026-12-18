<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\ProjectScoped;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The status report of a project for a period (BL-060). A draft shows the
 * figures live; approving writes them once and seals the report, a change
 * after that is a new version.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property CarbonInterface $period_from
 * @property CarbonInterface $period_to
 * @property int $version
 * @property string $health
 * @property string|null $highlights
 * @property string|null $risks
 * @property string|null $next_steps
 * @property array<string, mixed>|null $figures
 * @property string $status
 * @property CarbonInterface|null $approved_at
 * @property string|null $approved_by
 * @property string $created_by
 * @property CarbonInterface|null $created_at
 */
// Status, figures, approval, version and creator are set by StatusReports with forceFill, never from a request.
#[Fillable(['project_id', 'period_from', 'period_to', 'health', 'highlights', 'risks', 'next_steps'])]
class StatusReport extends Model implements ProjectScoped
{
    use BelongsToTenant, HasUlids;

    protected $table = 'project_status_reports';

    public const array HEALTH = ['green', 'amber', 'red'];

    public function scopedProjectId(): string
    {
        return $this->project_id;
    }

    /** Set only while seal() saves: a draft becomes approved on this path and no other. */
    private bool $sealing = false;

    /**
     * Seals the report: the figures are written once and the report never changes again.
     *
     * @param  array<string, mixed>  $figures
     */
    public function seal(string $by, array $figures): void
    {
        $this->sealing = true;
        try {
            $this->forceFill(['status' => 'approved', 'approved_at' => now(), 'approved_by' => $by, 'figures' => $figures])->save();
        } finally {
            $this->sealing = false;
        }
    }

    protected static function booted(): void
    {
        // A report is born a draft without figures and approval.
        static::creating(function (StatusReport $report): void {
            if (($report->getAttribute('status') ?? 'draft') !== 'draft' || $report->figures !== null || $report->approved_at !== null || $report->approved_by !== null) {
                throw new LogicException('A status report starts as a draft.');
            }
        });
        // The sealed state is checked on the stored value: a draft may become approved by seal(), nothing may change after.
        static::updating(function (StatusReport $report): void {
            if ($report->getOriginal('status') === 'approved' || ($report->status === 'approved' && ! $report->sealing)) {
                throw new LogicException('An approved status report does not change.');
            }
        });
        static::deleting(function (StatusReport $report): void {
            if ($report->getOriginal('status') === 'approved') {
                throw new LogicException('An approved status report is not deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'version' => 'integer', 'figures' => 'array', 'approved_at' => 'datetime'];
    }
}
