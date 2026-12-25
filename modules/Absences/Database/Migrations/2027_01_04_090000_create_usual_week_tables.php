<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1788: the usual working week of the company, and the days from which other public holidays count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_usual_weeks', function (Blueprint $table): void {
            $this->owned($table);
            $table->date('valid_from');
            // Minutes from Monday to Sunday.
            $table->json('minutes');
            $table->timestamps();

            $table->unique(['tenant_id', 'valid_from']);
        });

        Schema::create('absence_region_changes', function (Blueprint $table): void {
            $this->owned($table);
            // Empty for the company.
            $table->foreignUlid('user_id')->nullable();
            $table->date('valid_from');
            // Empty for a person who had the holidays of the company.
            $table->string('region_before', 20)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'valid_from']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absence_region_changes');
        Schema::dropIfExists('absence_usual_weeks');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->foreignUlid('created_by');
        $table->unique(['tenant_id', 'id']);
        $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
    }
};
