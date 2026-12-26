<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a draft was made for, and what its prices were before it was converted (S-1830). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->string('origin', 16)->nullable());
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->decimal('prior_price', 19, 4)->nullable();
            $table->char('prior_currency', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', fn (Blueprint $table) => $table->dropColumn(['prior_price', 'prior_currency']));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('origin'));
    }
};
