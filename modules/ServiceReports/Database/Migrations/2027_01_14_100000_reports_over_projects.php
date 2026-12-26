<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1827: a report for a customer or on a person holds the time of several
 * projects. It has none of its own and names those it holds, and how many
 * projects with time were left out because its author may not report on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->ulid('project_id')->nullable()->change();
            $table->text('project_ids')->nullable();
            $table->unsignedInteger('left_out')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->dropColumn(['project_ids', 'left_out']);
        });
    }
};
