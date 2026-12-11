<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Why a customer pays no US sales tax, with the certificate on file (PRD-US-02). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_exemption_certificates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('company_id');
            $table->char('state', 2)->nullable();
            $table->string('number', 60);
            $table->string('reason', 191);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->foreignUlid('file_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'company_id']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_exemption_certificates');
    }
};
