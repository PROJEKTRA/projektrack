<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1884: the company's own addresses for help, legal notice, privacy and terms. */
return new class extends Migration
{
    private const array COLUMNS = ['help_address', 'legal_notice_url', 'privacy_url', 'terms_url'];

    public function up(): void
    {
        Schema::table('brand_profiles', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                $table->string($column, 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('brand_profiles', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
