<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1749: which supplier invoice an outgoing bank transaction paid. Kept as a record: taken back, it is marked as
 * reversed, never deleted. The invoice and its payment are named by id only, as the module that keeps them may be absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_supplier_payouts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('transaction_id');
            $table->ulid('invoice_id');
            $table->ulid('payment_id');
            // Positive, the whole transaction, in its currency.
            $table->bigInteger('amount_minor');
            $table->date('confirmed_on');
            $table->foreignUlid('confirmed_by');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignUlid('reversed_by')->nullable();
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
        Schema::dropIfExists('bank_supplier_payouts');
    }
};
