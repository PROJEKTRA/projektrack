<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Many receivers put a key into the address rules send to (AUT-8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_connections', fn (Blueprint $table) => $table->text('url')->nullable()->change());
        $this->each(Crypt::encryptString(...));
    }

    public function down(): void
    {
        $this->each(Crypt::decryptString(...));
        Schema::table('automation_connections', fn (Blueprint $table) => $table->string('url', 500)->nullable()->change());
    }

    /** @param Closure(string): string $change */
    private function each(Closure $change): void
    {
        foreach (DB::table('automation_connections')->whereNotNull('url')->select(['id', 'url'])->lazyById(200) as $row) {
            if (is_string($row->url)) {
                DB::table('automation_connections')->where('id', $row->id)->update(['url' => $change($row->url)]);
            }
        }
    }
};
