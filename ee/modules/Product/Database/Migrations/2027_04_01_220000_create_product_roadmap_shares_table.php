<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1937: what may be shown outside, and what each link to a roadmap shows. Both start with the least. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_initiatives', fn (Blueprint $table) => $table->boolean('outside')->default(false));

        Schema::create('product_roadmap_shares', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // Null shows every active product.
            $table->foreignUlid('product_id')->nullable();
            $table->string('locale', 20);
            $table->string('dates', 10)->default('none');
            $table->boolean('products')->default(false);
            $table->boolean('goals')->default(false);
            $table->boolean('states')->default(false);
            $table->foreignUlid('actor_id');
            $table->timestamps();

            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_roadmap_shares');
        Schema::table('product_initiatives', fn (Blueprint $table) => $table->dropColumn('outside'));
    }
};
