<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The job a recurring booking is for (S-1750). Empty on earlier ones: they book
 * in the main job of the person, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_bookings', fn (Blueprint $table) => $table->ulid('job_role_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('recurring_bookings', fn (Blueprint $table) => $table->dropColumn('job_role_id'));
    }
};
