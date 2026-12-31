<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-2036: the hours of people over a year are summed from this index alone. It takes the place of the one with its first three columns. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', fn (Blueprint $table) => $table->index(['tenant_id', 'user_id', 'work_date', 'status', 'billable', 'billable_minutes', 'duration_minutes'], 'time_entries_people'));
        Schema::table('time_entries', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'user_id', 'work_date']));
    }

    public function down(): void
    {
        Schema::table('time_entries', fn (Blueprint $table) => $table->index(['tenant_id', 'user_id', 'work_date']));
        Schema::table('time_entries', fn (Blueprint $table) => $table->dropIndex('time_entries_people'));
    }
};
