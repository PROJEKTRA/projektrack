<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Now, next or later, and the order in that column (S-1935). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_initiatives', function (Blueprint $table): void {
            $table->string('horizon', 8)->default('later');
            $table->unsignedInteger('position')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('product_initiatives', fn (Blueprint $table) => $table->dropColumn(['horizon', 'position']));
    }
};
