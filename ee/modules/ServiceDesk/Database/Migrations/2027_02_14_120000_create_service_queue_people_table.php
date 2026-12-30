<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The people of a queue among whom a rule gives requests out, and whose turn it is (S-1910). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_queue_people', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->ulid('service_queue_id');
            $table->foreignUlid('user_id');
            $table->unsignedSmallInteger('position');
            // Goes up with each request given out in the queue: whoever has the lowest is next.
            $table->unsignedInteger('turn')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'service_queue_id', 'user_id']);
            $table->foreign(['tenant_id', 'service_queue_id'])->references(['tenant_id', 'id'])->on('service_queues')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_queue_people');
    }
};
