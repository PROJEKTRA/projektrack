<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * BL-031: series of invoices and cancellations that exist already start at the
 * lowest number they issued in each year; new series record their first number
 * when they are created.
 */
return new class extends Migration
{
    /** Series and the kinds of documents that take their numbers. */
    private const array SERIES = ['invoice' => ['invoice'], 'cancellation' => ['cancellation', 'credit_note']];

    public function up(): void
    {
        foreach (self::SERIES as $type => $kinds) {
            $lowest = [];
            foreach (DB::table('invoices')->whereIn('kind', $kinds)->whereNotNull('number')->orderBy('id')->select(['id', 'tenant_id', 'number'])->lazyById(500) as $row) {
                if (! is_string($row->number) || ! is_string($row->tenant_id)) {
                    continue;
                }
                $parts = explode('-', $row->number);
                $year = $parts[1] ?? '';
                $value = (int) end($parts);
                $key = $row->tenant_id.'|'.$year;
                $lowest[$key] = min($lowest[$key] ?? PHP_INT_MAX, $value);
            }
            foreach ($lowest as $key => $value) {
                [$tenant, $year] = explode('|', $key);
                DB::table('number_sequences')->where('tenant_id', $tenant)->where('document_type', $type)->where('period_key', $year)->whereNull('first_value')->update(['first_value' => $value]);
            }
        }
    }

    public function down(): void
    {
        // The column goes with the core migration.
    }
};
