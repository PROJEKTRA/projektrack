<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-055: the work packages that came from one paste of spreadsheet rows share
 * an identifier, so the paste can be undone as a whole and nothing else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->ulid('paste_id')->nullable();
            $table->index(['tenant_id', 'project_id', 'paste_id']);
        });
    }

    public function down(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'project_id', 'paste_id']);
            $table->dropColumn('paste_id');
        });
    }
};
