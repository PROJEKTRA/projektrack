<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-2065: the notes of a release. A row without a version is the draft; one with a version is published and stays. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_release_notes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('release_id');
            $table->unsignedInteger('version')->nullable();
            $table->json('texts');
            $table->json('tasks');
            $table->foreignUlid('actor_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'release_id', 'version']);
            $table->foreign(['tenant_id', 'release_id'])->references(['tenant_id', 'id'])->on('product_releases')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_release_notes');
    }
};
