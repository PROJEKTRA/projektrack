<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checklists of tasks (BL-097), and what a board keeps for everybody: how long
 * finished cards stay (BL-090) and the display shared with the team (BL-097).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_checks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('issue_id');
            $table->string('text', 200);
            $table->boolean('done')->default(false);
            $table->unsignedInteger('sort_order');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'issue_id', 'sort_order']);
            $table->foreign(['tenant_id', 'issue_id'])->references(['tenant_id', 'id'])->on('issues')->cascadeOnDelete();
        });

        Schema::table('boards', function (Blueprint $table): void {
            // Null: the usual two weeks.
            $table->unsignedSmallInteger('done_days')->nullable();
            // Null: nothing shared, each person has the standard display.
            $table->json('view')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boards', function (Blueprint $table): void {
            $table->dropColumn(['done_days', 'view']);
        });
        Schema::dropIfExists('issue_checks');
    }
};
