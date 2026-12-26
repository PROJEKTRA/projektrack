<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * S-1826: a budget of money for a contract, warnings of its own, and each budget told by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table): void {
            $table->bigInteger('budget_minor')->nullable();
            $table->json('budget_warnings')->nullable();
        });
        Schema::table('contract_budget_alerts', function (Blueprint $table): void {
            $table->string('budget', 16)->default('hours');
            // The new one first: the foreign key to the contract needs one of them all the time.
            $table->unique(['tenant_id', 'contract_id', 'budget', 'threshold_pct'], 'contract_budget_alerts_each');
        });
        Schema::table('contract_budget_alerts', fn (Blueprint $table) => $table->dropUnique('contract_budget_alerts_once'));
    }

    public function down(): void
    {
        DB::table('contract_budget_alerts')->where('budget', '!=', 'hours')->delete();
        Schema::table('contract_budget_alerts', fn (Blueprint $table) => $table->unique(['tenant_id', 'contract_id', 'threshold_pct'], 'contract_budget_alerts_once'));
        Schema::table('contract_budget_alerts', function (Blueprint $table): void {
            $table->dropUnique('contract_budget_alerts_each');
            $table->dropColumn('budget');
        });
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn(['budget_minor', 'budget_warnings']));
    }
};
