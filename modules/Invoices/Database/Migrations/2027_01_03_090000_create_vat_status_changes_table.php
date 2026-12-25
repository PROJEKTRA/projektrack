<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1787: since when another VAT status of the company counts. The setting invoices.vat_status holds the
 * newest one; without a row it has counted from the beginning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vat_status_changes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->string('status_before', 16);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_status_changes');
    }
};
