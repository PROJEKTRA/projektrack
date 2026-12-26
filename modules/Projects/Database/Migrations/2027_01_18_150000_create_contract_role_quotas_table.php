<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1841: hours of a job role in a contract for each month, each quarter or its whole term.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_role_quotas', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('contract_id');
            $table->char('job_role_id', 26);
            $table->string('period', 10);
            $table->unsignedInteger('quota_minutes');
            // First day of a period => the highest percentage told for it.
            $table->json('told')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'contract_id', 'job_role_id', 'period'], 'contract_role_quotas_unique');
            $table->index(['tenant_id', 'job_role_id']);
            $table->foreign(['tenant_id', 'contract_id'])->references(['tenant_id', 'id'])->on('contracts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_role_quotas');
    }
};
