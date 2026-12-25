<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Links in mails keep their address too, and a mail address can be 254 long (BL-156). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shared_links', fn (Blueprint $table) => $table->string('recipient', 254)->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('shared_links', fn (Blueprint $table) => $table->string('recipient', 191)->nullable()->change());
    }
};
