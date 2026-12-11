<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-TIME-12: how long a person works on each day of the week, and what was
 * added to or taken from the overtime by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_working_times', function (Blueprint $table): void {
            $this->owned($table);
            $table->date('valid_from');
            // Minutes from Monday to Sunday.
            $table->json('minutes');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'valid_from']);
        });

        Schema::create('absence_time_adjustments', function (Blueprint $table): void {
            $this->owned($table);
            $table->date('day');
            $table->integer('minutes');
            // Encrypted: it may tell about pay or health.
            $table->text('reason');
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'day']);
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absence_time_adjustments');
        Schema::dropIfExists('absence_working_times');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->foreignUlid('user_id');
        $table->unique(['tenant_id', 'id']);
        $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
    }
};
