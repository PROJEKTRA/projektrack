<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes;

use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\Models\User;
use App\Search\Search;
use App\SharedLinks\SharedLinkTargets;
use Illuminate\Database\Eloquent\Builder as Query;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\ServiceProvider;
use Modules\Projects\Contracts\ProjectOrigin;
use Modules\Quotes\Contracts\QuoteMaterial;
use Modules\Quotes\Domain\PastQuotes;
use Modules\Quotes\Domain\QueuedQuotes;
use Modules\Quotes\Domain\Quote;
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
    }

    public function boot(): void
    {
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
        $this->app->make(Search::class)->add('quotes', fn (User $user, string $words): array => $user->can('quotes.view')
            ? array_values(Quote::query()->where(fn (Query $q) => $q->whereRaw("lower(title) like ? escape '!'", [Search::like($words)])->orWhereRaw("lower(number) like ? escape '!'", [Search::like($words)]))->orderByDesc('number')->orderBy('id')->limit(Search::MOST)->get()
                ->map(fn (Quote $q): array => ['id' => $q->id, 'title' => $q->title, 'hint' => $q->number, 'href' => route('quotes.show', $q->id, false)])->all())
            : []);
    }
}
