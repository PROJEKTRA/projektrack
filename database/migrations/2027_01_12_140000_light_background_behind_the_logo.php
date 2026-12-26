<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A dark logo stands on a light area (S-1820). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brand_profiles', fn (Blueprint $table) => $table->boolean('logo_light')->default(false));
    }

    public function down(): void
    {
        Schema::table('brand_profiles', fn (Blueprint $table) => $table->dropColumn('logo_light'));
    }
};
