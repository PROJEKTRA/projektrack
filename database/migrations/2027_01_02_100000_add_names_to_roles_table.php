<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1785: the name and the purpose of a role a company made itself. Shipped roles have neither. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['name' => 120, 'description' => 500] as $column => $length) {
            if (! Schema::hasColumn('roles', $column)) {
                Schema::table('roles', fn (Blueprint $table) => $table->string($column, $length)->nullable());
            }
        }
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn(['name', 'description']));
    }
};
