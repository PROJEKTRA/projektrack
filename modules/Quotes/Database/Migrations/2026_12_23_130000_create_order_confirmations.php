<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The order confirmation of an accepted quote (S-1731): one per quote, with its own number and sealed
 * content. It is never changed or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_confirmations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_id');
            $table->foreignUlid('quote_version_id');
            $table->string('number', 40);
            $table->date('issued_on');
            $table->longText('snapshot');
            $table->char('content_hash', 64);
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'quote_id']);
            $table->foreign(['tenant_id', 'quote_id'])->references(['tenant_id', 'id'])->on('quotes')->restrictOnDelete();
            $table->foreign(['tenant_id', 'quote_version_id'])->references(['tenant_id', 'id'])->on('quote_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_confirmations');
    }
};
