<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai;

use App\Ai\Gateway;
use App\DataReset\DataAreas;
use App\Privacy\PersonalRecords;
use App\Settings\CompanyBasics;
use Illuminate\Support\ServiceProvider;
use Modules\Ai\Domain\AiGateway;
use Modules\Ai\Domain\AiRequest;
use Modules\Ai\Domain\AiSetting;
use Modules\Ai\Domain\PersonalCalls;
use Modules\Ai\Domain\Provider;
use Modules\Ai\Domain\UseCaseSetting;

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
        // S-1787: prices, limits and costs are kept without a currency of their own, so the currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => AiSetting::query()->where(fn ($q) => $q->whereNotNull('month_cost')->orWhereNotNull('user_month_cost'))->exists()
            || UseCaseSetting::query()->whereNotNull('month_cost')->exists() || Provider::query()->where(fn ($q) => $q->where('input_price', '>', 0)->orWhere('output_price', '>', 0))->exists() || AiRequest::query()->where('cost_micro', '>', 0)->exists());
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('automation', ['ai_settings', 'ai_providers', 'ai_use_cases']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
