<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* PRD-LIC-10: when this installation started its one trial. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instance_state', fn (Blueprint $table) => $table->dateTime('trial_started_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('instance_state', fn (Blueprint $table) => $table->dropColumn('trial_started_at'));
    }
};
