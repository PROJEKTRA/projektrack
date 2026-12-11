<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-TIME-07: time that comes back every week is proposed, never booked by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_bookings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id');
            $table->foreignUlid('work_package_id');
            // One bit per day of the week, Monday is 1 and Sunday 64.
            $table->unsignedTinyInteger('weekdays');
            $table->unsignedSmallInteger('minutes');
            $table->string('description', 500)->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'user_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'work_package_id'])->references(['tenant_id', 'id'])->on('work_packages')->cascadeOnDelete();
        });

        // What the person said to a proposal: one answer per rule and day, so nothing is booked twice.
        Schema::create('recurring_booking_answers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('recurring_booking_id');
            $table->date('work_date');
            $table->boolean('booked');
            $table->timestamps();

            $table->unique(['tenant_id', 'recurring_booking_id', 'work_date'], 'recurring_booking_answers_once');
            $table->foreign(['tenant_id', 'recurring_booking_id'], 'recurring_booking_answers_rule')->references(['tenant_id', 'id'])->on('recurring_bookings')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_booking_answers');
        Schema::dropIfExists('recurring_bookings');
    }
};
