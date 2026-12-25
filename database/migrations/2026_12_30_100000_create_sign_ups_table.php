<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1776: a company opens its workspace by itself. A request waits here for at most 24 hours and belongs to
 * no tenant, because there is none yet. max_users is the free plan; empty means no limit, as for every
 * workspace the operator has made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_ups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('company', 200);
            $table->string('name', 200);
            $table->string('email', 254);
            $table->char('country', 2);
            $table->string('locale', 16);
            $table->char('token', 64);
            $table->json('accepted');
            $table->timestamp('created_at')->index();
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedInteger('max_users')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('max_users');
        });
        Schema::dropIfExists('sign_ups');
    }
};
