<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The proof that a VAT number was asked at a public register, with the answer as it came (S-1799). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vat_id_validations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('company_id');
            $table->string('vat_id', 20);
            $table->string('own_vat_id', 20)->nullable();
            $table->string('register', 10);
            $table->boolean('qualified');
            $table->boolean('valid');
            // Name and address of the client at that moment; sent along only for a qualified answer.
            $table->json('about');
            // What the register says about each of them, and the name and address it has.
            $table->json('told');
            $table->string('reference', 120)->nullable();
            $table->foreignUlid('checked_by')->nullable();
            $table->timestamp('checked_at');
            $table->text('answer');
            $table->char('answer_hash', 64);

            $table->index(['tenant_id', 'company_id']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_id_validations');
    }
};
