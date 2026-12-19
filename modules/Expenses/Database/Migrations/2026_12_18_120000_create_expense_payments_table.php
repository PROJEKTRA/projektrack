<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-080: the day an approved expense was paid back to the person. A marker next
 * to the expense, never a change of it: amounts and approval stay as approved.
 * Taking the mark back deletes the row; the audit log keeps who did what and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_payments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('expense_id');
            $table->date('paid_back_on');
            $table->foreignUlid('paid_by');
            // Free text of the payer, for example the reference of the bank transfer.
            $table->string('reference', 120)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'expense_id']);
            $table->index(['tenant_id', 'paid_back_on']);
            $table->foreign(['tenant_id', 'expense_id'])->references(['tenant_id', 'id'])->on('expenses')->restrictOnDelete();
            $table->foreign(['tenant_id', 'paid_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_payments');
    }
};
