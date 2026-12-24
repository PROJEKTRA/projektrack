<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1748: an invoice typed in by a person may have no file, and its file may come again when a wrong
 * entry is rejected and typed in anew. Rows of before keep both values; the index stays, as it takes
 * any number of empty ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incoming_invoices', function (Blueprint $table): void {
            $table->char('file_id', 26)->nullable()->change();
            $table->char('original_sha256', 64)->nullable()->change();
        });
    }

    /** Fails once an invoice without a file was typed in: that data has no place in the table of before. */
    public function down(): void
    {
        Schema::table('incoming_invoices', function (Blueprint $table): void {
            $table->char('file_id', 26)->nullable(false)->change();
            $table->char('original_sha256', 64)->nullable(false)->change();
        });
    }
};
