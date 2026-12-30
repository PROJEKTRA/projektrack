<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1889: other rules hear of a decided approval, those of a project only of its own, and what AI wrote stays marked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_approvals', function (Blueprint $table): void {
            $table->foreignUlid('project_id')->nullable();
            $table->boolean('by_ai')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('automation_approvals', function (Blueprint $table): void {
            $table->dropColumn(['project_id', 'by_ai']);
        });
    }
};
