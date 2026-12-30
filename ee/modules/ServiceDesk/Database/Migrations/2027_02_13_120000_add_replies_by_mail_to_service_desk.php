<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1902: the key each mail carries, so that its answer finds the request, and the pause when two machines write to each other. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_mails', function (Blueprint $table): void {
            // Only a hash: whoever reads the table cannot answer in the name of a customer.
            $table->char('reply_hash', 64)->nullable();
            $table->index(['tenant_id', 'reply_hash']);
        });
        Schema::table('service_requests', function (Blueprint $table): void {
            $table->dateTime('mails_paused_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_requests', fn (Blueprint $table) => $table->dropColumn('mails_paused_until'));
        Schema::table('service_mails', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'reply_hash']);
            $table->dropColumn('reply_hash');
        });
    }
};
