<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1749, S-1754: the payment of an incoming invoice, confirmed at the bank or marked by hand. A row next to
 * the invoice, never a change of it. Taken back, it is marked as reversed and stays; an invoice is paid as long
 * as it has one that is not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incoming_invoice_payments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('incoming_invoice_id');
            // The invoice while the payment counts, null once it is taken back: the database lets one invoice be paid once.
            $table->char('active_key', 26)->nullable();
            // The whole open amount, in the currency of the invoice.
            $table->bigInteger('amount_minor');
            $table->date('paid_on');
            // bank, or manual with a note of the person (encrypted).
            $table->string('source', 8);
            $table->text('note')->nullable();
            $table->foreignUlid('recorded_by');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignUlid('reversed_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'active_key']);
            $table->index(['tenant_id', 'incoming_invoice_id']);
            $table->foreign(['tenant_id', 'incoming_invoice_id'], 'incoming_payments_invoice_foreign')->references(['tenant_id', 'id'])->on('incoming_invoices')->restrictOnDelete();
            $table->foreign(['tenant_id', 'recorded_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'reversed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incoming_invoice_payments');
    }
};
