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
 * The assistant (S-1723, S-1861 to S-1864, Business edition): what a person types
 * or a document says becomes filled forms. It only proposes: what a person
 * confirms runs through the action of the module it belongs to.
 */
class CommandWindowServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        // It can lead to an invoice.
        $this->app->make(UseCases::class)->add(new UseCase('command_window.command', 'financial', ['commands'], fields: true));
        // A setting of its own (S-1864): commands can be allowed without documents.
        $this->app->make(UseCases::class)->add(new UseCase('command_window.document', 'financial', ['documents'], ['commands'], fields: true, copies: true));
        // The text of a photo (S-1866), which then goes on as a document.
        $this->app->make(UseCases::class)->add(new UseCase('command_window.picture', 'financial', ['pictures'], copies: true));
    }
}
