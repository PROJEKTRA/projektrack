<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\QuoteDrafts;

use App\Ai\UseCase;
use App\Ai\UseCases;
use Illuminate\Support\ServiceProvider;

/**
 * Drafts of quotes from a request or a similar quote (PRD-AI-08, Business edition).
 */
class QuoteDraftsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(UseCases::class)->add(new UseCase('quote_drafts.draft', 'customer', ['texts'], ['customers', 'hours'], fields: true));
    }
}
