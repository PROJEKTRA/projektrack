<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1808, S-1809: the address of a list or a board under a name, for oneself or
 * for everybody, and who has which of them on the dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_views', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('owner_id');
            // The list, and after a colon what it is a list of: "board:<project>".
            $table->string('list', 60);
            $table->string('name', 80);
            $table->json('address');
            $table->boolean('shared')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'owner_id', 'list', 'name']);
            $table->index(['tenant_id', 'list']);
            $table->foreign(['tenant_id', 'owner_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('saved_view_tiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('view_id');
            $table->foreignUlid('user_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'view_id']);
            $table->foreign(['tenant_id', 'view_id'])->references(['tenant_id', 'id'])->on('saved_views')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_view_tiles');
        Schema::dropIfExists('saved_views');
    }
};
