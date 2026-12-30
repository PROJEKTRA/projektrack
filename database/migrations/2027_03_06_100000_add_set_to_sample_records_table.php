<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Samples that come and go on their own (S-1988): those of an empty company, and those of a module. */
    public function up(): void
    {
        Schema::table('sample_records', fn (Blueprint $table) => $table->string('sample_set', 40)->default('company'));
    }

    public function down(): void
    {
        Schema::table('sample_records', fn (Blueprint $table) => $table->dropColumn('sample_set'));
    }
};
