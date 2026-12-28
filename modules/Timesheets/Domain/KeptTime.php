<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Update\Kept;
use App\Update\Tally;
use Illuminate\Support\Facades\DB;

/** All approved time (S-1878). */
final class KeptTime implements Kept
{
    public function kept(): array
    {
        return ['timesheets:kept.approved' => Tally::of(DB::table('time_entries')->whereNotNull('approved_at')->orderBy('tenant_id')->orderBy('id')
            ->select(['tenant_id', 'id', 'user_id', 'work_date', 'duration_minutes', 'billable_minutes', 'approved_by', 'approved_at'])->cursor())];
    }
}
