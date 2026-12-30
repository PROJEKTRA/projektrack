<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1926: who works how much on a work package and when. The minutes of each day are kept as they were spread when
 * somebody planned them, so an absence or somebody leaving later moves nothing by itself. Without a person the hours
 * are open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planning_allocations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->foreignUlid('project_id');
            $table->foreignUlid('work_package_id');
            $table->foreignUlid('user_id')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('minutes');
            $table->unsignedInteger('minutes_per_week')->nullable();
            $table->boolean('tentative')->default(false);
            $table->boolean('told')->default(false);
            $table->foreignUlid('planned_by')->nullable();
            // The last day of the person, kept when the account goes.
            $table->date('left_on')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'end_date']);
            $table->index(['tenant_id', 'user_id', 'end_date']);
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'work_package_id'])->references(['tenant_id', 'id'])->on('work_packages')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('planning_days', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('allocation_id');
            $table->date('day');
            $table->unsignedInteger('minutes');

            $table->unique(['tenant_id', 'allocation_id', 'day']);
            $table->index(['tenant_id', 'day']);
            $table->foreign(['tenant_id', 'allocation_id'])->references(['tenant_id', 'id'])->on('planning_allocations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planning_days');
        Schema::dropIfExists('planning_allocations');
    }
};
