<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0998: requests with their working days, the vacation and region of a
 * person, and days off of the whole company. Days are counted in halves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_requests', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('user_id');
            $table->string('type', 32);
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('half_start');
            $table->boolean('half_end');
            $table->unsignedSmallInteger('halves');
            $table->string('status', 16);
            // Both notes are encrypted: they may tell about health.
            $table->text('note')->nullable();
            $table->foreignUlid('deputy_id')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'start_date']);
            $table->index(['tenant_id', 'status']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'deputy_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        // The working days of requests that are waiting or approved.
        Schema::create('absence_days', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('request_id');
            $table->foreignUlid('user_id');
            $table->date('day');
            $table->unsignedTinyInteger('halves');

            $table->unique(['request_id', 'day']);
            $table->index(['tenant_id', 'user_id', 'day']);
            $table->foreign(['tenant_id', 'request_id'])->references(['tenant_id', 'id'])->on('absence_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('absence_allowances', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('user_id');
            $table->unsignedSmallInteger('year');
            $table->unsignedSmallInteger('halves');
            $table->unsignedSmallInteger('carried_halves');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'year']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('absence_regions', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('user_id');
            $table->string('region', 16);
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('absence_company_days', function (Blueprint $table): void {
            $this->owned($table);
            $table->date('day');
            $table->string('name', 120);
            $table->timestamps();

            $table->unique(['tenant_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absence_company_days');
        Schema::dropIfExists('absence_regions');
        Schema::dropIfExists('absence_allowances');
        Schema::dropIfExists('absence_days');
        Schema::dropIfExists('absence_requests');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
