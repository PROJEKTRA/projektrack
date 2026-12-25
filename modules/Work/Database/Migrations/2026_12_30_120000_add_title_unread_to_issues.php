<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A title that a rule wrote with words of AI leaves the company only after a person (AUT-3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->boolean('title_unread')->default(false));
    }

    public function down(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->dropColumn('title_unread'));
    }
};
