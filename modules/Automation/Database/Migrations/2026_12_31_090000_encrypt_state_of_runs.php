<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a run that waits knows, names and texts among it, is not readable in the database (AUT-11).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_runs', fn (Blueprint $table) => $table->longText('state')->nullable()->change());
        $this->each(function (string $value): string {
            // Encrypted already by a run of this update that broke off.
            try {
                Crypt::decryptString($value);

                return $value;
            } catch (DecryptException) {
                return Crypt::encryptString($value);
            }
        });
    }

    public function down(): void
    {
        $this->each(Crypt::decryptString(...));
        // The column stays text: not every database turns text into JSON by itself.
    }

    /** @param Closure(string): string $change */
    private function each(Closure $change): void
    {
        foreach (DB::table('automation_runs')->whereNotNull('state')->select(['id', 'state'])->lazyById(200) as $row) {
            if (is_string($row->state)) {
                DB::table('automation_runs')->where('id', $row->id)->update(['state' => $change($row->state)]);
            }
        }
    }
};
