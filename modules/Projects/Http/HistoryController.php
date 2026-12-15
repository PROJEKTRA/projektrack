<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Projects\Domain\History;
use Modules\Projects\Domain\Project;

/**
 * The history of a project, its contracts and its work packages (BL-056).
 * Whoever may view the project may read it (route middleware).
 */
class HistoryController extends Controller
{
    public function show(Request $request, string $project, History $history): Response
    {
        $model = Project::query()->findOrFail($project);
        $page = $history->page($model, $this->currentUser($request));

        return Inertia::render('Projects::History', [
            'project' => $model->only(['id', 'name', 'number']),
            'history' => ['data' => $page->items(), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()],
        ]);
    }
}
