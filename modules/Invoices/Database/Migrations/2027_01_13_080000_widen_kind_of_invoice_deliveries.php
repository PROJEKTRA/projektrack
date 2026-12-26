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
        // It held "to", "cc" and "bcc" only; a handover is "portal" or "paper" (S-1803). SQLite does not mind the length, the other databases refuse it.
        Schema::table('invoice_deliveries', function (Blueprint $table): void {
            $table->string('kind', 10)->default('to')->change();
        });
    }

    public function down(): void
    {
        // The rows of handovers would not fit any more, so the column keeps its length.
    }
};
