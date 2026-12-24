<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1741: stock of catalogue items. Quantities are whole ten-thousandths, the precision of delivery
 * quantities. A movement is only ever added; a mistake is taken back by another movement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_catalog_items', function (Blueprint $table): void {
            $table->boolean('stock_kept')->default(false);
            $table->boolean('stock_negative')->default(false);
            // The sum of the movements, read and written under the lock of the item.
            $table->bigInteger('stock_quantity')->default(0);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('invoice_stock_movements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('item_id');
            $table->string('kind', 20);
            // Signed: goods coming in are positive, goods going out negative.
            $table->bigInteger('quantity');
            $table->string('reason', 200)->nullable();
            // The delivery note of another module: its id and its number, no foreign key.
            $table->ulid('source_id')->nullable();
            $table->string('source_number', 40)->nullable();
            $table->foreignUlid('created_by');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            // A note moves an item once and is taken back once.
            $table->unique(['tenant_id', 'source_id', 'item_id', 'kind'], 'invoice_stock_movements_source_unique');
            $table->index(['tenant_id', 'item_id']);
            $table->foreign(['tenant_id', 'item_id'])->references(['tenant_id', 'id'])->on('invoice_catalog_items')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_stock_movements');
        Schema::table('invoice_catalog_items', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'id']);
            $table->dropColumn(['stock_kept', 'stock_negative', 'stock_quantity']);
        });
    }
};
