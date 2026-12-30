<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hours of service, targets by priority, and the clocks of a request (S-1899, S-1900). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_hours', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 80);
            $table->string('timezone', 64);
            // Region of public holidays of the module Absences; "none" without.
            $table->string('region', 40);
            $table->boolean('company_days');
            // Seven days, Monday first: from and to as minutes of the day.
            $table->json('week');
            // Own days: date, name and the hours of that day, none for a day off.
            $table->json('days');
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('service_target_sets', function (Blueprint $table): void {
            $this->owned($table);
            $table->ulid('service_hours_id');
            // Whom it is for: "all", "company:ID" or "contract:ID". One set for each.
            $table->string('scope', 40);
            // Minutes to the first reply and to the solution, by priority; null for none.
            $table->json('targets');
            $table->unsignedSmallInteger('warn_percent')->default(75);
            $table->timestamps();
            $table->unique(['tenant_id', 'scope']);
            $table->foreign(['tenant_id', 'service_hours_id'])->references(['tenant_id', 'id'])->on('service_hours')->restrictOnDelete();
        });

        Schema::table('service_requests', function (Blueprint $table): void {
            // The set that counted when the request arrived, as it was then.
            $table->json('agreement')->nullable();
        });

        // Two for each request with an agreement: the first reply and the solution. Counted, never ticked (ADR-0007, 13).
        Schema::create('service_clocks', function (Blueprint $table): void {
            $this->owned($table);
            $table->ulid('service_request_id');
            $table->ulid('service_hours_id');
            $table->string('kind', 8);
            $table->unsignedInteger('target_minutes')->nullable();
            // Used before started_at.
            $table->unsignedInteger('used_minutes')->default(0);
            // Null while it stands still.
            $table->dateTime('started_at')->nullable();
            $table->dateTime('warn_at')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('warned_at')->nullable();
            $table->dateTime('missed_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'service_request_id', 'kind']);
            $table->index(['tenant_id', 'due_at']);
            $table->index(['tenant_id', 'warn_at']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'service_hours_id'])->references(['tenant_id', 'id'])->on('service_hours')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_clocks');
        Schema::table('service_requests', fn (Blueprint $table) => $table->dropColumn('agreement'));
        Schema::dropIfExists('service_target_sets');
        Schema::dropIfExists('service_hours');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
