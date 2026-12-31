<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requests of customers and their portal (E16, ADR-0012). Ids of tasks, contacts, projects and types of tasks
 * belong to other modules and are kept without a foreign key: what they name can go, the request stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row for each company: what customers see of it, and the next number of a request.
        Schema::create('service_desk_settings', function (Blueprint $table): void {
            $this->owned($table);
            $table->unsignedInteger('next_number');
            $table->string('staff_names', 8);
            // Text by language.
            $table->json('welcome')->nullable();
            $table->timestamps();
            $table->unique('tenant_id');
        });

        // An account of the portal and one of its customers.
        Schema::create('portal_accounts', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('user_id');
            $table->foreignUlid('company_id');
            $table->ulid('contact_id');
            $table->boolean('sees_all')->default(false);
            $table->foreignUlid('invited_by')->nullable();
            $table->dateTime('invited_at');
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id', 'company_id']);
            $table->index(['tenant_id', 'contact_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->cascadeOnDelete();
        });

        Schema::create('request_types', function (Blueprint $table): void {
            $this->owned($table);
            // Texts by language.
            $table->json('name');
            $table->json('description')->nullable();
            $table->string('icon', 40);
            $table->ulid('issue_type_id')->nullable();
            $table->string('priority', 16);
            $table->json('questions');
            // Colleagues of the requester never see these.
            $table->boolean('only_requester')->default(false);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order');
            $table->timestamps();
        });

        // Where the tasks of a customer go; with a type only those of this type.
        Schema::create('service_places', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('company_id');
            // Empty for all types: a unique index does not compare nulls.
            $table->string('request_type_id', 26)->default('');
            $table->ulid('project_id');
            $table->ulid('work_package_id')->nullable();
            // When the project lead was told that it takes no more requests.
            $table->dateTime('told_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'company_id', 'request_type_id']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->cascadeOnDelete();
        });

        // The public name of a status, where it is not the usual one of its category.
        Schema::create('service_public_statuses', function (Blueprint $table): void {
            $this->owned($table);
            $table->ulid('workflow_id');
            $table->string('status', 64);
            $table->string('public_status', 16);
            $table->timestamps();
            $table->unique(['tenant_id', 'workflow_id', 'status']);
        });

        Schema::create('service_requests', function (Blueprint $table): void {
            $this->owned($table);
            $table->unsignedInteger('number');
            $table->foreignUlid('company_id');
            // Whom it is about: who wrote it, or who took it over.
            $table->ulid('contact_id')->nullable();
            $table->foreignUlid('requester_id')->nullable();
            // Only of somebody without an account; else the name of the account is read.
            $table->string('requester_name', 191)->nullable();
            $table->foreignUlid('request_type_id')->nullable();
            $table->boolean('only_requester')->default(false);
            $table->string('subject', 200);
            // Questions as they were asked then, with their answers.
            $table->json('answers')->nullable();
            $table->string('channel', 16);
            $table->string('public_status', 16);
            $table->ulid('issue_id')->nullable();
            // Of its task, which never changes its project: it says who sees the request.
            $table->ulid('project_id')->nullable();
            // Its task was deleted: it has to be placed again.
            $table->boolean('task_gone')->default(false);
            $table->foreignUlid('entered_by')->nullable();
            $table->dateTime('arrived_at');
            $table->dateTime('solved_at')->nullable();
            // Made by the form: the same form sent twice is one request.
            $table->string('sent_key', 40)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'sent_key']);
            $table->index(['tenant_id', 'company_id', 'arrived_at']);
            $table->index(['tenant_id', 'issue_id']);
            $table->index(['tenant_id', 'project_id', 'arrived_at']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->restrictOnDelete();
            $table->foreign(['tenant_id', 'requester_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'request_type_id'])->references(['tenant_id', 'id'])->on('request_types')->restrictOnDelete();
            $table->foreign(['tenant_id', 'entered_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        // What customer and company write to each other. Nothing internal is ever here.
        Schema::create('service_messages', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('service_request_id');
            $table->string('side', 8);
            $table->foreignUlid('author_id')->nullable();
            // Only of somebody without an account; else the name of the account is read.
            $table->string('author_name', 191)->nullable();
            $table->text('body')->nullable();
            $table->dateTime('removed_at')->nullable();
            $table->foreignUlid('removed_by')->nullable();
            $table->string('sent_key', 40)->nullable();
            $table->dateTime('written_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'sent_key']);
            $table->index(['tenant_id', 'service_request_id', 'written_at']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'author_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'removed_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('service_message_files', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('service_message_id');
            $table->foreignUlid('file_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'service_message_id', 'file_id'], 'service_message_files_unique');
            $table->foreign(['tenant_id', 'service_message_id'])->references(['tenant_id', 'id'])->on('service_messages')->cascadeOnDelete();
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });

        // The history for staff (S-1993): only ever added to.
        Schema::create('service_events', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('service_request_id');
            $table->string('kind', 24);
            $table->foreignUlid('actor_id')->nullable();
            $table->json('data')->nullable();
            $table->dateTime('happened_at');

            $table->index(['tenant_id', 'service_request_id', 'happened_at']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        // Mails to contacts; the link at the end of each is made from its id.
        Schema::create('service_mails', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('service_request_id');
            $table->foreignUlid('service_message_id')->nullable();
            $table->string('kind', 16);
            $table->string('recipient', 191);
            $table->string('locale', 35);
            $table->string('status', 16);
            $table->timestamps();

            $table->index(['tenant_id', 'service_request_id']);
            $table->foreign(['tenant_id', 'service_request_id'])->references(['tenant_id', 'id'])->on('service_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'service_message_id'])->references(['tenant_id', 'id'])->on('service_messages')->cascadeOnDelete();
        });

        // Which mails an address does not want: of one request, of one kind, or none at all.
        Schema::create('service_mail_stops', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('recipient', 191);
            $table->string('service_request_id', 26)->default('');
            $table->string('kind', 16)->default('');
            $table->timestamps();
            $table->unique(['tenant_id', 'recipient', 'service_request_id', 'kind'], 'service_mail_stops_unique');
        });
    }

    public function down(): void
    {
        foreach (['service_mail_stops', 'service_mails', 'service_events', 'service_message_files', 'service_messages', 'service_requests', 'service_public_statuses', 'service_places', 'request_types', 'portal_accounts', 'service_desk_settings'] as $table) {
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
