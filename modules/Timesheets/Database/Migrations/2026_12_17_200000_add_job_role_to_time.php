<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The job a time was worked in (BL-113). Empty on everything booked before:
 * that time keeps the job role its person had on the day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', fn (Blueprint $table) => $table->ulid('job_role_id')->nullable());
        Schema::table('timers', fn (Blueprint $table) => $table->ulid('job_role_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('time_entries', fn (Blueprint $table) => $table->dropColumn('job_role_id'));
        Schema::table('timers', fn (Blueprint $table) => $table->dropColumn('job_role_id'));
    }
};
