<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P-4 (QA report 0.10): the contract the work package had when the time was
 * booked. Contract totals, hour budgets and contract reports count the time
 * there, wherever the package is now. Null: the package had no contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->foreignUlid('contract_id')->nullable();

            $table->index(['tenant_id', 'contract_id']);
            $table->foreign(['tenant_id', 'contract_id'])->references(['tenant_id', 'id'])->on('contracts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'contract_id']);
            $table->dropIndex(['tenant_id', 'contract_id']);
            $table->dropColumn('contract_id');
        });
    }
};
