<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1992: how much one person or one machine may send before it waits. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_desk_settings', function (Blueprint $table): void {
            // Of one account in an hour; messages also of one sender by mail.
            $table->unsignedInteger('limit_requests')->default(10);
            $table->unsignedInteger('limit_messages')->default(60);
            // New requests of one sender by mail in 24 hours, and mails of all that went on by themselves.
            $table->unsignedInteger('limit_sender')->default(20);
            $table->unsignedInteger('limit_mails')->default(500);
        });
    }

    public function down(): void
    {
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->dropColumn(['limit_requests', 'limit_messages', 'limit_sender', 'limit_mails']));
    }
};
