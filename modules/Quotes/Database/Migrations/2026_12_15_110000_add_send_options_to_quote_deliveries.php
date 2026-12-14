<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * GS-03: copies of a quote mail, and the own words of the sender. Nothing of
 * it is part of the sealed quote.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_deliveries', function (Blueprint $table): void {
            $table->string('kind', 3)->default('to');
            $table->string('subject', 150)->nullable();
            $table->text('message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quote_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'subject', 'message']);
        });
    }
};
