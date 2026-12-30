<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The answer of one person to an approval.
 *
 * @property string $id
 * @property string $approval_id
 * @property string $user_id
 * @property int $attempt
 * @property int $position step of the approval
 * @property string|null $shown_hash of what the person was shown
 * @property string|null $decided_by the deputy who answered for the person (S-2001)
 * @property bool|null $approved null until the person decided
 * @property string|null $comment
 * @property CarbonInterface|null $decided_at
 */
#[Fillable(['approval_id', 'user_id', 'attempt', 'position', 'approved', 'comment', 'decided_at', 'shown_hash', 'decided_by'])]
class Vote extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_approval_votes';

    /** @return BelongsTo<Approval, $this> */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class);
    }

    protected function casts(): array
    {
        return ['attempt' => 'integer', 'position' => 'integer', 'approved' => 'boolean', 'decided_at' => 'datetime'];
    }
}
