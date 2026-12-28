<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1853: the look chosen for a quote; one that was deleted no longer counts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', fn (Blueprint $table) => $table->ulid('document_look_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('quotes', fn (Blueprint $table) => $table->dropColumn('document_look_id'));
    }
};
