<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-REP-10: what a customer is asked to approve, what happened to it, and
 * its mails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signoff_requests', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('report_id');
            $table->string('status', 16);
            $table->foreignUlid('requested_by');
            $table->timestamps();

            // One request per version of a report.
            $table->unique(['tenant_id', 'report_id']);
            $table->foreign(['tenant_id', 'report_id'])->references(['tenant_id', 'id'])->on('service_reports')->restrictOnDelete();
            $table->foreign(['tenant_id', 'requested_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('signoff_events', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('signoff_request_id');
            $table->string('kind', 16);
            // Of the customer, as entered; of a user for what was done inside.
            $table->string('name', 191);
            // Who did it inside; for an answer, who handed the link out.
            $table->foreignUlid('user_id')->nullable();
            // Comment and address encrypted.
            $table->text('comment')->nullable();
            $table->text('ip_address')->nullable();
            $table->string('browser', 16)->nullable();
            // Links are deleted after a time, the evidence stays.
            $table->foreignUlid('shared_link_id')->nullable();
            // SHA-256 of the sealed content of the report that was shown.
            $table->char('content_hash', 64);
            $table->dateTime('occurred_at');

            $table->index(['tenant_id', 'signoff_request_id', 'occurred_at']);
            $table->foreign(['tenant_id', 'signoff_request_id'])->references(['tenant_id', 'id'])->on('signoff_requests')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('signoff_deliveries', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('signoff_request_id');
            $table->string('recipient', 191);
            $table->foreignUlid('shared_link_id')->nullable();
            $table->string('status', 16);
            $table->foreignUlid('sent_by');
            $table->timestamps();

            $table->foreign(['tenant_id', 'signoff_request_id'])->references(['tenant_id', 'id'])->on('signoff_requests')->restrictOnDelete();
            $table->foreign(['tenant_id', 'sent_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['signoff_deliveries', 'signoff_events', 'signoff_requests'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
