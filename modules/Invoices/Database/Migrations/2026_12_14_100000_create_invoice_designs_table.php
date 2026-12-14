<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The look of the invoice document and the own fields of a company (BL-067, BL-068). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_designs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->json('options');
            $table->json('fields');
            $table->timestamps();

            $table->unique('tenant_id');
        });
        Schema::table('invoices', function (Blueprint $table): void {
            $table->json('custom_values')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('custom_values'));
        Schema::dropIfExists('invoice_designs');
    }
};
