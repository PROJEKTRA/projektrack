<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The release of a product a task is in (S-1933, ADR-0014). Releases belong to a module that may be missing, so there
 * is no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->ulid('release_id')->nullable();
            $table->index(['tenant_id', 'release_id']);
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'release_id']);
            $table->dropColumn('release_id');
        });
    }
};
