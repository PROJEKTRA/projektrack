<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1933: releases of a product, and what changed in releases, initiatives and ideas. A task keeps the id of its
 * release itself (ADR-0014).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_releases', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 120);
            $table->string('version', 40)->nullable();
            $table->text('description')->nullable();
            $table->string('state', 16);
            $table->date('starts_on')->nullable();
            $table->date('planned_on')->nullable();
            $table->date('released_on')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'product_id', 'state']);
        });

        Schema::create('product_events', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('kind', 16);
            $table->ulid('about_id');
            $table->foreignUlid('actor_id')->nullable();
            $table->string('field', 40);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->dateTime('occurred_at');

            $table->index(['tenant_id', 'about_id', 'occurred_at']);
            $table->foreign(['tenant_id', 'actor_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_events');
        Schema::dropIfExists('product_releases');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
        $table->foreignUlid('product_id');
        $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
    }
};
