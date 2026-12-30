<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-2036: the utilization a department, or the company, wants to reach. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('utilization_targets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // The department, or "company": a unique key takes several nulls.
            $table->string('scope', 26);
            $table->unsignedSmallInteger('percent');
            $table->timestamps();
            $table->unique(['tenant_id', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utilization_targets');
    }
};
