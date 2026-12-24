<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1704: the own look of quotes and of service reports (none: the same as
 * invoices), and which document a version of the history belongs to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_designs', function (Blueprint $table): void {
            $table->json('documents')->nullable();
        });
        Schema::table('invoice_design_versions', function (Blueprint $table): void {
            $table->string('document', 10)->default('invoices');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_designs', function (Blueprint $table): void {
            $table->dropColumn('documents');
        });
        Schema::table('invoice_design_versions', function (Blueprint $table): void {
            $table->dropColumn('document');
        });
    }
};
