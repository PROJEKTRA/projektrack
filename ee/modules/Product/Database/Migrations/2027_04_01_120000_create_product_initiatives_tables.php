<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-2063: an initiative gathers epics and tasks of several projects. Tasks belong to another module: their ids have
 * no foreign key (ADR-0014). A task is in one initiative at most.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_initiatives', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('product_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignUlid('responsible_id')->nullable();
            $table->string('state', 16);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'product_id', 'state']);
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'responsible_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('product_initiative_items', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('initiative_id');
            $table->ulid('issue_id');
            $table->ulid('project_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'issue_id']);
            $table->index(['tenant_id', 'initiative_id']);
            $table->foreign(['tenant_id', 'initiative_id'], 'product_items_initiative_foreign')->references(['tenant_id', 'id'])->on('product_initiatives')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_initiative_items');
        Schema::dropIfExists('product_initiatives');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
