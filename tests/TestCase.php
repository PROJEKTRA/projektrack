<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * The tenant served at the test host ("localhost"). Database tests run
     * inside it, exactly like a request on a single-company installation.
     */
    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // Sessions in the database are swept on 2 requests in 100: a test that counts queries would fail now and then.
        config(['session.lottery' => [0, 100]]);

        // Audit anchors belong to one database: each test process has its own, empty for every test.
        // Otherwise a check of all tenants finds anchors of tests that ran before or run beside it.
        config(['audit.anchors' => $anchors = storage_path('framework/testing/audit-'.(getenv('TEST_TOKEN') ?: '0'))]);
        File::deleteDirectory($anchors);

        if (in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->tenant = Tenant::factory()->withDomain('localhost')->create();
            $this->app->make(TenantContext::class)->set($this->tenant);
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
