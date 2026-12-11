<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-AUTO-01, PRD-AUTO-06: rules, their versions and their runs. A version is
 * one document and never changes. The log of a run stands in its row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->foreignUlid('project_id')->nullable();
            // The rule does only what this person may do.
            $table->foreignUlid('owner_id');
            $table->boolean('enabled')->default(false);
            $table->string('paused', 16)->nullable();
            $table->string('trigger', 64);
            $table->foreignUlid('current_version_id')->nullable();
            $table->dateTime('next_run_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'trigger', 'enabled']);
            $table->index('next_run_at');
            $table->foreign(['tenant_id', 'owner_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('automation_rule_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('automation_rule_id');
            $table->unsignedInteger('version_no');
            $table->json('content');
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'automation_rule_id', 'version_no'], 'automation_versions_number_unique');
            $table->foreign(['tenant_id', 'automation_rule_id'], 'automation_versions_rule_foreign')->references(['tenant_id', 'id'])->on('automation_rules')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('automation_rule_id');
            $table->unsignedInteger('version_no');
            $table->string('status', 16);
            // The item it ran on, in the words of then: "PRO-12 Login page".
            $table->string('item', 300)->nullable();
            $table->foreignUlid('actor_id')->nullable();
            $table->json('log');
            // Steps that still wait, with what they need.
            $table->json('state')->nullable();
            $table->dateTime('resume_at')->nullable();
            // Goes on earlier when this is raised, for example an approval.
            $table->string('wake', 64)->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'automation_rule_id', 'created_at']);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['status', 'resume_at']);
            $table->index(['tenant_id', 'wake']);
            $table->foreign(['tenant_id', 'automation_rule_id'], 'automation_runs_rule_foreign')->references(['tenant_id', 'id'])->on('automation_rules')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rule_versions');
        Schema::dropIfExists('automation_rules');
    }
};
