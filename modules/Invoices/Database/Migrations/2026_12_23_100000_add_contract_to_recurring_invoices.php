<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A recurring invoice can belong to a retainer or maintenance contract (S-1722), at most one per contract.
 * The contract lives in another module, so there is no foreign key; the amount stays in the recurring invoice only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_invoices', function (Blueprint $table): void {
            $table->char('contract_id', 26)->nullable();
            $table->unique(['tenant_id', 'contract_id']);
        });
    }

    public function down(): void
    {
        Schema::table('recurring_invoices', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'contract_id']);
            $table->dropColumn('contract_id');
        });
    }
};
