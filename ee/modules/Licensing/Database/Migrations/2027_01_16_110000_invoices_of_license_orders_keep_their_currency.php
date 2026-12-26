<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: LicenseRef-Projektrack-Commercial
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Drafts made for an order before invoices kept what they were made for (S-1830). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['license_orders', 'license_order_changes'] as $table) {
            DB::table('invoices')->whereIn('id', DB::table($table)->whereNotNull('invoice_id')->select('invoice_id'))->update(['origin' => 'order']);
        }
    }

    public function down(): void
    {
        // Nothing to take back: the column goes with the module of the invoices.
    }
};
