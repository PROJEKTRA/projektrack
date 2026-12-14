<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes;

use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\Models\User;
use App\SharedLinks\SharedLinkTargets;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ProspectErased;
use Modules\Crm\Contracts\ProspectHold;
use Modules\Projects\Contracts\ProjectOrigin;
use Modules\Quotes\Contracts\QuoteMaterial;
use Modules\Quotes\Domain\EraseProspectQuotes;
use Modules\Quotes\Domain\PastQuotes;
use Modules\Quotes\Domain\ProspectQuotes;
use Modules\Quotes\Domain\QueuedQuotes;
use Modules\Quotes\Domain\QuoteLink;
use Modules\Quotes\Domain\QuoteOrigin;
use Modules\Quotes\Domain\Quotes;
use Modules\Quotes\Domain\QuoteVersion;

/**
 * Quotes with versions, costing and online acceptance (S-0995 to S-0997).
 */
class QuotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProjectOrigin::class, QuoteOrigin::class);
        $this->app->bind(QuoteMaterial::class, PastQuotes::class);
        $this->app->tag([QueuedQuotes::class], QueuedMails::TAG);
        $this->app->tag([ProspectQuotes::class], ProspectHold::TAG);
    }

    public function boot(): void
    {
        Event::listen(ProspectErased::class, EraseProspectQuotes::class);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'quotes');
        $this->callAfterResolving(SharedLinkTargets::class, fn (SharedLinkTargets $targets) => $targets->register($this->app->make(QuoteLink::class)));
        $this->app->make(Dashboard::class)->add('quotes', fn (User $user): array => $user->can('quotes.view') ? [[
            'label' => 'quotes:dashboard.open',
            'value' => (string) QuoteVersion::query()->where('status', 'sent')->whereDate('valid_until', '>=', $this->app->make(Quotes::class)->today())
                ->whereNotExists(fn (Builder $q) => $q->from('quote_versions as newer')->whereColumn('newer.quote_id', 'quote_versions.quote_id')->whereColumn('newer.version', '>', 'quote_versions.version')->where('newer.status', '!=', 'draft'))->count(),
            'href' => route('quotes.index', absolute: false),
        ]] : []);
    }
}
