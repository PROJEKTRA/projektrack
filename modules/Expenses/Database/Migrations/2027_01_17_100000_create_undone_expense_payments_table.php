<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A payment that was taken back stays in the records as undone (S-1832). It moves here, so the table of
 * payments holds only those that stand, one for each expense, and nothing that counts them has to look twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('undone_expense_payments', function (Blueprint $table): void {
            // The id the payment had, which a line of a bank statement may have named.
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('expense_id');
            $table->date('paid_back_on');
            $table->foreignUlid('paid_by');
            $table->string('reference', 120)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignUlid('undone_by');
            $table->timestamp('undone_at');
            $table->string('reason', 500);

            $table->index(['tenant_id', 'expense_id']);
            $table->foreign(['tenant_id', 'expense_id'])->references(['tenant_id', 'id'])->on('expenses')->restrictOnDelete();
            $table->foreign(['tenant_id', 'paid_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'undone_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undone_expense_payments');
    }
};
