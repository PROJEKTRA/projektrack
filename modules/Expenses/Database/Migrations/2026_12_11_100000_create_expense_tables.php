<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0999: agreed rates for mileage and per diems, and what people spent on a
 * project. Amounts in minor units, quantities as decimals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_rates', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('type', 32);
            $table->string('name', 120);
            $table->decimal('rate', 19, 4);
            $table->char('currency', 3);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'type', 'valid_from']);
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('user_id');
            $table->foreignUlid('project_id');
            $table->string('type', 32);
            $table->date('spent_on');
            $table->string('description', 191);
            // Kilometers or days at a rate; empty where a receipt says the amount.
            $table->decimal('quantity', 10, 2)->nullable();
            $table->foreignUlid('rate_id')->nullable();
            $table->decimal('unit_rate', 19, 4)->nullable();
            $table->bigInteger('amount_minor');
            // Value added tax on the receipt that the company gets back; not billed again.
            $table->bigInteger('tax_minor');
            $table->char('currency', 3);
            $table->boolean('rebillable');
            $table->foreignUlid('receipt_id')->nullable();
            $table->string('status', 16);
            $table->dateTime('submitted_at')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            // The first approval; from then on the expense and its receipts are kept.
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'spent_on']);
            $table->index(['tenant_id', 'project_id', 'status']);
            $table->index(['tenant_id', 'status']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->restrictOnDelete();
            $table->foreign(['tenant_id', 'rate_id'])->references(['tenant_id', 'id'])->on('expense_rates')->restrictOnDelete();
            $table->foreign('receipt_id')->references('id')->on('files')->restrictOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_rates');
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
