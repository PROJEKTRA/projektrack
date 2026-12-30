<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Dashboard\Dashboard;
use App\I18n\Strings;
use App\Models\AppNotification;
use App\Models\Tenant;
use App\Notifications\AppNotice;
use App\SavedViews\SavedViews;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const int NEWS = 6;

    public function __invoke(Request $request, Dashboard $dashboard, Strings $strings, TenantContext $tenants): Response|RedirectResponse
    {
        $user = $this->currentUser($request);
        $tenant = $tenants->current();
        // S-1713: the first administrator of a new company starts in the guided setup, once. Only the
        // request that writes the day goes there, also when two arrive at once.
        if ($tenant->setup_offered_at === null && $user->can('core.settings.manage')
            && Tenant::query()->whereKey($tenant->id)->whereNull('setup_offered_at')->update(['setup_offered_at' => now()]) === 1) {
            return to_route('setup');
        }
        // S-2048: the page a person chose in its place; "start" asks for this one all the same.
        $boards = $dashboard->boardsFor($user);
        if (($boards['first'] ?? null) !== null && ! $request->has('start')) {
            return redirect($boards['first']);
        }
        // Setting up the company is for those who may; nobody else waits for the checks.
        $steps = $user->can('core.settings.manage') ? $dashboard->steps() : [];

        // A skipped step counts like a done one (S-0936); the list goes once nothing is open.
        $open = array_filter($steps, fn (array $s): bool => ! $s['done'] && ! $s['skipped']);

        $news = AppNotification::query()->where('user_id', $user->id)->latest('created_at')->latest('id')->limit(self::NEWS)->get()
            ->map(fn (AppNotification $n): array => ['id' => $n->id, 'message' => $strings->get($n->data['message'], AppNotice::dated($n->data['args'] ?? [], $request->user())), 'at' => $n->created_at?->toIso8601String(), 'read' => $n->read_at !== null])
            ->all();

        $result = $dashboard->resultFor($user, now($tenant->timezone)->toDateString(), $tenant->base_currency);
        // The result of the period replaces the older chart of invoiced amounts, which counts otherwise (S-1742).
        $charts = array_values(array_filter($dashboard->chartsFor($user), fn (array $chart): bool => $result === null || $chart['key'] !== 'invoices.months'));

        return Inertia::render('Dashboard', ['cards' => [...$dashboard->for($user), ...app(SavedViews::class)->cards($user)], 'actions' => $dashboard->actionsFor($user), 'charts' => $charts, 'steps' => $open === [] ? [] : $steps, 'tasks' => $dashboard->tasksFor($user), 'news' => $news, 'events' => $dashboard->eventsFor($user), 'result' => $result, 'boards' => $boards]);
    }
}
