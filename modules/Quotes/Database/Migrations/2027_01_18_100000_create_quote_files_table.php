<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1835: files that go out with a version of a quote. Later versions point to the same file. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id');
            $table->foreignUlid('file_id')->constrained('files')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'quote_version_id', 'file_id']);
            $table->foreign(['tenant_id', 'quote_version_id'])->references(['tenant_id', 'id'])->on('quote_versions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_files');
    }
};
