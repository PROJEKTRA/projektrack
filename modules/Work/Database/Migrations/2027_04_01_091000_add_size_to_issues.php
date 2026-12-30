<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A rough size of a task, XS to XL, for products that count in sizes (S-1939). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->string('size', 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('issues', fn (Blueprint $table) => $table->dropColumn('size'));
    }
};
