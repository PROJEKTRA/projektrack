<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Authorization\ProjectScoped;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A task of any type.
 *
 * @property string $id
 * @property string $project_id
 * @property int $no
 * @property string $issue_type_id
 * @property string|null $parent_id
 * @property string $title
 * @property bool $title_unread a rule wrote it with words of AI, and no person has changed it since
 * @property string|null $description
 * @property string $workflow_id
 * @property string $status
 * @property string $status_category
 * @property string $priority
 * @property string|null $assignee_id
 * @property string $reporter_id
 * @property string|null $work_package_id
 * @property string|null $sprint_id
 * @property string|null $release_id of a product, kept also while that module is off (ADR-0014)
 * @property string|null $points
 * @property string|null $size XS to XL, for products that count in sizes
 * @property int|null $estimate_minutes
 * @property CarbonInterface|null $start_date
 * @property CarbonInterface|null $due_date
 * @property string $rank
 * @property CarbonInterface|null $resolved_at
 * @property int $lock_version
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 * @property CarbonInterface|null $deleted_at
 * @property-read Collection<int, IssueLabel> $labels
 */
#[Fillable(['project_id', 'no', 'issue_type_id', 'parent_id', 'title', 'title_unread', 'description', 'workflow_id', 'status', 'status_category', 'priority', 'assignee_id', 'reporter_id', 'work_package_id', 'sprint_id', 'release_id', 'points', 'size', 'estimate_minutes', 'start_date', 'due_date', 'rank', 'resolved_at', 'lock_version'])]
class Issue extends Model implements ProjectScoped
{
    use BelongsToTenant, HasUlids, SoftDeletes;

    public const array PRIORITIES = ['highest', 'high', 'normal', 'low', 'lowest'];

    public const array SIZES = ['XS', 'S', 'M', 'L', 'XL'];

    public function scopedProjectId(): string
    {
        return $this->project_id;
    }

    /** @return HasMany<IssueLabel, $this> */
    public function labels(): HasMany
    {
        return $this->hasMany(IssueLabel::class)->orderBy('name');
    }

    protected function casts(): array
    {
        return ['no' => 'integer', 'points' => 'decimal:1', 'estimate_minutes' => 'integer', 'start_date' => 'date', 'due_date' => 'date', 'resolved_at' => 'datetime', 'lock_version' => 'integer', 'title_unread' => 'boolean'];
    }
}
