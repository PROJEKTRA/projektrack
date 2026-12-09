<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * P-4: time booked before the contract was kept gets the contract its work
 * package has now, the best that is known of it; totals stay as they were.
 * Only the new column is filled: minutes, status and everything else of an
 * approved entry stay untouched. One statement in the database, tenant by
 * tenant through the key of the package.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('time_entries')->whereNull('contract_id')->update([
            'contract_id' => DB::raw('(select work_packages.contract_id from work_packages where work_packages.id = time_entries.work_package_id and work_packages.tenant_id = time_entries.tenant_id)'),
        ]);
    }

    public function down(): void
    {
        // The column goes with its own migration.
    }
};
