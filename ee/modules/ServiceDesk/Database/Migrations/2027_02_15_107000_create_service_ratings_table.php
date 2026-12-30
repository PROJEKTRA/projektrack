<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What contacts answered to the question how satisfied they are, one row for each closing of a request (S-1906). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_ratings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->ulid('service_request_id');
            $table->ulid('service_mail_id')->nullable();
            $table->ulid('contact_id')->nullable();
            $table->ulid('user_id')->nullable();
            $table->string('email', 191)->default('');
            $table->dateTime('closed_at');
            $table->string('reason', 16)->nullable();
            $table->dateTime('asked_at')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('comment')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'service_request_id', 'closed_at']);
            $table->index(['tenant_id', 'closed_at']);
            $table->index(['tenant_id', 'email', 'asked_at']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
        });
        Schema::table('service_desk_settings', function (Blueprint $table): void {
            $table->dateTime('ratings_since')->nullable();
            $table->json('rating_kinds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_desk_settings', function (Blueprint $table): void {
            $table->dropColumn(['ratings_since', 'rating_kinds']);
        });
        Schema::dropIfExists('service_ratings');
    }
};
