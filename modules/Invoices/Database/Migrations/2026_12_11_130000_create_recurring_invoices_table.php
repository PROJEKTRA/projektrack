<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-INV-01: retainers, maintenance and subscriptions, billed every period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_invoices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('company_id');
            $table->string('title', 160);
            $table->date('starts_on');
            $table->unsignedTinyInteger('months');
            // The last day of the last period, or open.
            $table->date('ends_on')->nullable();
            // Billed on the first day of a period, else on the day after its last.
            $table->boolean('in_advance');
            // The prices are in this currency, whatever the customer has later.
            $table->char('currency', 3);
            $table->json('lines');
            // Periods that have their draft; the next one is counted from the first day.
            $table->unsignedInteger('periods_done')->default(0);
            $table->string('problem', 500)->nullable();
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
        Schema::table('invoices', function (Blueprint $table): void {
            // The plan a draft came from; kept when the plan is deleted. Billed in advance, its period may still run.
            $table->ulid('recurring_invoice_id')->nullable();
            $table->boolean('billed_in_advance')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['recurring_invoice_id', 'billed_in_advance']));
        Schema::dropIfExists('recurring_invoices');
    }
};
