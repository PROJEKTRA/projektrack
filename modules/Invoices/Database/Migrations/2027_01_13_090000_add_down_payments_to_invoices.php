<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1823: advance marks an invoice as a down payment; taken_off_by_id is the final invoice that takes it
 * off, one at most. Its amounts in the row are what is left to pay, the whole stands in the sealed document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->boolean('advance')->default(false);
            $table->foreignUlid('taken_off_by_id')->nullable();
            $table->foreign(['tenant_id', 'taken_off_by_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'taken_off_by_id']);
            $table->dropColumn(['advance', 'taken_off_by_id']);
        });
    }
};
