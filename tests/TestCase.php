<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests;

use App\Auth\Confirmation;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * The tenant served at the test host ("localhost"). Database tests run
     * inside it, exactly like a request on a single-company installation.
     */
    protected Tenant $tenant;

    /**
     * A test that puts "auth.password_confirmed_at" in the session stands for a person who confirms
     * for what they do: the question of a sensitive action (S-1712) is answered for them. The tests
     * of S-1712 switch this off and confirm like a person.
     */
    protected bool $answersConfirmations = true;

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(RouteMatched::class, function (RouteMatched $event): void {
            $for = $this->answersConfirmations ? Confirmation::subject($event->route) : null;
            $session = $this->app->make('session')->driver();
            $at = $for === null ? null : $session->get(Confirmation::CONFIRMED);

            if ($for !== null && is_int($at) && now()->getTimestamp() - $at <= 900) {
                $this->app->make(Confirmation::class)->grant($session, $for);
            }
        });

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
