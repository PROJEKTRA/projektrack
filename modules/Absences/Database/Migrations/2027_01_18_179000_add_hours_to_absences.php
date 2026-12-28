<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leave by the hour (S-1854). Half days stay the unit of what is there; hours stand beside them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absence_requests', function (Blueprint $table): void {
            $table->string('from_time', 5)->nullable();
            $table->string('to_time', 5)->nullable();
            $table->unsignedSmallInteger('minutes')->nullable();
        });
        Schema::table('absence_days', function (Blueprint $table): void {
            $table->unsignedSmallInteger('minutes')->nullable();
            // The hours the person had to work that day: the minutes are this part of a day.
            $table->unsignedSmallInteger('day_minutes')->nullable();
        });
        Schema::table('absence_allowances', function (Blueprint $table): void {
            $table->unsignedSmallInteger('carried_parts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('absence_requests', fn (Blueprint $table) => $table->dropColumn(['from_time', 'to_time', 'minutes']));
        Schema::table('absence_days', fn (Blueprint $table) => $table->dropColumn(['minutes', 'day_minutes']));
        Schema::table('absence_allowances', fn (Blueprint $table) => $table->dropColumn('carried_parts'));
    }
};
