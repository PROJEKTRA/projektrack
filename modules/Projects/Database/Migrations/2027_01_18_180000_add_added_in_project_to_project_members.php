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
 * R28-20: who was added by somebody with a right only in this project. Such a place gives its leads no say about the absences of the person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_members', function (Blueprint $table): void {
            $table->boolean('added_in_project')->default(false);
        });
        // Nobody knows who gave the places from before: they count here once an administrator gives them again.
        DB::table('project_members')->update(['added_in_project' => true]);
    }

    public function down(): void
    {
        Schema::table('project_members', function (Blueprint $table): void {
            $table->dropColumn('added_in_project');
        });
    }
};
