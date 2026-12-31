<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\Strings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Board;
use Modules\Work\Domain\Boards;
use Modules\Work\Domain\Bulk;
use Modules\Work\Domain\Checks;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Filters;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueLink;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueSheet;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueTimes;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\Pql\PqlWords;
use Modules\Work\Domain\Sprints;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NULLABLE = ['type' => ['string', 'null']];

    private const array TIMER = ['type' => 'object', 'required' => ['here', 'started_at'], 'description' => 'The running timer of the token user; "here" is false when it runs on another task or on a work package.', 'properties' => ['here' => ['type' => 'boolean'], 'started_at' => ['type' => 'string', 'format' => 'date-time']]];

    private const array TEXTS = ['type' => 'array', 'items' => self::TEXT];

    private const array NAMED = ['type' => ['object', 'null'], 'properties' => ['id' => self::TEXT, 'name' => self::TEXT]];

    private const array LIST = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT]]];

    // "away" is the last day of an approved absence that covers today, for those who may see it.
    private const array PEOPLE = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'away' => ['type' => ['string', 'null'], 'format' => 'date'], 'told' => ['type' => 'boolean', 'description' => 'Whether the person may see the tasks of the project, and so hears of a mention.']]]];

    private const array SIZE = ['type' => ['string', 'null'], 'enum' => [...Issue::SIZES, null], 'description' => 'A rough estimate for products that count in sizes. Read only where the token user sees products.'];

    private const array ROW = ['type' => 'object', 'required' => ['id', 'key', 'title', 'project_id', 'status', 'category', 'version'], 'properties' => [
        'id' => self::TEXT, 'key' => self::TEXT, 'title' => self::TEXT, 'project_id' => self::TEXT, 'project' => self::TEXT, 'type_id' => self::TEXT, 'type' => self::TEXT, 'level' => ['type' => 'integer'], 'parent_id' => self::NULLABLE,
        'status' => self::TEXT, 'status_name' => self::TEXT, 'category' => ['type' => 'string', 'enum' => ['todo', 'in_progress', 'done']], 'column' => self::TEXT, 'priority' => ['type' => 'string', 'enum' => Issue::PRIORITIES],
        'assignee' => self::NAMED, 'sprint_id' => self::NULLABLE, 'release' => [...self::NAMED, 'description' => 'The release of a product. Missing where the token user sees no releases.'], 'points' => self::NULLABLE, 'size' => self::SIZE, 'estimate_minutes' => ['type' => ['integer', 'null']], 'due_date' => self::NULLABLE, 'labels' => self::TEXTS, 'checks' => ['type' => ['object', 'null'], 'properties' => ['done' => ['type' => 'integer'], 'total' => ['type' => 'integer']]], 'updated_at' => self::TEXT, 'version' => ['type' => 'integer'],
    ]];

    private const array ROWS = ['type' => 'array', 'items' => self::ROW];

    private const array DETAILS = ['type' => 'object', 'required' => ['id', 'key', 'title', 'status', 'transitions'], 'properties' => [
        ...self::ROW['properties'], 'description' => self::NULLABLE, 'reporter' => self::NAMED, 'start_date' => self::NULLABLE, 'created_at' => self::TEXT, 'resolved_at' => self::NULLABLE, 'work_package' => self::NAMED, 'sprint' => self::NAMED,
        'idea' => ['type' => ['object', 'null'], 'description' => 'The idea of a product the task was made of, with its votes and how many customers asked. Missing where the token user sees no products.', 'properties' => ['name' => self::TEXT, 'votes' => ['type' => 'integer'], 'customers' => ['type' => 'integer'], 'href' => self::TEXT]],
        'initiative' => ['type' => ['object', 'null'], 'description' => 'The initiative of a product that holds the task or its epic. Missing where the token user sees no products.', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'href' => self::TEXT]],
        'parent' => ['type' => ['object', 'null'], 'properties' => ['id' => self::TEXT, 'key' => self::TEXT, 'title' => self::TEXT]], 'children' => self::ROWS,
        'transitions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => self::TEXT, 'name' => self::TEXT, 'to' => self::TEXT, 'comment' => ['type' => 'boolean'], 'approval' => [...self::NULLABLE, 'description' => '\"ask\": it needs an approval that can be asked for; \"off\": it needs one, and nobody can be asked.'], 'missing' => self::TEXTS]]],
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'kind' => self::TEXT, 'issue' => self::ROW]]],
        'comments' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'author' => self::TEXT, 'body' => self::TEXT, 'at' => self::TEXT, 'edited' => ['type' => 'boolean'], 'own' => ['type' => 'boolean']]]],
        'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'bytes' => ['type' => 'integer'], 'by' => self::TEXT, 'at' => self::TEXT, 'own' => ['type' => 'boolean']]]],
        'history' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['at' => self::TEXT, 'by' => self::TEXT, 'rule' => [...self::NULLABLE, 'description' => 'Name of the rule that made the change, on behalf of "by".'], 'run' => [...self::NULLABLE, 'description' => 'Where the user can read what that rule did; null without the right, or when the run is deleted.'], 'field' => self::TEXT, 'name' => self::NULLABLE, 'old' => self::NULLABLE, 'new' => self::NULLABLE]]],
        'time' => ['type' => 'object', 'properties' => ['minutes' => ['type' => 'integer'], 'book' => ['type' => 'boolean'], 'today' => self::TEXT, 'hint' => [...self::NULLABLE, 'description' => 'Who else reads a note on this time.'], 'timer' => [...self::TIMER, 'type' => ['object', 'null']], 'roles' => [...self::LIST, 'description' => 'The job roles of the token user to choose from when booking, the one taken where none is said first; empty without a choice.'], 'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'day' => self::TEXT, 'person' => self::TEXT, 'minutes' => ['type' => 'integer'], 'note' => self::NULLABLE, 'own' => ['type' => 'boolean']]]]]],
        'fields' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'kind' => self::TEXT, 'values' => self::TEXTS, 'text' => self::TEXT]]],
        'checklist' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'text' => self::TEXT, 'done' => ['type' => 'boolean']]]],
        'watching' => ['type' => 'boolean'], 'watchers' => self::TEXTS, 'may' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
    ]];

    private const array FIELDS = [
        'title' => self::TEXT, 'description' => self::NULLABLE, 'issue_type_id' => self::TEXT, 'parent_id' => self::NULLABLE, 'priority' => ['type' => 'string', 'enum' => Issue::PRIORITIES], 'assignee_id' => self::NULLABLE, 'reporter_id' => self::TEXT,
        'work_package_id' => self::NULLABLE, 'sprint_id' => self::NULLABLE, 'release_id' => self::NULLABLE, 'points' => ['type' => ['number', 'null']], 'size' => self::SIZE, 'estimate_minutes' => ['type' => ['integer', 'null']], 'start_date' => self::NULLABLE, 'due_date' => self::NULLABLE, 'labels' => self::TEXTS,
        'fields' => ['type' => 'object', 'description' => 'Own fields of the company by id: a text, a number, a date, the id of a choice or a person, or a list of ids; null empties one.', 'additionalProperties' => true],
    ];

    private const array LOOK = ['type' => ['object', 'null'], 'description' => 'How the task list looks and what its fields narrow it to, as in its address: view (board, calendar or timeline), columns (separated by commas), sort, dir and the filters of GET /tasks. Left out of a change, it stays as it is.', 'additionalProperties' => self::TEXT];

    private const array FILTER = ['type' => 'object', 'required' => ['name', 'shared'], 'properties' => ['name' => self::TEXT, 'pql' => [...self::NULLABLE, 'description' => 'May be empty when "look" is given.'], 'shared' => ['type' => 'boolean'], 'look' => self::LOOK]];

    private const array FIELD = ['type' => 'object', 'required' => ['name', 'kind', 'required', 'active'], 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'kind' => ['type' => 'string', 'enum' => CustomField::KINDS], 'required' => ['type' => 'boolean'], 'active' => ['type' => 'boolean'], 'options' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['name'], 'properties' => ['id' => self::NULLABLE, 'name' => self::TEXT, 'active' => ['type' => 'boolean']]]], 'project_ids' => ['type' => ['array', 'null'], 'items' => self::TEXT], 'type_ids' => ['type' => ['array', 'null'], 'items' => self::TEXT]]];

    private const array SUM = ['type' => ['object', 'null'], 'properties' => ['points' => ['type' => 'number'], 'count' => ['type' => 'integer']]];

    private const array SPRINT_FIELDS = ['id' => self::TEXT, 'name' => self::TEXT, 'goal' => self::NULLABLE, 'state' => ['type' => 'string', 'enum' => ['planned', 'active', 'closed']], 'start_date' => self::NULLABLE, 'end_date' => self::NULLABLE, 'plan' => self::SUM];

    private const array SPRINT = ['type' => 'object', 'required' => ['id', 'name', 'state'], 'properties' => self::SPRINT_FIELDS];

    private const array SPRINT_INPUT = ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => self::TEXT, 'goal' => self::NULLABLE, 'start_date' => self::NULLABLE, 'end_date' => self::NULLABLE]];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    private const array ID = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => self::TEXT]];

    private const array TYPE = ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'level' => ['type' => 'integer', 'enum' => IssueTypes::LEVELS], 'workflow_id' => self::TEXT, 'active' => ['type' => 'boolean']]];

    private const array COLUMN = ['type' => 'object', 'required' => ['name', 'statuses'], 'properties' => ['name' => self::TEXT, 'statuses' => self::TEXTS, 'limit' => ['type' => ['integer', 'null']], 'category' => self::TEXT]];

    private const array SETTINGS = ['type' => 'object', 'required' => ['key'], 'properties' => ['key' => self::TEXT, 'types' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'enabled' => ['type' => 'boolean'], 'workflow_id' => self::NULLABLE]]]]];

    #[ApiOperation(summary: 'Tasks of all projects the token user sees, 50 per page. Query: page, sort (rank, updated, created, due, title, priority, status, assignee, project), dir (asc or desc), pql (a query such as status = Open AND due < today() ORDER BY priority), project, q (words or a number such as PRO-12), state (open, todo, in_progress, done), assignee (me, none or an id), type, priority, label, sprint (none or an id), parent, due (overdue, week: until Sunday, none), due_from and due_to (YYYY-MM-DD, both days included), created_from, created_to, updated_from and updated_to (the same, in the days of the company), reporter (me or an id).', scope: 'work:read', permission: 'work.view', response: ['type' => 'object', 'required' => ['data', 'page', 'pages', 'total'], 'properties' => ['data' => self::ROWS, 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'total' => ['type' => 'integer']]], tag: 'work')]
    public function index(Request $request, Access $access, IssueReader $reader): JsonResponse
    {
        try {
            return response()->json(IssueController::page($request, $access, $reader, $this->currentUser($request)));
        } catch (PqlError $e) {
            throw ValidationException::withMessages(['pql' => $e->getMessage()]);
        }
    }

    #[ApiOperation(summary: 'The same tasks as a file, at most 10,000. Query: format (xlsx or csv) and what narrows the list. The export is audited.', scope: 'work:read', permission: 'work.view', response: ['type' => 'string', 'format' => 'binary'], tag: 'work')]
    public function export(Request $request, Access $access, IssueReader $reader, IssueSheet $sheet, AuditLog $audit, Strings $strings): Response
    {
        try {
            return SearchController::file($request, $access, $reader, $sheet, $audit, $strings, $this->currentUser($request));
        } catch (PqlError $e) {
            throw ValidationException::withMessages(['pql' => $e->getMessage()]);
        }
    }

    #[ApiOperation(summary: 'Make the same change on up to 200 tasks. Each is changed for itself; "refused" says which were not and why. shift_days (-365 to 365) moves the start and due date of each task from its own; not together with start_date or due_date.', scope: 'work:write', permission: 'work.bulk_edit', response: ['type' => 'object', 'required' => ['changed', 'refused'], 'properties' => ['changed' => ['type' => 'integer'], 'refused' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => self::TEXT, 'why' => self::TEXT]]]]], request: ['type' => 'object', 'required' => ['ids'], 'properties' => ['ids' => self::TEXTS, 'status' => self::NULLABLE, 'assignee_id' => self::NULLABLE, 'priority' => self::TEXT, 'sprint_id' => self::NULLABLE, 'release_id' => self::NULLABLE, 'shift_days' => ['type' => ['integer', 'null']], 'start_date' => self::NULLABLE, 'due_date' => self::NULLABLE, 'work_package_id' => self::NULLABLE, 'issue_type_id' => self::TEXT, 'add_labels' => self::TEXTS, 'remove_labels' => self::TEXTS]], tag: 'work')]
    public function bulk(Request $request, Bulk $bulk): JsonResponse
    {
        return response()->json(SearchController::many($request, $bulk, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Kept queries: the own ones and those others share.', scope: 'work:read', permission: 'work.view', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'pql' => self::TEXT, 'shared' => ['type' => 'boolean'], 'own' => ['type' => 'boolean'], 'tile' => ['type' => 'boolean'], 'look' => self::LOOK]]]]], tag: 'work')]
    public function filters(Request $request, Filters $filters): JsonResponse
    {
        return response()->json(['data' => $filters->of($this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Keep a query.', scope: 'work:write', permission: 'work.view', response: self::ID, status: 201, request: self::FILTER, tag: 'work')]
    public function storeFilter(Request $request, Filters $filters): JsonResponse
    {
        return response()->json(['id' => SearchController::keep($request, null, $filters, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change an own kept query.', scope: 'work:write', permission: 'work.view', response: self::ID, request: self::FILTER, tag: 'work')]
    public function updateFilter(Request $request, string $filter, Filters $filters): JsonResponse
    {
        return response()->json(['id' => SearchController::keep($request, $filter, $filters, $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'Delete an own kept query.', scope: 'work:write', permission: 'work.view', response: self::DONE, tag: 'work')]
    public function destroyFilter(Request $request, string $filter, Filters $filters): JsonResponse
    {
        $filters->delete($filter, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'A task with everything on it: ways to go on, parts, links, comments, files and history.', scope: 'work:read', permission: 'work.view', response: self::DETAILS, tag: 'work')]
    public function show(Request $request, string $issue, Access $access, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details($access->issue($issue, $user), $user));
    }

    #[ApiOperation(summary: 'What a task of a project can have: types, people, work packages, sprints, parents and labels. A token also needs absences:read to learn who is away.', scope: 'work:read', permission: 'work.view', response: ['type' => 'object', 'properties' => ['types' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'level' => ['type' => 'integer'], 'standard' => self::NULLABLE]]], 'statuses' => self::LIST, 'people' => self::PEOPLE, 'packages' => self::LIST, 'sprints' => self::LIST, 'parents' => self::LIST, 'labels' => self::TEXTS, 'priorities' => self::TEXTS, 'fields' => ['type' => 'array', 'items' => self::FIELD]]], tag: 'work')]
    public function options(Request $request, string $project, Access $access, IssueReader $reader): JsonResponse
    {
        $access->project($project, $this->currentUser($request));

        return response()->json($reader->options($project));
    }

    #[ApiOperation(summary: 'Create a task in a project.', scope: 'work:write', permission: 'work.create', response: self::DETAILS, status: 201, request: ['type' => 'object', 'required' => ['title', 'issue_type_id'], 'properties' => self::FIELDS], tag: 'work')]
    public function store(Request $request, string $project, Access $access, Issues $issues, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details(IssueController::create($request, $project, $access, $issues, $user), $user), 201);
    }

    #[ApiOperation(summary: 'Change fields of a task; fields left out stay. With "version" the change is refused when somebody else was faster.', scope: 'work:write', permission: 'work.edit', response: self::DETAILS, request: ['type' => 'object', 'properties' => [...self::FIELDS, 'version' => ['type' => 'integer']]], tag: 'work')]
    public function update(Request $request, string $issue, Access $access, Issues $issues, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details(IssueController::change($request, $issue, $access, $issues, $user), $user));
    }

    #[ApiOperation(summary: 'Move a task on: by the key of a transition, or by the status to get to.', scope: 'work:write', permission: 'work.transition', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['transition' => self::TEXT, 'status' => self::TEXT, 'comment' => self::NULLABLE]], tag: 'work')]
    public function move(Request $request, string $issue, Access $access, Issues $issues, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details(IssueController::transition($request, $issue, $access, $issues, $user), $user));
    }

    #[ApiOperation(summary: 'Ask for the approval a transition needs ("approval": "ask"). A rule says who approves; after the last yes the task moves by itself. 422 when nobody can be asked or an approval waits already.', scope: 'work:write', permission: 'work.transition', response: self::DETAILS, request: ['type' => 'object', 'required' => ['transition'], 'properties' => ['transition' => self::TEXT, 'comment' => self::NULLABLE]], tag: 'work')]
    public function ask(Request $request, string $issue, Access $access, Issues $issues, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);
        IssueController::askApproval($request, $issue, $access, $issues, $user);

        return response()->json($reader->details(Issue::query()->findOrFail($issue), $user));
    }

    #[ApiOperation(summary: 'Put a task after or before another one in the order of the project, and with "sprint_id" into a sprint or back to the backlog (null).', scope: 'work:write', permission: 'work.edit', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['after' => self::NULLABLE, 'before' => self::NULLABLE, 'sprint_id' => self::NULLABLE]], tag: 'work')]
    public function rank(Request $request, string $issue, Access $access, Issues $issues, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details(IssueController::place($request, $issue, $access, $issues, $user), $user));
    }

    #[ApiOperation(summary: 'Drop a card of a board: another status (by "transition" or "status"), another row ("assignee_id", "priority" or "parent_id") and another place ("after" or "before") in one request. All or nothing: if the workflow, the permissions or the version refuse a part, nothing is changed and the error names the reason (422, or 403 when a part is not permitted).', scope: 'work:write', permission: 'work.transition', response: self::DETAILS, request: ['type' => 'object', 'properties' => ['transition' => self::TEXT, 'status' => self::TEXT, 'comment' => self::NULLABLE, 'assignee_id' => self::NULLABLE, 'priority' => self::TEXT, 'parent_id' => self::NULLABLE, 'after' => self::NULLABLE, 'before' => self::NULLABLE, 'version' => ['type' => 'integer']]], tag: 'work')]
    public function drop(Request $request, string $issue, Access $access, Issues $issues, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($reader->details(IssueController::dropped($request, $issue, $access, $issues, $user), $user));
    }

    #[ApiOperation(summary: 'Delete a task without parts.', scope: 'work:write', permission: 'work.delete', response: self::DONE, tag: 'work')]
    public function destroy(Request $request, string $issue, Access $access, Issues $issues): JsonResponse
    {
        $user = $this->currentUser($request);
        $access->issue($issue, $user, 'work.delete');
        $issues->delete($issue, $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'The tasks deleted in a project in the last 90 days, the last one first, 50 on a page ("page"), with who deleted them.', scope: 'work:read', permission: 'work.delete', response: ['type' => 'object', 'required' => ['tasks', 'page', 'pages'], 'properties' => ['tasks' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'key', 'title', 'by', 'at'], 'properties' => ['id' => ['type' => 'string'], 'key' => ['type' => 'string'], 'title' => ['type' => 'string'], 'by' => ['type' => ['string', 'null']], 'at' => ['type' => ['string', 'null'], 'format' => 'date-time']]]], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer']]], tag: 'work')]
    public function deleted(Request $request, string $project, Access $access): JsonResponse
    {
        $access->project($project, $this->currentUser($request), 'work.delete');

        return response()->json(IssueController::deletedRows($project));
    }

    #[ApiOperation(summary: 'Bring back a task deleted in the last 90 days, with its number, comments, files and links. When the task above it is gone, it stands on its own.', scope: 'work:write', permission: 'work.delete', response: self::DONE, tag: 'work')]
    public function restore(Request $request, string $issue, Access $access, Issues $issues): JsonResponse
    {
        $user = $this->currentUser($request);
        $issues->restore($access->deleted($issue, $user), $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Put a point on the checklist of a task, at most 100.', scope: 'work:write', permission: 'work.edit', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['text'], 'properties' => ['text' => self::TEXT]], tag: 'work')]
    public function addCheck(Request $request, string $issue, Access $access, Checks $checks): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = $access->issue($issue, $user, 'work.edit');

        return response()->json(['id' => $checks->add($model, IssueController::checkData($request, true)['text'] ?? '', $user)->id], 201);
    }

    #[ApiOperation(summary: 'Tick a point of a checklist off, or change its words.', scope: 'work:write', permission: 'work.edit', response: self::DONE, request: ['type' => 'object', 'properties' => ['text' => self::TEXT, 'done' => ['type' => 'boolean']]], tag: 'work')]
    public function updateCheck(Request $request, string $issue, string $check, Access $access, Checks $checks): JsonResponse
    {
        $user = $this->currentUser($request);
        $checks->change($access->issue($issue, $user, 'work.edit'), $check, IssueController::checkData($request, false), $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Take a point off a checklist.', scope: 'work:write', permission: 'work.edit', response: self::DONE, tag: 'work')]
    public function removeCheck(Request $request, string $issue, string $check, Access $access, Checks $checks): JsonResponse
    {
        $user = $this->currentUser($request);
        $checks->remove($access->issue($issue, $user, 'work.edit'), $check, $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Set the display of a board that everybody in the project starts with; null for none.', scope: 'work:write', permission: 'work.boards.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['view'], 'properties' => ['view' => ['type' => ['object', 'null']]]], tag: 'work')]
    public function shareBoardView(Request $request, string $project, Access $access, Boards $boards): JsonResponse
    {
        BoardController::share($request, $project, $access, $boards, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Write a comment. "@Name Surname" tells a member of the project.', scope: 'work:write', permission: 'work.comment', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['body'], 'properties' => ['body' => self::TEXT]], tag: 'work')]
    public function comment(Request $request, string $issue, Access $access, Issues $issues): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(['id' => $issues->comment($access->issue($issue, $user, 'work.comment'), IssueController::body($request), $user)->id], 201);
    }

    #[ApiOperation(summary: 'Watch a task, or stop watching it. Who watches is told about changes.', scope: 'work:write', permission: 'work.view', response: self::DONE, request: ['type' => 'object', 'required' => ['watching'], 'properties' => ['watching' => ['type' => 'boolean']]], tag: 'work')]
    public function watch(Request $request, string $issue, Access $access, Issues $issues): JsonResponse
    {
        IssueController::keepWatch($request, $issue, $access, $issues, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Change an own comment.', scope: 'work:write', permission: 'work.comment', response: self::DONE, request: ['type' => 'object', 'required' => ['body'], 'properties' => ['body' => self::TEXT]], tag: 'work')]
    public function editComment(Request $request, string $issue, string $comment, Access $access, Issues $issues): JsonResponse
    {
        IssueController::changeComment($request, $issue, $comment, $access, $issues, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Delete an own comment, or any with the permission to delete tasks.', scope: 'work:write', permission: 'work.comment', response: self::DONE, tag: 'work')]
    public function removeComment(Request $request, string $issue, string $comment, Access $access, Issues $issues): JsonResponse
    {
        IssueController::dropComment($issue, $comment, $access, $issues, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Take a former title, description or own text out of the history of a task for good.', scope: 'work:write', permission: 'work.delete', response: self::DONE, tag: 'work')]
    public function emptyEvent(Request $request, string $issue, string $event, Access $access, Issues $issues): JsonResponse
    {
        $user = $this->currentUser($request);
        $issues->emptyEvent($access->issue($issue, $user, 'work.delete'), $event, $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Link a task with another one, named by its number (PRO-12).', scope: 'work:write', permission: 'work.edit', response: self::DONE, request: ['type' => 'object', 'required' => ['kind', 'other'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['blocks', 'blocked_by', 'duplicates', 'duplicated_by', 'relates']], 'other' => self::TEXT]], tag: 'work')]
    public function link(Request $request, string $issue, Access $access, Issues $issues): JsonResponse
    {
        IssueController::connect($request, $issue, $access, $issues, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Remove a link.', scope: 'work:write', permission: 'work.edit', response: self::DONE, tag: 'work')]
    public function unlink(Request $request, string $issue, string $link, Access $access, Issues $issues): JsonResponse
    {
        $user = $this->currentUser($request);
        $issues->unlink($access->issue($issue, $user, 'work.edit'), IssueLink::query()->findOrFail($link), $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Own fields of the company on its tasks.', scope: 'work:read', permission: 'work.custom_fields.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::FIELD]]], tag: 'work')]
    public function fields(Fields $fields): JsonResponse
    {
        return response()->json(['data' => FieldController::rows($fields)]);
    }

    #[ApiOperation(summary: 'Add an own field. Without "project_ids" or "type_ids" it is asked for everywhere.', scope: 'work:write', permission: 'work.custom_fields.manage', response: self::ID, status: 201, request: self::FIELD, tag: 'work')]
    public function storeField(Request $request, Fields $fields, PqlWords $words): JsonResponse
    {
        return response()->json(['id' => $fields->save(null, FieldController::data($request, $words), $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change an own field. Its kind stays; choices left out are no longer offered, but stay in the tasks that have them.', scope: 'work:write', permission: 'work.custom_fields.manage', response: self::ID, request: self::FIELD, tag: 'work')]
    public function updateField(Request $request, string $field, Fields $fields, PqlWords $words): JsonResponse
    {
        return response()->json(['id' => $fields->save($field, FieldController::data($request, $words), $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'Book own time on a task. It goes into the timesheet of the token user on the work package of the task, or of the one above it.', scope: 'work:write', permission: 'timesheets.book', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['date', 'minutes'], 'properties' => ['date' => ['type' => 'string', 'format' => 'date'], 'minutes' => ['type' => 'integer'], 'note' => self::NULLABLE, 'job_role_id' => ['type' => ['string', 'null'], 'description' => 'For a person with several job roles in the project; left out, the first of time.roles of the task.']]], tag: 'work')]
    public function book(Request $request, string $issue, Access $access, IssueTimes $times, IssueReader $reader): JsonResponse
    {
        return response()->json(['id' => IssueController::time($request, $issue, $access, $times, $reader, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Start the timer of the token user on a task. There is only one timer: a running one is stopped and booked first, and 422 says when that time cannot be booked. Needs the scope timesheets:write too.', scope: 'work:write', permission: 'timesheets.book', response: ['type' => 'object', 'required' => ['timer'], 'properties' => ['timer' => self::TIMER]], request: ['type' => 'object', 'properties' => ['job_role_id' => ['type' => ['string', 'null'], 'description' => 'For a person with several job roles in the project; left out, the first of time.roles of the task when the timer stops.']]], tag: 'work')]
    public function startTimer(Request $request, string $issue, Access $access, IssueTimes $times, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(['timer' => $times->timer(IssueController::timerOn($request, $issue, $access, $times, $reader, $user)[0], $user)]);
    }

    #[ApiOperation(summary: 'Stop the timer that runs on this task and book its time on the task and in the timesheet, per local day. 422 when it does not run here, or when its time cannot be booked; then it goes on. The description takes 500 characters. Needs the scope timesheets:write too.', scope: 'work:write', permission: 'timesheets.book', response: ['type' => 'object', 'required' => ['minutes'], 'properties' => ['minutes' => ['type' => 'integer']]], request: ['type' => 'object', 'properties' => ['description' => self::NULLABLE]], tag: 'work')]
    public function stopTimer(Request $request, string $issue, Access $access, IssueTimes $times): JsonResponse
    {
        return response()->json(['minutes' => IssueController::timerOff($request, $issue, $access, $times, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Take own time back from a task and the timesheet, as long as it was not submitted.', scope: 'work:write', permission: 'timesheets.book', response: self::DONE, tag: 'work')]
    public function removeTime(Request $request, string $issue, string $time, Access $access, IssueTimes $times): JsonResponse
    {
        $user = $this->currentUser($request);
        $access->issue($issue, $user);
        $times->remove(IssueTime::query()->where('issue_id', $issue)->findOrFail($time), $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Attach a file (multipart/form-data, field "file", up to 25 MB).', scope: 'work:write', permission: 'work.comment', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], tag: 'work')]
    public function attach(Request $request, string $issue, Access $access, Issues $issues): JsonResponse
    {
        return response()->json(['id' => IssueController::upload($request, $issue, $access, $issues, $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'A file of a task as a download. 403 while the virus scan has it locked.', scope: 'work:read', permission: 'work.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'work')]
    public function file(Request $request, string $issue, string $file, Access $access, FileStore $files): StreamedResponse
    {
        return IssueController::stored($request, $issue, $file, $access, $files, $this->currentUser($request));
    }

    #[ApiOperation(summary: 'Remove an own file, or any with the permission to edit tasks.', scope: 'work:write', permission: 'work.comment', response: self::DONE, tag: 'work')]
    public function detach(Request $request, string $issue, string $file, Access $access, Issues $issues): JsonResponse
    {
        IssueController::dropFile($issue, $file, $access, $issues, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'The board of a project: columns, cards and the active sprint of a Scrum board.', scope: 'work:read', permission: 'work.view', response: ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => Board::KINDS], 'columns' => ['type' => 'array', 'items' => self::COLUMN], 'cards' => self::ROWS, 'parents' => self::LIST, 'sprint' => ['type' => ['object', 'null'], 'properties' => self::SPRINT_FIELDS], 'done_days' => ['type' => 'integer'], 'view' => ['type' => ['object', 'null']], 'may' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]]], tag: 'work')]
    public function board(Request $request, string $project, Access $access, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);
        $access->project($project, $user);

        return response()->json($reader->board($project, $user));
    }

    #[ApiOperation(summary: 'Set the kind and the columns of a board; no columns means one per status. A status is written as "workflow.status".', scope: 'work:write', permission: 'work.boards.manage', response: self::DONE, request: ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => Board::KINDS], 'columns' => ['type' => ['array', 'null'], 'items' => self::COLUMN], 'done_days' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 365]]], tag: 'work')]
    public function saveBoard(Request $request, string $project, Access $access, Boards $boards): JsonResponse
    {
        BoardController::columns($request, $project, $access, $boards, $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Sprints that are not closed, and the tasks in them and in the backlog, in their order. "hours" are the minutes of the team in the sprint, with (free) and without (full) absences.', scope: 'work:read', permission: 'work.view', response: ['type' => 'object', 'properties' => ['sprints' => ['type' => 'array', 'items' => [...self::SPRINT, 'properties' => [...self::SPRINT_FIELDS, 'hours' => ['type' => ['object', 'null'], 'properties' => ['full' => ['type' => 'integer'], 'free' => ['type' => 'integer']]]]]], 'issues' => self::ROWS, 'may' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]]], tag: 'work')]
    public function backlog(Request $request, string $project, Access $access, IssueReader $reader): JsonResponse
    {
        $user = $this->currentUser($request);
        $access->project($project, $user);

        return response()->json($reader->backlog($project, $user));
    }

    #[ApiOperation(summary: 'Burndown of a sprint ("sprint", default the active or the last one), velocity of the last eight, and the flow of the last twelve weeks: tasks done per week and median lead and cycle days per type.', scope: 'work:read', permission: 'work.view', response: ['type' => 'object', 'properties' => [
        'sprints' => ['type' => 'array', 'items' => self::SPRINT],
        'sprint' => ['type' => ['object', 'null'], 'properties' => [...self::SPRINT_FIELDS, 'result' => ['type' => ['object', 'null'], 'properties' => ['done' => self::SUM, 'left' => self::SUM]], 'days' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['day' => self::TEXT, 'points' => ['type' => 'number'], 'count' => ['type' => 'integer']]]]]],
        'velocity' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => self::TEXT, 'planned' => self::SUM, 'done' => self::SUM]]],
        'flow' => ['type' => 'object', 'properties' => [
            'weeks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['week' => self::TEXT, 'done' => ['type' => 'integer']]]],
            'types' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => self::TEXT, 'done' => ['type' => 'integer'], 'lead_days' => ['type' => 'number'], 'cycle_days' => ['type' => ['number', 'null']]]]],
            'stages' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['week' => self::TEXT, 'todo' => ['type' => 'integer'], 'in_progress' => ['type' => 'integer'], 'done' => ['type' => 'integer']]]],
            'points' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => self::TEXT, 'title' => self::TEXT, 'day' => self::TEXT, 'lead_days' => ['type' => 'number'], 'cycle_days' => ['type' => ['number', 'null']]]]],
        ]],
    ]], tag: 'work')]
    public function reports(Request $request, string $project, Access $access, Sprints $sprints): JsonResponse
    {
        $access->project($project, $this->currentUser($request));

        return response()->json(BoardController::figures($request, $project, $sprints));
    }

    #[ApiOperation(summary: 'Plan a sprint.', scope: 'work:write', permission: 'work.sprints.manage', response: self::SPRINT, status: 201, request: self::SPRINT_INPUT, tag: 'work')]
    public function storeSprint(Request $request, string $project, Access $access, Sprints $sprints): JsonResponse
    {
        $user = $this->currentUser($request);
        $access->project($project, $user, 'work.sprints.manage');

        return response()->json(IssueReader::sprint($sprints->save($project, null, BoardController::sprintData($request), $user)), 201);
    }

    #[ApiOperation(summary: 'Change a sprint that is not closed.', scope: 'work:write', permission: 'work.sprints.manage', response: self::SPRINT, request: self::SPRINT_INPUT, tag: 'work')]
    public function updateSprint(Request $request, string $sprint, Access $access, Sprints $sprints): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = BoardController::sprint($sprint, $access, $user);

        return response()->json(IssueReader::sprint($sprints->save($model->project_id, $model, BoardController::sprintData($request), $user)));
    }

    #[ApiOperation(summary: 'Start a planned sprint today; a project has one active sprint at a time.', scope: 'work:write', permission: 'work.sprints.manage', response: self::DONE, tag: 'work')]
    public function startSprint(Request $request, string $sprint, Access $access, Sprints $sprints): JsonResponse
    {
        $user = $this->currentUser($request);
        $sprints->start(BoardController::sprint($sprint, $access, $user)->id, $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Close the active sprint; open tasks go to the planned sprint "next", else back to the backlog.', scope: 'work:write', permission: 'work.sprints.manage', response: self::DONE, request: ['type' => 'object', 'properties' => ['next' => self::NULLABLE]], tag: 'work')]
    public function closeSprint(Request $request, string $sprint, Access $access, Sprints $sprints): JsonResponse
    {
        $user = $this->currentUser($request);
        $sprints->close(BoardController::sprint($sprint, $access, $user)->id, BoardController::next($request), $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Delete a planned sprint; its tasks go back to the backlog.', scope: 'work:write', permission: 'work.sprints.manage', response: self::DONE, tag: 'work')]
    public function destroySprint(Request $request, string $sprint, Access $access, Sprints $sprints): JsonResponse
    {
        $user = $this->currentUser($request);
        $sprints->delete(BoardController::sprint($sprint, $access, $user)->id, $user);

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'The types of tasks of the company.', scope: 'work:read', permission: 'work.issue_types.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::TYPE]]], tag: 'work')]
    public function types(IssueTypes $types): JsonResponse
    {
        return response()->json(['data' => SettingsController::rows($types)]);
    }

    #[ApiOperation(summary: 'Add a type. Level 1 holds others (epic), 0 is work, -1 is a part of it.', scope: 'work:write', permission: 'work.issue_types.manage', response: self::ID, status: 201, request: self::TYPE, tag: 'work')]
    public function storeType(Request $request, IssueTypes $types): JsonResponse
    {
        return response()->json(['id' => $types->save(null, SettingsController::typeData($request), $this->currentUser($request))->id], 201);
    }

    #[ApiOperation(summary: 'Change a type. With another workflow its tasks move onto it.', scope: 'work:write', permission: 'work.issue_types.manage', response: self::ID, request: self::TYPE, tag: 'work')]
    public function updateType(Request $request, string $type, IssueTypes $types): JsonResponse
    {
        return response()->json(['id' => $types->save($type, SettingsController::typeData($request), $this->currentUser($request))->id]);
    }

    #[ApiOperation(summary: 'The short name of a project in its task numbers, and which types it uses on which workflow.', scope: 'work:read', permission: 'work.boards.manage', response: self::SETTINGS, tag: 'work')]
    public function settings(Request $request, string $project, Access $access, Issues $issues, IssueTypes $types): JsonResponse
    {
        $access->project($project, $this->currentUser($request), 'work.boards.manage');

        return response()->json(SettingsController::projectRows($project, $issues, $types));
    }

    #[ApiOperation(summary: 'Change the short name, the types and the workflows of a project; "workflow_id" null follows the company.', scope: 'work:write', permission: 'work.boards.manage', response: self::SETTINGS, request: self::SETTINGS, tag: 'work')]
    public function saveSettings(Request $request, string $project, Access $access, Issues $issues, IssueTypes $types): JsonResponse
    {
        SettingsController::saveFor($request, $project, $access, $issues, $types, $this->currentUser($request));

        return response()->json(SettingsController::projectRows($project, $issues, $types));
    }
}
