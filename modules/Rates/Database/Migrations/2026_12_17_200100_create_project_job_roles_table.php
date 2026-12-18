<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The jobs a person works in on one project, each with the rates of that job (BL-113).
 * A job taken away is kept: the first one ever given stays the one that time without
 * a job belongs to, so approved amounts never move.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_job_roles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id');
            $table->foreignUlid('user_id');
            $table->foreignUlid('job_role_id');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id', 'user_id', 'job_role_id'], 'project_job_roles_unique');
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'job_role_id'])->references(['tenant_id', 'id'])->on('job_roles')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_job_roles');
    }
};
