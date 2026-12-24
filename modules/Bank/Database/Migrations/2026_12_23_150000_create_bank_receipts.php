<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Receipts of bank transactions (S-1732): the file that explains a payment, kept for the books.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('transaction_id');
            // A receipt is kept: its file can not be taken from under it.
            $table->foreignUlid('file_id')->constrained('files')->restrictOnDelete();
            $table->foreignUlid('added_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'transaction_id']);
            $table->foreign(['tenant_id', 'transaction_id'])->references(['tenant_id', 'id'])->on('bank_transactions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'added_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_receipts');
    }
};
