<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1938: one order over all projects of a product, and how far a task is refined. The order inside a project belongs
 * to the module Work and is not touched; the tasks have no foreign key here (ADR-0014).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->json('ready_needs')->nullable());

        Schema::create('product_backlog_items', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('product_id');
            $table->ulid('issue_id');
            $table->unsignedInteger('position')->nullable();
            $table->string('refinement', 16)->default('new');
            $table->timestamps();

            $table->unique(['tenant_id', 'product_id', 'issue_id']);
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
        });

        // The order a project had before it took over the one of the product; gone the next day.
        Schema::create('product_order_takes', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('product_id');
            $table->ulid('project_id');
            $table->foreignUlid('actor_id')->nullable();
            $table->json('before');
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id']);
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_order_takes');
        Schema::dropIfExists('product_backlog_items');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('ready_needs'));
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
