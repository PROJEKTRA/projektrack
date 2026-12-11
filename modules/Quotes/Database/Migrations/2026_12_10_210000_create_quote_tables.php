<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-0995 to S-0997: quotes with versions. What was sent is sealed and never
 * changes; costs stay in the lines and are in no document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('number', 40);
            $table->string('title', 191);
            $table->foreignUlid('company_id');
            $table->foreignUlid('project_id')->nullable();
            $table->char('currency', 3);
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->restrictOnDelete();
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('quote_versions', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('quote_id');
            $table->unsignedSmallInteger('version');
            $table->string('status', 16);
            $table->date('valid_until');
            $table->unsignedInteger('discount_ppm')->default(0);
            $table->text('intro')->nullable();
            $table->text('closing')->nullable();
            // After the discount, without optional lines that were not chosen.
            $table->bigInteger('net_minor')->default(0);
            $table->longText('snapshot')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->foreignUlid('sent_by')->nullable();
            $table->date('decided_on')->nullable();
            $table->foreignUlid('decided_by')->nullable();
            $table->string('decided_name', 191)->nullable();
            $table->string('decision_note', 500)->nullable();
            // The shared link it was decided through; empty when a user entered it.
            $table->foreignUlid('decided_link_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'quote_id', 'version']);
            $table->index(['tenant_id', 'status', 'valid_until']);
            $table->foreign(['tenant_id', 'quote_id'])->references(['tenant_id', 'id'])->on('quotes')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'sent_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('quote_lines', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('quote_version_id');
            $table->unsignedSmallInteger('position');
            $table->string('kind', 16);
            // A job role of the rates module, without a foreign key into its tables.
            $table->foreignUlid('job_role_id')->nullable();
            $table->string('description', 500);
            $table->decimal('quantity', 14, 4);
            $table->string('unit', 16);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->unsignedInteger('discount_ppm')->default(0);
            $table->string('rate_class', 16);
            $table->string('choice', 16);
            $table->boolean('chosen')->default(false);
            $table->bigInteger('net_minor');
            $table->bigInteger('cost_minor')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'quote_version_id', 'position']);
            $table->foreign(['tenant_id', 'quote_version_id'])->references(['tenant_id', 'id'])->on('quote_versions')->cascadeOnDelete();
        });

        Schema::create('quote_deliveries', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('quote_version_id');
            $table->string('recipient', 254);
            // The link in this mail, so a decision shows whom it was sent to.
            $table->foreignUlid('shared_link_id')->nullable();
            $table->string('status', 16);
            $table->foreignUlid('sent_by');
            $table->timestamps();

            $table->foreign(['tenant_id', 'quote_version_id'])->references(['tenant_id', 'id'])->on('quote_versions')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'sent_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['quote_deliveries', 'quote_lines', 'quote_versions', 'quotes'] as $table) {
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
