<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai;

use App\Ai\Gateway;
use Illuminate\Support\ServiceProvider;
use Modules\Ai\Domain\AiGateway;

/**
 * AI with the own provider of the company (PRD 5.16, ADR-0009). Off until an
 * administrator switches on the module and then AI itself.
 */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Gateway::class, AiGateway::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
