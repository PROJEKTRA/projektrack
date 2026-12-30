<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A question a rule asks people before it goes on.
 *
 * @property string $id
 * @property string $subject
 * @property string|null $detail what AI wrote and what is sent after a yes, to be read before
 * @property string|null $link where the thing it is about is shown
 * @property string $asked_by owner of the rule
 * @property string|null $project_id project of the rule that asked
 * @property string|null $about trigger and item the rule that asked started on
 * @property bool $by_ai the subject may hold words AI wrote
 * @property bool $everybody every person has to say yes, not just one
 * @property 'open'|'approved'|'refused'|'expired' $status
 * @property CarbonInterface $due_at
 * @property CarbonInterface $created_at
 * @property-read Collection<int, Vote> $votes
 */
#[Fillable(['subject', 'detail', 'link', 'asked_by', 'project_id', 'about', 'by_ai', 'everybody', 'status', 'due_at'])]
class Approval extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_approvals';

    /** @return HasMany<Vote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class, 'approval_id')->orderBy('id');
    }

    protected function casts(): array
    {
        return ['everybody' => 'boolean', 'by_ai' => 'boolean', 'due_at' => 'datetime'];
    }
}
