<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Own fields on work packages and contracts (S-1811, S-1812): a field says what it belongs to, and a
 * value stands at exactly one project, work package or contract.
 */
return new class extends Migration
{
    private const array PARTS = ['work_package_id' => 'work_packages', 'contract_id' => 'contracts'];

    public function up(): void
    {
        Schema::table('project_fields', fn (Blueprint $table) => $table->string('object', 16)->default('project'));
        Schema::table('project_field_values', function (Blueprint $table): void {
            $table->foreignUlid('project_id')->nullable()->change();
            foreach (self::PARTS as $column => $on) {
                $table->foreignUlid($column)->nullable();
                $table->unique(['tenant_id', $column, 'project_field_id'], "project_field_values_{$on}");
                $table->foreign(['tenant_id', $column], "project_field_values_{$on}_foreign")->references(['tenant_id', 'id'])->on($on)->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        DB::table('project_field_values')->whereNull('project_id')->delete();
        DB::table('project_fields')->where('object', '!=', 'project')->delete();
        Schema::table('project_field_values', function (Blueprint $table): void {
            foreach (self::PARTS as $column => $on) {
                $table->dropForeign("project_field_values_{$on}_foreign");
                $table->dropUnique("project_field_values_{$on}");
                $table->dropColumn($column);
            }
        });
        Schema::table('project_field_values', fn (Blueprint $table) => $table->foreignUlid('project_id')->nullable(false)->change());
        Schema::table('project_fields', fn (Blueprint $table) => $table->dropColumn('object'));
    }
};
