<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-ABS-03: who decides on the absences of a person, and the first of two approvals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_approvers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id');
            $table->foreignUlid('approver_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'user_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'approver_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::table('absence_requests', function (Blueprint $table): void {
            $table->foreignUlid('first_by')->nullable();
            $table->dateTime('first_at')->nullable();

            $table->foreign(['tenant_id', 'first_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('absence_requests', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'first_by']);
            $table->dropColumn(['first_by', 'first_at']);
        });
        Schema::dropIfExists('absence_approvers');
    }
};
