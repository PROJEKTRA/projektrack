<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Queues with a head that requests are handed to, and a time after which somebody should have one (S-1911). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_queues', function (Blueprint $table): void {
            $table->ulid('head_id')->nullable();
            // Only what was handed to it, not everything its filter finds.
            $table->boolean('handed_only')->default(false);
        });
        Schema::table('service_requests', function (Blueprint $table): void {
            $table->ulid('service_queue_id')->nullable();
            $table->index(['tenant_id', 'service_queue_id']);
        });
        Schema::table('service_target_sets', fn (Blueprint $table) => $table->unsignedInteger('nobody_minutes')->nullable());
    }

    public function down(): void
    {
        Schema::table('service_target_sets', fn (Blueprint $table) => $table->dropColumn('nobody_minutes'));
        Schema::table('service_requests', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'service_queue_id']);
            $table->dropColumn('service_queue_id');
        });
        Schema::table('service_queues', fn (Blueprint $table) => $table->dropColumn(['head_id', 'handed_only']));
    }
};
