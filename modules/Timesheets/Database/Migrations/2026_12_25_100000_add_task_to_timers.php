<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The task a timer runs for, and what its time entry says (S-1756). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timers', function (Blueprint $table): void {
            $table->ulid('issue_id')->nullable();
            $table->string('description', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('timers', fn (Blueprint $table) => $table->dropColumn(['issue_id', 'description']));
    }
};
