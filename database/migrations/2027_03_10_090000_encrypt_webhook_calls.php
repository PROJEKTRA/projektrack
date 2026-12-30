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
 * Kept calls of webhooks can carry what was written to a customer (S-1991).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Encrypted text is longer than the text.
        Schema::table('webhook_calls', fn (Blueprint $table) => $table->longText('body')->change());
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
        Schema::table('webhook_calls', fn (Blueprint $table) => $table->text('body')->change());
    }

    /** @param Closure(string): string $change */
    private function each(Closure $change): void
    {
        foreach (DB::table('webhook_calls')->select(['id', 'body'])->lazyById(200) as $row) {
            if (is_string($row->body)) {
                DB::table('webhook_calls')->where('id', $row->id)->update(['body' => $change($row->body)]);
            }
        }
    }
};
