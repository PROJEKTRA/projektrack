<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-052: fields a company adds to its projects. Every value is one normalised
 * string (a number as "3.5", a date as Y-m-d, a choice as its text), so a list
 * filter is an exact match on an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_fields', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('type', 16);
            // The choices of a list; null for other types.
            $table->json('options')->nullable();
            $table->boolean('required')->default(false);
            // Only those with projects.budget.view see and change a restricted field.
            $table->boolean('restricted')->default(false);
            $table->boolean('in_list')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('project_field_values', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id');
            $table->foreignUlid('project_field_id');
            $table->string('value', 255);
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id', 'project_field_id'], 'project_field_values_unique');
            $table->index(['tenant_id', 'project_field_id', 'value'], 'project_field_values_value');
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_field_id'])->references(['tenant_id', 'id'])->on('project_fields')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_field_values');
        Schema::dropIfExists('project_fields');
    }
};
