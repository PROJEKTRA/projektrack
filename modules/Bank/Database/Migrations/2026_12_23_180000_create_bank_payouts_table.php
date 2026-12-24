<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1728: which expense an outgoing bank transaction paid back. Kept as a record: taken back, it is marked as
 * reversed, never deleted. The expense and its paid mark are named by id only, the tables of expenses are never
 * read from here; the mark itself is removed there when the match is taken back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_payouts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('transaction_id');
            $table->ulid('expense_id');
            $table->ulid('payment_id');
            // Positive, in the currency of the transaction: the rows of one transaction add up to it.
            $table->bigInteger('amount_minor');
            // How the proposal was ranked: clear, name or amount.
            $table->string('rank', 10);
            $table->date('confirmed_on');
            $table->foreignUlid('confirmed_by');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignUlid('reversed_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'payment_id']);
            $table->index(['tenant_id', 'transaction_id']);
            $table->index(['tenant_id', 'expense_id']);
            $table->foreign(['tenant_id', 'transaction_id'])->references(['tenant_id', 'id'])->on('bank_transactions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'confirmed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'reversed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_payouts');
    }
};
