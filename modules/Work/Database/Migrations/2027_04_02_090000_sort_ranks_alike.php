<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A PostgreSQL database sorts text by its language: in a Croatian one "lj" stands after "lz", in a Czech one "ch"
     * after "d". Places in an order are signs, not words. The other databases sort digits and small letters alike.
     */
    public function up(): void
    {
        $this->sort('C');
    }

    public function down(): void
    {
        $this->sort('default');
    }

    private function sort(string $by): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            Schema::table('issues', fn (Blueprint $table) => $table->string('rank', 80)->collation($by)->change());
        }
    }
};
