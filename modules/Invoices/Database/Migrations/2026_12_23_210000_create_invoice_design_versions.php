<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1704: the history of the invoice design. A row holds the look as it was
 * before a change; who made the change and when. It is only ever added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_design_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->json('options');
            $table->foreignUlid('created_by');
            $table->timestamp('created_at');

            $table->index(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_design_versions');
    }
};
