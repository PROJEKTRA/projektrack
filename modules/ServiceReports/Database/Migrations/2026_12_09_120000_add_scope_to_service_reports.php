<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0953 (BL-044): the preset of a report inside its project: the whole project,
 * one work package with the packages below it, one contract or one person.
 * Reports generated before are of the whole project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->string('scope', 16)->default('project');
            // The work package, contract or user; null for the whole project.
            $table->ulid('scope_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->dropColumn(['scope', 'scope_id']);
        });
    }
};
