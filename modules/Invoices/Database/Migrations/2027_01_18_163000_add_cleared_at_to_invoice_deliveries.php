<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1845: when the words and the extra file of a mail were deleted; that it was sent stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_deliveries', function (Blueprint $table): void {
            $table->timestamp('cleared_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_deliveries', function (Blueprint $table): void {
            $table->dropColumn('cleared_at');
        });
    }
};
