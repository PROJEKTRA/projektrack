<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S-1976: mailboxes whose mails become requests. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_mailboxes', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 80);
            $table->string('host', 191);
            $table->string('username', 191);
            // Encrypted.
            $table->text('password');
            // Where customers write to, and where their answers go.
            $table->string('address', 191);
            // The kind of request its mails become.
            $table->foreignUlid('request_type_id')->nullable();
            $table->unsignedBigInteger('uid_validity');
            $table->unsignedBigInteger('last_uid');
            // Older mails are nobody's request, also when the server numbers them anew.
            $table->dateTime('reads_from');
            $table->dateTime('checked_at')->nullable();
            $table->string('error', 32)->nullable();
            $table->dateTime('failing_since')->nullable();
            // When those who may change it were told that it fails.
            $table->dateTime('told_at')->nullable();
            // The test in both directions: what the mail holds is kept as a hash.
            $table->char('test_hash', 64)->nullable();
            $table->dateTime('test_sent_at')->nullable();
            $table->dateTime('tested_at')->nullable();
            $table->foreignUlid('set_up_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'host', 'username']);
            $table->foreign(['tenant_id', 'request_type_id'])->references(['tenant_id', 'id'])->on('request_types')->restrictOnDelete();
            $table->foreign(['tenant_id', 'set_up_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_mailboxes');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
