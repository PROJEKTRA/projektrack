<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1727: bank accounts, imported statements and their transactions. A transaction is
 * what the bank reported and is never changed or deleted afterwards, only matched or ignored.
 * Amounts are integer minor units; an IBAN is stored encrypted next to a keyed hash for lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->char('currency', 3);
            $table->text('iban_enc')->nullable();
            $table->char('iban_hash', 64)->nullable();
            // A domestic number where the account has no IBAN.
            $table->string('domestic_number', 34)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'iban_hash']);
        });

        Schema::create('bank_statements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('account_id');
            // The statement's own identity in the file, and the hash of the file as it came.
            $table->string('statement_id', 64);
            $table->char('file_sha256', 64);
            $table->string('format', 12);
            $table->date('from_on');
            $table->date('to_on');
            $table->bigInteger('opening_minor')->nullable();
            $table->bigInteger('closing_minor')->nullable();
            $table->foreignUlid('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignUlid('imported_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'account_id', 'file_sha256']);
            $table->unique(['tenant_id', 'account_id', 'statement_id']);
            $table->index(['tenant_id', 'account_id', 'from_on']);
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('bank_accounts')->restrictOnDelete();
        });

        Schema::create('bank_transactions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('statement_id');
            $table->foreignUlid('account_id');
            $table->date('booked_on');
            $table->date('value_on')->nullable();
            // Signed: a payment received is positive, a payment made is negative.
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->boolean('reversal')->default(false);
            $table->string('counterparty_name', 140)->nullable();
            $table->text('counterparty_iban_enc')->nullable();
            $table->string('reference', 280)->nullable();
            $table->string('bank_ref', 64)->nullable();
            $table->char('dedupe_key', 64);
            $table->string('status', 10)->default('open');
            $table->string('ignore_reason', 200)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'account_id', 'dedupe_key']);
            $table->index(['tenant_id', 'account_id', 'booked_on']);
            $table->index(['tenant_id', 'status', 'booked_on']);
            $table->foreign(['tenant_id', 'statement_id'])->references(['tenant_id', 'id'])->on('bank_statements')->restrictOnDelete();
            $table->foreign(['tenant_id', 'account_id'])->references(['tenant_id', 'id'])->on('bank_accounts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_statements');
        Schema::dropIfExists('bank_accounts');
    }
};
