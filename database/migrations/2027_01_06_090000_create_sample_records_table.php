<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Which records are samples (S-1798): made by the program, and gone again when they are removed. */
    public function up(): void
    {
        Schema::create('sample_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->ulid('record_id');
            // The name it was given: with another one it is no longer a sample but somebody's own.
            $table->string('name', 191)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['tenant_id', 'kind', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_records');
    }
};
