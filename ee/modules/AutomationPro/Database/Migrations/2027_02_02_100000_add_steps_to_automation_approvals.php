<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * S-1909: an approval in up to five steps, each asked when it is its turn. "everybody" and "due_at" are those of the
 * step that waits now; an approval from before has one step and no plan. S-2001: who answered for somebody else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_approvals', function (Blueprint $table): void {
            // It begins anew when what would be sent has changed.
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('position')->default(1);
            // Encrypted: people, and texts for customers.
            $table->longText('plan')->nullable();
            $table->char('sends_hash', 64)->nullable();
            $table->string('item_type', 40)->nullable();
            $table->string('item_id', 40)->nullable();
            // Who set the rule off: nobody approves their own request.
            $table->foreignUlid('started_by')->nullable();
            // Who wrote the rule, also where it runs as a service account.
            $table->foreignUlid('written_by')->nullable();
            // Why it stopped without an answer.
            $table->string('why', 40)->nullable();

            $table->index(['tenant_id', 'item_type', 'item_id'], 'automation_approvals_item');
        });
        Schema::table('automation_approval_votes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('position')->default(1);
            // Of the text the person was shown.
            $table->char('shown_hash', 64)->nullable();
            // The deputy who answered; null for the person themselves.
            $table->foreignUlid('decided_by')->nullable();

            // Before the old one goes: MySQL needs an index for the foreign key at any time.
            $table->unique(['tenant_id', 'approval_id', 'attempt', 'position', 'user_id'], 'automation_votes_turn');
            $table->index(['tenant_id', 'decided_by'], 'automation_votes_deputy');
        });
        Schema::table('automation_approval_votes', function (Blueprint $table): void {
            $table->dropUnique('automation_votes_once');
            $table->foreign(['tenant_id', 'decided_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Before this there was one round: votes of later steps have no place there.
        DB::table('automation_approval_votes')->where(fn (Builder $q) => $q->where('attempt', '>', 1)->orWhere('position', '>', 1))->delete();
        Schema::table('automation_approval_votes', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'approval_id', 'user_id'], 'automation_votes_once');
        });
        Schema::table('automation_approval_votes', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'decided_by']);
        });
        Schema::table('automation_approval_votes', function (Blueprint $table): void {
            $table->dropIndex('automation_votes_deputy');
            $table->dropUnique('automation_votes_turn');
            $table->dropColumn(['attempt', 'position', 'shown_hash', 'decided_by']);
        });
        Schema::table('automation_approvals', function (Blueprint $table): void {
            $table->dropIndex('automation_approvals_item');
            $table->dropColumn(['attempt', 'position', 'plan', 'sends_hash', 'item_type', 'item_id', 'started_by', 'written_by', 'why']);
        });
    }
};
