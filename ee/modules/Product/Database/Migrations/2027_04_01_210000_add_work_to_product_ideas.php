<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-2073: the work an idea became, a task or epic, or an initiative. The task belongs to another module: its id only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_ideas', function (Blueprint $table): void {
            $table->ulid('issue_id')->nullable();
            $table->ulid('initiative_id')->nullable();
            $table->index(['tenant_id', 'issue_id'], 'product_ideas_issue_index');
        });
    }

    public function down(): void
    {
        Schema::table('product_ideas', function (Blueprint $table): void {
            $table->dropIndex('product_ideas_issue_index');
            $table->dropColumn(['issue_id', 'initiative_id']);
        });
    }
};
