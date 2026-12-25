<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1759: what AI may cost in a month for one person and for one use, in minor units of the base currency. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_settings', fn (Blueprint $table) => $table->unsignedBigInteger('user_month_cost')->nullable());
        Schema::table('ai_use_cases', fn (Blueprint $table) => $table->unsignedBigInteger('month_cost')->nullable());
    }

    public function down(): void
    {
        Schema::table('ai_settings', fn (Blueprint $table) => $table->dropColumn('user_month_cost'));
        Schema::table('ai_use_cases', fn (Blueprint $table) => $table->dropColumn('month_cost'));
    }
};
