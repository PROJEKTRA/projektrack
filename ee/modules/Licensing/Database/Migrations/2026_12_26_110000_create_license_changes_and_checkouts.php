<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRD-LIC-08, PRD-LIC-11: more users and the next term of a sold license.
 * PRD-LIC-09: licenses bought online through a merchant of record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('license_plans', function (Blueprint $table): void {
            // The product of the merchant of record; without one the plan is not sold online.
            $table->string('provider_product', 100)->nullable();
        });
        Schema::table('license_orders', function (Blueprint $table): void {
            // The merchant of record sells to the customer, so there may be no company here.
            $table->foreignUlid('company_id')->nullable()->change();
            $table->string('channel', 16)->default('direct');
            $table->boolean('renews')->default(true);
            $table->string('buyer_email', 254)->nullable();
            $table->string('buyer_locale', 10)->nullable();
            $table->string('provider_subscription', 100)->nullable();
            // Days before the end the managers were last told about.
            $table->unsignedSmallInteger('renewal_notice')->nullable();
            // A person took the first invoice as it is.
            $table->boolean('accepted')->default(false);

            $table->unique(['tenant_id', 'provider_subscription']);
        });
        Schema::create('license_order_changes', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('license_order_id');
            $table->foreignUlid('invoice_id')->nullable();
            $table->string('kind', 16);
            $table->string('status', 16);
            // What the order is once the change is paid.
            $table->unsignedInteger('full_seats');
            $table->unsignedInteger('light_seats');
            $table->decimal('full_price', 19, 4);
            $table->decimal('light_price', 19, 4);
            $table->unsignedInteger('added_full')->default(0);
            $table->unsignedInteger('added_light')->default(0);
            // The days it covers.
            $table->date('starts_on');
            $table->date('ends_on');
            $table->bigInteger('net_minor');
            $table->boolean('accepted')->default(false);
            $table->timestamps();

            $table->foreign(['tenant_id', 'license_order_id'])->references(['tenant_id', 'id'])->on('license_orders')->restrictOnDelete();
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
        });
        Schema::create('license_checkouts', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignUlid('license_plan_id');
            $table->foreignUlid('license_order_id')->nullable();
            // The key of the page of the buyer, as a hash.
            $table->char('secret_hash', 64);
            $table->unsignedInteger('full_seats');
            $table->unsignedInteger('light_seats');
            $table->string('instance_id', 40);
            $table->string('domain', 253);
            $table->string('customer_name', 200);
            $table->string('email', 254);
            $table->string('locale', 10);
            $table->decimal('full_price', 19, 4);
            $table->decimal('light_price', 19, 4);
            $table->char('currency', 3);
            $table->bigInteger('net_minor');
            $table->timestamps();

            $table->unique('secret_hash');
            $table->foreign(['tenant_id', 'license_plan_id'])->references(['tenant_id', 'id'])->on('license_plans')->restrictOnDelete();
            $table->foreign(['tenant_id', 'license_order_id'])->references(['tenant_id', 'id'])->on('license_orders')->restrictOnDelete();
        });
        // Every message of the merchant of record counts once.
        Schema::create('license_provider_events', function (Blueprint $table): void {
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 120);
            $table->string('type', 32);
            $table->timestamp('created_at');

            $table->primary(['tenant_id', 'event_id']);
        });
    }

    public function down(): void
    {
        foreach (['license_provider_events', 'license_checkouts', 'license_order_changes'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('license_orders', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'provider_subscription']);
        });
        Schema::table('license_orders', function (Blueprint $table): void {
            // company_id stays nullable: orders bought online have none.
            $table->dropColumn(['channel', 'renews', 'buyer_email', 'buyer_locale', 'provider_subscription', 'renewal_notice', 'accepted']);
        });
        Schema::table('license_plans', fn (Blueprint $table) => $table->dropColumn('provider_product'));
    }

    private function owned(Blueprint $table): void
    {
        $table->ulid('id')->primary();
        $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
        $table->unique(['tenant_id', 'id']);
    }
};
