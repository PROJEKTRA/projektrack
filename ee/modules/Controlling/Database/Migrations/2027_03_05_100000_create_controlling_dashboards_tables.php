<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-2048: dashboards a person put together, and which one somebody has beside the start page or in its place. Only
 * what is shown and in which order; no figure is ever kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('controlling_dashboards', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('owner_id');
            $table->string('name', 80);
            $table->json('cards');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'owner_id']);
            $table->foreign(['tenant_id', 'owner_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
        Schema::create('controlling_dashboard_uses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id');
            $table->foreignUlid('dashboard_id');
            // Opens in place of the start page; at most one for a person.
            $table->boolean('first')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'dashboard_id'], 'controlling_dashboard_uses_once');
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'dashboard_id'], 'controlling_dashboard_uses_dashboard')->references(['tenant_id', 'id'])->on('controlling_dashboards')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('controlling_dashboard_uses');
        Schema::dropIfExists('controlling_dashboards');
    }
};
