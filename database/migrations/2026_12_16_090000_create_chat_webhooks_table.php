<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The incoming webhook address of the chat tool of a company (BL-064): one per
 * company, kept encrypted because the address itself is the key to the room.
 * Only the host is kept in the open, for the screen and the audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_webhooks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->string('host', 255);
            $table->timestamps();

            $table->unique('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_webhooks');
    }
};
