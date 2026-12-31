<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1932: a product and the projects that work for it. The projects belong to another module, which this one needs;
 * a project works for one product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 120);
            $table->string('key', 10);
            $table->text('description')->nullable();
            $table->foreignUlid('responsible_id')->nullable();
            $table->string('state', 16);
            $table->string('color', 16);
            $table->timestamps();

            $table->unique(['tenant_id', 'key']);
            $table->foreign(['tenant_id', 'responsible_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('product_projects', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('product_id');
            $table->foreignUlid('project_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id']);
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_projects');
        Schema::dropIfExists('products');
    }
};
