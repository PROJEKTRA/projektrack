<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-2067: when somebody said that a release is out, how it stood then, and what was moved with it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_releases', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable();
            $table->json('result')->nullable();
            $table->json('moved')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_releases', fn (Blueprint $table) => $table->dropColumn(['closed_at', 'result', 'moved']));
    }
};
