<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A rule reminds the customer, and closes a quiet request where the company allows it (S-2003). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_messages', function (Blueprint $table): void {
            $table->string('rule', 191)->nullable();
        });
        Schema::table('service_requests', function (Blueprint $table): void {
            $table->dateTime('rule_closed_at')->nullable();
        });
        Schema::table('service_desk_settings', function (Blueprint $table): void {
            $table->boolean('rules_close')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('service_desk_settings', function (Blueprint $table): void {
            $table->dropColumn('rules_close');
        });
        Schema::table('service_requests', function (Blueprint $table): void {
            $table->dropColumn('rule_closed_at');
        });
        Schema::table('service_messages', function (Blueprint $table): void {
            $table->dropColumn('rule');
        });
    }
};
