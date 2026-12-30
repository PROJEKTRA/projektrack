<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A customer says that a request is solved, or not (S-1996). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_desk_settings', function (Blueprint $table): void {
            // Days after closing in which a customer can open a request again; 0 for never.
            $table->unsignedSmallInteger('reopen_days')->default(14);
        });
        Schema::table('service_requests', function (Blueprint $table): void {
            // The customer said so, but the workflow asks staff for something before it closes.
            $table->dateTime('said_solved_at')->nullable();
            // The closed request a new one is about.
            $table->ulid('follows_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_requests', fn (Blueprint $table) => $table->dropColumn(['said_solved_at', 'follows_id']));
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->dropColumn('reopen_days'));
    }
};
