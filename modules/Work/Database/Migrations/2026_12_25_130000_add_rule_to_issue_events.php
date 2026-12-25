<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The name of the rule that made the change (S-1761); null when a person did, and before this. For the check by a
 * second person (S-1762): who pressed the button of that rule, and whether a new status was a step somebody took
 * or only followed from another workflow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_events', function (Blueprint $table): void {
            $table->string('rule', 120)->nullable();
            $table->char('started_by', 26)->nullable();
            $table->boolean('taken')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('issue_events', fn (Blueprint $table) => $table->dropColumn(['rule', 'started_by', 'taken']));
    }
};
