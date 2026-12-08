<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-032: the billable flag, rounding step and minimum of a cell as they were at
 * its first approval. Corrections and later approvals of the same cell use
 * them; entries approved before stay without (null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->boolean('billable')->nullable();
            $table->unsignedSmallInteger('rounding_minutes')->nullable();
            $table->unsignedSmallInteger('minimum_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->dropColumn(['billable', 'rounding_minutes', 'minimum_minutes']);
        });
    }
};
