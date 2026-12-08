<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0972: the files of an issued document as they were first rendered, with
 * their hash and the day until which they are kept. Neither the tenant nor
 * the invoice can be deleted while an original refers to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_originals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('invoice_id');
            $table->string('kind', 8);
            $table->string('disk', 32);
            $table->string('path', 191);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->date('retain_until');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'invoice_id', 'kind']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_originals');
    }
};
