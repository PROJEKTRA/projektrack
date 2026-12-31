<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Authorization\PortalEntry;
use App\Automation\Automations;
use App\Automation\Happened;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\NoticeGuard;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\SavedViews\ListSource;
use App\SharedLinks\SharedLinkTargets;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\ContactIdeas;
use Modules\Product\Domain\IdeaGuard;
use Modules\Product\Domain\IdeaWork;
use Modules\Product\Domain\Initiatives;
use Modules\Product\Domain\PersonalIdeas;
use Modules\Product\Domain\PortalIdeasEntry;
use Modules\Product\Domain\ProductAutomation;
use Modules\Product\Domain\ReleaseNotes;
use Modules\Product\Domain\ReleasesOfTasks;
use Modules\Product\Domain\RoadmapLink;
use Modules\Product\Http\RoadmapViews;
use Modules\Work\Contracts\Releases;
use Modules\Work\Contracts\TaskGone;

/**
 * Products over several projects: goals, roadmap, releases, backlog and ideas (E19, Business edition).
 */
class ProductServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Access::class);
        // The module Work asks for the releases of a task (ADR-0014).
        $this->app->bind(Releases::class, ReleasesOfTasks::class);
        $this->app->tag([RoadmapViews::class], ListSource::TAG);
        $this->app->tag([PersonalIdeas::class], PersonalRecords::TAG);
        $this->app->tag([ContactIdeas::class], ContactRecords::TAG);
        $this->app->tag([IdeaGuard::class], NoticeGuard::TAG);
        $this->app->tag([PortalIdeasEntry::class], PortalEntry::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['products', 'product_projects', 'product_releases', 'product_release_notes', 'product_events', 'product_goals', 'product_backlog_items', 'product_order_takes', 'product_initiatives', 'product_initiative_items', 'product_ideas', 'product_idea_votes', 'product_idea_requests', 'product_idea_files', 'product_idea_mails', 'product_roadmap_shares']);
        $this->app->make(Automations::class)->add('product', ProductAutomation::class);
        // Makes sentences out of titles when the company has switched it on; a person publishes (S-2065).
        $this->app->make(UseCases::class)->add(new UseCase(ReleaseNotes::AI, 'customer', ['texts']));
        // A task that gets an epic, or comes back, is in one initiative only (S-1939).
        Event::listen(Happened::class, function (Happened $event): void {
            if ($event->trigger === 'work.changed' && $event->itemId !== null && in_array('parent_id', (array) ($event->facts['field'] ?? []), true)) {
                $this->app->make(Initiatives::class)->follow($event->itemId, User::query()->find($event->actorId));
            }
        });
        Event::listen(TaskGone::class, function (TaskGone $event): void {
            if ($event->back) {
                $this->app->make(Initiatives::class)->follow($event->id, User::query()->find($event->actorId));
            }
        });
        Event::listen(TaskGone::class, fn (TaskGone $event) => $event->back ? null : $this->app->make(IdeaWork::class)->deleted($event->id, User::query()->find($event->actorId)));
        $this->callAfterResolving(SharedLinkTargets::class, fn (SharedLinkTargets $targets) => $targets->register($this->app->make(RoadmapLink::class)));
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        // Also where the module is switched off: what was deleted ends all the same.
        Artisan::command('projektrack:product:prune', function (): void {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    app(TenantContext::class)->run($tenant, Initiatives::prune(...));
                } catch (\Throwable $e) {
                    // One company does not hold up the others.
                    report($e);
                }
            }
        })->purpose('Remove initiatives for good that were deleted long ago');
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('projektrack:product:prune')->dailyAt('04:25')->withoutOverlapping(60);
        });
    }
}
