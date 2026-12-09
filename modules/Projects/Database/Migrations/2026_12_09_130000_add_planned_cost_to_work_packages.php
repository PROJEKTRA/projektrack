<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0942 (BL-044): the planned cost of a work package, in minor units of the
 * currency of its project, entered by hand beside its planned hours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->bigInteger('planned_cost_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->dropColumn('planned_cost_minor');
        });
    }
};
