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
 * S-1844: the leads of a person's projects decide on their absences, in place of a name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absence_approvers', function (Blueprint $table): void {
            $table->char('approver_id', 26)->nullable()->change();
            $table->boolean('by_lead')->default(false);
        });
    }

    public function down(): void
    {
        // A choice without a name can not be kept.
        DB::table('absence_approvers')->whereNull('approver_id')->delete();
        Schema::table('absence_approvers', function (Blueprint $table): void {
            $table->char('approver_id', 26)->nullable(false)->change();
            $table->dropColumn('by_lead');
        });
    }
};
