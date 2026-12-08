<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-031: the first number a series gave in a year, so a missing first number
 * is a gap too; and the last result of scheduled checks, kept in the database
 * so clearing the cache or a deployment does not hide a failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('number_sequences', function (Blueprint $table): void {
            $table->unsignedInteger('first_value')->nullable();
        });
        Schema::create('check_results', function (Blueprint $table): void {
            $table->string('check_key', 64)->primary();
            $table->text('result');
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_results');
        Schema::table('number_sequences', function (Blueprint $table): void {
            $table->dropColumn('first_value');
        });
    }
};
