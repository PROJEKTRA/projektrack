<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-PROJ-07, PRD-GANTT-01, PRD-GANTT-02: milestones and what has to wait for what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('milestones', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id');
            $table->foreignUlid('work_package_id')->nullable();
            $table->string('name');
            $table->date('due_date');
            $table->string('status', 20)->default('open');
            $table->boolean('billing_relevant')->default(false);
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'due_date']);
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'work_package_id'])->references(['tenant_id', 'id'])->on('work_packages')->restrictOnDelete();
        });

        Schema::create('plan_dependencies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id');
            // Items of other modules too, so there is no foreign key; what is gone is left out when reading.
            $table->string('predecessor', 60);
            $table->string('successor', 60);
            $table->string('kind', 2);
            $table->smallInteger('lag_days')->default(0);
            $table->timestamps();

            // The generated name is too long for MySQL.
            $table->unique(['tenant_id', 'project_id', 'predecessor', 'successor'], 'plan_dependencies_pair_unique');
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_dependencies');
        Schema::dropIfExists('milestones');
    }
};
