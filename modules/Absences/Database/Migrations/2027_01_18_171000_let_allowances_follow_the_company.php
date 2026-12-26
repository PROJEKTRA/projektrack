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
 * S-1846: who only got days carried over keeps the vacation of the company, also when the company changes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absence_allowances', function (Blueprint $table): void {
            $table->unsignedSmallInteger('halves')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('absence_allowances')->whereNull('halves')->update(['halves' => 0]);
        Schema::table('absence_allowances', function (Blueprint $table): void {
            $table->unsignedSmallInteger('halves')->nullable(false)->change();
        });
    }
};
