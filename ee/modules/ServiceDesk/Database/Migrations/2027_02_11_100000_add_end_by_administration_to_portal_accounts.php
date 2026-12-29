<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_accounts', function (Blueprint $table): void {
            // Its person was deactivated by who manages people: an invitation alone does not undo that.
            $table->boolean('barred')->default(false);
            // The person said "not now" to the second step of the sign-in.
            $table->boolean('second_step_declined')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('portal_accounts', function (Blueprint $table): void {
            $table->dropColumn(['barred', 'second_step_declined']);
        });
    }
};
