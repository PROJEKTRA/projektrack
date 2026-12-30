<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who stands in for whom on requests, and which requests went to a deputy (S-1914). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->boolean('deputies_take')->default(false));
        Schema::create('service_covers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id');
            $table->foreignUlid('deputy_id');
            $table->date('until');
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'ended_at', 'user_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'deputy_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
        Schema::create('service_handovers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->ulid('service_cover_id');
            $table->ulid('service_request_id');
            // False: the deputy may not open it, so it stayed, and the head of its queue was told.
            $table->boolean('taken');
            // Taken back, or left where it is, by the person who was away.
            $table->dateTime('settled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'service_cover_id', 'service_request_id'], 'service_handovers_once');
            $table->foreign(['tenant_id', 'service_cover_id'])->references(['tenant_id', 'id'])->on('service_covers')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_handovers');
        Schema::dropIfExists('service_covers');
        Schema::table('service_desk_settings', fn (Blueprint $table) => $table->dropColumn('deputies_take'));
    }
};
