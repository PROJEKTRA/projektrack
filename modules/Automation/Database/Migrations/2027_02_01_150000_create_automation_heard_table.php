<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What happened in the last weeks, so that a rule can be tried on it before it is on (S-2015). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_heard', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('trigger', 64);
            // Encrypted: names, amounts and reasons of other modules stand in it.
            $table->longText('happened');
            $table->dateTime('occurred_at');

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'trigger', 'occurred_at']);
            $table->index(['tenant_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_heard');
    }
};
