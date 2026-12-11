<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-TASK-08: how much of the booked time went into a task. What counts for
 * controlling and the customer is the time entry; this says what it was for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_times', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('issue_id');
            $table->foreignUlid('user_id');
            $table->date('work_date');
            $table->unsignedInteger('minutes');
            $table->string('note', 500)->nullable();
            // Without a constraint: the timesheets are another module, which may be off.
            $table->foreignUlid('time_entry_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'issue_id', 'work_date']);
            $table->index(['tenant_id', 'time_entry_id']);
            $table->foreign(['tenant_id', 'issue_id'])->references(['tenant_id', 'id'])->on('issues')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_times');
    }
};
