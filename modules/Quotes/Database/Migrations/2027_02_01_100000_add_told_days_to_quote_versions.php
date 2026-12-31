<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1885: rules hear once that an offer ends in three days without an answer, and once that it has ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_versions', function (Blueprint $table): void {
            $table->date('ending_told_on')->nullable();
            $table->date('ended_told_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quote_versions', function (Blueprint $table): void {
            $table->dropColumn(['ending_told_on', 'ended_told_on']);
        });
    }
};
