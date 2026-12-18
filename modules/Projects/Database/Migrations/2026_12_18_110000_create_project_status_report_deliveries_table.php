<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-060: one mail of an approved status report to one address, and whether it
 * was sent, as the deliveries of quotes and invoices. The names of the keys are
 * given, as the generated ones are too long for MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A schema change is not undone on MySQL: after a failure further down, a second run starts here again.
        if (! Schema::hasIndex('project_status_reports', 'project_status_reports_tenant_id_unique')) {
            Schema::table('project_status_reports', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'id'], 'project_status_reports_tenant_id_unique');
            });
        }

        Schema::create('project_status_report_deliveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('report_id');
            $table->string('recipient', 254);
            $table->string('status', 16);
            $table->text('note')->nullable();
            $table->foreignUlid('sent_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'psr_deliveries_tenant_id_unique');
            $table->index(['tenant_id', 'report_id'], 'psr_deliveries_report_index');
            $table->foreign(['tenant_id', 'report_id'], 'psr_deliveries_report_foreign')->references(['tenant_id', 'id'])->on('project_status_reports')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'sent_by'], 'psr_deliveries_sent_by_foreign')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_status_report_deliveries');
        Schema::table('project_status_reports', function (Blueprint $table): void {
            $table->dropUnique('project_status_reports_tenant_id_unique');
        });
    }
};
