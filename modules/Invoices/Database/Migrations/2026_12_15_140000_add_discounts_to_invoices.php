<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A discount per line and on the whole invoice, in millionths (GS-08).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->unsignedInteger('discount_ppm')->default(0);
        });
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->unsignedInteger('discount_ppm')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('discount_ppm');
        });
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->dropColumn('discount_ppm');
        });
    }
};
