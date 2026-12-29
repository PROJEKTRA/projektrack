<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1943: the days of a release are kept when it goes out, so that later changes do not redraw them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_releases', fn (Blueprint $table) => $table->json('days')->nullable());
    }

    public function down(): void
    {
        Schema::table('product_releases', fn (Blueprint $table) => $table->dropColumn('days'));
    }
};
