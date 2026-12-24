<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1733: the cash book. An entry is only ever added; a mistake is a reversing entry. A sealed month
 * keeps its report as it was, with a hash. Amounts are integer minor units.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32);
            // The year and the value the number counts: together they are the order of recording.
            $table->char('series_period', 4);
            $table->unsignedInteger('series_value');
            $table->date('day');
            // Signed: money put in is positive, money taken out is negative.
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('description', 200);
            // The number of the paper that proves the entry.
            $table->string('reference', 64)->nullable();
            $table->foreignUlid('reverses_id')->nullable();
            $table->string('reason', 200)->nullable();
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'number']);
            // An entry is reversed once.
            $table->unique(['tenant_id', 'reverses_id']);
            $table->index(['tenant_id', 'day']);
            $table->foreign(['tenant_id', 'reverses_id'])->references(['tenant_id', 'id'])->on('cash_entries')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('cash_months', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // "2026-12".
            $table->char('period', 7);
            $table->char('currency', 3);
            $table->bigInteger('opening_minor');
            $table->bigInteger('closing_minor');
            $table->unsignedInteger('entry_count');
            // The report as it was sealed, and its hash.
            $table->longText('content');
            $table->char('content_hash', 64);
            $table->foreignUlid('sealed_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'period']);
            $table->foreign(['tenant_id', 'sealed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_months');
        Schema::dropIfExists('cash_entries');
    }
};
