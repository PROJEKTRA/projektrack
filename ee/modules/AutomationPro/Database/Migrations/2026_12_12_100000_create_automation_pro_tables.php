<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Addresses rules talk to and are called at (PRD-AUTO-01, PRD-AUTO-03), and
 * approvals rules ask for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_connections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // "out": a rule sends to url. "in": somebody calls us with the token.
            $table->string('direction', 3);
            $table->string('url', 500)->nullable();
            $table->text('secret')->nullable();
            $table->char('token', 64)->nullable();
            $table->dateTime('used_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'token']);
        });

        Schema::create('automation_approvals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('subject', 255);
            $table->string('link', 255)->nullable();
            $table->foreignUlid('asked_by');
            $table->boolean('everybody');
            $table->string('status', 16);
            $table->dateTime('due_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status', 'due_at']);
            $table->foreign(['tenant_id', 'asked_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('automation_approval_votes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('approval_id');
            $table->foreignUlid('user_id');
            $table->boolean('approved')->nullable();
            $table->text('comment')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'approval_id', 'user_id'], 'automation_votes_once');
            $table->index(['tenant_id', 'user_id', 'decided_at'], 'automation_votes_open');
            $table->foreign(['tenant_id', 'approval_id'], 'automation_votes_approval')->references(['tenant_id', 'id'])->on('automation_approvals')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'automation_votes_user')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_approval_votes');
        Schema::dropIfExists('automation_approvals');
        Schema::dropIfExists('automation_connections');
    }
};
