<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-INV-17: levels of reminders, the reminders as they were issued, their
 * mails, and invoices nobody should be reminded of for now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dunning_levels', function (Blueprint $table): void {
            $this->owned($table);
            $table->unsignedTinyInteger('level_no');
            $table->unsignedSmallInteger('days_after_due');
            $table->unsignedSmallInteger('pay_within_days');
            // In the base currency of the company.
            $table->bigInteger('fee_minor');
            // Per year, in millionths: 92700 is 9.27 %.
            $table->unsignedInteger('interest_ppm');
            // The law allows less against private customers.
            $table->unsignedInteger('private_interest_ppm');
            // Own title and text by language; left out ones come with the application.
            $table->json('texts');
            $table->timestamps();

            $table->unique(['tenant_id', 'level_no']);
        });

        Schema::create('dunning_notices', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('invoice_id');
            $table->foreignUlid('company_id');
            $table->string('invoice_number', 64);
            $table->unsignedTinyInteger('level_no');
            $table->unsignedSmallInteger('days_after_due');
            $table->date('issued_on');
            $table->date('pay_until');
            $table->char('currency', 3);
            $table->bigInteger('open_minor');
            $table->bigInteger('fee_minor');
            $table->bigInteger('interest_minor');
            $table->bigInteger('total_minor');
            $table->longText('snapshot');
            $table->char('content_hash', 64);
            $table->foreignUlid('issued_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'invoice_id', 'level_no']);
            $table->index(['tenant_id', 'issued_on']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->restrictOnDelete();
            $table->foreign(['tenant_id', 'issued_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('dunning_deliveries', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('dunning_notice_id');
            $table->string('recipient', 191);
            $table->string('status', 16);
            $table->foreignUlid('sent_by');
            $table->timestamps();

            $table->foreign(['tenant_id', 'dunning_notice_id'])->references(['tenant_id', 'id'])->on('dunning_notices')->restrictOnDelete();
            $table->foreign(['tenant_id', 'sent_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('dunning_holds', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('invoice_id');
            // Encrypted.
            $table->text('reason');
            $table->date('until')->nullable();
            $table->foreignUlid('held_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'invoice_id']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['tenant_id', 'held_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['dunning_holds', 'dunning_deliveries', 'dunning_notices', 'dunning_levels'] as $table) {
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
