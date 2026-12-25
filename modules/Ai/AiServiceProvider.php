<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai;

use App\Ai\Gateway;
use App\DataReset\DataAreas;
use App\Privacy\PersonalRecords;
use Illuminate\Support\ServiceProvider;
use Modules\Ai\Domain\AiGateway;
use Modules\Ai\Domain\PersonalCalls;

/**
 * AI with the own provider of the company (PRD 5.16, ADR-0009). Off until an
 * administrator switches on the module and then AI itself.
 */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalCalls::class], PersonalRecords::TAG);
        $this->app->bind(Gateway::class, AiGateway::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('automation', ['ai_settings', 'ai_providers', 'ai_use_cases']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
