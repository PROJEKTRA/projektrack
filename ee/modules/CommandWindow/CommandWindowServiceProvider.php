<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow;

use App\Ai\UseCase;
use App\Ai\UseCases;
use Illuminate\Support\ServiceProvider;

/**
 * One typed command, one proposed action, one confirmation (S-1723, Business
 * edition). It only proposes: what a person confirms runs through the action of
 * the module it belongs to.
 */
class CommandWindowServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        // It can lead to an invoice.
        $this->app->make(UseCases::class)->add(new UseCase('command_window.command', 'financial', ['commands'], fields: true));
    }
}
