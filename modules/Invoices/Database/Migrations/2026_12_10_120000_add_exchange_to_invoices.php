<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The exchange rate a draft was converted with into its currency, as printed:
 * 1 exchange_from = exchange_rate exchange_to, of the day exchange_date. Empty
 * when the draft was never converted. replaces_id: the cancelled invoice a
 * correction replaces, named on the new one (QA-67).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->char('exchange_from', 3)->nullable();
            $table->char('exchange_to', 3)->nullable();
            $table->decimal('exchange_rate', 20, 10)->nullable();
            $table->date('exchange_date')->nullable();
            $table->foreignUlid('replaces_id')->nullable();
            $table->foreign(['tenant_id', 'replaces_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
            // The invoice a draft was copied from, for the warnings before issuing.
            $table->foreignUlid('copied_from_id')->nullable();
            $table->foreign(['tenant_id', 'copied_from_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'replaces_id']);
            $table->dropForeign(['tenant_id', 'copied_from_id']);
            $table->dropColumn(['exchange_from', 'exchange_to', 'exchange_rate', 'exchange_date', 'replaces_id', 'copied_from_id']);
        });
    }
};
