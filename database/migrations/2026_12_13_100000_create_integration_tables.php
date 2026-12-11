<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sign-in with an account elsewhere (PRD-INT-06), apps that act for people,
 * and calls to other systems (PRD-INT-02). Secrets are stored hashed, or
 * encrypted where the installation has to use them itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_providers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('issuer', 500);
            $table->string('client_id', 255);
            $table->text('client_secret')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('user_identities', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('provider_id');
            $table->foreignUlid('user_id');
            // SHA-256 of the subject: compared exactly on every database.
            $table->char('subject', 64);
            $table->dateTime('used_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'provider_id', 'subject']);
            $table->unique(['tenant_id', 'provider_id', 'user_id']);
            $table->foreign(['tenant_id', 'provider_id'])->references(['tenant_id', 'id'])->on('identity_providers')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('oauth_apps', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // SHA-256; empty for an app that cannot keep a secret.
            $table->char('secret', 64)->nullable();
            $table->json('redirects');
            $table->json('scopes');
            // Requests a minute, for all its people together.
            $table->unsignedSmallInteger('per_minute')->default(60);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
        });

        // What one person allowed one app; its tokens go with it.
        Schema::create('oauth_grants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('app_id');
            $table->foreignUlid('user_id');
            $table->json('scopes');
            $table->string('redirect', 500);
            $table->char('code', 64)->nullable()->unique();
            $table->string('challenge', 64)->nullable();
            $table->dateTime('code_until')->nullable();
            $table->dateTime('code_used_at')->nullable();
            $table->char('refresh', 64)->nullable()->unique();
            $table->char('refresh_family', 64)->nullable()->unique();
            $table->dateTime('expires_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'app_id'])->references(['tenant_id', 'id'])->on('oauth_apps')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->foreignUlid('grant_id')->nullable();
            $table->foreignUlid('app_id')->nullable();
            $table->foreign(['tenant_id', 'grant_id'])->references(['tenant_id', 'id'])->on('oauth_grants')->cascadeOnDelete();
        });

        Schema::create('webhooks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('url', 500);
            $table->text('secret');
            $table->json('events');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('webhook_calls', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('webhook_id');
            $table->string('event', 80);
            $table->text('body');
            $table->string('status', 16)->default('waiting');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('answer')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'webhook_id', 'created_at']);
            $table->foreign(['tenant_id', 'webhook_id'])->references(['tenant_id', 'id'])->on('webhooks')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_calls');
        Schema::dropIfExists('webhooks');
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'grant_id']);
            $table->dropColumn(['grant_id', 'app_id']);
        });
        Schema::dropIfExists('oauth_grants');
        Schema::dropIfExists('oauth_apps');
        Schema::dropIfExists('user_identities');
        Schema::dropIfExists('identity_providers');
    }
};
