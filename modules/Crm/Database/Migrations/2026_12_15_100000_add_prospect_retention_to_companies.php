<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * GS-01, GS-02: data of a person who only asked for a quote is kept for a time.
 * Only records with a last activity are ever erased, so prospects entered
 * before this release stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->date('prospect_activity_on')->nullable();
            $table->date('prospect_keep_until')->nullable();
            $table->date('prospect_notified_on')->nullable();
            $table->date('prospect_erased_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn(['prospect_activity_on', 'prospect_keep_until', 'prospect_notified_on', 'prospect_erased_on']);
        });
    }
};
