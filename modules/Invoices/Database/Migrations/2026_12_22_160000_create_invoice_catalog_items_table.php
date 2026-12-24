<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1739: products and services to choose a line from. A line copies the values: a catalogue item is never linked to a document. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_catalog_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500);
            $table->string('unit', 10);
            // The price as typed, a decimal text (at most four places), never a float.
            $table->string('unit_price', 20);
            $table->string('currency', 3);
            $table->string('locale', 12);
            $table->string('rate_class', 20);
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->index(['tenant_id', 'locale', 'currency']);
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_catalog_items');
    }
};
