<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1846: whether the days from the year before came by the carry-over, not by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absence_allowances', function (Blueprint $table): void {
            $table->boolean('carried_over')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('absence_allowances', function (Blueprint $table): void {
            $table->dropColumn('carried_over');
        });
    }
};
