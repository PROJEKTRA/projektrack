<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1857: the minutes behind the hours of a copied time line, so its amount stays the same to the cent. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', fn (Blueprint $table) => $table->integer('billed_minutes')->nullable());
    }

    public function down(): void
    {
        Schema::table('invoice_lines', fn (Blueprint $table) => $table->dropColumn('billed_minutes'));
    }
};
