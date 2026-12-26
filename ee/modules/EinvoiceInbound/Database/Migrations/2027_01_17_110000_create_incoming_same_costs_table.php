<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1833: what a person said to the question whether an expense and an incoming invoice are the same cost.
 * Neither of the two changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incoming_same_costs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('incoming_invoice_id');
            // Of another module, so without a foreign key.
            $table->foreignUlid('expense_id');
            $table->boolean('same');
            // The expense while the answer is yes, else null: the database lets one invoice only stand for an expense.
            $table->char('active_key', 26)->nullable();
            $table->foreignUlid('decided_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'incoming_invoice_id', 'expense_id'], 'incoming_same_costs_pair_unique');
            $table->unique(['tenant_id', 'active_key']);
            $table->foreign(['tenant_id', 'incoming_invoice_id'], 'incoming_same_costs_invoice_foreign')->references(['tenant_id', 'id'])->on('incoming_invoices')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incoming_same_costs');
    }
};
