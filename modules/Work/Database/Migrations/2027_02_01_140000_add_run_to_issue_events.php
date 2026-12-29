<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The run of the rule that made a change (S-2013). No foreign key: runs belong to another module and are deleted after a while. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->char('run_id', 26)->nullable());
    }

    public function down(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->dropColumn('run_id'));
    }
};
