<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1728: which part of a bank transaction paid which invoice. Kept as a record: a match is taken back by a
 * negative payment and marked as reversed, never deleted. The invoice and the payment are named by id only,
 * the tables of invoices are never read from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_matches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('transaction_id');
            $table->ulid('invoice_id');
            $table->ulid('payment_id');
            $table->bigInteger('amount_minor');
            // How the proposal was ranked: clear, number, amount, or manual when the person chose it.
            $table->string('rank', 10);
            $table->date('confirmed_on');
            $table->foreignUlid('confirmed_by');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignUlid('reversed_by')->nullable();
            $table->ulid('reversal_payment_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'payment_id']);
            $table->index(['tenant_id', 'transaction_id']);
            $table->index(['tenant_id', 'invoice_id']);
            $table->foreign(['tenant_id', 'transaction_id'])->references(['tenant_id', 'id'])->on('bank_transactions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'confirmed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'reversed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_matches');
    }
};
