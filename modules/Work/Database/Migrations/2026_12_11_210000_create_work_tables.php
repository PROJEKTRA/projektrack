<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-TASK-01 to PRD-TASK-05: tasks with their types, history, comments,
 * links, labels, watchers and files; boards and sprints of a project.
 */
return new class extends Migration
{
    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }

    private function to(Blueprint $table, string $column, string $on, string $delete = 'restrict'): void
    {
        $table->foreign(['tenant_id', $column], "{$table->getTable()}_{$column}_foreign")->references(['tenant_id', 'id'])->on($on)->onDelete($delete);
    }

    public function up(): void
    {
        // The short name of a project in the numbers of its tasks, and the next number.
        Schema::create('work_projects', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('project_id');
            $table->string('key', 10);
            $table->unsignedInteger('next_no')->default(1);
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id']);
            $table->unique(['tenant_id', 'key']);
            $this->to($table, 'project_id', 'projects', 'cascade');
        });

        Schema::create('issue_types', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 60);
            // Set for a shipped one, so it is made only once.
            $table->string('standard', 16)->nullable();
            // 1 holds others (epic), 0 is work, -1 is a part of it.
            $table->smallInteger('level');
            $table->foreignUlid('workflow_id');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'standard']);
            $this->to($table, 'workflow_id', 'workflow_definitions');
        });

        // Only where a project does something else than the rest of the company.
        Schema::create('issue_type_projects', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('issue_type_id');
            $table->foreignUlid('project_id');
            $table->foreignUlid('workflow_id')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id', 'issue_type_id']);
            $this->to($table, 'issue_type_id', 'issue_types', 'cascade');
            $this->to($table, 'project_id', 'projects', 'cascade');
            $this->to($table, 'workflow_id', 'workflow_definitions');
        });

        Schema::create('sprints', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('project_id');
            $table->string('name', 120);
            $table->text('goal')->nullable();
            $table->string('state', 16);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            // What was planned when it started, and what came out of it.
            $table->json('plan')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'state']);
            $this->to($table, 'project_id', 'projects', 'cascade');
        });

        Schema::create('issues', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('project_id');
            $table->unsignedInteger('no');
            $table->foreignUlid('issue_type_id');
            $table->foreignUlid('parent_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignUlid('workflow_id');
            $table->string('status', 40);
            // Of the status, for lists that mix workflows.
            $table->string('status_category', 16);
            $table->string('priority', 16);
            $table->foreignUlid('assignee_id')->nullable();
            $table->foreignUlid('reporter_id');
            $table->foreignUlid('work_package_id')->nullable();
            $table->foreignUlid('sprint_id')->nullable();
            $table->decimal('points', 6, 1)->nullable();
            $table->unsignedInteger('estimate_minutes')->nullable();
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            // Order in the project; digits and small letters only, so every database sorts it alike.
            $table->string('rank', 80);
            $table->dateTime('resolved_at')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'project_id', 'no']);
            $table->index(['tenant_id', 'project_id', 'status_category', 'rank']);
            $table->index(['tenant_id', 'assignee_id', 'status_category']);
            $table->index(['tenant_id', 'sprint_id']);
            $table->index(['tenant_id', 'workflow_id', 'status']);
            $table->index(['tenant_id', 'parent_id']);
            $this->to($table, 'project_id', 'projects');
            $this->to($table, 'issue_type_id', 'issue_types');
            $this->to($table, 'workflow_id', 'workflow_definitions');
            $this->to($table, 'assignee_id', 'users');
            $this->to($table, 'reporter_id', 'users');
            $this->to($table, 'work_package_id', 'work_packages');
            $this->to($table, 'sprint_id', 'sprints');
        });
        Schema::table('issues', fn (Blueprint $table) => $this->to($table, 'parent_id', 'issues'));

        // Every change of a field, never changed itself. Ids stay ids: names are looked up when somebody reads.
        Schema::create('issue_events', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('issue_id');
            $table->foreignUlid('actor_id')->nullable();
            $table->string('field', 40);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->dateTime('occurred_at');

            $table->index(['tenant_id', 'issue_id', 'occurred_at']);
            $this->to($table, 'issue_id', 'issues', 'cascade');
            $this->to($table, 'actor_id', 'users');
        });

        Schema::create('issue_comments', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('issue_id');
            $table->foreignUlid('author_id');
            $table->text('body');
            $table->dateTime('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'issue_id']);
            $this->to($table, 'issue_id', 'issues', 'cascade');
            $this->to($table, 'author_id', 'users');
        });

        Schema::create('issue_links', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('kind', 16);
            $table->foreignUlid('source_id');
            $table->foreignUlid('target_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'source_id', 'target_id', 'kind']);
            $table->index(['tenant_id', 'target_id']);
            $this->to($table, 'source_id', 'issues', 'cascade');
            $this->to($table, 'target_id', 'issues', 'cascade');
        });

        Schema::create('issue_watchers', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('issue_id');
            $table->foreignUlid('user_id');
            // False: the person does not want to hear of it, whatever they do with it.
            $table->boolean('watching')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'issue_id', 'user_id']);
            $this->to($table, 'issue_id', 'issues', 'cascade');
            $this->to($table, 'user_id', 'users', 'cascade');
        });

        Schema::create('issue_labels', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('issue_id');
            $table->string('name', 40);
            $table->timestamps();

            $table->unique(['tenant_id', 'issue_id', 'name']);
            $table->index(['tenant_id', 'name']);
            $this->to($table, 'issue_id', 'issues', 'cascade');
        });

        Schema::create('issue_files', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('issue_id');
            $table->foreignUlid('file_id');
            $table->timestamps();

            $table->index(['tenant_id', 'issue_id']);
            $this->to($table, 'issue_id', 'issues', 'cascade');
        });

        Schema::create('boards', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('project_id');
            $table->string('kind', 16);
            // Null: one column for each status of the workflows in the project.
            $table->json('columns')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'project_id']);
            $this->to($table, 'project_id', 'projects', 'cascade');
        });
    }

    public function down(): void
    {
        foreach (['boards', 'issue_files', 'issue_labels', 'issue_watchers', 'issue_links', 'issue_comments', 'issue_events', 'issues', 'sprints', 'issue_type_projects', 'issue_types', 'work_projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
