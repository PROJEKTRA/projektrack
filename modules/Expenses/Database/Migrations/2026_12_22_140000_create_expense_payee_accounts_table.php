<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1730: the account a person gets approved expenses paid back to. The IBAN is personal data: it is encrypted
 * with the application key and leaves the server only inside a transfer file a controller makes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_payee_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id');
            $table->string('holder', 70);
            $table->text('iban_enc');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_payee_accounts');
    }
};
