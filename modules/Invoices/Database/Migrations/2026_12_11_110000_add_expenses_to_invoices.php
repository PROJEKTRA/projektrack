<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0999: expenses on invoices, held like time. The expenses module is
 * optional, so there is no foreign key to its table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->foreignUlid('expense_id')->nullable();
        });

        Schema::create('invoice_expenses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('invoice_id');
            $table->foreignUlid('expense_id');
            $table->char('active_key', 26)->nullable();
            $table->date('spent_on');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'active_key']);
            $table->index(['tenant_id', 'expense_id']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_expenses');
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->dropColumn('expense_id');
        });
    }
};
