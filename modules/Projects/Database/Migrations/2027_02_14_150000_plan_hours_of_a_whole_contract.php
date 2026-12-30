<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Hours for each month or quarter of a whole contract stand beside those of a job role, without a role (S-1908). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_role_quotas', fn (Blueprint $table) => $table->char('job_role_id', 26)->nullable()->change());
    }

    public function down(): void
    {
        DB::table('contract_role_quotas')->whereNull('job_role_id')->delete();
        Schema::table('contract_role_quotas', fn (Blueprint $table) => $table->char('job_role_id', 26)->nullable(false)->change());
    }
};
