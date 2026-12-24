<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1740: saved texts for the opening and the closing of a draft. Inserting copies the text; a block never links to a document. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_text_blocks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('locale', 12);
            $table->string('name', 80);
            $table->text('body');
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->index(['tenant_id', 'locale', 'kind']);
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_text_blocks');
    }
};
