<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1941: ideas of a product, votes for them and the customers who asked. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_ideas', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('product_id');
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('state', 20)->default('new');
            $table->foreignUlid('author_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'product_id', 'state']);
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'author_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('product_idea_votes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('idea_id');
            $table->foreignUlid('user_id');
            $table->timestamp('created_at');

            $table->unique(['tenant_id', 'idea_id', 'user_id']);
            $table->foreign(['tenant_id', 'idea_id'])->references(['tenant_id', 'id'])->on('product_ideas')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        // The customer belongs to another module: its id only, no key to its tables.
        Schema::create('product_idea_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('idea_id');
            $table->ulid('company_id');
            $table->ulid('contact_id')->nullable();
            $table->timestamp('created_at');

            $table->index(['tenant_id', 'idea_id']);
            $table->index(['tenant_id', 'company_id']);
            $table->foreign(['tenant_id', 'idea_id'])->references(['tenant_id', 'id'])->on('product_ideas')->cascadeOnDelete();
        });

        Schema::create('product_idea_files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('idea_id');
            $table->foreignUlid('file_id')->constrained('files')->restrictOnDelete();

            $table->index(['tenant_id', 'idea_id']);
            $table->foreign(['tenant_id', 'idea_id'])->references(['tenant_id', 'id'])->on('product_ideas')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_idea_files');
        Schema::dropIfExists('product_idea_requests');
        Schema::dropIfExists('product_idea_votes');
        Schema::dropIfExists('product_ideas');
    }
};
