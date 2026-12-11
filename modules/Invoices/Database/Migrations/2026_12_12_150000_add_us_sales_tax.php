<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rates of US sales tax, and what US invoices say: purchase order and ship to (PRD-US-02, PRD-US-03). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_tax_rates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->char('state', 2);
            $table->string('level', 16);
            $table->string('name', 120);
            // Codes or first digits, separated by spaces; null for the whole state.
            $table->text('postal_codes')->nullable();
            $table->unsignedInteger('rate_ppm');
            $table->boolean('taxes_services')->default(false);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'state', 'level', 'name', 'valid_from'], 'sales_tax_rates_unique');
        });
        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('po_number', 60)->nullable();
            $table->json('ship_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['po_number', 'ship_to']));
        Schema::dropIfExists('sales_tax_rates');
    }
};
