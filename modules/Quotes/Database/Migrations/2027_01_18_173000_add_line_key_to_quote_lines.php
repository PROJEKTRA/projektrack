<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1849: every save writes the lines anew with other ids; the key stays with a line, so a costing sheet finds it again.
 * Null: a line that was not saved again since; its id is the key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_lines', fn (Blueprint $table) => $table->char('line_key', 26)->nullable());
    }

    public function down(): void
    {
        Schema::table('quote_lines', fn (Blueprint $table) => $table->dropColumn('line_key'));
    }
};
