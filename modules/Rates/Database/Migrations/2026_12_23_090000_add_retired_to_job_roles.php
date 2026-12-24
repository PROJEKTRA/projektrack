<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A job role can be retired (S-1721): it is offered nowhere for new entries, while what was booked, priced
 * and issued with it stays. Nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_roles', function (Blueprint $table): void {
            $table->timestamp('retired_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('job_roles', function (Blueprint $table): void {
            $table->dropColumn('retired_at');
        });
    }
};
