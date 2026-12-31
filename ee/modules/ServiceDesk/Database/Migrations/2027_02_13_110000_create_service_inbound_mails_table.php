<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1901, S-1977, S-1999: mails that came in, and what of a mail stands in a request. */
return new class extends Migration
{
    public function up(): void
    {
        // What became of each mail, kept for 90 days. Words and files are here only while the mail waits for a person.
        Schema::create('service_inbound_mails', function (Blueprint $table): void {
            $this->owned($table);
            // Without a foreign key: a mail that waits stays when its mailbox is removed.
            $table->ulid('mailbox_id');
            $table->unsignedBigInteger('uid');
            // The same mail read again is known by it, also after its words are gone.
            $table->char('mail_key', 64)->nullable();
            $table->string('status', 16);
            $table->string('reason', 24)->nullable();
            $table->string('kind', 16)->default('person');
            // The address the mail claims to be from, readable: blocks, limits and the data of a person need it.
            $table->string('email', 191)->nullable();
            // Encrypted, all four.
            $table->text('sender')->nullable();
            $table->text('subject')->nullable();
            $table->longText('body')->nullable();
            $table->longText('held_back')->nullable();
            $table->string('sender_check', 100)->nullable();
            $table->string('mail_id', 255)->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->foreignUlid('service_request_id')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->dateTime('arrived_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'mail_key']);
            $table->index(['tenant_id', 'status', 'arrived_at']);
            $table->index(['tenant_id', 'email', 'created_at']);
            $table->index(['tenant_id', 'service_request_id', 'created_at'], 'service_inbound_mails_request_index');
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('service_inbound_files', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('service_inbound_mail_id');
            $table->foreignUlid('file_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'service_inbound_mail_id', 'file_id'], 'service_inbound_files_unique');
            $table->foreign(['tenant_id', 'service_inbound_mail_id'], 'service_inbound_files_mail_foreign')->references(['tenant_id', 'id'])->on('service_inbound_mails')->cascadeOnDelete();
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });

        // Whose mails go to spam: an address, or all unknown senders of a domain (S-1977).
        Schema::create('service_blocked_senders', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('email', 191)->nullable();
            $table->string('domain', 191)->nullable();
            $table->foreignUlid('blocked_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'email']);
            $table->unique(['tenant_id', 'domain']);
            $table->foreign(['tenant_id', 'blocked_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::table('service_requests', function (Blueprint $table): void {
            // The address of who wrote by mail, or for whom staff wrote: the data of the person is found by it.
            $table->string('requester_email', 191)->nullable();
            $table->ulid('mailbox_id')->nullable();
            $table->index(['tenant_id', 'requester_email']);
        });

        Schema::table('service_messages', function (Blueprint $table): void {
            $table->string('author_email', 191)->nullable();
            $table->boolean('by_mail')->default(false);
            // Earlier mails quoted below the words, and what is beyond the length of a message: folded, not lost.
            $table->longText('quoted')->nullable();
            // Files that did not come through, with the reason. Encrypted: names can be personal.
            $table->text('held_back')->nullable();
            // The id of the mail, for the thread in the program of the customer.
            $table->string('mail_id', 255)->nullable();
            $table->index(['tenant_id', 'author_email']);
        });
    }

    public function down(): void
    {
        Schema::table('service_messages', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'author_email']);
            $table->dropColumn(['author_email', 'by_mail', 'quoted', 'held_back', 'mail_id']);
        });
        Schema::table('service_requests', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'requester_email']);
            $table->dropColumn(['requester_email', 'mailbox_id']);
        });
        Schema::dropIfExists('service_blocked_senders');
        Schema::dropIfExists('service_inbound_files');
        Schema::dropIfExists('service_inbound_mails');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
