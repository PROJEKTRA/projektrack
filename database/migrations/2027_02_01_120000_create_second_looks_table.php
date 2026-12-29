<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1890, S-1891: the yes of a second person before a quote or an invoice goes out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('second_looks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // The table and the id of the document, and what is to happen with it.
            $table->string('record_type', 64);
            $table->ulid('record_id');
            $table->string('action', 16);
            // What was looked at: anything else is not covered by the yes.
            $table->char('mark', 64);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->text('details')->nullable();
            $table->string('status', 16);
            // Null when nobody asked: a repeated invoice does.
            $table->foreignUlid('asked_by')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('decided_at')->nullable();
            // One yes is for one document.
            $table->dateTime('used_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'record_type', 'record_id', 'action']);
            $table->index(['tenant_id', 'status']);
            $table->foreign(['tenant_id', 'asked_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('second_looks');
    }
};
