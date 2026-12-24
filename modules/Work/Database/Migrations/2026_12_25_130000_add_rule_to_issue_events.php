<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The name of the rule that made the change (S-1761); null when a person did, and before this. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->string('rule', 120)->nullable());
    }

    public function down(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->dropColumn('rule'));
    }
};
