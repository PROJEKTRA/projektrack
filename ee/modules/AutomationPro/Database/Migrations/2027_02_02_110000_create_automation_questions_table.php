<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-2000: what a contact of a customer was asked in a step of an approval, and what they said. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_questions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('approval_id');
            $table->unsignedSmallInteger('attempt');
            $table->unsignedSmallInteger('position');
            // Without foreign keys: the answer stays as proof when the contact is gone.
            $table->foreignUlid('company_id');
            $table->foreignUlid('contact_id');
            $table->string('contact_name', 255);
            $table->string('recipient', 254);
            $table->string('locale', 12);
            // Encrypted, exactly as shown; the hash is over the same text.
            $table->longText('shown');
            $table->char('shown_hash', 64);
            $table->string('mail_status', 16);
            $table->boolean('approved')->nullable();
            $table->string('name', 191)->nullable();
            // Encrypted.
            $table->text('comment')->nullable();
            $table->string('via', 10)->nullable();
            $table->foreignUlid('shared_link_id')->nullable();
            $table->string('ip_prefix', 45)->nullable();
            $table->string('browser', 20)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'approval_id', 'attempt', 'position', 'contact_id'], 'automation_questions_once');
            $table->index(['tenant_id', 'contact_id', 'decided_at'], 'automation_questions_contact');
            $table->index(['tenant_id', 'company_id'], 'automation_questions_company');
            $table->foreign(['tenant_id', 'approval_id'], 'automation_questions_approval')->references(['tenant_id', 'id'])->on('automation_approvals')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_questions');
    }
};
