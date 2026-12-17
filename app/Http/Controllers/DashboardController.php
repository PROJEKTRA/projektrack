<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Dashboard\Dashboard;
use App\I18n\Strings;
use App\Models\AppNotification;
use App\Notifications\AppNotice;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const int NEWS = 6;

    public function __invoke(Request $request, Dashboard $dashboard, Strings $strings): Response
    {
        $user = $this->currentUser($request);
        // Setting up the company is for those who may; nobody else waits for the checks.
        $steps = $user->can('core.settings.manage') ? $dashboard->steps() : [];

        // A skipped step counts like a done one (S-0936); the list goes once nothing is open.
        $open = array_filter($steps, fn (array $s): bool => ! $s['done'] && ! $s['skipped']);

        $news = AppNotification::query()->where('user_id', $user->id)->latest('created_at')->latest('id')->limit(self::NEWS)->get()
            ->map(fn (AppNotification $n): array => ['id' => $n->id, 'message' => $strings->get($n->data['message'], AppNotice::dated($n->data['args'] ?? [], $request->user())), 'at' => $n->created_at?->toIso8601String(), 'read' => $n->read_at !== null])
            ->all();

        return Inertia::render('Dashboard', ['cards' => $dashboard->for($user), 'charts' => $dashboard->chartsFor($user), 'steps' => $open === [] ? [] : $steps, 'tasks' => $dashboard->tasksFor($user), 'news' => $news]);
    }
}
