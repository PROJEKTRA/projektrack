<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1942: how much of their time people have for a release, in percent; who is not named has all of it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_releases', fn (Blueprint $table) => $table->json('shares')->nullable());
    }

    public function down(): void
    {
        Schema::table('product_releases', fn (Blueprint $table) => $table->dropColumn('shares'));
    }
};
