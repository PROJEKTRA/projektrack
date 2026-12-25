<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The name of the rule that wrote a comment in the name of its owner (WRK-3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_comments', fn (Blueprint $table) => $table->string('rule', 120)->nullable());
    }

    public function down(): void
    {
        Schema::table('issue_comments', fn (Blueprint $table) => $table->dropColumn('rule'));
    }
};
