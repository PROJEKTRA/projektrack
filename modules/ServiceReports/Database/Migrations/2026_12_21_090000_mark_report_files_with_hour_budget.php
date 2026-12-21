<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\ServiceReports\Domain\ReportFiles;

/*
 * BL-124: the hour budget left the documents for the customer. Files stored at an
 * earlier approval still print it and do not change; they are marked once, so that
 * only who may see budgets gets them.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A run that stopped after the column is repeated; marking again changes nothing.
        if (! Schema::hasColumn('service_report_files', 'shows_budget')) {
            Schema::table('service_report_files', function (Blueprint $table): void {
                $table->boolean('shows_budget')->default(false);
            });
        }
        ReportFiles::markBudget();
    }

    public function down(): void
    {
        Schema::table('service_report_files', function (Blueprint $table): void {
            $table->dropColumn('shows_budget');
        });
    }
};
