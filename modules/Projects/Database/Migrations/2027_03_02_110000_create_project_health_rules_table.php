<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a project is amber or red (S-1921): the rules of the company, and those one project has instead. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_health_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // Null: the rule of the company.
            $table->foreignUlid('project_id')->nullable();
            $table->string('rule', 20);
            // Both null: the rule is off.
            $table->integer('amber')->nullable();
            $table->integer('red')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'project_id', 'rule']);
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_health_rules');
    }
};
