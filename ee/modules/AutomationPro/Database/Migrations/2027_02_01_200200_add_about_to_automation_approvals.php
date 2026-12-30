<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1889: what the rule that asked started on. Other rules are told the subject only for who may see that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_approvals', fn (Blueprint $table) => $table->string('about', 100)->nullable());
    }

    public function down(): void
    {
        Schema::table('automation_approvals', fn (Blueprint $table) => $table->dropColumn('about'));
    }
};
