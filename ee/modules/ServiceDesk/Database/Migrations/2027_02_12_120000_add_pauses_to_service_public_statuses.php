<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Statuses in which the clocks of a request stand still (S-1900). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_public_statuses', function (Blueprint $table): void {
            $table->boolean('pauses')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('service_public_statuses', fn (Blueprint $table) => $table->dropColumn('pauses'));
    }
};
