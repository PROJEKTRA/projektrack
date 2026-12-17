<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * BL-103: a work package with a running timer or a recurring booking is not removed
 * with them. The database refuses it, as it does for booked time.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['timers', 'recurring_bookings'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropForeign(['tenant_id', 'work_package_id']);
                $table->foreign(['tenant_id', 'work_package_id'])->references(['tenant_id', 'id'])->on('work_packages')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['timers', 'recurring_bookings'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropForeign(['tenant_id', 'work_package_id']);
                $table->foreign(['tenant_id', 'work_package_id'])->references(['tenant_id', 'id'])->on('work_packages')->cascadeOnDelete();
            });
        }
    }
};
