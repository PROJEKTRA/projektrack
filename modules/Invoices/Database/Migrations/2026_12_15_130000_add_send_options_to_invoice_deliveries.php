<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Copies, own words and an extra attachment of an invoice mail (GS-09).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_deliveries', function (Blueprint $table): void {
            $table->string('kind', 3)->default('to');
            $table->string('subject', 150)->nullable();
            $table->text('message')->nullable();
            $table->foreignUlid('attachment_file_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'subject', 'message', 'attachment_file_id']);
        });
    }
};
