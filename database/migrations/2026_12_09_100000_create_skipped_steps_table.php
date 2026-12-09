<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0936 (BL-044): steps of "Getting started" a tenant admin skipped. One row
 * per tenant and step, named by the string key of the step; undo removes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skipped_steps', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('step', 120);
            $table->timestamps();

            $table->unique(['tenant_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skipped_steps');
    }
};
