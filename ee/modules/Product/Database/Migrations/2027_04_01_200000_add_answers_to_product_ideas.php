<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-2072: what those who asked read, what only the company reads, and the mails with an answer. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_ideas', function (Blueprint $table): void {
            $table->text('answer')->nullable();
            $table->text('internal_note')->nullable();
        });

        Schema::create('product_idea_mails', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('idea_id');
            $table->string('recipient', 254);
            $table->string('locale', 20);
            $table->string('state', 20);
            $table->text('answer')->nullable();
            $table->string('status', 10)->default('queued');
            $table->foreignUlid('actor_id');
            $table->timestamps();

            $table->index(['tenant_id', 'idea_id']);
            $table->foreign(['tenant_id', 'idea_id'])->references(['tenant_id', 'id'])->on('product_ideas')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_idea_mails');
        Schema::table('product_ideas', fn (Blueprint $table) => $table->dropColumn(['answer', 'internal_note']));
    }
};
