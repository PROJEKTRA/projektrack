<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-2041: a hash like "cell", of person, day and work package only. Null in the notes from before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entry_changes', fn (Blueprint $table) => $table->string('place', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('time_entry_changes', fn (Blueprint $table) => $table->dropColumn('place'));
    }
};
