<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0961: the approved service report version an invoice was drafted from.
 * One invoice per version; a discarded draft is deleted and gives it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->foreignUlid('service_report_id')->nullable();
            $table->unique(['tenant_id', 'service_report_id']);
            $table->foreign(['tenant_id', 'service_report_id'])->references(['tenant_id', 'id'])->on('service_reports')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'service_report_id']);
            $table->dropUnique(['tenant_id', 'service_report_id']);
            $table->dropColumn('service_report_id');
        });
    }
};
