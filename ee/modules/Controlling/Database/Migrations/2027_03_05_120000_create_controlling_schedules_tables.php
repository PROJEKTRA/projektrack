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
        // A report by mail at fixed times (S-1924); times are those of the company, next_at is UTC and null while it stands still.
        Schema::create('controlling_schedules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('owner_id');
            $table->string('report', 40);
            $table->string('only_for', 40)->nullable();
            $table->string('period', 20);
            $table->string('file_format', 8);
            $table->string('every', 12);
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->unsignedTinyInteger('monthday')->nullable();
            $table->string('at_time', 5);
            $table->boolean('send_empty')->default(true);
            $table->dateTime('next_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'owner_id']);
            $table->foreign(['tenant_id', 'owner_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });
        Schema::create('controlling_schedule_people', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('schedule_id');
            $table->foreignUlid('user_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'schedule_id', 'user_id'], 'controlling_schedule_people_once');
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'schedule_id'])->references(['tenant_id', 'id'])->on('controlling_schedules')->cascadeOnDelete();
        });
        Schema::create('controlling_deliveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('schedule_id');
            $table->foreignUlid('user_id');
            $table->dateTime('due_at');
            // queued, sent, left_out, empty, failed
            $table->string('status', 12);
            $table->timestamps();

            // One mail for one person at one time, whatever runs twice.
            $table->unique(['tenant_id', 'schedule_id', 'user_id', 'due_at'], 'controlling_deliveries_once');
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'schedule_id'])->references(['tenant_id', 'id'])->on('controlling_schedules')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('controlling_deliveries');
        Schema::dropIfExists('controlling_schedule_people');
        Schema::dropIfExists('controlling_schedules');
    }
};
