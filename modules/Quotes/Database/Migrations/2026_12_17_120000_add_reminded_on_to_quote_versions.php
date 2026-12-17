<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The day somebody was told that the offer runs out; once per version.
        Schema::table('quote_versions', fn (Blueprint $table) => $table->date('reminded_on')->nullable());
    }

    public function down(): void
    {
        Schema::table('quote_versions', fn (Blueprint $table) => $table->dropColumn('reminded_on'));
    }
};
