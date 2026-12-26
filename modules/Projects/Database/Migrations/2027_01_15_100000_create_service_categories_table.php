<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The service categories of a company, once it changes those that ship (S-1829). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_categories', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // What work packages keep in service_category.
            $table->string('key', 32);
            $table->string('name', 60)->nullable();
            $table->json('names')->nullable();
            $table->boolean('hidden')->default(false);
            $table->string('rate_class', 16)->default('standard');
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_categories');
    }
};
