<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An invoice handed over in the portal of the client or on paper: the day a person says, and a reference (S-1803).
        Schema::table('invoice_deliveries', function (Blueprint $table): void {
            $table->date('delivered_on')->nullable();
            $table->string('reference', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_deliveries', fn (Blueprint $table) => $table->dropColumn(['delivered_on', 'reference']));
    }
};
