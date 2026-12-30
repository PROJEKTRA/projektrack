<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Automation\Automations;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Work\Contracts\TaskPanel;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Boards;
use Modules\Work\Domain\Checks;
use Modules\Work\Domain\Filters;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\IssueFile;
use Modules\Work\Domain\IssueLink;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueTimes;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\WorkProject;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @phpstan-import-type Values from Issues
 * @phpstan-import-type Row from IssueReader
 */
class IssueController extends Controller
{
    /** A calendar or a line of time is read, not leafed through. */
    private const int OVER_TIME = 1000;

    private const array SORTS = ['rank' => ['rank', 'asc'], 'updated' => ['updated_at', 'desc'], 'created' => ['id', 'desc'], 'due' => ['due_date', 'asc'], 'title' => ['title', 'asc'], 'priority' => ['priority', 'asc'], 'status' => ['status_category', 'asc'], 'assignee' => ['assignee_id', 'asc'], 'project' => ['project_id', 'asc']];

    public const array FILTERS = ['project', 'q', 'state', 'assignee', 'type', 'label', 'sprint', 'priority', 'parent', 'due', 'due_from', 'due_to', 'created_from', 'created_to', 'updated_from', 'updated_to', 'reporter'];

    public function index(Request $request, Access $access, IssueReader $reader, Filters $filters): Response
    {
        $user = $this->currentUser($request);
        abort_if($access->projectIds($user) === [], 403);
        $wrong = null;
        // A calendar, a line of time or a board instead of the list (PRD-VIEW-01, BL-091).
        $over = in_array($request->query('view'), ['board', 'calendar', 'timeline'], true) ? $request->query('view') : '';
        $today = now()->setTimezone(app(TenantContext::class)->current()->timezone)->toDateString();
        $month = preg_match('/\A20\d\d-(0[1-9]|1[0-2])\z/', $request->string('month')->toString()) === 1 ? $request->string('month')->toString() : substr($today, 0, 7);
        // The columns of a board are the states: a list narrowed to open tasks would leave "done" empty.
        if ($over === 'board') {
            $request->query->remove('state');
        }
        try {
            $list = $over === '' ? self::page($request, $access, $reader, $user) : self::overTime($request, $over, $month, $access, $reader, $user);
        } catch (PqlError $e) {
            [$list, $wrong] = [['data' => [], 'page' => 1, 'pages' => 1, 'total' => 0], $e->getMessage()];
        }
        $project = $request->string('project')->toString();
        $projects = $access->projects($user);
        $all = array_column($projects, 'id');
        $known = in_array($project, $all, true);
        // Of the projects already read: a company can have hundreds, and the page asks for three rights.
        $may = fn (string $permission): array => ($ids = $access->projectIds($user, $permission)) === null ? $all : array_values(array_intersect($all, $ids));

        return Inertia::render('Work::Tasks', [
            'projects' => array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], $projects),
            'creatable' => $may('work.create'), 'editable' => $may('work.edit'), 'bulk' => $may('work.bulk_edit') !== [],
            'view' => $over, 'month' => $month, 'today' => $today,
            'moves' => isset($list['moves']) ? (object) $list['moves'] : null,
            'kept' => $filters->of($user), 'pqlError' => $wrong,
            'filters' => (object) array_filter($request->only([...self::FILTERS, ...Filters::LOOK, 'pql', 'kept']), is_string(...)),
            'issues' => $list['data'], 'page' => $list['page'], 'pages' => $list['pages'], 'total' => $list['total'],
            'project' => $known ? $access->heading($project, $user) : null, 'options' => $known ? $reader->options($project) : null,
            'opened' => $this->opened($request, $access, $reader, $user),
            'newProject' => $this->newProject($user),
        ]);
    }

    /**
     * The task shown beside the list. One that is not there and one that may not be seen look the same: none.
     *
     * @return array<string, mixed>|null
     */
    private function opened(Request $request, Access $access, IssueReader $reader, User $user): ?array
    {
        $id = $request->query('task');
        $issue = is_string($id) && Str::isUlid($id) ? $access->visible(Issue::query(), $user)->find($id) : null;

        // Who works on it, how soon and until when are changed right in the panel.
        return $issue === null ? null : [...$reader->details($issue, $user), 'people' => $reader->people($issue->project_id), 'priorities' => Issue::PRIORITIES];
    }

    /**
     * A task always belongs to a project (BL-092): who may start one gets what it needs in the task form.
     *
     * @return array{companies: list<array{value: string, text: string}>, currency: string}|null
     */
    private function newProject(User $user): ?array
    {
        return $user->can('projects.create') ? [
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], app(CompanyDirectory::class)->choices()),
            'currency' => app(TenantContext::class)->current()->base_currency,
        ] : null;
    }

    public function options(Request $request, string $project, Access $access, IssueReader $reader): JsonResponse
    {
        $access->project($project, $this->currentUser($request));

        return response()->json($reader->options($project));
    }

    public function show(Request $request, string $issue, Access $access, IssueReader $reader, Automations $automations, TaskPanel $panel): Response
    {
        $user = $this->currentUser($request);
        $model = $access->issue($issue, $user);

        return Inertia::render('Work::Task', ['issue' => $reader->details($model, $user), 'options' => $reader->options($model->project_id), 'rules' => $automations->buttons('work', $model->id, $model->project_id, $user), 'approval' => $automations->waiting('work', $model->id, $user), 'panel' => $panel->of($model->id, $user)]);
    }

    public function store(Request $request, string $project, Access $access, Issues $issues, IssueReader $reader): RedirectResponse
    {
        $issue = self::create($request, $project, $access, $issues, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.created', ['key' => $reader->key($issue)])]);

        return $request->boolean('open') ? to_route('work.show', $issue->id) : back();
    }

    public function update(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::change($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function move(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::transition($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    /** Ask for the approval a way of the workflow needs. */
    public function ask(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::askApproval($request, $issue, $access, $issues, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.approval_asked')]);

        return back();
    }

    public function rank(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::place($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function drop(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::dropped($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function destroy(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        $user = $this->currentUser($request);
        $model = $access->issue($issue, $user, 'work.delete');
        $issues->delete($issue, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.deleted'), 'action' => ['label' => __('work:undo'), 'url' => route('work.restore', $issue, false)]]);

        return to_route('work.index', ['project' => $model->project_id]);
    }

    /** What was deleted in a project and can be brought back (S-1794). */
    public function deleted(Request $request, string $project, Access $access): Response
    {
        $user = $this->currentUser($request);
        $heading = $access->heading($project, $user, 'work.delete');

        return Inertia::render('Work::Deleted', ['project' => $heading, ...self::deletedRows($project), 'days' => Issues::KEEP_DELETED_DAYS]);
    }

    public function restore(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        $user = $this->currentUser($request);
        $issues->restore($access->deleted($issue, $user), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:toast.restored')]);

        return to_route('work.show', $issue);
    }

    /** @return array{tasks: list<array{id: string, key: string, title: string, by: string|null, at: string|null}>, page: int, pages: int} shared with the API */
    public static function deletedRows(string $project): array
    {
        $page = Issues::deleted($project)->paginate(50);
        $tasks = array_values($page->items());
        $reader = app(IssueReader::class);
        $by = $names = [];
        foreach (IssueEvent::query()->whereIn('issue_id', array_map(fn (Issue $i): string => $i->id, $tasks))->where('field', 'deleted')->orderBy('occurred_at')->orderBy('id')->get(['issue_id', 'actor_id']) as $event) {
            $by[$event->issue_id] = (string) $event->actor_id;
        }
        foreach (User::query()->whereIn('id', array_unique(array_values($by)))->get(['id', 'name']) as $person) {
            $names[$person->id] = $person->name;
        }

        return ['tasks' => array_map(fn (Issue $i): array => [
            'id' => $i->id, 'key' => $reader->key($i), 'title' => $i->title, 'by' => $names[$by[$i->id] ?? ''] ?? null, 'at' => $i->deleted_at?->toIso8601ZuluString(),
        ], $tasks), 'page' => $page->currentPage(), 'pages' => $page->lastPage()];
    }

    public function watch(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::keepWatch($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    public static function keepWatch(Request $request, string $issue, Access $access, Issues $issues, User $user): void
    {
        // First the task: one of another company is not there, whatever is sent.
        $found = $access->issue($issue, $user);
        $request->validate(['watching' => ['required', 'boolean']]);
        $issues->watch($found, $request->boolean('watching'), $user);
    }

    public function comment(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        $user = $this->currentUser($request);
        $issues->comment($access->issue($issue, $user, 'work.comment'), self::body($request), $user);

        return back();
    }

    public function editComment(Request $request, string $issue, string $comment, Access $access, Issues $issues): RedirectResponse
    {
        self::changeComment($request, $issue, $comment, $access, $issues, $this->currentUser($request));

        return back();
    }

    public static function changeComment(Request $request, string $issue, string $comment, Access $access, Issues $issues, User $user): void
    {
        $access->issue($issue, $user, 'work.comment');
        $issues->editComment(IssueComment::query()->where('issue_id', $issue)->findOrFail($comment), self::body($request), $user);
    }

    public function removeComment(Request $request, string $issue, string $comment, Access $access, Issues $issues): RedirectResponse
    {
        self::dropComment($issue, $comment, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function emptyEvent(Request $request, string $issue, string $event, Access $access, Issues $issues): RedirectResponse
    {
        $user = $this->currentUser($request);
        $issues->emptyEvent($access->issue($issue, $user, 'work.delete'), $event, $user);

        return back();
    }

    public function link(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::connect($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function unlink(Request $request, string $issue, string $link, Access $access, Issues $issues): RedirectResponse
    {
        $user = $this->currentUser($request);
        $issues->unlink($access->issue($issue, $user, 'work.edit'), IssueLink::query()->findOrFail($link), $user);

        return back();
    }

    public function attach(Request $request, string $issue, Access $access, Issues $issues): RedirectResponse
    {
        self::upload($request, $issue, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function detach(Request $request, string $issue, string $file, Access $access, Issues $issues): RedirectResponse
    {
        self::dropFile($issue, $file, $access, $issues, $this->currentUser($request));

        return back();
    }

    public function file(Request $request, string $issue, string $file, Access $access, FileStore $files): StreamedResponse
    {
        return self::stored($request, $issue, $file, $access, $files, $this->currentUser($request));
    }

    public static function stored(Request $request, string $issue, string $file, Access $access, FileStore $files, User $user): StreamedResponse
    {
        $access->issue($issue, $user);
        $stored = StoredFile::query()->findOrFail(IssueFile::query()->where('issue_id', $issue)->findOrFail($file)->file_id);

        return $files->download($stored, $request->boolean('inline'));
    }

    public function addCheck(Request $request, string $issue, Access $access, Checks $checks): RedirectResponse
    {
        $user = $this->currentUser($request);
        $checks->add($access->issue($issue, $user, 'work.edit'), self::checkData($request, true)['text'] ?? '', $user);

        return back();
    }

    public function updateCheck(Request $request, string $issue, string $check, Access $access, Checks $checks): RedirectResponse
    {
        $user = $this->currentUser($request);
        $checks->change($access->issue($issue, $user, 'work.edit'), $check, self::checkData($request, false), $user);

        return back();
    }

    public function removeCheck(Request $request, string $issue, string $check, Access $access, Checks $checks): RedirectResponse
    {
        $user = $this->currentUser($request);
        $checks->remove($access->issue($issue, $user, 'work.edit'), $check, $user);

        return back();
    }

    /**
     * Shared by the web routes and the API.
     *
     * @return array{text?: string, done?: bool}
     */
    public static function checkData(Request $request, bool $new): array
    {
        $request->validate(['text' => [$new ? 'required' : 'sometimes', 'string', 'max:200'], 'done' => ['sometimes', 'boolean']]);
        $data = [];
        if ($request->has('text')) {
            $data['text'] = $request->string('text')->trim()->toString();
        }
        if (! $new && $request->has('done')) {
            $data['done'] = $request->boolean('done');
        }

        return $data;
    }

    public function book(Request $request, string $issue, Access $access, IssueTimes $times, IssueReader $reader): RedirectResponse
    {
        self::time($request, $issue, $access, $times, $reader, $this->currentUser($request));

        return back();
    }

    public function startTimer(Request $request, string $issue, Access $access, IssueTimes $times, IssueReader $reader): RedirectResponse
    {
        [, $minutes] = self::timerOn($request, $issue, $access, $times, $reader, $this->currentUser($request));
        if ($minutes > 0) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('work:time.timer_booked', ['minutes' => $minutes])]);
        }

        return back();
    }

    public function stopTimer(Request $request, string $issue, Access $access, IssueTimes $times): RedirectResponse
    {
        $minutes = self::timerOff($request, $issue, $access, $times, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('work:time.timer_booked', ['minutes' => $minutes])]);

        return back();
    }

    public function removeTime(Request $request, string $issue, string $time, Access $access, IssueTimes $times): RedirectResponse
    {
        $user = $this->currentUser($request);
        $access->issue($issue, $user);
        $times->remove(IssueTime::query()->where('issue_id', $issue)->findOrFail($time), $user);

        return back();
    }

    // Shared by the web routes and the API.

    /** @return array{0: Issue, 1: int} the task, and the minutes booked for the timer that ran before */
    public static function timerOn(Request $request, string $issue, Access $access, IssueTimes $times, IssueReader $reader, User $user): array
    {
        $model = $access->issue($issue, $user);
        $request->validate(['job_role_id' => ['nullable', 'ulid']]);
        $minutes = $times->startTimer($model, $reader->key($model), $user, $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null);

        return [$model, $minutes];
    }

    public static function timerOff(Request $request, string $issue, Access $access, IssueTimes $times, User $user): int
    {
        $model = $access->issue($issue, $user);
        $request->validate(['description' => ['nullable', 'string', 'max:500']]);

        return $times->stopTimer($model, $user, $request->filled('description') ? $request->string('description')->trim()->toString() : null);
    }

    public static function time(Request $request, string $issue, Access $access, IssueTimes $times, IssueReader $reader, User $user): IssueTime
    {
        $model = $access->issue($issue, $user);
        $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'minutes' => ['required', 'integer', 'min:1', 'max:1500'], 'note' => ['nullable', 'string', 'max:500'], 'job_role_id' => ['nullable', 'ulid']]);

        return $times->book($model, $reader->key($model), $request->string('date')->toString(), $request->integer('minutes'), $request->filled('note') ? $request->string('note')->trim()->toString() : null, $user,
            $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null);
    }

    /**
     * @return array{data: list<Row>, page: int, pages: int, total: int}
     *
     * @throws PqlError
     */
    public static function page(Request $request, Access $access, IssueReader $reader, User $user): array
    {
        $page = self::found($request, $access, $reader, $user)->paginate(50);

        return ['data' => $reader->rows($page->items()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()];
    }

    /**
     * The tasks due in a month and the days around it, or all that have days.
     *
     * @return array{data: list<Row>, page: int, pages: int, total: int, moves?: array<string, array<string, string>>}
     *
     * @throws PqlError
     */
    private static function overTime(Request $request, string $view, string $month, Access $access, IssueReader $reader, User $user): array
    {
        $first = CarbonImmutable::parse("{$month}-01", 'UTC');
        $query = self::found($request, $access, $reader, $user);
        match ($view) {
            'calendar' => $query->whereBetween('due_date', [$first->subDays(6)->toDateString(), $first->endOfMonth()->addDays(6)->toDateString()]),
            // As the board of a project: no epics, and what was done long ago is gone.
            'board' => app(IssueTypes::class)->ofLevels($query, -1, 0)
                ->where(fn (Builder $q) => app(Boards::class)->stillShown($q)),
            default => $query->where(fn (Builder $q) => $q->whereNotNull('due_date')->orWhereNotNull('start_date')),
        };
        $total = $query->count();
        if ($view === 'board' && $total > self::OVER_TIME) {
            // Where not all fit, the open ones come first and then the newest done ones.
            $open = (clone $query)->where('status_category', '!=', 'done')->limit(self::OVER_TIME)->get();
            $done = $query->where('status_category', 'done')->reorder()->orderByDesc('resolved_at')->orderByDesc('id')->limit(self::OVER_TIME - $open->count())->get();
            $found = $open->concat($done);
        } else {
            $found = $query->limit(self::OVER_TIME)->get();
        }

        return ['data' => $reader->rows($found), 'page' => 1, 'pages' => 1, 'total' => $total, ...($view === 'board' ? ['moves' => $reader->moves($found, $user)] : [])];
    }

    /**
     * The tasks a request asks for, in their order.
     *
     * @return Builder<Issue>
     *
     * @throws PqlError
     */
    public static function found(Request $request, Access $access, IssueReader $reader, User $user): Builder
    {
        $by = ['pql' => is_string($request->query('pql')) ? trim($request->query('pql')) : ''];
        foreach (self::FILTERS as $key) {
            $by[$key] = is_string($request->query($key)) ? $request->string($key)->limit(200, '')->toString() : '';
        }
        $query = $reader->filter($access->visible(Issue::query(), $user), $by, $user);
        [$column, $way] = self::SORTS[$request->string('sort')->toString()] ?? self::SORTS[($by['project'] ?? '') === '' ? 'updated' : 'rank'];

        $way = match ($request->query('dir')) {
            'asc' => 'asc', 'desc' => 'desc', default => $way,
        };
        // An order the query gives comes first. Without a date or a person last, on every database.
        match ($column) {
            'due_date' => $query->orderByRaw('case when due_date is null then 1 else 0 end')->orderBy($column, $way),
            // By what the words mean, not by their letters.
            'priority' => $query->orderBy(DB::raw("case priority when 'highest' then 0 when 'high' then 1 when 'normal' then 2 when 'low' then 3 else 4 end"), $way),
            'status_category' => $query->orderBy(DB::raw("case status_category when 'todo' then 0 when 'in_progress' then 1 else 2 end"), $way),
            'assignee_id' => $query->orderByRaw('case when assignee_id is null then 1 else 0 end')->orderBy(User::query()->select('name')->whereColumn('users.id', (new Issue)->qualifyColumn('assignee_id')), $way),
            // By the letters its task numbers begin with; within one, in the order they were made.
            'project_id' => $query->orderBy(WorkProject::query()->select('key')->whereColumn((new WorkProject)->qualifyColumn('project_id'), (new Issue)->qualifyColumn('project_id')), $way)->orderBy('no'),
            default => $query->orderBy($column, $way),
        };

        // The way of the index on updated_at, so that not all tasks are sorted for one page.
        return $query->orderBy('id', $column === 'updated_at' ? $way : 'asc');
    }

    public static function create(Request $request, string $project, Access $access, Issues $issues, User $user): Issue
    {
        $access->project($project, $user, 'work.create');
        [$values, $labels] = self::values($request, true);
        if (($values['assignee_id'] ?? null) !== null && $values['assignee_id'] !== $user->id) {
            abort_unless($access->may($user, 'work.assign', $project), 403);
        }

        return $issues->create($project, $values, $labels ?? [], $user, self::own($request) ?? []);
    }

    public static function change(Request $request, string $issue, Access $access, Issues $issues, User $user): Issue
    {
        $model = $access->issue($issue, $user);
        [$values, $labels] = self::values($request, false);
        $given = self::own($request);
        abort_unless(self::may($access, $model, $values, $labels !== null || $given !== null, $user), 403);

        return $issues->change($issue, $values, $labels, $request->filled('version') ? $request->integer('version') : null, $user, $given ?? []);
    }

    /**
     * May a person change these fields of a task: the fields of a row need the
     * right to edit, the assignee the right to assign.
     *
     * @param  Values  $values
     */
    private static function may(Access $access, Issue $model, array $values, bool $beyond, User $user): bool
    {
        $fields = array_keys($values);
        if ((array_diff($fields, ['assignee_id']) !== [] || $beyond) && ! $access->may($user, 'work.edit', $model->project_id)) {
            return false;
        }
        if (! in_array('assignee_id', $fields, true)) {
            return true;
        }
        // Whoever works on tasks may take one that nobody has, and give the own one back.
        $to = $values['assignee_id'] ?? null;
        $own = ($model->assignee_id === null && $to === $user->id) || ($model->assignee_id === $user->id && $to === null);

        return $access->may($user, 'work.assign', $model->project_id) || ($own && $access->may($user, 'work.transition', $model->project_id));
    }

    /**
     * A card dropped in another column and another row, with its place: one
     * request, and every part is checked before any is done.
     */
    public static function dropped(Request $request, string $issue, Access $access, Issues $issues, User $user): Issue
    {
        $model = $access->issue($issue, $user);
        $id = ['sometimes', 'nullable', 'string', 'ulid'];
        $given = $request->validate([
            'transition' => ['sometimes', 'nullable', 'string', 'max:40'], 'status' => ['sometimes', 'nullable', 'string', 'max:40'], 'comment' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'after' => $id, 'before' => $id, 'version' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'assignee_id' => $id, 'parent_id' => $id, 'priority' => ['sometimes', Rule::in(Issue::PRIORITIES)],
        ]);
        /** @var Values $row */
        $row = array_map(fn (mixed $value): ?string => is_scalar($value) ? strtolower((string) $value) : null, Arr::only($given, ['assignee_id', 'parent_id', 'priority']));
        $text = fn (string $key): ?string => isset($given[$key]) && is_string($given[$key]) && $given[$key] !== '' ? $given[$key] : null;
        $byStatus = $text('transition') === null;
        $how = $text($byStatus ? 'status' : 'transition');
        $placed = $text('after') !== null || $text('before') !== null;
        abort_unless(
            ($how === null || $access->may($user, 'work.transition', $model->project_id)) && (! $placed || $access->may($user, 'work.edit', $model->project_id)) && self::may($access, $model, $row, false, $user),
            403,
            __('work:errors.no_drop'),
        );

        return $issues->drop($issue, $row, $request->filled('version') ? $request->integer('version') : null, $how, $byStatus, $text('comment'), $text('after'), $text('before'), $user, fn (Issue $locked) => abort_unless(self::may($access, $locked, $row, false, $user), 403, __('work:errors.no_drop')));
    }

    public static function transition(Request $request, string $issue, Access $access, Issues $issues, User $user): Issue
    {
        $access->issue($issue, $user, 'work.transition');
        $request->validate(['transition' => ['required_without:status', 'string', 'max:40'], 'status' => ['required_without:transition', 'string', 'max:40'], 'comment' => ['nullable', 'string', 'max:10000']]);
        $byStatus = ! $request->filled('transition');

        return $issues->move($issue, $request->string($byStatus ? 'status' : 'transition')->toString(), $byStatus, $request->filled('comment') ? $request->string('comment')->toString() : null, $user);
    }

    public static function askApproval(Request $request, string $issue, Access $access, Issues $issues, User $user): void
    {
        $access->issue($issue, $user, 'work.transition');
        $request->validate(['transition' => ['required', 'string', 'max:40'], 'comment' => ['nullable', 'string', 'max:10000']]);
        $issues->askApproval($issue, $request->string('transition')->toString(), $request->filled('comment') ? $request->string('comment')->toString() : null, $user);
    }

    /** A new place, and with "sprint_id" a new sprint. */
    public static function place(Request $request, string $issue, Access $access, Issues $issues, User $user): Issue
    {
        $access->issue($issue, $user, 'work.edit');
        $request->validate(['after' => ['nullable', 'string', 'ulid'], 'before' => ['nullable', 'string', 'ulid'], 'sprint_id' => ['sometimes', 'nullable', 'string', 'ulid']]);
        $id = fn (string $key): ?string => $request->filled($key) ? $request->string($key)->lower()->toString() : null;
        if ($request->has('sprint_id')) {
            $issues->change($issue, ['sprint_id' => $id('sprint_id')], null, null, $user);
        }

        return $issues->rank($issue, $id('after'), $id('before'));
    }

    public static function dropComment(string $issue, string $comment, Access $access, Issues $issues, User $user): void
    {
        $model = $access->issue($issue, $user, 'work.comment');
        $issues->removeComment(IssueComment::query()->where('issue_id', $issue)->findOrFail($comment), $access->may($user, 'work.delete', $model->project_id), $user);
    }

    /** "other" is the number of a task, for example "PRO-12". */
    public static function connect(Request $request, string $issue, Access $access, Issues $issues, User $user): void
    {
        $model = $access->issue($issue, $user, 'work.edit');
        $request->validate(['kind' => ['required', Rule::in([...array_keys(IssueLink::KINDS), ...array_values(IssueLink::KINDS)])], 'other' => ['required', 'string', 'max:40']]);
        $other = null;
        if (preg_match('/^([a-z][a-z0-9]*)-(\d{1,9})\z/i', $request->string('other')->trim()->toString(), $m) === 1) {
            $project = WorkProject::query()->where('key', strtoupper($m[1]))->value('project_id');
            $other = $access->visible(Issue::query(), $user)->where('project_id', $project)->where('no', (int) $m[2])->first();
        }
        if ($other === null) {
            throw ValidationException::withMessages(['other' => __('work:errors.unknown')]);
        }
        $issues->link($model, $request->string('kind')->toString(), $other, $user);
    }

    public static function upload(Request $request, string $issue, Access $access, Issues $issues, User $user): IssueFile
    {
        $model = $access->issue($issue, $user, 'work.comment');
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $issues->attach($model, $file, $user);
    }

    public static function dropFile(string $issue, string $file, Access $access, Issues $issues, User $user): void
    {
        $model = $access->issue($issue, $user, 'work.comment');
        $issues->detach($model, IssueFile::query()->findOrFail($file), $access->may($user, 'work.edit', $model->project_id), $user);
    }

    public static function body(Request $request): string
    {
        $request->validate(['body' => ['required', 'string', 'max:10000']]);

        return $request->string('body')->trim()->toString();
    }

    /** @return array<array-key, mixed>|null fields of the company by id */
    public static function own(Request $request): ?array
    {
        $request->validate(['fields' => ['sometimes', 'array', 'max:200']]);

        return $request->has('fields') ? $request->array('fields') : null;
    }

    /** @return array{0: Values, 1: list<string>|null} only what the request names */
    public static function values(Request $request, bool $new): array
    {
        $id = ['sometimes', 'nullable', 'string', 'ulid'];
        $given = Validator::make($request->all(), [
            'title' => [$new ? 'required' : 'sometimes', 'string', 'max:255'], 'description' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'issue_type_id' => [$new ? 'required' : 'sometimes', 'string', 'ulid'], 'priority' => ['sometimes', Rule::in(Issue::PRIORITIES)],
            'parent_id' => $id, 'assignee_id' => $id, 'reporter_id' => ['sometimes', 'string', 'ulid'], 'work_package_id' => $id, 'sprint_id' => $id, 'release_id' => $id,
            'points' => ['sometimes', 'nullable', 'numeric', 'decimal:0,1', 'min:0', 'max:9999'], 'estimate_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:6000000'],
            'size' => ['sometimes', 'nullable', Rule::in(Issue::SIZES)],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'labels' => ['sometimes', 'list', 'max:50'], 'labels.*' => ['string', 'max:40'],
        ], [], ['title' => __('work:field.title'), 'parent_id' => __('work:field.parent')])->validate();
        $labels = null;
        $values = [];
        foreach ($given as $key => $value) {
            if ($key === 'labels') {
                $labels = array_values(array_filter(is_array($value) ? $value : [], is_string(...)));
            } elseif (is_string($value) && str_ends_with((string) $key, '_id')) {
                // An identifier in capitals is the same identifier; stored ones are lower case.
                $values[(string) $key] = strtolower($value);
            } else {
                $values[(string) $key] = $key === 'estimate_minutes' && is_numeric($value) ? (int) $value : (is_scalar($value) ? (string) $value : null);
            }
        }

        /** @var Values $values */
        return [$values, $labels];
    }
}
