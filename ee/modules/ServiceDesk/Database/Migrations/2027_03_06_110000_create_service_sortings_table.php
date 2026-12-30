<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What AI proposed for a request, what came of it, and the note for customers on their data (S-1913). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_sortings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->ulid('service_request_id');
            // In the log of AI, and the rule that asked: both of other modules.
            $table->ulid('ai_request_id');
            $table->ulid('rule_id')->nullable();
            $table->string('rule')->nullable();
            $table->string('state', 16);
            // Empty where AI was not sure or was not asked.
            $table->ulid('request_type_id')->nullable();
            $table->ulid('service_queue_id')->nullable();
            $table->string('priority', 16)->nullable();
            $table->json('unsure');
            $table->text('reason')->nullable();
            // What was set, and what stood there before.
            $table->json('set')->nullable();
            $table->json('before')->nullable();
            $table->ulid('decided_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'service_request_id']);
            $table->index(['tenant_id', 'rule_id']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
        });
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->json('ai_note')->nullable());
    }

    public function down(): void
    {
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->dropColumn('ai_note'));
        Schema::dropIfExists('service_sortings');
    }
};
