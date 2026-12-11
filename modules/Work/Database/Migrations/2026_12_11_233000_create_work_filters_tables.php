<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-TASK-06: queries people keep, for themselves or for everybody, and who
 * has which of them on the dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_filters', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('owner_id');
            $table->string('name', 80);
            $table->text('query');
            $table->boolean('shared')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'owner_id', 'name']);
            $table->foreign(['tenant_id', 'owner_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('work_filter_tiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('filter_id');
            $table->foreignUlid('user_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'filter_id']);
            $table->foreign(['tenant_id', 'filter_id'])->references(['tenant_id', 'id'])->on('work_filters')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_filter_tiles');
        Schema::dropIfExists('work_filters');
    }
};
