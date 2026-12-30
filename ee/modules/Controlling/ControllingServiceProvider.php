<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling;

use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\Edition;
use App\Privacy\PersonalRecords;
use Illuminate\Support\ServiceProvider;
use Modules\Controlling\Domain\Dashboards;
use Modules\Controlling\Domain\PersonalDashboards;
use Modules\Controlling\Domain\SharedDashboards;

/** Forecasts and other figures for steering projects (S-1918) and dashboards of them (S-2048), Business edition. It counts from the figures of the core and keeps none itself. */
class ControllingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalDashboards::class], PersonalRecords::TAG);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'controlling');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadRoutesFrom(__DIR__.'/Http/dashboards.php');
        $this->loadRoutesFrom(__DIR__.'/Http/reports.php');
        $this->loadRoutesFrom(__DIR__.'/Http/shares.php');
        $this->app->make(DataAreas::class)->add('people', ['controlling_dashboards', 'controlling_dashboard_uses', 'controlling_dashboard_shares']);
        $this->app->make(Dashboard::class)->boards('controlling', function (User $user): ?array {
            $dashboards = $this->app->make(Dashboards::class);
            $beside = $dashboards->beside($user);
            $uses = $dashboards->uses($user);
            $shared = $this->app->make(SharedDashboards::class)->for($user);
            // Those of others only where the person put them, and only while they are meant for this person (S-1922).
            foreach ($shared as $one) {
                if (isset($uses[$one->id])) {
                    $beside[] = ['dashboard' => $one, 'first' => $uses[$one->id]];
                }
            }
            $arrange = $this->app->make(EditionGate::class)->allows(Edition::Business);
            if ($beside === [] && $shared === [] && ! $arrange) {
                return null;
            }
            $address = fn (string $id): string => route('controlling.dashboards.show', $id, false);
            $first = array_find($beside, fn (array $b): bool => $b['first']);

            return [
                'first' => $first === null ? null : $address($first['dashboard']->id),
                'boards' => array_map(fn (array $b): array => ['name' => $b['dashboard']->name, 'href' => $address($b['dashboard']->id)], $beside),
                'shared' => $shared === [] ? null : route('controlling.dashboards.shared', absolute: false),
                'arrange' => $arrange ? route('controlling.dashboards.create', absolute: false) : null,
            ];
        });
    }
}
