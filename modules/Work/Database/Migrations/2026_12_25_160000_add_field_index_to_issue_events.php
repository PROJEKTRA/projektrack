<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Reports ask for the moves of the last weeks; without the index the whole history of the company is read (S-1768). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->index(['tenant_id', 'field', 'occurred_at']));
    }

    public function down(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'field', 'occurred_at']));
    }
};
