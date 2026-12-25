<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Projects\Domain\ProjectTemplate;

/** What the gallery shows of a template, beside its whole content (BL-173). */
return new class extends Migration
{
    public function up(): void
    {
        // An update that broke off goes on where it stood.
        if (! Schema::hasColumn('project_templates', 'outline')) {
            Schema::table('project_templates', fn (Blueprint $table) => $table->json('outline')->nullable());
        }
        foreach (DB::table('project_templates')->orderBy('id')->pluck('id') as $id) {
            $payload = DB::table('project_templates')->where('id', $id)->value('payload');
            $payload = is_string($payload) ? json_decode($payload, true) : null;
            DB::table('project_templates')->where('id', $id)->update(['outline' => json_encode(ProjectTemplate::outlineOf(is_array($payload) ? $payload : []), JSON_THROW_ON_ERROR)]);
        }
    }

    public function down(): void
    {
        Schema::table('project_templates', fn (Blueprint $table) => $table->dropColumn('outline'));
    }
};
