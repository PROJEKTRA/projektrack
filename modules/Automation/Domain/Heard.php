<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Automation\Happened;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Something that happened, kept for a few weeks so that a rule can be tried on it (S-2015). It starts nothing.
 *
 * @property string $id
 * @property string $trigger
 * @property string $happened
 * @property CarbonInterface $occurred_at
 */
#[Fillable(['trigger', 'happened', 'occurred_at'])]
class Heard extends Model
{
    use BelongsToTenant, HasUlids;

    public const int KEEP_DAYS = 30;

    /** Events of one trigger that a list or a count looks at: a page has to answer. The daily clean-up keeps no more. */
    public const int KEPT = 1000;

    public $timestamps = false;

    protected $table = 'automation_heard';

    public static function keep(Happened $happened): void
    {
        self::query()->create(['trigger' => $happened->trigger, 'happened' => serialize($happened), 'occurred_at' => now()]);
    }

    public function event(): ?Happened
    {
        $happened = unserialize($this->happened, ['allowed_classes' => [Happened::class]]);

        return $happened instanceof Happened ? $happened : null;
    }

    protected function casts(): array
    {
        return ['happened' => 'encrypted', 'occurred_at' => 'datetime'];
    }
}
