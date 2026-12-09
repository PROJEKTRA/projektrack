<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0942 (BL-044): one owner and several assignees of a work package, all
 * members of its project. Foreign keys carry the tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->foreignUlid('owner_id')->nullable();
            $table->foreign(['tenant_id', 'owner_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('work_package_assignees', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('work_package_id');
            $table->foreignUlid('user_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'work_package_id', 'user_id'], 'work_package_assignees_unique');
            $table->index(['tenant_id', 'user_id']);
            $table->foreign(['tenant_id', 'work_package_id'])->references(['tenant_id', 'id'])->on('work_packages')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_package_assignees');
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'owner_id']);
            $table->dropColumn('owner_id');
        });
    }
};
