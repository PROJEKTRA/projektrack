<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1743: the one person of a company who may reset its data. Written by a console command only; no role
 * and no page can give it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_reset_grants', function (Blueprint $table): void {
            $table->foreignUlid('tenant_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            // Of the password, address and second factor: a change of any of them ends the right.
            $table->char('fingerprint', 64);
            $table->timestamp('granted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_reset_grants');
    }
};
