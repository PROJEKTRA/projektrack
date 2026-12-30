<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Repairs of the review of mails: the text of mails that wait counts, a hundred names of files fit, and two addresses that look alike can both be blocked. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_inbound_mails', function (Blueprint $table): void {
            $table->unsignedInteger('text_bytes')->default(0);
        });
        Schema::table('service_messages', function (Blueprint $table): void {
            $table->longText('held_back')->nullable()->change();
        });
        Schema::table('service_blocked_senders', function (Blueprint $table): void {
            $table->index(['tenant_id', 'email']);
            $table->dropUnique(['tenant_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::table('service_blocked_senders', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'email']);
            $table->dropIndex(['tenant_id', 'email']);
        });
        Schema::table('service_messages', function (Blueprint $table): void {
            $table->text('held_back')->nullable()->change();
        });
        Schema::table('service_inbound_mails', function (Blueprint $table): void {
            $table->dropColumn('text_bytes');
        });
    }
};
