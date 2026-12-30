<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\SavedViews\SavedViews;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Work\Contracts\Releases;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Board;
use Modules\Work\Domain\Boards;
use Modules\Work\Domain\Flow;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Sprint;
use Modules\Work\Domain\Sprints;

/**
 * Board, backlog and sprints of a project.
 */
class BoardController extends Controller
{
    public function board(Request $request, string $project, Access $access, IssueReader $reader, Boards $boards, BoardViews $views): Response
    {
        $user = $this->currentUser($request);
        // The day and the zone it is counted in come from one place.
        $zone = app(TenantContext::class)->current()->timezone;

        return Inertia::render('Work::Board', [
            'project' => $access->heading($project, $user), 'board' => $reader->board($project, $user), 'options' => $reader->options($project),
            'today' => now()->setTimezone($zone)->toDateString(), 'timeZone' => $zone,
            // What the address asks for, as a saved view does; null for the usual look.
            'asked' => ($asked = $views->fit($request->query(), $user, $project)) === [] ? null : (object) $asked,
            'saved' => app(SavedViews::class)->bar("board:{$project}", $user, $request),
            'statuses' => array_map(fn (string $id, array $s): array => ['id' => $id, ...$s], array_keys($boards->statuses($project)), array_values($boards->statuses($project))),
        ]);
    }

    public function save(Request $request, string $project, Access $access, Boards $boards): RedirectResponse
    {
        self::columns($request, $project, $access, $boards, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.board')]);

        return back();
    }

    public function shareView(Request $request, string $project, Access $access, Boards $boards): RedirectResponse
    {
        self::share($request, $project, $access, $boards, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.board')]);

        return back();
    }

    public function backlog(Request $request, string $project, Access $access, IssueReader $reader, Releases $releases): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Work::Backlog', ['project' => $access->heading($project, $user), 'backlog' => $reader->backlog($project, $user, true), 'options' => $reader->options($project), 'mayDelete' => $access->may($user, 'work.delete', $project), 'product' => $access->may($user, 'work.edit', $project) ? $releases->order($project) : null]);
    }

    public function reports(Request $request, string $project, Access $access, Sprints $sprints): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Work::Reports', ['project' => $access->heading($project, $user), ...self::figures($request, $project, $sprints)]);
    }

    public function storeSprint(Request $request, string $project, Access $access, Sprints $sprints): RedirectResponse
    {
        $user = $this->currentUser($request);
        $access->project($project, $user, 'work.sprints.manage');
        $sprints->save($project, null, self::sprintData($request), $user);

        return back();
    }

    public function updateSprint(Request $request, string $sprint, Access $access, Sprints $sprints): RedirectResponse
    {
        $user = $this->currentUser($request);
        $model = self::sprint($sprint, $access, $user);
        $sprints->save($model->project_id, $model, self::sprintData($request), $user);

        return back();
    }

    public function startSprint(Request $request, string $sprint, Access $access, Sprints $sprints): RedirectResponse
    {
        $user = $this->currentUser($request);
        $sprints->start(self::sprint($sprint, $access, $user)->id, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.sprint_started')]);

        return back();
    }

    public function closeSprint(Request $request, string $sprint, Access $access, Sprints $sprints): RedirectResponse
    {
        $user = $this->currentUser($request);
        $sprints->close(self::sprint($sprint, $access, $user)->id, self::next($request), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.sprint_closed')]);

        return back();
    }

    public function destroySprint(Request $request, string $sprint, Access $access, Sprints $sprints): RedirectResponse
    {
        $user = $this->currentUser($request);
        $sprints->delete(self::sprint($sprint, $access, $user)->id, $user);

        return back();
    }

    // Shared by the web routes and the API.

    public static function sprint(string $id, Access $access, User $user): Sprint
    {
        $sprint = Sprint::query()->findOrFail($id);
        $access->project($sprint->project_id, $user, 'work.sprints.manage');

        return $sprint;
    }

    /** @return array{name: string, goal: string|null, start_date: string|null, end_date: string|null} */
    public static function sprintData(Request $request): array
    {
        $request->validate(['name' => ['required', 'string', 'max:120'], 'goal' => ['nullable', 'string', 'max:2000'], 'start_date' => ['nullable', 'date_format:Y-m-d'], 'end_date' => ['nullable', 'date_format:Y-m-d']]);
        $text = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->trim()->toString() : null;

        return ['name' => (string) $text('name'), 'goal' => $text('goal'), 'start_date' => $text('start_date'), 'end_date' => $text('end_date')];
    }

    public static function next(Request $request): ?string
    {
        $request->validate(['next' => ['nullable', 'string', 'ulid']]);

        return $request->filled('next') ? $request->string('next')->toString() : null;
    }

    public static function columns(Request $request, string $project, Access $access, Boards $boards, User $user): void
    {
        $access->project($project, $user, 'work.boards.manage');
        $request->validate([
            'kind' => ['required', Rule::in(Board::KINDS)], 'columns' => ['nullable', 'list', 'max:30'], 'columns.*.name' => ['required', 'string', 'max:60'],
            'done_days' => ['nullable', 'integer', 'min:1', 'max:365'], 'columns.*.limit' => ['nullable', 'integer', 'min:1', 'max:999'], 'columns.*.statuses' => ['present', 'list', 'max:100'], 'columns.*.statuses.*' => ['string', 'max:80'],
        ]);
        $columns = [];
        foreach ($request->array('columns') as $c) {
            $c = is_array($c) ? $c : [];
            $columns[] = ['name' => is_string($c['name'] ?? null) ? trim($c['name']) : '', 'statuses' => array_values(array_filter(is_array($c['statuses'] ?? null) ? $c['statuses'] : [], is_string(...))), 'limit' => is_numeric($c['limit'] ?? null) ? (int) $c['limit'] : null];
        }
        $boards->save($project, $request->string('kind')->toString(), $columns === [] ? null : $columns, $user, $request->filled('done_days') ? $request->integer('done_days') : null);
    }

    /** The display everybody in the project starts with, or none. */
    public static function share(Request $request, string $project, Access $access, Boards $boards, User $user): void
    {
        $access->project($project, $user, 'work.boards.manage');
        $request->validate([
            'view' => ['present', 'nullable', 'array'], 'view.fields' => ['list', 'max:20'], 'view.fields.*' => ['string', 'max:20'],
            'view.compact' => ['boolean'], 'view.wide' => ['boolean'], 'view.colour' => ['string', 'max:20'], 'view.lanes' => ['string', 'max:20'],
        ]);
        $given = $request->array('view');
        // Folded columns are each person's own; nothing else is kept.
        $view = array_intersect_key($given, array_flip(['fields', 'compact', 'wide', 'colour', 'lanes']));
        foreach (['compact', 'wide'] as $flag) {
            if (array_key_exists($flag, $view)) {
                $view[$flag] = (bool) $view[$flag];
            }
        }
        $boards->share($project, $view === [] ? null : $view, $user);
    }

    /** @return array<string, mixed> the burndown of the sprint asked for, else of the active or the last one, and the velocity */
    public static function figures(Request $request, string $project, Sprints $sprints): array
    {
        $all = Sprint::query()->where('project_id', $project)->where('state', '!=', 'planned')->orderBy('state')->orderByDesc('started_at')->get();
        $chosen = $all->firstWhere('id', $request->string('sprint')->toString()) ?? $all->first();

        return [
            'sprints' => array_values($all->map(IssueReader::sprint(...))->all()),
            'sprint' => $chosen === null ? null : [...IssueReader::sprint($chosen), 'result' => $chosen->result === null ? null : ['done' => $chosen->result['done'], 'left' => $chosen->result['left']], 'days' => $sprints->burndown($chosen)],
            'velocity' => $sprints->velocity($project),
            'flow' => app(Flow::class)->of($project),
        ];
    }
}
