<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The list of tasks begins with the ones changed last; without the index all of them are sorted for each page (S-1768). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->index(['tenant_id', 'updated_at', 'id']));
    }

    public function down(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'updated_at', 'id']));
    }
};
