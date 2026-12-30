<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-2046: figures of many projects over a year are summed from this index alone, without reading each entry. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', fn (Blueprint $table) => $table->index(['tenant_id', 'project_id', 'work_date', 'status', 'work_package_id', 'contract_id', 'user_id', 'job_role_id', 'duration_minutes', 'billable_minutes', 'id'], 'time_entries_figures'));
    }

    public function down(): void
    {
        Schema::table('time_entries', fn (Blueprint $table) => $table->dropIndex('time_entries_figures'));
    }
};
