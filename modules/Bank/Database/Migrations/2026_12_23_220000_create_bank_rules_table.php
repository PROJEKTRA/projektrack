<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1728: "this account is always this customer", remembered when a person asks. The account of the payer is
 * kept as a keyed hash only, the customer by id only. A rule narrows a proposal; it never books anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('iban_hash', 64);
            $table->ulid('company_id');
            // The match it was learned from: taking that one back forgets the rule.
            $table->foreignUlid('match_id');
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'iban_hash']);
            $table->index(['tenant_id', 'match_id']);
            $table->foreign(['tenant_id', 'match_id'])->references(['tenant_id', 'id'])->on('bank_matches')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_rules');
    }
};
