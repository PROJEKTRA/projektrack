<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0957: approval with stored files, the outdated mark and versions of one number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->unsignedSmallInteger('version')->default(1);
            // The billable entries of the report, for the invoice (S-0961).
            $table->longText('entries')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->foreignUlid('approved_by')->nullable();
            $table->dateTime('outdated_at')->nullable();
            $table->foreign(['tenant_id', 'approved_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'number', 'version']);
        });

        Schema::create('service_report_files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->foreignUlid('service_report_id');
            $table->string('format', 8);
            $table->string('disk', 32);
            $table->string('path', 191);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();

            $table->unique(['tenant_id', 'service_report_id', 'format']);
            $table->foreign(['tenant_id', 'service_report_id'])->references(['tenant_id', 'id'])->on('service_reports')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_report_files');
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'number', 'version']);
            $table->unique(['tenant_id', 'number']);
        });
        Schema::table('service_reports', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'approved_by']);
            $table->dropColumn(['version', 'entries', 'approved_at', 'approved_by', 'outdated_at']);
        });
    }
};
