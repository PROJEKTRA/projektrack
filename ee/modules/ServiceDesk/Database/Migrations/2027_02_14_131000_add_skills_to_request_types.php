<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Skills a kind of request needs, and whether customers read who is in charge of them (S-2002). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_types', fn (Blueprint $table) => $table->json('skills')->nullable());
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->boolean('shows_owner')->default(false));
    }

    public function down(): void
    {
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->dropColumn('shows_owner'));
        Schema::table('request_types', fn (Blueprint $table) => $table->dropColumn('skills'));
    }
};
