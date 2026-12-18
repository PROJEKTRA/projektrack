<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-060: the status report of a project per period. The figures are written
 * once, at approval; an approved report never changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_status_reports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id');
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedInteger('version')->default(1);
            $table->string('health', 10);
            $table->text('highlights')->nullable();
            $table->text('risks')->nullable();
            $table->text('next_steps')->nullable();
            $table->json('figures')->nullable();
            $table->string('status', 10)->default('draft');
            $table->timestamp('approved_at')->nullable();
            $table->foreignUlid('approved_by')->nullable();
            $table->foreignUlid('created_by');
            $table->timestamps();

            // The generated name is too long for MySQL.
            $table->unique(['tenant_id', 'project_id', 'period_from', 'period_to', 'version'], 'project_status_reports_period_unique');
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'approved_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_status_reports');
    }
};
