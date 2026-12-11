<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-INV-14: e-invoices of suppliers as received, and the projects they are
 * costs of.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incoming_invoices', function (Blueprint $table): void {
            $this->owned($table);
            // The file as received, never changed.
            $table->foreignUlid('file_id');
            $table->char('original_sha256', 64);
            $table->string('syntax', 8);
            $table->string('kind', 16);
            $table->string('number', 100);
            $table->string('supplier_name', 191);
            // VAT ID, else the name: two invoices with the same number are only suspicious from the same supplier.
            $table->string('supplier_key', 191);
            $table->foreignUlid('supplier_company_id')->nullable();
            $table->date('issue_date');
            $table->date('due_date')->nullable();
            $table->char('currency', 3);
            // A credit note is negative.
            $table->bigInteger('net_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('gross_minor');
            // What the invoice costs the company: net, or gross when it deducts no input tax.
            $table->bigInteger('cost_minor');
            $table->longText('content');
            $table->char('content_hash', 64);
            $table->json('problems');
            $table->string('status', 16);
            // Encrypted.
            $table->text('reason')->nullable();
            $table->foreignUlid('received_by');
            // Encrypted; only for an invoice that came by mail.
            $table->text('sender')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'original_sha256']);
            $table->index(['tenant_id', 'supplier_key', 'number']);
            $table->index(['tenant_id', 'status', 'issue_date']);
            $table->foreign(['tenant_id', 'supplier_company_id'])->references(['tenant_id', 'id'])->on('companies')->restrictOnDelete();
            $table->foreign(['tenant_id', 'received_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('incoming_invoice_allocations', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('incoming_invoice_id');
            $table->foreignUlid('project_id');
            $table->foreignUlid('work_package_id');
            $table->string('cost_category', 32);
            // In the currency of the invoice, and in that of the project at the rate of the day of the invoice.
            $table->bigInteger('amount_minor');
            $table->bigInteger('project_amount_minor');
            $table->char('project_currency', 3);
            $table->timestamps();

            $table->index(['tenant_id', 'project_id']);
            $table->foreign(['tenant_id', 'incoming_invoice_id'], 'incoming_allocations_invoice_foreign')->references(['tenant_id', 'id'])->on('incoming_invoices')->restrictOnDelete();
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_package_id'], 'incoming_allocations_package_foreign')->references(['tenant_id', 'id'])->on('work_packages')->restrictOnDelete();
        });

        // Where suppliers mail their invoices to, one per company.
        Schema::create('incoming_mailboxes', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('host', 191);
            $table->string('username', 191);
            // Encrypted.
            $table->text('password');
            $table->unsignedBigInteger('uid_validity');
            $table->unsignedBigInteger('last_uid');
            $table->timestamp('checked_at')->nullable();
            $table->string('error', 32)->nullable();
            $table->foreignUlid('set_up_by');
            $table->timestamps();

            $table->unique('tenant_id');
            $table->foreign(['tenant_id', 'set_up_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('incoming_mails', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('mailbox_id');
            $table->unsignedBigInteger('uid');
            // Encrypted.
            $table->text('sender');
            $table->text('subject');
            $table->json('results')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
            $table->foreign(['tenant_id', 'mailbox_id'])->references(['tenant_id', 'id'])->on('incoming_mailboxes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['incoming_mails', 'incoming_mailboxes', 'incoming_invoice_allocations', 'incoming_invoices'] as $table) {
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
