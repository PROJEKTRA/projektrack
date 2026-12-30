<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * S-2013: who may read a run is asked for the rule as it was then. A version keeps the project it was written for, and
 * a run what else its texts tell of.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_rule_versions', fn (Blueprint $table) => $table->string('scope', 26)->nullable());
        Schema::table('automation_runs', fn (Blueprint $table) => $table->string('about', 100)->nullable());
        // Where an older version belonged is not known: only who may read the log of the whole company sees its runs.
        DB::table('automation_rule_versions')->whereIn('id', DB::table('automation_rules')->whereNotNull('current_version_id')->select('current_version_id'))
            ->update(['scope' => DB::raw("coalesce((select r.project_id from automation_rules r where r.current_version_id = automation_rule_versions.id), 'company')")]);
    }

    public function down(): void
    {
        Schema::table('automation_runs', fn (Blueprint $table) => $table->dropColumn('about'));
        Schema::table('automation_rule_versions', fn (Blueprint $table) => $table->dropColumn('scope'));
    }
};
