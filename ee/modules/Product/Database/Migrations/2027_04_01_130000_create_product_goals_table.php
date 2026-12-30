<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-2061: goals of a product in two levels, above the initiatives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_goals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->foreignUlid('product_id');
            $table->foreignUlid('parent_id')->nullable();
            $table->string('title');
            $table->text('reason')->nullable();
            $table->foreignUlid('responsible_id')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('state', 16);
            $table->text('outcome')->nullable();
            // The progress of the day it was closed, by project.
            $table->json('result')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'product_id']);
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'responsible_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
        Schema::table('product_goals', fn (Blueprint $table) => $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('product_goals')->restrictOnDelete());
        Schema::table('product_initiatives', function (Blueprint $table): void {
            $table->foreignUlid('goal_id')->nullable();
            $table->index(['tenant_id', 'goal_id']);
        });
    }

    public function down(): void
    {
        Schema::table('product_initiatives', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'goal_id']);
            $table->dropColumn('goal_id');
        });
        Schema::dropIfExists('product_goals');
    }
};
