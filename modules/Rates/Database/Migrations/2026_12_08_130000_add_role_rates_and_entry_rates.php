<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-038: a rate of a contract or project can hold for one job role only, and
 * one time entry can get a rate of its own before it is approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rate_rules', function (Blueprint $table): void {
            $table->char('job_role_id', 26)->nullable();
            $table->foreign(['tenant_id', 'job_role_id'])->references(['tenant_id', 'id'])->on('job_roles')->restrictOnDelete();
        });

        Schema::create('entry_rates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('time_entry_id');
            $table->decimal('rate', 19, 4);
            $table->char('currency', 3);
            $table->string('reason', 500);
            $table->foreignUlid('set_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'time_entry_id']);
            // As for valuations: the rate goes before its entry (event TimeEntryDropped), never after it.
            $table->foreign(['tenant_id', 'time_entry_id'])->references(['tenant_id', 'id'])->on('time_entries')->restrictOnDelete();
            $table->foreign(['tenant_id', 'set_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_rates');
        Schema::table('rate_rules', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'job_role_id']);
            $table->dropColumn('job_role_id');
        });
    }
};
