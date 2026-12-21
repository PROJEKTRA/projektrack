<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-127: a link copied by hand names the address it is meant for, so the
 * policy for external sharing can judge it. Links mailed by the system keep
 * their address with the delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shared_links', function (Blueprint $table): void {
            $table->string('recipient', 191)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shared_links', function (Blueprint $table): void {
            $table->dropColumn('recipient');
        });
    }
};
