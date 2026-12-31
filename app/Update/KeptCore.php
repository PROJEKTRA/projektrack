<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use Illuminate\Support\Facades\DB;

/** The audit chains and the number series of all companies (S-1878). */
final class KeptCore implements Kept
{
    public function kept(): array
    {
        return [
            'core:updates.kept.audit' => Tally::of(DB::table('audit_log')->orderBy('tenant_id')->orderBy('seq')->select(['tenant_id', 'seq', 'hash'])->cursor()),
            // The next numbers: without gaps also for what is issued afterwards.
            'core:updates.kept.sequences' => Tally::of(DB::table('number_sequences')->orderBy('tenant_id')->orderBy('id')->select(['tenant_id', 'document_type', 'period_key', 'next_value'])->cursor()),
        ];
    }
}
