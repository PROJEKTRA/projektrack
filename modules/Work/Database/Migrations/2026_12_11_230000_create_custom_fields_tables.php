<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-TASK-03: fields a company adds to its tasks. Every kind of value has a
 * column of its own, so the query language filters and sorts on an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_fields', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('kind', 16);
            $table->boolean('required')->default(false);
            $table->boolean('active')->default(true);
            // Choices of a list: id, name, active. Null for other kinds.
            $table->json('options')->nullable();
            // Where the field is asked for; null is everywhere.
            $table->json('project_ids')->nullable();
            $table->json('type_ids')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('custom_field_values', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('custom_field_id');
            $table->foreignUlid('issue_id');
            // Text, or the id of a choice or a person. Several choices are several rows.
            $table->string('value_string', 500)->nullable();
            $table->decimal('value_number', 18, 4)->nullable();
            $table->date('value_date')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'issue_id', 'custom_field_id']);
            $table->index(['tenant_id', 'custom_field_id', 'value_number'], 'custom_field_values_number');
            $table->index(['tenant_id', 'custom_field_id', 'value_date'], 'custom_field_values_date');
            $table->foreign(['tenant_id', 'custom_field_id'])->references(['tenant_id', 'id'])->on('custom_fields')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'issue_id'])->references(['tenant_id', 'id'])->on('issues')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_field_values');
        Schema::dropIfExists('custom_fields');
    }
};
