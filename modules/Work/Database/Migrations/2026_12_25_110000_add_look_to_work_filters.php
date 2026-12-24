<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* How the list looks when a kept filter is opened (S-1757); null for those kept before. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_filters', fn (Blueprint $table) => $table->json('look')->nullable());
    }

    public function down(): void
    {
        Schema::table('work_filters', fn (Blueprint $table) => $table->dropColumn('look'));
    }
};
