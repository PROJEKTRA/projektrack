<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1805: what must be settled at the start of a project. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_checks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id');
            $table->string('text', 191);
            $table->unsignedSmallInteger('sort_order');
            $table->timestamp('done_at')->nullable();
            $table->foreignUlid('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'sort_order']);
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });
        Schema::table('projects', fn (Blueprint $table) => $table->timestamp('checks_closed_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('checks_closed_at'));
        Schema::dropIfExists('project_checks');
    }
};
