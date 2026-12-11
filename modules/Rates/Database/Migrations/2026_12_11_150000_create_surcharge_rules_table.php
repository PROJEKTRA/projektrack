<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-RATE-05: surcharges on the sales rate, frozen with the value of the time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surcharge_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('scope', 16);
            $table->foreignUlid('scope_id')->nullable();
            // "percent" of the rate, or "amount" per hour in the currency.
            $table->string('mode', 8);
            $table->decimal('value', 19, 4);
            $table->char('currency', 3)->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'scope', 'scope_id', 'valid_from']);
        });

        Schema::table('time_entry_valuations', function (Blueprint $table): void {
            // The rate before surcharges in the currency of the value; "rate" holds both together.
            $table->decimal('base_rate', 19, 4)->nullable();
            $table->json('surcharges')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('time_entry_valuations', fn (Blueprint $table) => $table->dropColumn(['base_rate', 'surcharges']));
        Schema::dropIfExists('surcharge_rules');
    }
};
