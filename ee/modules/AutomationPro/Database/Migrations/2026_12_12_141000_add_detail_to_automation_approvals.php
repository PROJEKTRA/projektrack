<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The text AI wrote: whoever approves has to see what they approve (PRD-AI-06). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_approvals', fn (Blueprint $table) => $table->text('detail')->nullable());
    }

    public function down(): void
    {
        Schema::table('automation_approvals', fn (Blueprint $table) => $table->dropColumn('detail'));
    }
};
