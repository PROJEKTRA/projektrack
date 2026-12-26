<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * S-1848: by how much time was changed after its day was over. Without the person: "cell" only tells changes
 * of the same person, day, work package and job from others, so what was put back is no change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('time_entry_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            // Null in the one row of a company that says since when changes are noted.
            $table->foreignUlid('project_id')->nullable();
            $table->string('cell', 64);
            $table->date('work_date');
            $table->integer('minutes');
            $table->dateTime('entered_at');
            $table->dateTime('changed_at');

            $table->index(['tenant_id', 'project_id', 'changed_at']);
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });

        // Time from before this update may have been changed without a note.
        $now = now()->utc()->toDateTimeString();
        foreach (DB::table('time_entries')->distinct()->pluck('tenant_id') as $tenant) {
            DB::table('time_entry_changes')->insert(['id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'project_id' => null, 'cell' => '', 'work_date' => substr($now, 0, 10), 'minutes' => 0, 'entered_at' => $now, 'changed_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('time_entry_changes');
    }
};
