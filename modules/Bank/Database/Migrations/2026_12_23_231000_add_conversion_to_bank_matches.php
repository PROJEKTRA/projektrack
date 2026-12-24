<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1728: a payment in BAM for an invoice in EUR, or the other way round. "amount_minor" stays the part of the
 * transaction; here is what was booked on the invoice, at which rate and day. All empty for one currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_matches', function (Blueprint $table): void {
            $table->bigInteger('invoice_amount_minor')->nullable();
            $table->char('invoice_currency', 3)->nullable();
            $table->string('rate', 20)->nullable();
            $table->date('rate_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bank_matches', function (Blueprint $table): void {
            $table->dropColumn(['invoice_amount_minor', 'invoice_currency', 'rate', 'rate_on']);
        });
    }
};
