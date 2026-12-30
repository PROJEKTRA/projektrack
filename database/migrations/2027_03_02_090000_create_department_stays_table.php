<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/* S-2036: since when a person is in which department, so that past months keep the people they had. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('department_stays', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // Without a foreign key, as users.department_id: one that was deleted stays here for the months before.
            $table->ulid('department_id')->nullable();
            $table->date('valid_from');
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id', 'valid_from']);
        });
        // Nobody wrote down since when; so it is as if it had always been as today.
        DB::table('users')->whereNotNull('department_id')->select(['id', 'tenant_id', 'department_id'])->chunkById(500, function (Collection $people): void {
            DB::table('department_stays')->insert(array_values($people->map(fn (object $person): array => [
                'id' => strtolower((string) Str::ulid()), 'tenant_id' => $person->tenant_id ?? null, 'user_id' => $person->id ?? null, 'department_id' => $person->department_id ?? null,
                'valid_from' => '1970-01-01', 'created_at' => now(), 'updated_at' => now(),
            ])->all()));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('department_stays');
    }
};
