<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-WF-01, PRD-WF-02: workflows and their versions. Statuses and transitions
 * of a version are one document, so a published version cannot change in parts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_definitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('template', 32)->nullable();
            // Set once for the workflow a tenant got by itself from a template, so it is made only once.
            $table->string('standard', 32)->nullable();
            $table->foreignUlid('current_version_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'standard']);
        });

        Schema::create('workflow_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('workflow_definition_id');
            $table->unsignedInteger('version_no');
            $table->json('content');
            $table->foreignUlid('published_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'workflow_definition_id', 'version_no'], 'workflow_versions_number_unique');
            $table->foreign(['tenant_id', 'workflow_definition_id'], 'workflow_versions_definition_foreign')->references(['tenant_id', 'id'])->on('workflow_definitions')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'published_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_versions');
        Schema::dropIfExists('workflow_definitions');
    }
};
