<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who may look at a dashboard besides its owner (S-1922): one person, one department, or with neither everybody of the company.
        Schema::create('controlling_dashboard_shares', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('dashboard_id');
            $table->foreignUlid('user_id')->nullable();
            $table->foreignUlid('department_id')->nullable()->constrained('departments')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'dashboard_id']);
            $table->index(['tenant_id', 'user_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'dashboard_id'], 'controlling_dashboard_shares_dashboard')->references(['tenant_id', 'id'])->on('controlling_dashboards')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('controlling_dashboard_shares');
    }
};
