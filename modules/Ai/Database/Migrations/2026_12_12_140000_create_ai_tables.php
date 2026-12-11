<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* AI providers of a company, what they may be used for, and the log of every call (PRD-AI-01 to PRD-AI-06). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // Who agreed that data goes to the provider, and when.
            $table->foreignUlid('accepted_by')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->boolean('redact')->default(true);
            // Minor units of the base currency.
            $table->unsignedBigInteger('month_cost')->nullable();
            $table->unsignedInteger('day_requests')->nullable();
            $table->unsignedInteger('user_day_requests')->nullable();
            $table->timestamps();

            $table->foreign(['tenant_id', 'accepted_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('ai_providers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('kind', 16);
            $table->string('url', 500);
            $table->text('api_key')->nullable();
            // Start of the SHA-256 of the key, to tell keys apart; the key itself is never shown.
            $table->char('key_print', 8)->nullable();
            $table->string('model', 120);
            // Minor units of the base currency for a million tokens.
            $table->unsignedBigInteger('input_price')->default(0);
            $table->unsignedBigInteger('output_price')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('ai_use_cases', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('use_case', 64);
            $table->boolean('enabled')->default(false);
            $table->foreignUlid('provider_id')->nullable();
            $table->json('categories');
            $table->unsignedInteger('day_requests')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'use_case']);
            $table->foreign(['tenant_id', 'provider_id'])->references(['tenant_id', 'id'])->on('ai_providers')->restrictOnDelete();
        });

        Schema::create('ai_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id');
            $table->ulid('rule_id')->nullable();
            $table->string('use_case', 64);
            // As they were: a provider can be changed or deleted later.
            $table->string('provider', 120);
            $table->string('model', 120);
            $table->json('categories');
            $table->string('status', 16);
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            // Tokens times price: millionths of a minor unit, so nothing is rounded away.
            $table->unsignedBigInteger('cost_micro')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->char('input_hash', 64);
            $table->char('output_hash', 64)->nullable();
            $table->boolean('accepted')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_requests');
        Schema::dropIfExists('ai_use_cases');
        Schema::dropIfExists('ai_providers');
        Schema::dropIfExists('ai_settings');
    }
};
