<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-2071: ideas of customers in the portal. Nothing of what is there already is shown there. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('portal_open')->default(false);
            $table->boolean('portal_votes')->default(false);
        });
        // The customer belongs to another module: its id only, no key to its tables.
        Schema::table('product_ideas', function (Blueprint $table): void {
            $table->ulid('company_id')->nullable();
            $table->boolean('outside')->default(false);
            $table->string('outside_title', 200)->nullable();

            $table->index(['tenant_id', 'company_id']);
        });
        Schema::table('product_idea_votes', function (Blueprint $table): void {
            $table->ulid('company_id')->nullable();
            $table->ulid('contact_id')->nullable();
        });
        // Not everybody who gets an answer may read the title the idea has inside.
        Schema::table('product_idea_mails', fn (Blueprint $table) => $table->string('title', 200)->nullable());
    }

    public function down(): void
    {
        Schema::table('product_idea_mails', fn (Blueprint $table) => $table->dropColumn('title'));
        Schema::table('product_idea_votes', fn (Blueprint $table) => $table->dropColumn(['company_id', 'contact_id']));
        Schema::table('product_ideas', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'company_id']);
            $table->dropColumn(['company_id', 'outside', 'outside_title']);
        });
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['portal_open', 'portal_votes']));
    }
};
