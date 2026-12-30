<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Automation\Causation;
use App\Files\MalwareScan;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Automation\Domain\Rule;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackageRole;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimePeriod;
use Modules\Timesheets\Domain\Timer;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Filters;
use Modules\Work\Domain\Flow;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueCheck;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\IssueFile;
use Modules\Work\Domain\IssueGuard;
use Modules\Work\Domain\IssueLink;
use Modules\Work\Domain\IssueNotice;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\IssueWatcher;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\Pql\PqlSearch;
use Modules\Work\Domain\Rank;
use Modules\Work\Domain\Sprint;
use Modules\Work\Domain\Sprints;
use Modules\Work\Domain\WorkFilter;
use Modules\Work\Domain\WorkProject;
use Modules\Workflow\Contracts\Workflows;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\WorkflowDefinition;
use Modules\Workflow\Domain\WorkflowVersion;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * PRD-TASK-01, PRD-TASK-04, PRD-TASK-05: tasks, boards, backlog and sprints.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('work');
    app()->forgetScopedInstances();
    // As on a server: notices go out behind the request.
    config(['queue.default' => 'database']);
    $this->travelTo('2026-12-01 09:00:00');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = workProject('P-00001', 'Čarobni portal');
    $this->lead = workUser('project_lead', 'Ana Marić', 'project_lead');
    $this->member = workUser('employee', 'Ana', 'project_member');
    $this->stranger = workUser('employee', 'Strang Er');
});

function workProject(string $number, string $name): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

function workUser(string $role, string $name, ?string $in = null): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    if ($in !== null) {
        ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $in)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user;
}

/** The worker runs, and the test has its company again. */
function workQueue(): void
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
}

function workType(string $standard): string
{
    return array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === $standard)->id;
}

/** @param array<string, mixed> $more */
function workIssue(string $title, array $more = [], string $type = 'task'): Issue
{
    test()->actingAs(test()->lead)->post('/tasks/projects/'.test()->project->id, ['title' => $title, 'issue_type_id' => workType($type), ...$more])->assertSessionHasNoErrors()->assertRedirect();

    return Issue::query()->where('title', $title)->firstOrFail();
}

it('numbers the tasks of a project and lists only what a person may see', function () {
    $one = workIssue('First', ['labels' => ['Web ', 'web', 'urgent'], 'points' => '2.5', 'estimate_minutes' => 90]);
    workIssue('Second');
    expect($one->no)->toBe(1)->and($one->labels()->pluck('name')->all())->toBe(['urgent', 'web']);

    $this->actingAs($this->member)->get('/tasks?q=caro-2')->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Tasks', false)->has('issues', 1)->where('issues.0.key', 'CARO-2'));
    $this->get('/tasks?label=WEB&project='.$this->project->id)->assertInertia(fn (AssertableInertia $p) => $p->has('issues', 1)->where('issues.0.points', '2.5')->where('project.manage', false)->has('options.types', 5));

    // A task of a project somebody is not in looks like none.
    $this->actingAs($this->stranger)->get('/tasks')->assertForbidden();
    $this->get("/tasks/{$one->id}")->assertNotFound();
    $this->get("/tasks/projects/{$this->project->id}/board")->assertNotFound();
    $this->post("/tasks/{$one->id}/comments", ['body' => 'x'])->assertNotFound();
});

it('lets members move and take tasks, but not edit or create them', function () {
    $task = workIssue('Work');
    $this->actingAs($this->member);
    $this->patch("/tasks/{$task->id}", ['title' => 'Other'])->assertForbidden();
    $this->post("/tasks/projects/{$this->project->id}", ['title' => 'x', 'issue_type_id' => workType('task')])->assertForbidden();
    $this->patch("/tasks/{$task->id}", ['assignee_id' => $this->lead->id])->assertForbidden();
    $this->delete("/tasks/{$task->id}")->assertForbidden();

    $this->patch("/tasks/{$task->id}", ['assignee_id' => $this->member->id])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    $task->refresh();
    expect($task->assignee_id)->toBe($this->member->id)->and($task->status_category)->toBe('done')->and($task->resolved_at)->not->toBeNull()
        ->and(IssueEvent::query()->where('issue_id', $task->id)->pluck('field')->all())->toEqualCanonicalizing(['created', 'assignee_id', 'status', 'status_category']);

    $this->post("/tasks/{$task->id}/move", ['transition' => 'to_todo'])->assertSessionHasNoErrors();
    expect($task->refresh()->resolved_at)->toBeNull();
});

it('refuses to write over the change of somebody else', function () {
    $task = workIssue('Work');
    $this->patch("/tasks/{$task->id}", ['title' => 'Mine', 'version' => 1])->assertSessionHasNoErrors();
    $this->patch("/tasks/{$task->id}", ['title' => 'Late', 'version' => 1])->assertSessionHasErrors('version');
    expect($task->refresh()->title)->toBe('Mine');
});

it('holds the levels: epics above work, sub-tasks below it', function () {
    $epic = workIssue('Epic', [], 'epic');
    $task = workIssue('Task', ['parent_id' => $epic->id]);
    $part = workIssue('Part', ['parent_id' => $task->id], 'subtask');
    $url = "/tasks/projects/{$this->project->id}";
    $this->post($url, ['title' => 'Loose', 'issue_type_id' => workType('subtask')])->assertSessionHasErrors('parent_id');
    $this->post($url, ['title' => 'Wrong', 'issue_type_id' => workType('subtask'), 'parent_id' => $epic->id])->assertSessionHasErrors('parent_id');
    $this->patch("/tasks/{$task->id}", ['issue_type_id' => workType('epic'), 'parent_id' => null])->assertSessionHasErrors('issue_type_id');
    $this->delete("/tasks/{$task->id}")->assertSessionHasErrors('issue');
    $this->delete("/tasks/{$part->id}")->assertSessionHasNoErrors();
    $this->delete("/tasks/{$task->id}")->assertSessionHasNoErrors();
    expect(Issue::query()->count())->toBe(1);

    // Foreign people, sprints and dates that do not fit.
    $other = workProject('P-00002', 'Other');
    $sprint = Sprint::query()->create(['project_id' => $other->id, 'name' => 'S', 'state' => 'planned']);
    foreach (['assignee_id' => $this->stranger->id, 'sprint_id' => $sprint->id] as $field => $id) {
        $this->patch("/tasks/{$epic->id}", [$field => $id])->assertSessionHasErrors($field);
    }
    $this->patch("/tasks/{$epic->id}", ['start_date' => '2026-12-05', 'due_date' => '2026-12-04'])->assertSessionHasErrors('due_date');
});

it('follows the workflow of the type and moves its tasks when that changes', function () {
    $task = workIssue('Build', [], 'story');
    $this->post("/tasks/{$task->id}/move", ['status' => 'doing']);
    $before = $task->workflow_id;
    $software = app(Workflows::class)->standard('software');
    $admin = workUser('admin', 'Admin');
    $this->actingAs($this->lead)->get('/tasks/types')->assertForbidden();
    $this->actingAs($admin)->put('/tasks/types/'.workType('story'), ['name' => 'Story', 'level' => 0, 'workflow_id' => $software->id, 'active' => true])->assertSessionHasNoErrors();
    expect($task->refresh()->only(['workflow_id', 'status']))->toBe(['workflow_id' => $software->id, 'status' => 'doing'])
        // The log names both: with another workflow tasks can get past an approval (A7).
        ->and(AuditEntry::query()->where('action', 'work.type_saved')->sole()->contextData())->toMatchArray(['workflow' => $software->id, 'workflow_before' => $before]);

    // Only the ways of the workflow, and only with what they ask for.
    $this->actingAs($this->member)->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasErrors('transition');
    $this->post("/tasks/{$task->id}/move", ['transition' => 'to_review'])->assertSessionHasErrors('transition');
    $this->patch("/tasks/{$task->id}", ['assignee_id' => $this->member->id]);
    $this->post("/tasks/{$task->id}/move", ['transition' => 'to_review'])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('review');

    // The project goes its own way: back to the simple one, where nothing is called "review".
    $this->actingAs($this->lead)->put("/tasks/projects/{$this->project->id}/settings", ['key' => 'WEB', 'types' => [['id' => workType('story'), 'enabled' => true, 'workflow_id' => app(Workflows::class)->standard('simple')->id], ['id' => workType('bug'), 'enabled' => false, 'workflow_id' => null]]])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('doing');
    $this->post("/tasks/projects/{$this->project->id}", ['title' => 'x', 'issue_type_id' => workType('bug')])->assertSessionHasErrors('issue_type_id');
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Task', false)->where('issue.key', 'WEB-1')->has('issue.transitions', 2));
});

it('keeps identifiers sent in capitals as those they stand for (reviews of 0.31)', function () {
    $epic = workIssue('Epic', [], 'epic');
    $task = workIssue('Task');
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $sprint = Sprint::query()->create(['project_id' => $this->project->id, 'name' => 'S', 'state' => 'planned']);
    $ids = ['parent_id' => $epic->id, 'assignee_id' => $this->member->id, 'reporter_id' => $this->lead->id, 'work_package_id' => $package->id, 'sprint_id' => $sprint->id, 'issue_type_id' => workType('story')];
    $this->patch("/tasks/{$task->id}", array_map(strtoupper(...), $ids))->assertSessionHasNoErrors();
    expect($task->refresh()->only(array_keys($ids)))->toEqual($ids);

    $this->patch("/tasks/{$task->id}", ['parent_id' => null, 'assignee_id' => null, 'sprint_id' => null])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/drop", ['parent_id' => strtoupper($epic->id), 'assignee_id' => strtoupper($this->member->id)])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/rank", ['sprint_id' => strtoupper($sprint->id)])->assertSessionHasNoErrors();
    expect($task->refresh()->only(['parent_id', 'assignee_id', 'sprint_id']))->toEqual(['parent_id' => $epic->id, 'assignee_id' => $this->member->id, 'sprint_id' => $sprint->id]);

    $software = app(Workflows::class)->standard('software')->id;
    $this->put("/tasks/projects/{$this->project->id}/settings", ['key' => 'WEB', 'types' => [['id' => strtoupper(workType('story')), 'enabled' => true, 'workflow_id' => strtoupper($software)]]])->assertSessionHasNoErrors();
    expect(DB::table('issue_type_projects')->where('project_id', $this->project->id)->where('workflow_id', $software)->value('issue_type_id'))->toBe(workType('story'));
    $this->actingAs(workUser('admin', 'Admin'))->put('/tasks/types/'.workType('bug'), ['name' => 'Bug', 'level' => 0, 'workflow_id' => strtoupper($software), 'active' => true])->assertSessionHasNoErrors();
    expect(IssueType::query()->findOrFail(workType('bug'))->workflow_id)->toBe($software);

    $this->post('/tasks/fields', ['name' => 'Browser', 'kind' => 'text', 'required' => false, 'active' => true, 'project_ids' => [strtoupper($this->project->id)], 'type_ids' => [strtoupper(workType('bug'))]])->assertSessionHasNoErrors();
    $field = CustomField::query()->where('name', 'Browser')->sole();
    expect([$field->project_ids, $field->type_ids])->toEqual([[$this->project->id], [workType('bug')]]);
});

it('tells who gets a task, who is named and who watches', function () {
    Notification::fake();
    $task = workIssue('Work', ['assignee_id' => $this->member->id]);
    workQueue();
    Notification::assertSentToTimes($this->member, IssueNotice::class, 1);

    // "@Ana Marić" is the lead, not also "Ana".
    $this->actingAs($this->member)->post("/tasks/{$task->id}/comments", ['body' => 'Look @ana marić, please'])->assertSessionHasNoErrors();
    workQueue();
    Notification::assertSentTo($this->lead, IssueNotice::class, fn (IssueNotice $n) => $n->type() === 'work.mentioned' && $n->arguments()['key'] === 'CARO-1');
    Notification::assertSentToTimes($this->member, IssueNotice::class, 1);

    $this->put("/tasks/{$task->id}/watch", ['watching' => false]);
    $this->actingAs($this->lead)->post("/tasks/{$task->id}/move", ['status' => 'done']);
    workQueue();
    Notification::assertSentToTimes($this->member, IssueNotice::class, 1);

    $comment = IssueComment::query()->sole();
    $this->put("/tasks/{$task->id}/comments/{$comment->id}", ['body' => 'Mine now'])->assertForbidden();
    $this->delete("/tasks/{$task->id}/comments/{$comment->id}")->assertSessionHasNoErrors();
    expect(IssueComment::query()->count())->toBe(0);
});

it('links tasks and keeps files behind the task', function () {
    $one = workIssue('One');
    $two = workIssue('Two');
    $this->post("/tasks/{$one->id}/links", ['kind' => 'blocked_by', 'other' => 'caro-2'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$two->id}/links", ['kind' => 'blocks', 'other' => 'CARO-1'])->assertSessionHasErrors('other');
    $this->post("/tasks/{$two->id}/links", ['kind' => 'blocks', 'other' => 'CARO-99'])->assertSessionHasErrors('other');
    expect(IssueLink::query()->sole()->only(['kind', 'source_id', 'target_id']))->toBe(['kind' => 'blocks', 'source_id' => $two->id, 'target_id' => $one->id]);

    $this->actingAs($this->member)->post("/tasks/{$one->id}/files", ['file' => UploadedFile::fake()->createWithContent('note.txt', 'hello')])->assertSessionHasNoErrors();
    $this->get("/tasks/{$one->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.links.0.kind', 'blocked_by')->where('issue.files.0.name', 'note.txt')->has('issue.history'));
    $file = IssueFile::query()->sole();
    $this->get("/tasks/{$one->id}/files/{$file->id}")->assertOk();
    $this->get("/tasks/{$two->id}/files/{$file->id}")->assertNotFound();
    $this->actingAs($this->stranger)->get("/tasks/{$one->id}/files/{$file->id}")->assertNotFound();
});

it('keeps an order that lasts', function () {
    expect(Rank::between('a', 'c'))->toBe('b')->and(Rank::after('i00009'))->toBe('i0000a');
    $low = 'i00000';
    $high = 'i00001';
    for ($i = 0; $i < 200; $i++) {
        $mid = Rank::between($low, $high);
        expect(strcmp($low, $mid))->toBeLessThan(0)->and(strcmp($mid, $high))->toBeLessThan(0);
        $i % 2 === 0 ? $low = $mid : $high = $mid;
    }

    $ids = array_map(fn (int $n) => workIssue("T{$n}")->id, range(1, 4));
    $order = fn () => Issue::query()->orderBy('rank')->pluck('no')->all();
    $this->post("/tasks/{$ids[3]}/rank", ['before' => $ids[0]]);
    $this->post("/tasks/{$ids[0]}/rank", ['after' => $ids[1]]);
    expect($order())->toBe([4, 2, 1, 3]);
    // Again and again into the same gap: the order is written anew and stays right.
    for ($i = 0; $i < 90; $i++) {
        app(Issues::class)->rank($ids[$i % 2 === 0 ? 2 : 0], $ids[1], null);
    }
    expect($order())->toBe([4, 2, 1, 3])->and(strlen((string) Issue::query()->max('rank')))->toBeLessThanOrEqual(Rank::MAX);
});

it('shows every status on the board and takes columns with limits', function () {
    workIssue('One');
    workIssue('Epic', [], 'epic');
    $url = "/tasks/projects/{$this->project->id}/board";
    $simple = app(Workflows::class)->standard('simple')->id;
    $this->get($url)->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Board', false)->has('board.columns', 3)->has('board.cards', 1)->where('board.cards.0.column', "{$simple}.todo")->where('board.may.assign', true));

    $column = fn (string ...$s) => ['name' => 'Open', 'limit' => 3, 'statuses' => array_map(fn ($k) => "{$simple}.{$k}", $s)];
    $this->put($url, ['kind' => 'kanban', 'columns' => [$column('todo'), $column('todo')]])->assertSessionHasErrors('columns');
    $this->put($url, ['kind' => 'kanban', 'columns' => [$column('todo', 'doing')]])->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn (AssertableInertia $p) => $p->has('board.columns', 2)->where('board.columns.0.limit', 3)->where('board.columns.1.category', 'done'));
    $this->actingAs($this->member)->put($url, ['kind' => 'scrum', 'columns' => []])->assertForbidden();
});

it('runs a sprint from plan to burndown', function () {
    $project = "/tasks/projects/{$this->project->id}";
    [$a, $b, $c] = [workIssue('A', ['points' => 5]), workIssue('B', ['points' => 3]), workIssue('C', ['points' => 1])];
    $this->post("{$project}/sprints", ['name' => 'S1', 'start_date' => '2026-12-01', 'end_date' => '2026-12-04'])->assertSessionHasNoErrors();
    $this->post("{$project}/sprints", ['name' => 'S2', 'end_date' => '2026-12-20']);
    [$one, $two] = Sprint::query()->orderBy('name')->get();
    foreach ([$a, $b] as $issue) {
        $this->post("/tasks/{$issue->id}/rank", ['sprint_id' => $one->id])->assertSessionHasNoErrors();
    }
    $this->actingAs($this->member)->post("/tasks/sprints/{$one->id}/start")->assertForbidden();
    $this->actingAs($this->lead)->post("/tasks/sprints/{$one->id}/start")->assertSessionHasNoErrors();
    $this->post("/tasks/sprints/{$two->id}/start")->assertSessionHasErrors('sprint');
    expect($one->refresh()->plan)->toEqual(['points' => 8, 'count' => 2]);

    $this->travelTo('2026-12-02 10:00:00');
    auth()->logout();
    $this->flushSession()->actingAs($this->lead);
    $this->post("/tasks/{$a->id}/move", ['status' => 'done']);
    $this->travelTo('2026-12-03 10:00:00');
    auth()->logout();
    $this->flushSession()->actingAs($this->lead);
    $this->post("/tasks/{$c->id}/rank", ['sprint_id' => $one->id]);
    $this->travelTo('2026-12-04 10:00:00');
    auth()->logout();
    $this->flushSession()->actingAs($this->lead);
    $days = fn (AssertableInertia $p) => $p->component('Work::Reports', false)->where('sprint.days', fn ($d) => collect($d)->pluck('points')->map(floatval(...))->all() === [8.0, 3.0, 4.0, 4.0]);
    $this->get("{$project}/reports")->assertOk()->assertInertia($days);

    $this->post("/tasks/sprints/{$one->id}/close", ['next' => $two->id])->assertSessionHasNoErrors();
    expect($b->refresh()->sprint_id)->toBe($two->id)->and($a->refresh()->sprint_id)->toBe($one->id)
        ->and($one->refresh()->result['done'])->toEqual(['points' => 5, 'count' => 1])->and($one->result['left'])->toEqual(['points' => 4, 'count' => 2]);
    // What happens afterwards does not change the report.
    $this->post("/tasks/{$a->id}/move", ['status' => 'todo']);
    $this->get("{$project}/reports")->assertInertia(fn (AssertableInertia $p) => $days($p)->has('velocity', 1));
    $this->get("{$project}/backlog")->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Backlog', false)->has('backlog.sprints', 1)->has('backlog.issues', 2)
        // Two thousand rows: nothing the page does not show (BL-181).
        ->where('backlog.issues.0', fn ($row): bool => $row->keys()->all() === ['id', 'key', 'title', 'type', 'status_name', 'category', 'assignee', 'sprint_id', 'points', 'estimate_minutes']));
});

it('counts a task of a sprint on the days it was in it, with its points of that day (S-1768, review)', function () {
    $project = "/tasks/projects/{$this->project->id}";
    [$a, $b, $c] = [workIssue('A', ['points' => 5]), workIssue('B', ['points' => 3]), workIssue('C', ['points' => 2])];
    $this->post("{$project}/sprints", ['name' => 'S1', 'start_date' => '2026-12-02', 'end_date' => '2026-12-04'])->assertSessionHasNoErrors();
    $sprint = Sprint::query()->sole();
    $on = function (string $moment): void {
        $this->travelTo($moment);
        auth()->logout();
        $this->flushSession()->actingAs($this->lead);
    };
    foreach ([$a, $b, $c] as $issue) {
        $this->post("/tasks/{$issue->id}/rank", ['sprint_id' => $sprint->id])->assertSessionHasNoErrors();
    }
    // Taken out before the start: in no day.
    $this->post("/tasks/{$c->id}/rank", ['sprint_id' => null])->assertSessionHasNoErrors();
    $on('2026-12-02 09:00:00');
    $this->post("/tasks/sprints/{$sprint->id}/start")->assertSessionHasNoErrors();
    $on('2026-12-03 10:00:00');
    $this->post("/tasks/{$b->id}/rank", ['sprint_id' => null])->assertSessionHasNoErrors();
    $on('2026-12-04 10:00:00');
    $this->patch("/tasks/{$a->id}", ['points' => 8])->assertSessionHasNoErrors();

    $days = app(Sprints::class)->burndown($sprint->refresh());
    expect(array_column($days, 'points'))->toEqual([8, 5, 8])->and(array_column($days, 'count'))->toBe([2, 1, 1]);
});

it('says where old and moved tasks stood at the end of each week, over a change of the clock (S-1768, review)', function () {
    Tenant::query()->whereKey(app(TenantContext::class)->id())->update(['timezone' => 'Europe/Sarajevo']);
    app(TenantContext::class)->set(Tenant::query()->findOrFail(app(TenantContext::class)->id()));
    $this->travelTo('2026-12-02 10:00:00');
    auth()->logout();
    $this->flushSession();
    $put = function (Issue $issue, string $category, string $changed, ?string $from = null): void {
        DB::table('issues')->where('id', $issue->id)->update(['status_category' => $category, 'created_at' => '2026-02-01 08:00:00', 'updated_at' => $changed, 'resolved_at' => $category === 'done' ? $changed : null]);
        if ($from !== null) {
            IssueEvent::query()->create(['issue_id' => $issue->id, 'field' => 'status_category', 'old_value' => $from, 'new_value' => $category, 'occurred_at' => $changed]);
        }
    };
    $put(workIssue('Done long ago'), 'done', '2026-03-01 08:00:00', 'todo');
    $put(workIssue('Begun lately'), 'in_progress', '2026-11-10 08:00:00', 'todo');
    // The clock went back on Sunday, 25 October. The last second of that week, and the first of the next.
    $put(workIssue('Last second'), 'done', '2026-10-25 22:59:59', 'todo');
    $put(workIssue('First second'), 'done', '2026-10-25 23:00:00', 'todo');
    $open = workIssue('Never touched');
    $put(workIssue('Part', ['parent_id' => $open->id], 'subtask'), 'todo', '2026-02-01 08:00:00');
    $put($open, 'todo', '2026-02-01 08:00:00');
    $put(workIssue('Heading', [], 'epic'), 'done', '2026-11-10 08:00:00', 'todo');
    $gone = workIssue('Gone');
    $put($gone, 'done', '2026-11-10 08:00:00', 'todo');
    $gone->delete();

    $flow = app(Flow::class)->of($this->project->id);
    expect($flow['stages'][0]['week'])->toBe('2026-09-14')->and($flow['stages'][5]['week'])->toBe('2026-10-19')
        ->and(array_column($flow['stages'], 'todo'))->toBe([5, 5, 5, 5, 5, 4, 3, 3, 2, 2, 2, 2])
        ->and(array_column($flow['stages'], 'in_progress'))->toBe([0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1])
        ->and(array_column($flow['stages'], 'done'))->toBe([1, 1, 1, 1, 1, 2, 3, 3, 3, 3, 3, 3])
        ->and(array_column($flow['weeks'], 'done'))->toBe([0, 0, 0, 0, 0, 1, 1, 0, 0, 0, 0, 0]);
});

it('books time on a task into the timesheet', function () {
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $task = workIssue('Work', ['work_package_id' => $package->id]);
    $part = workIssue('Part', ['parent_id' => $task->id], 'subtask');
    $bare = workIssue('Bare');

    $this->actingAs($this->member);
    $this->post("/tasks/{$bare->id}/time", ['date' => '2026-12-01', 'minutes' => 30])->assertSessionHasErrors('minutes');
    $this->post("/tasks/{$task->id}/time", ['date' => '2026-12-01', 'minutes' => 60, 'note' => 'Login'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$part->id}/time", ['date' => '2026-12-01', 'minutes' => 30])->assertSessionHasNoErrors();
    $entry = TimeEntry::query()->sole();
    expect($entry->only(['user_id', 'work_package_id', 'duration_minutes', 'description']))->toBe(['user_id' => $this->member->id, 'work_package_id' => $package->id, 'duration_minutes' => 90, 'description' => 'CARO-1: Login; CARO-2: Part']);
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.time.minutes', 90)->has('issue.time.rows', 1)->where('issue.time.book', true));

    [$one, $two] = IssueTime::query()->orderBy('minutes')->get();
    $this->delete("/tasks/{$part->id}/time/{$one->id}")->assertSessionHasNoErrors();
    expect($entry->refresh()->duration_minutes)->toBe(60);
    // Submitted time stays, on the task too.
    $entry->update(['status' => 'submitted']);
    $this->delete("/tasks/{$task->id}/time/{$two->id}")->assertSessionHasErrors('time');
    $this->actingAs($this->lead)->delete("/tasks/{$task->id}/time/{$two->id}")->assertForbidden();
    $entry->update(['status' => 'draft']);
    // Emptied in the timesheet, it is gone from the task as well.
    app(Timesheets::class)->book($this->member, $package->id, '2026-12-01', 0, null);
    expect(IssueTime::query()->count())->toBe(0);
});

it('books time on a task in the role the person chose (S-1750)', function () {
    app(TenantModules::class)->enable('timesheets');
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $task = workIssue('Work', ['work_package_id' => $package->id]);
    $roles = array_map(fn (string $name): JobRole => JobRole::query()->create(['name' => $name]), ['Lead', 'Developer', 'Tester']);
    [$lead, $developer, $tester] = $roles;
    $hold = fn (JobRole $role) => ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->member->id, 'job_role_id' => $role->id]);
    $shown = fn (): array => $this->actingAs($this->member)->get("/tasks/{$task->id}")->assertOk()->inertiaProps('issue.time.roles');
    $time = ['date' => '2026-12-01', 'minutes' => 60];

    // One role: nothing is asked, and it is the one booked in.
    $hold($lead);
    expect($shown())->toBe([]);
    $this->post("/tasks/{$task->id}/time", $time)->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->job_role_id)->toBe($lead->id);

    $hold($developer);
    expect(array_column($shown(), 'name'))->toBe(['Lead', 'Developer']);
    $this->post("/tasks/{$task->id}/time", [...$time, 'job_role_id' => $developer->id])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->where('job_role_id', $developer->id)->sole()->duration_minutes)->toBe(60);
    // The role the work package is assigned to stands first, as it is the one taken where none is said.
    WorkPackageRole::query()->create(['work_package_id' => $package->id, 'job_role_id' => $developer->id]);
    expect(array_column($shown(), 'name'))->toBe(['Developer', 'Lead']);

    $this->post("/tasks/{$task->id}/time", [...$time, 'job_role_id' => $tester->id])->assertSessionHasErrors('job_role_id');
    $this->post("/tasks/{$task->id}/time", [...$time, 'job_role_id' => 'x'])->assertSessionHasErrors('job_role_id');
    expect((int) TimeEntry::query()->sum('duration_minutes'))->toBe(120)->and(IssueTime::query()->count())->toBe(2);

    // The time taken back leaves the entry of its own role.
    $this->delete("/tasks/{$task->id}/time/".IssueTime::query()->orderByDesc('id')->firstOrFail()->id)->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->job_role_id)->toBe($lead->id);
});

it('books time on a task in a role through the API (S-1750)', function () {
    app(TenantModules::class)->enable('timesheets');
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $task = workIssue('Work', ['work_package_id' => $package->id]);
    foreach (['Lead', 'Developer'] as $name) {
        $role = JobRole::query()->create(['name' => $name]);
        ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->member->id, 'job_role_id' => $role->id]);
    }
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->member->refresh(), ['work:read', 'work:write']);

    $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('time.roles.1.id', $role->id);
    $this->postJson("/api/v1/tasks/{$task->id}/time", ['date' => '2026-12-01', 'minutes' => 30, 'job_role_id' => $role->id])->assertCreated();
    expect(TimeEntry::query()->sole()->job_role_id)->toBe($role->id);
});

/** A task on a work package the member may book on. */
function timedTask(string $title = 'Work'): Issue
{
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    test()->package = app(WorkBreakdown::class)->add(test()->project, ['name' => 'Build', 'billable' => true], null);

    return workIssue($title, ['work_package_id' => test()->package->id]);
}

it('runs the timer on a task and books it there and in the timesheet (S-1756)', function () {
    $task = timedTask();
    $timer = fn (Issue $of): ?array => $this->actingAs($this->member)->get("/tasks/{$of->id}")->assertOk()->inertiaProps('issue.time.timer');
    expect($timer($task))->toBeNull();

    $this->from("/tasks/{$task->id}")->post("/tasks/{$task->id}/timer")->assertSessionHasNoErrors()->assertRedirect("/tasks/{$task->id}");
    expect($timer($task))->toBe(['here' => true, 'started_at' => '2026-12-01T09:00:00Z']);
    // The page of the day names the task it runs on.
    expect($this->get('/timesheets/day?date=2026-12-01')->assertOk()->inertiaProps('timer.name'))->toContain('CARO-1: Work');
    // Nobody else sees or stops it.
    $this->actingAs($this->lead)->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.time.timer', null));

    $this->travelTo('2026-12-01 09:25:40');
    $this->actingAs($this->member)->post("/tasks/{$task->id}/timer/stop", ['description' => 'Login'])->assertSessionHasNoErrors()->assertRedirect();
    $entry = TimeEntry::query()->sole();
    expect($entry->only(['user_id', 'work_package_id', 'duration_minutes', 'description', 'status']))->toBe(['user_id' => $this->member->id, 'work_package_id' => $this->package->id, 'duration_minutes' => 25, 'description' => 'CARO-1: Work; Login', 'status' => 'draft']);
    expect(IssueTime::query()->sole()->only(['issue_id', 'user_id', 'minutes', 'note', 'time_entry_id']))->toBe(['issue_id' => $task->id, 'user_id' => $this->member->id, 'minutes' => 25, 'note' => 'Login', 'time_entry_id' => $entry->id]);
    expect($timer($task))->toBeNull();

    // Taken back as time that was typed.
    $this->delete("/tasks/{$task->id}/time/".IssueTime::query()->sole()->id)->assertSessionHasNoErrors();
    expect(TimeEntry::query()->count())->toBe(0);
});

it('books the time so far where the timer ran before it starts on another task (S-1756)', function () {
    $one = timedTask('One');
    $two = workIssue('Two', ['work_package_id' => $this->package->id]);
    $this->actingAs($this->member)->post("/tasks/{$one->id}/timer")->assertSessionHasNoErrors();
    $this->travelTo('2026-12-01 09:10:00');
    expect($this->get("/tasks/{$two->id}")->inertiaProps('issue.time.timer'))->toBe(['here' => false, 'started_at' => '2026-12-01T09:00:00Z']);

    $this->post("/tasks/{$two->id}/timer")->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', '10 minutes booked');
    expect(IssueTime::query()->sole()->only(['issue_id', 'minutes']))->toBe(['issue_id' => $one->id, 'minutes' => 10]);
    expect($this->get("/tasks/{$two->id}")->inertiaProps('issue.time.timer.here'))->toBeTrue();

    // Stopped on the page of the day or over the API, the time still belongs to the task.
    $this->travelTo('2026-12-01 09:30:00');
    $this->post('/timesheets/timer/stop', ['ended_at' => '2026-12-01T10:15'])->assertSessionHasNoErrors();
    expect(IssueTime::query()->where('issue_id', $two->id)->sole()->minutes)->toBe(5);
    // A timer on a work package leaves the tasks alone.
    $this->post('/timesheets/timer', ['work_package_id' => $this->package->id])->assertSessionHasNoErrors();
    $this->travelTo('2026-12-01 10:00:00');
    $this->post('/timesheets/timer/stop')->assertSessionHasNoErrors();
    expect(IssueTime::query()->count())->toBe(2)->and((int) TimeEntry::query()->sum('duration_minutes'))->toBe(45);
});

it('gives each day its part when the timer of a task runs over midnight (S-1756)', function () {
    $task = timedTask();
    $this->member->forceFill(['timezone' => 'Europe/Sarajevo'])->save();
    $this->travelTo('2026-12-01 22:50:00');
    // Signed in again: the session of the morning has ended.
    $this->flushSession();
    $this->actingAs($this->member)->post("/tasks/{$task->id}/timer")->assertSessionHasNoErrors();
    $this->travelTo('2026-12-01 23:20:00');
    $this->post("/tasks/{$task->id}/timer/stop")->assertSessionHasNoErrors();

    expect(IssueTime::query()->orderBy('work_date')->get()->map(fn (IssueTime $t): array => [$t->work_date->toDateString(), $t->minutes])->all())->toBe([['2026-12-01', 10], ['2026-12-02', 20]]);
    expect(TimeEntry::query()->count())->toBe(2);
});

it('keeps the timer of a task running when its time cannot be booked (S-1756)', function () {
    $task = timedTask();
    $this->actingAs($this->member)->post("/tasks/{$task->id}/timer")->assertSessionHasNoErrors();
    // The month was closed meanwhile.
    TimePeriod::query()->create(['month' => '2026-12', 'locked' => true]);
    $this->travelTo('2026-12-01 09:30:00');
    $this->post("/tasks/{$task->id}/timer/stop")->assertSessionHasErrors();
    expect(IssueTime::query()->count())->toBe(0)->and(TimeEntry::query()->count())->toBe(0);
    expect($this->get("/tasks/{$task->id}")->inertiaProps('issue.time.timer.started_at'))->toBe('2026-12-01T09:00:00Z');
});

it('books on the work package alone when the task is gone or out of reach (S-1756)', function (string $how) {
    $task = timedTask();
    $this->actingAs($this->member)->post("/tasks/{$task->id}/timer")->assertSessionHasNoErrors();
    if ($how === 'deleted') {
        $task->delete();
    } else {
        DB::table('project_role_permissions')->where('permission_key', 'work.view')->delete();
    }
    app()->forgetScopedInstances();
    $this->travelTo('2026-12-01 09:30:00');
    app(Timers::class)->stop($this->member->refresh(), null);

    expect(TimeEntry::query()->sole()->duration_minutes)->toBe(30)->and(IssueTime::query()->count())->toBe(0);
})->with(['deleted', 'out of reach']);

it('keeps the time of a task with the entry its own was joined into (S-1756)', function () {
    $task = timedTask();
    $run = function (string $from, string $to) use ($task): void {
        $this->travelTo("2026-12-01 {$from}:00");
        $this->actingAs($this->member)->post("/tasks/{$task->id}/timer")->assertSessionHasNoErrors();
        $this->travelTo("2026-12-01 {$to}:00");
        $this->post("/tasks/{$task->id}/timer/stop")->assertSessionHasNoErrors();
    };
    $run('09:00', '09:25');
    app(Timesheets::class)->submitWeek($this->member, '2026-12-01');
    $run('10:00', '10:20');
    $first = TimeEntry::query()->where('status', 'submitted')->sole();
    app(Timesheets::class)->reject($this->lead, [$first->id], 'Which part?');
    $left = TimeEntry::query()->sole();
    expect($left->duration_minutes)->toBe(45)->and(IssueTime::query()->pluck('time_entry_id')->unique()->all())->toBe([$left->id]);

    // Taken back, it leaves both.
    $this->delete("/tasks/{$task->id}/time/".IssueTime::query()->where('minutes', 20)->sole()->id)->assertSessionHasNoErrors();
    expect($left->refresh()->duration_minutes)->toBe(25)->and((int) IssueTime::query()->sum('minutes'))->toBe(25);
});

it('says in the timesheet what each run of a timer was, and nothing twice (S-1756)', function () {
    $task = timedTask();
    $other = workIssue('Other', ['work_package_id' => $this->package->id]);
    $this->actingAs($this->member);
    foreach ([[$task, '09:00'], [$other, '09:10'], [$task, '09:20']] as [$on, $at]) {
        $this->travelTo("2026-12-01 {$at}:00");
        $this->post("/tasks/{$on->id}/timer")->assertSessionHasNoErrors();
    }
    $this->travelTo('2026-12-01 09:30:00');
    // The page of another task does not stop it, and nobody else does.
    $this->post("/tasks/{$other->id}/timer/stop")->assertSessionHasErrors('timer');
    $this->actingAs($this->lead)->post("/tasks/{$task->id}/timer/stop")->assertSessionHasErrors('timer');
    expect(Timer::query()->sole()->issue_id)->toBe($task->id);
    $this->actingAs($this->member)->post("/tasks/{$task->id}/timer/stop", ['description' => 'Login'])->assertSessionHasNoErrors();
    expect(TimeEntry::query()->sole()->only(['duration_minutes', 'description']))->toBe(['duration_minutes' => 30, 'description' => 'CARO-1: Work; CARO-2: Other; CARO-1: Work; Login']);
});

it('says why and goes on when the person left the project while the timer ran (S-1756)', function () {
    $task = timedTask();
    $this->actingAs($this->member)->post("/tasks/{$task->id}/timer")->assertSessionHasNoErrors();
    ProjectMember::query()->where('user_id', $this->member->id)->delete();
    app()->forgetScopedInstances();
    $this->travelTo('2026-12-01 09:30:00');
    $this->post('/timesheets/timer/stop')->assertSessionHasErrors();
    expect(Timer::query()->count())->toBe(1)->and(TimeEntry::query()->count())->toBe(0);
});

it('says who hears of a mention: those who may see the tasks (S-1755)', function () {
    workUser('employee', 'View Er', 'project_viewer');
    workUser('employee', 'Later On', 'project_member');
    ProjectMember::query()->whereIn('user_id', User::query()->where('name', 'Later On')->select('id'))->update(['joined_on' => '2027-01-01']);
    $told = collect(app(IssueReader::class)->people($this->project->id))->pluck('told', 'name')->all();
    expect($told)->toMatchArray(['View Er' => false, 'Later On' => false, $this->member->name => true, $this->lead->name => true]);
    // The same answer as asking person by person.
    foreach (User::query()->whereIn('name', array_keys($told))->get() as $person) {
        expect($told[$person->name])->toBe(app(Access::class)->may($person, 'work.view', $this->project->id));
    }
});

it('offers a timer only for time that could be booked (S-1756)', function () {
    $task = timedTask();
    $bare = workIssue('Bare');
    $this->actingAs($this->member)->post("/tasks/{$bare->id}/timer")->assertSessionHasErrors('timer');
    $this->actingAs($this->stranger)->post("/tasks/{$task->id}/timer")->assertNotFound();
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'employee')->sole(), ['timesheets.book']);
    app()->forgetScopedInstances();
    $this->actingAs($this->member->refresh())->post("/tasks/{$task->id}/timer")->assertForbidden();
    expect(Timer::query()->count())->toBe(0);
});

it('starts the timer of a task in a role and through the API (S-1756)', function () {
    $task = timedTask();
    app(TenantModules::class)->enable('rates');
    foreach (['Lead', 'Developer'] as $name) {
        $role = JobRole::query()->create(['name' => $name]);
        ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->member->id, 'job_role_id' => $role->id]);
    }
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    // The timer belongs to the timesheet: a token for tasks alone does not end it.
    Sanctum::actingAs($this->member->refresh(), ['work:read', 'work:write']);
    $this->postJson("/api/v1/tasks/{$task->id}/timer")->assertForbidden();
    $this->postJson("/api/v1/tasks/{$task->id}/timer/stop")->assertForbidden();
    Sanctum::actingAs($this->member, ['work:read', 'work:write', 'timesheets:write']);

    $this->postJson("/api/v1/tasks/{$task->id}/timer", ['job_role_id' => $role->id])->assertOk()->assertJsonPath('timer.here', true);
    $this->travelTo('2026-12-01 09:30:00');
    $this->postJson("/api/v1/tasks/{$task->id}/timer/stop")->assertOk()->assertJsonPath('minutes', 30);
    expect(TimeEntry::query()->sole()->job_role_id)->toBe($role->id)->and(IssueTime::query()->sole()->minutes)->toBe(30);
    // Another task runs: its page does not stop that one.
    $this->postJson("/api/v1/tasks/{$task->id}/timer/stop")->assertUnprocessable();
});

it('keeps own fields of the company on tasks', function () {
    $admin = workUser('admin', 'Admin');
    $types = app(IssueTypes::class)->all();
    $bug = array_find($types, fn ($t) => $t->standard === 'bug')->id;
    $field = fn (string $name, string $kind, array $more = []) => $this->actingAs($admin)->post('/tasks/fields', ['name' => $name, 'kind' => $kind, 'required' => false, 'active' => true, ...$more]);
    $field('Order', 'text', ['required' => true, 'type_ids' => [$bug]])->assertSessionHasNoErrors();
    $field('order', 'text')->assertSessionHasErrors('name');
    $field('Cost', 'number')->assertSessionHasNoErrors();
    $field('Areas', 'multi_select', ['options' => [['name' => 'Shop'], ['name' => 'App']]])->assertSessionHasNoErrors();
    $field('Tester', 'user')->assertSessionHasNoErrors();
    $this->actingAs($this->lead)->get('/tasks/fields')->assertForbidden();
    app()->forgetScopedInstances();
    [$order, $cost, $areas, $tester] = app(Fields::class)->all();

    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Broken', 'issue_type_id' => $bug])->assertSessionHasErrors("fields.{$order->id}");
    $this->post("/tasks/projects/{$this->project->id}", ['title' => 'Broken', 'issue_type_id' => $bug, 'fields' => [$order->id => 'A-1', $cost->id => '12,50', $areas->id => [$areas->options[1]['id'], $areas->options[0]['id']], $tester->id => $this->member->id]])->assertSessionHasNoErrors();
    $task = Issue::query()->sole();
    $shown = array_column(app(Fields::class)->shown($task), 'text', 'name');
    expect($shown)->toBe(['Order' => 'A-1', 'Cost' => '12.5', 'Areas' => 'Shop, App', 'Tester' => 'Ana']);

    foreach ([[$cost->id => 'much'], [$areas->id => ['nowhere']], [$tester->id => $this->stranger->id], [$order->id => '']] as $wrong) {
        $this->patch("/tasks/{$task->id}", ['fields' => $wrong])->assertSessionHasErrors('fields.'.array_key_first($wrong));
    }
    $this->patch("/tasks/{$task->id}", ['fields' => [$cost->id => '12.500', $areas->id => [$areas->options[0]['id']]]])->assertSessionHasNoErrors();
    expect(IssueEvent::query()->where('field', 'like', 'field:%')->count())->toBe(1)->and($task->refresh()->lock_version)->toBe(2);
    // A choice that was taken back is not offered any more, but stays in the task.
    $this->actingAs($admin)->put("/tasks/fields/{$areas->id}", ['name' => 'Areas', 'kind' => 'multi_select', 'required' => false, 'active' => true, 'options' => [$areas->options[1]]])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(array_column(app(Fields::class)->shown($task), 'text', 'name')['Areas'])->toBe('Shop');
    $other = workIssue('Other');
    $this->actingAs($this->lead)->patch("/tasks/{$other->id}", ['fields' => [$areas->id => [$areas->options[0]['id']]]])->assertSessionHasErrors("fields.{$areas->id}");
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('issue.fields', 4)->has('options.fields', 4)->where('issue.history.0.name', 'Areas')->where('issue.history.0.old', 'Shop, App'));
});

it('finds tasks with a query', function () {
    $one = workIssue('Login page', ['assignee_id' => $this->member->id, 'due_date' => '2026-12-05', 'priority' => 'high', 'points' => '3']);
    $two = workIssue('Search 100%', ['priority' => 'low', 'estimate_minutes' => 90]);
    $three = workIssue('Hidden');
    $other = workProject('P-00002', 'Secret');
    $three->update(['project_id' => $other->id]);
    app(Issues::class)->move($two->id, 'done', true, null, $this->lead);
    app()->forgetScopedInstances();
    $find = function (string $pql): array {
        $query = app(Access::class)->visible(Issue::query(), $this->member);
        app(PqlSearch::class)->apply($query, $pql, $this->member);

        return $query->orderBy('no')->get()->map(fn (Issue $i): string => $i->title)->all();
    };
    [$login, $search] = ['Login page', 'Search 100%'];
    foreach ([
        ['', [$login, $search]],
        ['assignee = currentUser()', [$login]],
        ['Izvršilac = "Ana"', [$login]],
        ['assignee != Ana', [$search]],
        ['NOT (assignee = Ana AND priority = high)', [$search]],
        ['assignee IS EMPTY OR due < +7d', [$login, $search]],
        ['due = 2026-12-05 AND due >= today()', [$login]],
        ['due IS NOT EMPTY', [$login]],
        ['priority > normal', [$login]],
        ['priority IN ("nizak", Visok)', [$login, $search]],
        ['category = done', [$search]],
        ['status = Završeno', [$search]],
        ['status != Done', [$login]],
        ['status WAS "To do"', [$login, $search]],
        ['status CHANGED AFTER -1d', [$search]],
        ['status CHANGED BEFORE today()', []],
        ['text ~ "100%"', [$search]],
        ['title ~ "%"', [$search]],
        ['estimate = 1:30', [$search]],
        ['points >= 2.5', [$login]],
        ['key = CARO-1', [$login]],
        ['project = "čarobni portal" AND created >= startOfMonth()', [$login, $search]],
        ['key IN (CARO-1, CARO-2) ORDER BY priority', [$search, $login]],
        ['ORDER BY due DESC', [$login, $search]],
    ] as [$pql, $expected]) {
        expect($find($pql))->toBe($expected, $pql);
    }
    foreach (['status', 'status =', 'nothing = 1', 'status = Nowhere', 'project = Secret', 'assignee = "Strang Er"', 'due = soon', '(due = today()', 'title < 3', 'ORDER BY label', 'points = x', 'due = today() due = today()', str_repeat('NOT ', 30).'due IS EMPTY'] as $wrong) {
        expect(fn () => $find($wrong))->toThrow(PqlError::class);
    }

    $this->actingAs($this->member)->get('/tasks?pql='.urlencode('status = Nowhere'))->assertInertia(fn (AssertableInertia $p) => $p->has('issues', 0)->where('pqlError', 'There is no "Nowhere".'));
    $this->get('/tasks?pql='.urlencode('priority = high'))->assertInertia(fn (AssertableInertia $p) => $p->where('total', 1)->where('pqlError', null));
    $csv = $this->get('/tasks/export?format=csv&pql='.urlencode('category = done'))->assertOk()->getContent();
    expect($csv)->toContain('CARO-2')->not->toContain('CARO-1')->not->toContain('Hidden');
    $names = collect($this->getJson('/tasks/words')->assertOk()->json('fields'))->keyBy('key');
    expect($names['project']['values'])->toBe(['Čarobni portal'])->and($names['assignee']['values'])->not->toContain('Strang Er');
});

it('keeps filters and shows them on the dashboard', function () {
    workIssue('One', ['priority' => 'high']);
    $this->actingAs($this->lead)->post('/tasks/filters', ['name' => 'Urgent', 'pql' => 'priority = x', 'shared' => true])->assertSessionHasErrors('pql');
    $this->post('/tasks/filters', ['name' => 'Urgent', 'pql' => 'priority = high', 'shared' => true])->assertSessionHasNoErrors();
    $this->post('/tasks/filters', ['name' => 'Urgent', 'pql' => 'priority = low', 'shared' => false])->assertSessionHasErrors('name');
    $this->post('/tasks/filters', ['name' => 'Mine', 'pql' => 'priority = low', 'shared' => false])->assertSessionHasNoErrors();
    [$urgent, $mine] = WorkFilter::query()->orderBy('id')->get();

    $this->actingAs($this->member)->put("/tasks/filters/{$mine->id}/tile", ['tile' => true])->assertNotFound();
    $this->delete("/tasks/filters/{$urgent->id}")->assertNotFound();
    $this->put("/tasks/filters/{$urgent->id}/tile", ['tile' => true])->assertSessionHasNoErrors();
    expect(app(Filters::class)->of($this->member))->toHaveCount(1)->and(array_column(app(Filters::class)->cards($this->member), 'value', 'name'))->toBe(['Urgent' => '1']);
    // Somebody without tasks in any project has no filters either.
    $this->actingAs($this->stranger)->put("/tasks/filters/{$urgent->id}/tile", ['tile' => true])->assertForbidden();
    expect(app(Filters::class)->cards($this->stranger))->toBe([]);
});

it('keeps how the list looks with a filter, and counts its fields on the dashboard (S-1757)', function () {
    workIssue('One', ['priority' => 'high', 'assignee_id' => $this->member->id]);
    workIssue('Two', ['priority' => 'high']);
    $look = ['view' => 'board', 'columns' => 'title,status', 'sort' => 'due', 'dir' => 'desc', 'priority' => 'high', 'assignee' => 'me'];
    // Without a query, and without what is no part of a list.
    $this->actingAs($this->lead)->post('/tasks/filters', ['name' => 'Monday', 'pql' => '', 'shared' => true, 'look' => [...$look, 'page' => '3', 'task' => 'x', 'q' => ' ']])->assertSessionHasNoErrors();
    $view = WorkFilter::query()->sole();
    expect($view->look)->toEqual($look)->and($view->query)->toBe('');
    $this->post('/tasks/filters', ['name' => 'Nothing', 'pql' => '', 'shared' => true, 'look' => ['page' => '3']])->assertSessionHasErrors('pql');
    $this->post('/tasks/filters', ['name' => 'Wrong', 'pql' => '', 'shared' => true, 'look' => ['sort' => ['due']]])->assertSessionHasErrors('look.sort');
    $this->post('/tasks/filters', ['name' => 'Wrong', 'pql' => '', 'shared' => true, 'look' => ['view' => 'x']])->assertSessionHasErrors('look.view');

    // A colleague opens it with the same look; "me" is whoever looks.
    $this->actingAs($this->member)->get('/tasks?'.http_build_query([...$look, 'kept' => $view->id]))
        ->assertInertia(fn (AssertableInertia $p) => $p->where('view', 'board')->where('total', 1)->where('filters.columns', 'title,status')->where('filters.kept', $view->id)->where('kept.0.look.sort', 'due'));
    $this->put("/tasks/filters/{$view->id}/tile", ['tile' => true])->assertSessionHasNoErrors();
    $card = app(Filters::class)->cards($this->member)[0];
    parse_str((string) parse_url($card['href'], PHP_URL_QUERY), $address);
    expect($card['value'])->toBe('1')->and($address)->toEqual([...$look, 'kept' => $view->id]);
    // And cannot change it.
    $this->put("/tasks/filters/{$view->id}", ['name' => 'Monday', 'pql' => '', 'shared' => true, 'look' => ['sort' => 'title']])->assertNotFound();
    expect($view->refresh()->look)->toEqual($look);
});

it('leaves how a filter looks when the API changes only its name, and opens earlier filters as before (S-1757)', function () {
    $view = app(Filters::class)->save(null, 'Late', 'priority = high', ['sort' => 'due'], false, $this->lead);
    $old = WorkFilter::query()->create(['owner_id' => $this->lead->id, 'name' => 'Old', 'query' => 'priority = low', 'shared' => false]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    Sanctum::actingAs($this->lead, ['work:read', 'work:write']);
    $this->putJson("/api/v1/tasks/filters/{$view->id}", ['name' => 'Later', 'pql' => 'priority = high', 'shared' => false])->assertOk();
    expect($view->refresh()->only(['name', 'look']))->toEqual(['name' => 'Later', 'look' => ['sort' => 'due']]);
    $rows = collect($this->getJson('/api/v1/tasks/filters')->assertOk()->json('data'))->keyBy('name');
    expect($rows['Later']['look'])->toBe(['sort' => 'due'])->and($rows['Old']['look'])->toBeNull()->and($rows['Old']['pql'])->toBe($old->query);
});

it('changes many tasks at once', function () {
    $one = workIssue('One', ['due_date' => '2026-12-01', 'start_date' => '2026-12-01']);
    $two = workIssue('Two', ['start_date' => '2026-12-20']);
    $far = workIssue('Far');
    $far->update(['project_id' => workProject('P-00002', 'Secret')->id]);
    $ids = [$one->id, $two->id, $far->id];
    $this->actingAs($this->lead)->post('/tasks/bulk', ['ids' => $ids])->assertSessionHasErrors('ids');
    $this->post('/tasks/bulk', ['ids' => $ids, 'priority' => 'high', 'due_date' => '2026-12-10', 'add_labels' => ['Shop'], 'status' => 'done'])->assertSessionHasNoErrors();
    expect($one->refresh()->only(['priority', 'status']))->toBe(['priority' => 'high', 'status' => 'done'])->and($one->labels()->pluck('name')->all())->toBe(['shop'])
        // Its end would be before its start, so nothing of it changes.
        ->and($two->refresh()->only(['priority', 'status_category']))->toBe(['priority' => 'normal', 'status_category' => 'todo'])
        ->and($far->refresh()->priority)->toBe('normal');
    $this->actingAs($this->member)->post('/tasks/bulk', ['ids' => [$one->id], 'priority' => 'low'])->assertSessionHasNoErrors();
    expect($one->refresh()->priority)->toBe('high');
});

it('gives many tasks a start and a work package at once, and filters by priority', function () {
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    [$one, $two] = [workIssue('One', ['priority' => 'high']), workIssue('Two')];
    $this->actingAs($this->lead)->get('/tasks?priority=high')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('total', 1)->where('issues.0.title', 'One')->where('filters.priority', 'high'));

    $this->post('/tasks/bulk', ['ids' => [$one->id, $two->id], 'start_date' => '2026-12-02', 'work_package_id' => $package->id])->assertSessionHasNoErrors();
    expect(Issue::query()->whereKey([$one->id, $two->id])->get()->map(fn (Issue $i): array => [$i->start_date?->toDateString(), $i->work_package_id])->all())
        ->toBe([['2026-12-02', $package->id], ['2026-12-02', $package->id]]);
    $this->post('/tasks/bulk', ['ids' => [$one->id], 'work_package_id' => null])->assertSessionHasNoErrors();
    expect($one->refresh()->work_package_id)->toBeNull();
});

it('says which of the offered types is the plain task, for the quick line', function () {
    $types = $this->actingAs($this->lead)->getJson("/tasks/projects/{$this->project->id}/options")->assertOk()->json('types');
    expect(collect($types)->firstWhere('standard', 'task')['id'])->toBe(workType('task'));
});

it('does not report a task as refused when its new type already has the chosen status', function () {
    $task = workIssue('Retype');
    $this->actingAs(workUser('admin', 'Admin'))->put('/tasks/types/'.workType('story'), ['name' => 'Story', 'level' => 0, 'workflow_id' => app(Workflows::class)->standard('kanban')->id, 'active' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    $done = $this->actingAs($this->lead)->post('/tasks/bulk', ['ids' => [$task->id], 'issue_type_id' => workType('story'), 'status' => 'backlog']);
    expect($task->refresh()->status)->toBe('backlog');
    $done->assertInertiaFlash('toast.type', 'success');
});

it('filters by what the due date says, in the days of the company', function () {
    $this->travelTo('2026-12-16 23:30:00'); // Thursday 17 December in Sarajevo.
    workIssue('Late', ['due_date' => '2026-12-16']);
    workIssue('Today', ['due_date' => '2026-12-17']);
    workIssue('Sunday', ['due_date' => '2026-12-20']);
    workIssue('Next', ['due_date' => '2026-12-21']);
    workIssue('Open');
    $found = fn (string $due) => $this->actingAs($this->lead)->get("/tasks?due={$due}&sort=title");
    foreach (['overdue' => ['Late'], 'week' => ['Sunday', 'Today'], 'none' => ['Open']] as $due => $titles) {
        $found($due)->assertInertia(fn (AssertableInertia $p) => $p->where('total', count($titles))
            ->where('issues', fn ($rows) => collect($rows)->pluck('title')->all() === $titles));
    }
});

it('moves the dates of many tasks by days, each from its own', function () {
    $both = workIssue('Both', ['start_date' => '2026-12-28', 'due_date' => '2026-12-30']);
    $due = workIssue('Due', ['due_date' => '2027-02-27']);
    $none = workIssue('None');
    $ids = [$both->id, $due->id, $none->id];
    $this->actingAs($this->lead)->post('/tasks/bulk', ['ids' => $ids, 'shift_days' => 5, 'due_date' => '2026-12-01'])->assertSessionHasErrors('shift_days');
    $this->post('/tasks/bulk', ['ids' => $ids, 'shift_days' => 400])->assertSessionHasErrors('shift_days');
    $this->post('/tasks/bulk', ['ids' => $ids, 'shift_days' => 5])->assertSessionHasNoErrors()->assertInertiaFlash('toast.type', 'warning');
    $days = fn (Issue $i): array => [$i->refresh()->start_date?->toDateString(), $i->due_date?->toDateString()];
    expect($days($both))->toBe(['2027-01-02', '2027-01-04'])->and($days($due))->toBe([null, '2027-03-04'])->and($days($none))->toBe([null, null]);
});

it('refuses a date shift to who may change many tasks but not edit them', function () {
    $task = workIssue('Dates', ['due_date' => '2026-12-01']);
    $role = Role::query()->create(['key' => 'sorter', 'name_string' => 'Sorter']);
    app(RoleManager::class)->grant($role->refresh(), ['work.view', 'work.bulk_edit']);
    $sorter = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($sorter, $role);
    app()->forgetScopedInstances();

    $this->actingAs($sorter)->post('/tasks/bulk', ['ids' => [$task->id], 'shift_days' => 3])->assertInertiaFlash('toast.type', 'warning');
    expect($task->refresh()->due_date?->toDateString())->toBe('2026-12-01');
});

it('does not shift a date somebody changed in between', function () {
    $task = workIssue('Raced', ['due_date' => '2026-12-01']);
    $done = false;
    Issue::retrieved(function (Issue $i) use (&$done): void {
        if (! $done) {
            $done = true;
            DB::table($i->getTable())->where('id', $i->id)->update(['due_date' => '2026-12-20', 'lock_version' => $i->lock_version + 1]);
        }
    });

    $this->actingAs($this->lead)->post('/tasks/bulk', ['ids' => [$task->id], 'shift_days' => 3])->assertInertiaFlash('toast.type', 'warning');
    expect(Issue::query()->findOrFail($task->id)->due_date?->toDateString())->toBe('2026-12-20');
});

it('filters by a range of due dates, and ignores what is no date', function () {
    workIssue('Early', ['due_date' => '2026-11-30']);
    workIssue('First', ['due_date' => '2026-12-01']);
    workIssue('Last', ['due_date' => '2026-12-31']);
    workIssue('Later', ['due_date' => '2027-01-01']);
    workIssue('Open');
    $found = fn (string $query, array $titles) => $this->actingAs($this->lead)->get("/tasks?sort=title&{$query}")
        ->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('issues', fn ($rows) => collect($rows)->pluck('title')->all() === $titles));

    $found('due_from=2026-12-01&due_to=2026-12-31', ['First', 'Last']);
    $found('due_from=2026-12-31', ['Last', 'Later']);
    $found('due_to=2026-11-30', ['Early']);
    $found('due=range&due_from=2026-02-31&due_to=soon', ['Early', 'First', 'Last', 'Later', 'Open']);
});

it('filters by the days a task was created, as the company counts them', function () {
    foreach (['Night' => '2026-11-30 23:30:00', 'Noon' => '2026-12-02 12:00:00'] as $title => $moment) {
        // The first is already 1 December in Sarajevo.
        Issue::query()->whereKey(workIssue($title)->id)->toBase()->update(['created_at' => $moment]);
    }
    $found = fn (string $query, array $titles) => $this->actingAs($this->lead)->get("/tasks?sort=title&{$query}")
        ->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('issues', fn ($rows) => collect($rows)->pluck('title')->all() === $titles));

    $found('created_from=2026-12-01&created_to=2026-12-01', ['Night']);
    $found('created_to=2026-11-30', []);
    $found('created_from=2026-12-02', ['Noon']);
    $found('created_from=yesterday', ['Night', 'Noon']);
});

it('filters by the days a task was last changed', function () {
    foreach (['Old' => '2026-11-10 12:00:00', 'Fresh' => '2026-11-30 23:30:00'] as $title => $moment) {
        Issue::query()->whereKey(workIssue($title)->id)->toBase()->update(['created_at' => '2026-11-01 12:00:00', 'updated_at' => $moment]);
    }
    $found = fn (string $query, array $titles) => $this->actingAs($this->lead)->get("/tasks?sort=title&{$query}")
        ->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('issues', fn ($rows) => collect($rows)->pluck('title')->all() === $titles));

    $found('updated_from=2026-12-01', ['Fresh']);
    $found('updated_to=2026-11-10', ['Old']);
    $found('updated_from=2026-02-30', ['Fresh', 'Old']);
});

it('sorts by the project, as its task numbers begin', function () {
    $first = $this->project;
    $this->project = workProject('P-00002', 'Arhiva');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    workIssue('Old papers');
    $other = $this->project;
    $this->project = $first;
    workIssue('Front door');
    workIssue('Back door');

    $keys = WorkProject::query()->pluck('key', 'project_id');
    $expected = collect([$keys[$other->id] => ['Old papers'], $keys[$first->id] => ['Front door', 'Back door']])->sortKeys()->flatten()->all();
    $this->actingAs($this->lead)->get('/tasks?sort=project')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('issues', fn ($rows) => collect($rows)->pluck('title')->all() === $expected));
});

it('takes a day of an impossible year as no day', function () {
    workIssue('Any');
    foreach (['created_to=0001-01-01', 'created_from=9999-12-31', 'updated_to=1899-12-31', 'updated_from=9999-12-31'] as $query) {
        $this->actingAs($this->lead)->get("/tasks?{$query}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('issues', 1));
    }
});

it('ends a day at its own midnight, also where the clocks change there', function () {
    // In Santiago 6 September 2026 starts at 01:00: the day before still ends at 00:00 local time.
    Tenant::query()->whereKey(app(TenantContext::class)->id())->update(['timezone' => 'America/Santiago']);
    app()->forgetScopedInstances();
    Issue::query()->whereKey(workIssue('After')->id)->toBase()->update(['created_at' => '2026-09-07 03:30:00']);

    $this->actingAs($this->lead)->get('/tasks?created_to=2026-09-06')->assertInertia(fn (AssertableInertia $p) => $p->has('issues', 0));
});

it('filters by who reported a task', function () {
    workIssue('Mine');
    workIssue('Theirs', ['reporter_id' => $this->member->id]);
    foreach (['me' => 'Mine', $this->member->id => 'Theirs'] as $who => $title) {
        $this->actingAs($this->lead)->get("/tasks?reporter={$who}")
            ->assertInertia(fn (AssertableInertia $p) => $p->where('total', 1)->where('issues.0.title', $title));
    }
    // "me" is whoever asks, not the one who made the project.
    $this->actingAs($this->member)->get('/tasks?reporter=me')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('total', 1)->where('issues.0.title', 'Theirs'));
});

it('sorts the list by a column, either way, with the empty ones last', function () {
    workIssue('Beta', ['priority' => 'low']);
    workIssue('Alpha', ['priority' => 'highest', 'assignee_id' => $this->member->id]);
    workIssue('Gamma', ['due_date' => '2026-12-05', 'assignee_id' => $this->lead->id]);
    $titles = function (string $query): array {
        $found = [];
        $this->actingAs($this->lead)->get("/tasks?{$query}")->assertInertia(function (AssertableInertia $p) use (&$found) {
            $found = array_column($p->toArray()['props']['issues'], 'title');
        });

        return $found;
    };
    $by = [$this->lead->name => 'Gamma', $this->member->name => 'Alpha'];
    ksort($by);

    expect($titles('sort=title'))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($titles('sort=title&dir=desc'))->toBe(['Gamma', 'Beta', 'Alpha'])
        ->and($titles('sort=priority'))->toBe(['Alpha', 'Gamma', 'Beta'])
        ->and($titles('sort=priority&dir=desc'))->toBe(['Beta', 'Gamma', 'Alpha'])
        ->and($titles('sort=assignee'))->toBe([...array_values($by), 'Beta'])
        ->and($titles('sort=assignee&dir=desc'))->toBe([...array_values(array_reverse($by)), 'Beta'])
        ->and($titles('sort=due&dir=desc')[0])->toBe('Gamma')
        ->and($titles('sort=status&dir=sideways'))->toHaveCount(3);
});

it('does the same over the API, within the scopes and permissions', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    $stranger = workUser('project_lead', 'Other Lead');
    Sanctum::actingAs($this->lead, ['work:read', 'work:write']);
    $id = $this->postJson("/api/v1/tasks/projects/{$this->project->id}", ['title' => 'Api', 'issue_type_id' => workType('task')])->assertCreated()->assertJsonPath('key', 'CARO-1')->json('id');
    $this->patchJson("/api/v1/tasks/{$id}", ['points' => 3])->assertOk()->assertJsonPath('points', '3');
    $this->postJson("/api/v1/tasks/{$id}/move", ['status' => 'doing'])->assertOk()->assertJsonPath('category', 'in_progress');
    $this->getJson('/api/v1/tasks?state=in_progress')->assertOk()->assertJsonPath('total', 1);
    $this->getJson("/api/v1/tasks/projects/{$this->project->id}/board")->assertOk()->assertJsonCount(1, 'cards');

    Sanctum::actingAs($this->lead, ['work:read']);
    $this->deleteJson("/api/v1/tasks/{$id}")->assertForbidden();
    Sanctum::actingAs($stranger, ['work:read', 'work:write']);
    $this->getJson("/api/v1/tasks/{$id}")->assertNotFound();
});

// BL-092: a project can be made where a task is made.

it('offers a new project in the task form only to who may make one', function () {
    $admin = workUser('admin', 'Adem');

    $this->actingAs($admin)->get('/tasks')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('newProject.currency', app(TenantContext::class)->current()->base_currency)
        ->where('newProject.companies', [['value' => test()->company->id, 'text' => 'Demo']]));

    $this->actingAs($this->member)->get('/tasks')->assertInertia(fn (AssertableInertia $page) => $page->where('newProject', null));
});

it('returns to the tasks after a project made there', function () {
    $admin = workUser('admin', 'Adem');

    $this->actingAs($admin)->from('/tasks')->post('/projects', [
        'name' => 'Iz zadatka', 'company_id' => $this->company->id, 'billing_model' => 'time_and_material',
        'currency' => 'EUR', 'stay' => true,
    ])->assertSessionHasNoErrors()->assertRedirect('/tasks');

    $project = Project::query()->where('name', 'Iz zadatka')->sole();
    app()->forgetScopedInstances();
    // Whoever made it can put the task on it at once.
    $this->actingAs($admin)->get('/tasks')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('creatable', fn ($ids) => collect($ids)->contains($project->id)));
});

it('opens the tasks before the first project for who can start one', function () {
    $this->project->delete();
    app()->forgetScopedInstances();

    $this->actingAs(workUser('admin', 'Adem'))->get('/tasks')->assertOk();
    $this->actingAs($this->stranger)->get('/tasks')->assertForbidden();
});

// BL-090: how work flows, also without sprints.

it('tells the days work takes and how much is done in each week', function () {
    $quick = workIssue('Quick');
    $slow = workIssue('Slow');
    workIssue('Open');
    $this->travelTo('2026-12-03 09:00:00');
    $this->flushSession()->actingAs($this->lead)->post("/tasks/{$slow->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors()->assertRedirect();
    $this->post("/tasks/{$quick->id}/move", ['status' => 'done'])->assertSessionHasNoErrors()->assertRedirect();
    $this->travelTo('2026-12-09 09:00:00');
    $this->flushSession()->actingAs($this->lead)->post("/tasks/{$slow->id}/move", ['status' => 'done'])->assertSessionHasNoErrors()->assertRedirect();

    $this->flushSession()->actingAs($this->lead)->get("/tasks/projects/{$this->project->id}/reports")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->has('flow.weeks', 12)
        ->where('flow.weeks.10', ['week' => '2026-11-30', 'done' => 1])
        ->where('flow.weeks.11', ['week' => '2026-12-07', 'done' => 1])
        ->has('flow.types', 1)
        ->where('flow.types.0.done', 2)
        // Two and eight days: the middle of both; only the slow one was ever in work.
        ->where('flow.types.0.lead_days', fn ($days) => (float) $days === 5.0)
        ->where('flow.types.0.cycle_days', fn ($days) => (float) $days === 6.0));
});

// BL-091: one board over the tasks of every project, and of one person.

it('shows what was searched for as a board with the steps a person may take', function () {
    $mine = workIssue('Mine', ['assignee_id' => $this->member->id]);
    $other = workIssue('Other');
    workIssue('Big', type: 'epic');
    $old = workIssue('Old');
    $this->post("/tasks/{$old->id}/move", ['status' => 'done']);
    Issue::query()->whereKey($old->id)->update(['resolved_at' => now()->subDays(20)]);

    $this->actingAs($this->member)->get('/tasks?view=board')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('view', 'board')
        ->where('issues', fn ($rows) => collect($rows)->pluck('title')->sort()->values()->all() === ['Mine', 'Other'])
        ->where('moves', fn ($moves) => ($moves[$mine->id]['in_progress'] ?? null) === 'doing' && ($moves[$mine->id]['done'] ?? null) === 'done' && ! isset($moves[$mine->id]['todo'])));

    $this->get('/tasks?view=board&assignee=me')->assertInertia(fn (AssertableInertia $p) => $p->has('issues', 1)->where('issues.0.id', $mine->id));
    $this->get('/tasks')->assertInertia(fn (AssertableInertia $p) => $p->where('moves', null));
});

it('returns to the page after a form, not to what it fetched in the background', function () {
    $this->actingAs($this->lead)->get('/tasks')->assertOk();
    // As the task form does: the choices of a project, without the header of older pages.
    $this->get("/tasks/projects/{$this->project->id}/options", ['Accept' => 'application/json'])->assertOk();

    $this->post("/tasks/projects/{$this->project->id}", ['title' => 'After', 'issue_type_id' => workType('task')])
        ->assertSessionHasNoErrors()->assertRedirect('/tasks');
});

it('keeps a checklist of a task, counted on its card, for who may edit', function () {
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Listed', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $issue = Issue::query()->where('title', 'Listed')->firstOrFail();

    $this->post("/tasks/{$issue->id}/checks", ['text' => ' Draw it '])->assertSessionHasNoErrors();
    $this->post("/tasks/{$issue->id}/checks", ['text' => 'Build it'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$issue->id}/checks", ['text' => ''])->assertSessionHasErrors('text');
    [$first, $second] = IssueCheck::query()->where('issue_id', $issue->id)->orderBy('sort_order')->get()->all();
    $this->patch("/tasks/{$issue->id}/checks/{$first->id}", ['done' => true])->assertSessionHasNoErrors();

    $this->get("/tasks/{$issue->id}")->assertInertia(fn ($page) => $page
        ->where('issue.checklist.0.text', 'Draw it')->where('issue.checklist.0.done', true)->where('issue.checklist.1.done', false));
    $this->get("/tasks/projects/{$this->project->id}/board")->assertInertia(fn ($page) => $page
        ->where('board.cards.0.checks', ['done' => 1, 'total' => 2]));

    // A line of another task is not reached through this one.
    $this->post("/tasks/projects/{$this->project->id}", ['title' => 'Other', 'issue_type_id' => workType('task')]);
    $other = Issue::query()->where('title', 'Other')->firstOrFail();
    $this->delete("/tasks/{$other->id}/checks/{$second->id}")->assertNotFound();
    $this->delete("/tasks/{$issue->id}/checks/{$second->id}")->assertSessionHasNoErrors();
    expect(IssueCheck::query()->count())->toBe(1);

    $outsider = User::factory()->create(['tenant_id' => $this->lead->tenant_id]);
    $this->actingAs($outsider)->post("/tasks/{$issue->id}/checks", ['text' => 'No'])->assertNotFound();
    $this->actingAs($outsider)->patch("/tasks/{$issue->id}/checks/{$first->id}", ['done' => false])->assertNotFound();
});

it('lets who arranges the board say how long done cards stay and what everybody starts with', function () {
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Old', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    Issue::query()->where('title', 'Old')->update(['status' => 'done', 'status_category' => 'done', 'resolved_at' => now()->subDays(20)]);
    $board = "/tasks/projects/{$this->project->id}/board";
    $this->get($board)->assertInertia(fn ($page) => $page->has('board.cards', 0)->where('board.done_days', 14)->where('board.view', null));

    $this->put($board, ['kind' => 'kanban', 'done_days' => 30])->assertSessionHasNoErrors();
    $this->put($board, ['kind' => 'kanban', 'done_days' => 500])->assertSessionHasErrors('done_days');
    // A save that does not say keeps what was set.
    $this->put($board, ['kind' => 'kanban'])->assertSessionHasNoErrors();
    $this->put("{$board}/view", ['view' => ['compact' => true, 'colour' => 'type', 'collapsed' => ['Done']]])->assertSessionHasNoErrors();
    $this->get($board)->assertInertia(fn ($page) => $page->has('board.cards', 1)->where('board.done_days', 30)
        ->where('board.view', ['compact' => true, 'colour' => 'type']));
    $this->put("{$board}/view", ['view' => null])->assertSessionHasNoErrors();
    $this->get($board)->assertInertia(fn ($page) => $page->where('board.view', null));

    $outsider = User::factory()->create(['tenant_id' => $this->lead->tenant_id]);
    $this->actingAs($outsider)->put("{$board}/view", ['view' => ['compact' => true]])->assertNotFound();
});

it('counts where the tasks stood at the end of each week and lists the finished ones', function () {
    $this->travelTo(now()->startOfWeek()->subWeeks(2)->addDay());
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Walked', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $issue = Issue::query()->where('title', 'Walked')->firstOrFail();
    $this->travelTo(now()->addWeek());
    $this->flushSession()->actingAs($this->lead)->post("/tasks/{$issue->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    $this->travelTo(now()->addWeek());
    $this->flushSession()->actingAs($this->lead)->post("/tasks/{$issue->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();

    $this->get("/tasks/projects/{$this->project->id}/reports")->assertInertia(fn ($page) => $page
        ->where('flow.stages.9.todo', 1)->where('flow.stages.9.in_progress', 0)
        ->where('flow.stages.10.in_progress', 1)->where('flow.stages.11.done', 1)->where('flow.stages.11.todo', 0)
        ->has('flow.points', 1)->where('flow.points.0.title', 'Walked')->where('flow.points.0.lead_days', 14));
});

it('keeps open tasks on a board that has more done cards than it can show', function () {
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Done once', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $this->post("/tasks/projects/{$this->project->id}", ['title' => 'Still open', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $open = Issue::query()->where('title', 'Still open')->firstOrFail();
    $done = (array) DB::table('issues')->where('title', 'Done once')->first();
    $rows = [];
    for ($i = 0; $i < 1000; $i++) {
        // Ranked before the open one, as tasks made and finished earlier are.
        $rows[] = [...$done, 'id' => strtolower((string) Str::ulid()), 'no' => 1000 + $i, 'status' => 'done', 'status_category' => 'done', 'resolved_at' => now()->subDay(), 'rank' => '0'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('issues')->insert($chunk);
    }

    $this->get("/tasks/projects/{$this->project->id}/board")->assertInertia(fn ($page) => $page
        ->where('board.cards', fn ($cards) => count($cards) === 1000 && collect($cards)->contains('id', $open->id)));
});

it('writes into the history what was done to a checklist', function () {
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Kept', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $issue = Issue::query()->where('title', 'Kept')->firstOrFail();

    $this->post("/tasks/{$issue->id}/checks", ['text' => 'Sign']);
    $line = IssueCheck::query()->where('issue_id', $issue->id)->firstOrFail();
    $this->patch("/tasks/{$issue->id}/checks/{$line->id}", ['done' => true]);
    // Saying again what is so changes nothing and is not written.
    $this->patch("/tasks/{$issue->id}/checks/{$line->id}", ['done' => true]);
    $this->patch("/tasks/{$issue->id}/checks/{$line->id}", ['text' => 'Sign twice']);
    $this->delete("/tasks/{$issue->id}/checks/{$line->id}");

    expect(IssueEvent::query()->where('issue_id', $issue->id)->where('field', 'checklist')->orderBy('id')->get()->map(fn (IssueEvent $e): array => [$e->actor_id, $e->old_value, $e->new_value])->all())
        ->toBe([
            [$this->lead->id, null, '☐ Sign'],
            [$this->lead->id, '☐ Sign', '☑ Sign'],
            [$this->lead->id, '☑ Sign', '☑ Sign twice'],
            [$this->lead->id, '☑ Sign twice', null],
        ]);
});

it('does not offer on the board a step that asks for a comment', function () {
    $task = workIssue('Ask first');
    $definition = WorkflowDefinition::query()->findOrFail(Issue::query()->findOrFail($task->id)->workflow_id);
    $current = WorkflowVersion::query()->findOrFail($definition->current_version_id);
    $content = $current->content;
    $content['transitions'] = array_map(fn (array $step): array => $step['to'] === 'done' ? [...$step, 'require' => ['comment']] : $step, $content['transitions']);
    app(Definitions::class)->publish($definition->id, $definition->name, $content, [], $current->version_no, workUser('admin', 'Admin'));

    // The board has no field for a comment, so the step is taken on the task itself.
    $this->actingAs($this->lead)->get('/tasks?view=board')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('moves', fn ($moves) => ($moves[$task->id]['in_progress'] ?? null) === 'doing' && ! isset($moves[$task->id]['done'])));
});

it('keeps a finished card on the board over all projects as long as its project says', function () {
    $task = workIssue('Old');
    $this->post("/tasks/{$task->id}/move", ['status' => 'done']);
    Issue::query()->whereKey($task->id)->update(['resolved_at' => now()->subDays(20)]);
    $titles = fn () => collect($this->actingAs($this->lead)->get('/tasks?view=board')->viewData('page')['props']['issues'])->pluck('title')->all();

    // The usual 14 days, then what the project has set, longer or shorter.
    expect($titles())->toBe([]);
    $this->put("/tasks/projects/{$this->project->id}/board", ['kind' => 'kanban', 'done_days' => 30])->assertSessionHasNoErrors();
    expect($titles())->toBe(['Old']);
    $this->put("/tasks/projects/{$this->project->id}/board", ['kind' => 'kanban', 'done_days' => 7])->assertSessionHasNoErrors();
    Issue::query()->whereKey($task->id)->update(['resolved_at' => now()->subDays(10)]);
    expect($titles())->toBe([]);
});

it('keeps the open cards when the board over all projects is full', function () {
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Still open', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $open = Issue::query()->where('title', 'Still open')->firstOrFail();
    Issue::query()->whereKey($open->id)->update(['updated_at' => now()->subDays(3)]);
    $done = (array) DB::table('issues')->where('id', $open->id)->first();
    $rows = [];
    for ($i = 0; $i < 1000; $i++) {
        $rows[] = [...$done, 'id' => strtolower((string) Str::ulid()), 'no' => 1000 + $i, 'status' => 'done', 'status_category' => 'done', 'resolved_at' => now()->subDay(), 'updated_at' => now()];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('issues')->insert($chunk);
    }

    $this->get('/tasks?view=board')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('total', 1001)
        ->where('issues', fn ($cards) => count($cards) === 1000 && collect($cards)->contains('id', $open->id)));
});

it('shows on the board over all projects no card of a project that is not the person\'s, however long it keeps them', function () {
    $other = workProject('P-HIDDEN', 'Hidden');
    workIssue('Mine');
    $this->actingAs($this->lead)->post("/tasks/projects/{$this->project->id}", ['title' => 'Ours done', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $admin = workUser('admin', 'Admin');
    $this->actingAs($admin)->post("/tasks/projects/{$other->id}", ['title' => 'Theirs', 'issue_type_id' => workType('task')])->assertSessionHasNoErrors();
    $this->put("/tasks/projects/{$other->id}/board", ['kind' => 'kanban', 'done_days' => 365])->assertSessionHasNoErrors();
    Issue::query()->whereIn('title', ['Theirs', 'Ours done'])->update(['status' => 'done', 'status_category' => 'done', 'resolved_at' => now()->subDays(2)]);

    $this->actingAs($this->member)->get('/tasks?view=board')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('issues', fn ($rows) => collect($rows)->pluck('title')->sort()->values()->all() === ['Mine', 'Ours done']));
});

// The findings of the QA review of 0.15.0.

it('shows finished work on the board although the list was narrowed to open tasks', function () {
    $done = workIssue('Finished');
    $this->post("/tasks/{$done->id}/move", ['status' => 'done']);

    $this->get('/tasks?view=board&state=open&project='.$this->project->id)->assertInertia(fn (AssertableInertia $p) => $p
        ->has('issues', 1)->where('issues.0.id', $done->id)->missing('filters.state'));
    $this->get('/tasks?state=open')->assertInertia(fn (AssertableInertia $p) => $p->has('issues', 0)->where('filters.state', 'open'));
});

it('keeps the age of a task that is only put in another place of the order', function () {
    $first = workIssue('First');
    $second = workIssue('Second');
    $before = $second->refresh()->updated_at->toIso8601String();

    $this->travelTo('2026-12-01 09:05:00');
    $this->post("/tasks/{$second->id}/rank", ['before' => $first->id])->assertSessionHasNoErrors();

    expect(Issue::query()->orderBy('rank')->pluck('no')->all())->toBe([2, 1])
        ->and($second->refresh()->updated_at->toIso8601String())->toBe($before);
});

it('tells the boards which day it is where the company works', function () {
    $this->lead->tenant->update(['timezone' => 'Europe/Sarajevo']);
    app()->forgetScopedInstances();
    $this->travelTo('2026-12-01 23:30:00');

    $this->actingAs($this->lead)->get("/tasks/projects/{$this->project->id}/board")
        ->assertInertia(fn (AssertableInertia $p) => $p->where('today', '2026-12-02')->where('timeZone', 'Europe/Sarajevo'));
});

it('lets only those who manage boards set the display for the team', function () {
    $this->actingAs($this->member)->put("/tasks/projects/{$this->project->id}/board/view", ['view' => ['compact' => true]])->assertForbidden();
});

it('shows a task beside the list to who may see it, and nothing to everybody else', function () {
    $task = workIssue('Beside');
    $this->actingAs($this->member)->get("/tasks?task={$task->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('opened.title', 'Beside')->where('opened.may.comment', true)
            // The panel changes these three itself, so it needs what can be chosen.
            ->where('opened.priorities', Issue::PRIORITIES)->has('opened.people.0.name')->where('opened.version', 1));

    // Not a number, one that is not there and one that may not be seen: no task and no error.
    foreach (['abc', '01jzzzzzzzzzzzzzzzzzzzzzzz'] as $id) {
        $this->actingAs($this->member)->get("/tasks?task={$id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('opened', null));
    }
    $this->actingAs($this->member)->get('/tasks?task[]=x')->assertOk();

    $other = workProject('P-00002', 'Elsewhere');
    ProjectMember::query()->create(['project_id' => $other->id, 'user_id' => $this->stranger->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $this->actingAs($this->stranger)->get("/tasks?task={$task->id}")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('opened', null));
});

it('lists the own open tasks on the dashboard, those with a date first', function () {
    workIssue('Undated', ['assignee_id' => $this->member->id]);
    workIssue('Late', ['assignee_id' => $this->member->id, 'due_date' => '2026-11-30']);
    workIssue('Soon', ['assignee_id' => $this->member->id, 'due_date' => '2026-12-03']);
    workIssue('Of another', ['assignee_id' => $this->lead->id, 'due_date' => '2026-12-02']);

    $this->actingAs($this->member)->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('tasks.today', '2026-12-01')
            ->where('tasks.rows', fn ($rows) => collect($rows)->pluck('title')->all() === ['Late', 'Soon', 'Undated']));

    // Without the right to see tasks there is no list.
    $this->actingAs($this->stranger)->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('tasks', null));
});

it('has no task list on the dashboard when tasks are switched off', function () {
    workIssue('Hidden', ['assignee_id' => $this->member->id]);
    app(TenantModules::class)->disable('work');
    app()->forgetScopedInstances();

    $this->actingAs($this->member)->get('/dashboard')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('tasks', null));
});

// BL-099: a card is dropped in another column and another row in one request.

/** A story on the workflow with a review, where a member may not go to "done" from "doing". */
function workStory(): Issue
{
    $admin = workUser('admin', 'Admin');
    test()->actingAs($admin)->put('/tasks/types/'.workType('story'), ['name' => 'Story', 'level' => 0, 'workflow_id' => app(Workflows::class)->standard('software')->id, 'active' => true])->assertSessionHasNoErrors();
    $story = workIssue('Build', [], 'story');
    test()->actingAs(test()->lead)->post("/tasks/{$story->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    // Moving it on took it for the lead: it is nobody's again.
    Issue::query()->whereKey($story->id)->toBase()->update(['assignee_id' => null]);

    return $story->refresh();
}

it('drops a card in another column and another row in one request, with one entry per change', function () {
    $task = workIssue('Card');
    $other = workIssue('Next');
    $before = IssueEvent::query()->count();

    $this->actingAs($this->lead)->post("/tasks/{$task->id}/drop", ['status' => 'doing', 'assignee_id' => $this->member->id, 'priority' => 'high', 'before' => $other->id, 'version' => $task->lock_version])->assertSessionHasNoErrors();

    $task->refresh();
    expect($task->only(['status', 'assignee_id', 'priority']))->toBe(['status' => 'doing', 'assignee_id' => $this->member->id, 'priority' => 'high'])
        ->and($task->rank < $other->refresh()->rank)->toBeTrue()
        ->and(IssueEvent::query()->where('issue_id', $task->id)->pluck('field')->sort()->values()->all())->toBe(['assignee_id', 'created', 'priority', 'status', 'status_category'])
        ->and(IssueEvent::query()->count() - $before)->toBe(4);
});

it('applies nothing when the workflow refuses the step of a drop', function () {
    $story = workStory();
    $events = IssueEvent::query()->count();
    $version = $story->lock_version;

    $this->actingAs($this->member)->post("/tasks/{$story->id}/drop", ['status' => 'done', 'assignee_id' => $this->member->id])->assertSessionHasErrors('transition');

    $story->refresh();
    expect($story->assignee_id)->toBeNull()->and($story->status)->toBe('doing')->and($story->lock_version)->toBe($version)->and(IssueEvent::query()->count())->toBe($events);
});

it('applies nothing when the step wants what the row of the drop does not give', function () {
    $story = workStory();
    // To review needs somebody who works on it: dropped into the row of nobody, the step is refused.
    $this->actingAs($this->lead)->post("/tasks/{$story->id}/drop", ['transition' => 'to_review', 'priority' => 'low'])->assertSessionHasErrors('transition');
    expect($story->refresh()->priority)->toBe('normal')->and($story->status)->toBe('doing');

    // The row gives it: the same drop goes through.
    $this->post("/tasks/{$story->id}/drop", ['transition' => 'to_review', 'assignee_id' => $this->member->id])->assertSessionHasNoErrors();
    expect($story->refresh()->status)->toBe('review')->and($story->assignee_id)->toBe($this->member->id);
});

it('applies nothing when a part of a drop is not permitted', function () {
    $task = workIssue('Card');
    $other = workIssue('Next');
    $events = IssueEvent::query()->count();

    // A member may move a task and take it, but neither edit its priority, give it to others nor change its place.
    foreach ([['priority' => 'high'], ['assignee_id' => $this->lead->id], ['before' => $other->id]] as $part) {
        $this->actingAs($this->member)->post("/tasks/{$task->id}/drop", ['status' => 'doing', ...$part])->assertForbidden();
    }
    $this->actingAs($this->stranger)->post("/tasks/{$task->id}/drop", ['status' => 'doing'])->assertNotFound();

    expect($task->refresh()->only(['status', 'assignee_id', 'priority']))->toBe(['status' => 'todo', 'assignee_id' => null, 'priority' => 'normal'])
        ->and(IssueEvent::query()->count())->toBe($events);

    // What a member may do, a drop does too: take the task and move it.
    $this->actingAs($this->member)->post("/tasks/{$task->id}/drop", ['status' => 'doing', 'assignee_id' => $this->member->id])->assertSessionHasNoErrors();
    expect($task->refresh()->only(['status', 'assignee_id']))->toBe(['status' => 'doing', 'assignee_id' => $this->member->id]);
});

it('refuses a drop on a task somebody changed meanwhile, as the other changes do', function () {
    $task = workIssue('Card');
    $this->actingAs($this->lead)->patch("/tasks/{$task->id}", ['title' => 'Faster', 'version' => 1])->assertSessionHasNoErrors();

    $this->post("/tasks/{$task->id}/drop", ['status' => 'doing', 'priority' => 'high', 'version' => 1])->assertSessionHasErrors('version');
    expect($task->refresh()->only(['status', 'priority']))->toBe(['status' => 'todo', 'priority' => 'normal']);

    $this->post("/tasks/{$task->id}/drop", ['status' => 'doing', 'priority' => 'high', 'version' => $task->lock_version])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('doing');
});

it('keeps the old requests for the row and for the column', function () {
    $task = workIssue('Card');
    $this->actingAs($this->lead);
    $this->patch("/tasks/{$task->id}", ['priority' => 'low'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/rank", ['after' => $task->id])->assertSessionHasNoErrors();
    expect($task->refresh()->only(['status', 'priority']))->toBe(['status' => 'doing', 'priority' => 'low']);
});

it('drops a card over the API and answers the reason of a refusal', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    $story = workStory();
    Sanctum::actingAs($this->lead, ['work:read', 'work:write']);

    $this->postJson("/api/v1/tasks/{$story->id}/drop", ['transition' => 'to_review', 'priority' => 'low'])->assertUnprocessable()->assertJsonValidationErrors('transition');
    expect($story->refresh()->priority)->toBe('normal');

    $this->postJson("/api/v1/tasks/{$story->id}/drop", ['transition' => 'to_review', 'assignee_id' => $this->member->id, 'priority' => 'low'])->assertOk()
        ->assertJsonPath('status', 'review')->assertJsonPath('priority', 'low');

    Sanctum::actingAs($this->lead, ['work:read']);
    $this->postJson("/api/v1/tasks/{$story->id}/drop", ['priority' => 'high'])->assertForbidden();
    Sanctum::actingAs(workUser('project_lead', 'Other Lead'), ['work:read', 'work:write']);
    $this->postJson("/api/v1/tasks/{$story->id}/drop", ['priority' => 'high'])->assertNotFound();
    expect($story->refresh()->priority)->toBe('low');
});

it('does not drop the card of another company', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, function () use ($other) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Foreign', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        return app(Issues::class)->create($project->id, ['title' => 'Foreign', 'issue_type_id' => workType('task')], [], User::factory()->create(['tenant_id' => $other->id]));
    });

    $this->actingAs($this->lead)->post("/tasks/{$foreign->id}/drop", ['status' => 'doing', 'priority' => 'high'])->assertNotFound();
    Sanctum::actingAs($this->lead, ['work:read', 'work:write']);
    $this->postJson("/api/v1/tasks/{$foreign->id}/drop", ['priority' => 'high'])->assertNotFound();
    expect(app(TenantContext::class)->run($other, fn () => Issue::query()->findOrFail($foreign->id)->only(['status', 'priority'])))->toBe(['status' => 'todo', 'priority' => 'normal']);
});

it('checks the right to take a task again on the locked row, when somebody else took it after the first check', function () {
    $task = workIssue('Card');
    $issues = app(Issues::class);
    // The check at the door saw nobody on the task; before the lock the lead took it.
    $recheck = function (Issue $locked): void {
        abort_unless($locked->assignee_id === null || $locked->assignee_id === test()->member->id, 403, __('work:errors.no_drop'));
    };
    Issue::query()->whereKey($task->id)->toBase()->update(['assignee_id' => $this->lead->id]);

    expect(fn () => $issues->drop($task->id, ['assignee_id' => $this->member->id], null, 'doing', true, null, null, null, $this->member, $recheck))
        ->toThrow(HttpException::class)
        ->and($task->refresh()->only(['status', 'assignee_id']))->toBe(['status' => 'todo', 'assignee_id' => $this->lead->id]);
});

it('lets the digest ask again whether a person may still open the task of a notice', function () {
    $issue = workIssue('Secret plan');
    $guard = app(IssueGuard::class);
    $notice = new IssueNotice('work.assigned', 'P-00001-1', 'Secret plan', $issue->id, 'Ana', null);

    expect($notice->subject())->toBe(['issues', $issue->id])
        ->and($guard->subject())->toBe('issues')
        ->and($guard->mayOpen($this->member, $issue->id))->toBeTrue();

    // Removed from the project after the notice was made.
    ProjectMember::query()->where('user_id', $this->member->id)->delete();
    app()->forgetScopedInstances();

    expect(app(IssueGuard::class)->mayOpen($this->member, $issue->id))->toBeFalse()
        ->and(app(IssueGuard::class)->mayOpen($this->stranger, $issue->id))->toBeFalse();
});

/** @param array<string, mixed> $more  what the steps to a status ask for and do, as the page sends it */
function workStep(Issue $task, string $to, array $more): void
{
    $id = Issue::query()->findOrFail($task->id)->workflow_id;
    test()->actingAs(User::query()->where('name', 'Admin')->first() ?? workUser('admin', 'Admin'));
    $now = test()->get("/workflows/{$id}")->assertOk()->inertiaProps('workflow');
    $ways = array_map(fn (array $t): array => $t['to'] === $to ? [...$t, ...$more] : $t, $now['transitions']);
    test()->put("/workflows/{$id}", ['name' => $now['name'], 'version' => $now['version'], 'statuses' => $now['statuses'], 'transitions' => $ways])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
}

/** @return list<string> the statuses a person is offered on the page of a task */
function workWays(Issue $task, User $user): array
{
    app()->forgetScopedInstances();

    return array_column(test()->actingAs($user)->get("/tasks/{$task->id}")->assertOk()->inertiaProps('issue')['transitions'], 'to');
}

it('keeps a step for other eyes than those of the step before (S-1762)', function () {
    $task = workIssue('Four eyes');
    $emir = workUser('employee', 'Emir', 'project_member');
    workStep($task, 'done', ['other' => true]);
    // Whoever made the task took the first step.
    expect(workWays($task, $this->lead))->toBe(['In progress'])->and(workWays($task, $this->member))->toBe(['In progress', 'Done']);
    $this->actingAs($this->member)->post("/tasks/{$task->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    expect(workWays($task, $this->member))->toBe(['To do'])->and(workWays($task, $emir))->toBe(['To do', 'Done']);
    $this->actingAs($this->member)->get('/tasks?view=board')->assertInertia(fn (AssertableInertia $p) => $p->where('moves', fn ($moves) => ! isset($moves[$task->id]['done'])));
    $this->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasErrors(['transition' => 'Somebody other than the person who took the step before has to take this one.']);
    // A rule of somebody else is no second person.
    $other = app(Causation::class)->within(['r'], function () use ($task, $emir): ?string {
        try {
            app(Issues::class)->move($task->id, 'done', true, null, $emir);
        } catch (ValidationException $e) {
            return $e->getMessage();
        }

        return null;
    }, 'Rule');
    expect($other)->toContain('Somebody other');
    $this->actingAs($emir)->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('done');
});

it('lets the reporter or people with a role take a step (S-1762)', function () {
    $task = workIssue('Who');
    Issue::query()->whereKey($task->id)->update(['reporter_id' => $this->member->id]);
    $emir = workUser('employee', 'Emir', 'project_member');
    workStep($task, 'done', ['who' => 'reporter']);
    expect(workWays($task, $this->member))->toContain('Done')->and(workWays($task, $emir))->not->toContain('Done')->and(workWays($task, $this->lead))->toContain('Done');

    $role = ProjectRole::query()->create(['key' => 'tester', 'is_system' => false]);
    app(RoleManager::class)->grantInProject($role, ['work.view', 'work.transition']);
    $tester = workUser('employee', 'Tess', 'tester');
    workStep($task, 'done', ['who' => 'role', 'roles' => [$role->id]]);
    expect(workWays($task, $tester))->toContain('Done')->and(workWays($task, $this->member))->not->toContain('Done')->and(workWays($task, $this->lead))->toContain('Done');
    $this->actingAs($emir)->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasErrors('transition');
    $this->actingAs($tester)->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
});

it('asks for more before a step, also for an own field, and says what is missing (S-1762)', function () {
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $sprint = Sprint::query()->create(['project_id' => $this->project->id, 'name' => 'S1', 'state' => 'active']);
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $admin = workUser('admin', 'Admin');
    $save = fn (string $name, ?array $projects) => app(Fields::class)->save(null, ['name' => $name, 'kind' => 'text', 'required' => false, 'active' => true, 'options' => [], 'project_ids' => $projects, 'type_ids' => null], $admin);
    $origin = $save('Origin', null);
    $far = $save('Far', [workProject('P-00009', 'Far')->id]);
    $task = workIssue('Needs', ['work_package_id' => $package->id]);
    $part = workIssue('Needs part', ['parent_id' => $task->id], 'subtask');
    workStep($task, 'done', ['require' => ['description', 'start_date', 'sprint', 'label', 'time', "field:{$origin->id}", "field:{$far->id}"]]);

    $this->actingAs($this->lead)->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.transitions.1.missing', ['description', 'start_date', 'sprint', 'label', 'time', "field:{$origin->id}"]));
    $this->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasErrors(['transition' => 'First needed: a description, a start date, a sprint, a label, booked time, Origin']);
    $this->patch("/tasks/{$task->id}", ['description' => 'What', 'start_date' => '2026-12-01', 'sprint_id' => $sprint->id, 'labels' => ['a'], 'fields' => [$origin->id => 'Shop']])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasErrors(['transition' => 'First needed: booked time']);
    // Time of a sub-task is time of the task, as its page counts it.
    $this->post("/tasks/{$part->id}/time", ['minutes' => 30, 'date' => '2026-12-01'])->assertRedirect()->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('done');
});

it('tells the people a step names, each once and only who may see the task (S-1762)', function () {
    $role = ProjectRole::query()->create(['key' => 'silent', 'is_system' => false]);
    $blind = workUser('employee', 'Blind', 'silent');
    $task = workIssue('Tell', ['assignee_id' => $this->member->id]);
    $emir = workUser('employee', 'Emir', 'project_member');
    workStep($task, 'doing', ['tell' => ['lead', 'reporter', "role:{$role->id}"]]);
    workQueue();
    Notification::fake();
    // The lead reported the task and watches it as well.
    $this->actingAs($emir)->post("/tasks/{$task->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    workQueue();
    Notification::assertSentToTimes($this->lead, IssueNotice::class, 1);
    Notification::assertNotSentTo($blind, IssueNotice::class);
    // Somebody who does not watch hears of it as well.
    IssueWatcher::query()->where('issue_id', $task->id)->delete();
    workStep($task, 'done', ['tell' => ['assignee']]);
    $this->actingAs($emir)->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    workQueue();
    Notification::assertSentToTimes($this->lead, IssueNotice::class, 1);
    Notification::assertSentTo($this->member, IssueNotice::class, fn (IssueNotice $n): bool => $n->type() === 'work.changed' && $n->arguments()['status'] === 'Done');
});

it('counts the owner of a rule and who pressed its button as those who took its step (S-1762, review)', function () {
    app(TenantModules::class)->enable('automation');
    app()->forgetScopedInstances();
    $emir = workUser('project_lead', 'Emir', 'project_member');
    $third = workUser('employee', 'Third', 'project_member');
    $task = workIssue('By a rule');
    workStep($task, 'done', ['other' => true]);
    $this->actingAs($this->lead)->post('/automation', ['name' => 'Start it', 'project_id' => $this->project->id, 'trigger' => 'work.manual', 'steps' => [['do' => 'work.move', 'settings' => ['status' => 'doing']]]])->assertSessionHasNoErrors();
    $rule = Rule::query()->sole();
    $this->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    $this->actingAs($emir)->post("/automation/{$rule->id}/start", ['item' => $task->id])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe('doing');
    // The lead owns the rule, Emir set it off; the third person has not touched the task.
    expect(workWays($task, $this->lead))->not->toContain('Done')->and(workWays($task, $emir))->not->toContain('Done')->and(workWays($task, $third))->toContain('Done');
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($emir, ['work:read', 'work:write']);
    $this->postJson("/api/v1/tasks/{$task->id}/move", ['status' => 'done'])->assertStatus(422)->assertJsonValidationErrors('transition');
});

it('counts the owner of the rule that made a task, and keeps the person before a rule (S-1762, review)', function () {
    $emir = workUser('employee', 'Emir', 'project_member');
    $made = app(Causation::class)->within(['r'], fn (): Issue => workIssue('Made by a rule'), 'Rule');
    workStep($made, 'done', ['other' => true]);
    expect(workWays($made, $this->lead))->not->toContain('Done')->and(workWays($made, $emir))->toContain('Done');

    $task = workIssue('Passed on');
    $this->actingAs($this->member)->post("/tasks/{$task->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    app(Causation::class)->within(['r'], fn () => app(Issues::class)->move($task->id, 'todo', true, null, $this->lead), 'Rule');
    // A rule of somebody else does not free the person who took the step before it.
    expect(workWays($task, $this->member))->not->toContain('Done')->and(workWays($task, $this->lead))->not->toContain('Done')->and(workWays($task, $emir))->toContain('Done');
});

it('does not pass the check of a second person by a change of the type (S-1762, review)', function () {
    $task = workIssue('Detour');
    workStep($task, 'done', ['other' => true]);
    $free = workType('story');
    $checked = workType('task');
    $admin = User::query()->where('name', 'Admin')->sole();
    $this->actingAs($admin)->post('/workflows', ['name' => 'Free', 'template' => 'simple'])->assertRedirect();
    $id = WorkflowDefinition::query()->where('name', 'Free')->sole()->id;
    IssueType::query()->whereKey($free)->update(['workflow_id' => $id]);
    app()->forgetScopedInstances();
    $this->actingAs($this->lead)->post("/tasks/{$task->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    $this->patch("/tasks/{$task->id}", ['issue_type_id' => $free])->assertSessionHasNoErrors();
    $this->post("/tasks/{$task->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    $this->patch("/tasks/{$task->id}", ['issue_type_id' => $checked])->assertSessionHasNoErrors();
    // Nobody else looked: the task starts anew in the workflow that asks for it.
    expect($task->refresh()->status)->toBe('todo')->and($task->resolved_at)->toBeNull();

    // A status that needs no second person stays, and the change of the type is no step of anybody.
    $other = workIssue('Under way');
    $this->actingAs($this->member)->post("/tasks/{$other->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    $this->actingAs($this->lead)->patch("/tasks/{$other->id}", ['issue_type_id' => $free])->assertSessionHasNoErrors();
    $this->patch("/tasks/{$other->id}", ['issue_type_id' => $checked])->assertSessionHasNoErrors();
    expect($other->refresh()->status)->toBe('doing')->and(workWays($other, $this->member))->not->toContain('Done')->and(workWays($other, $this->lead))->toContain('Done');
});

it('lets only who manages types take a check by a second person out of a project (BL-174, WFL-1)', function () {
    $task = workIssue('Switch');
    workStep($task, 'done', ['other' => true]);
    $admin = User::query()->where('name', 'Admin')->sole();
    $this->actingAs($admin)->post('/workflows', ['name' => 'Free', 'template' => 'simple'])->assertRedirect();
    $free = WorkflowDefinition::query()->where('name', 'Free')->sole()->id;
    app()->forgetScopedInstances();
    $save = fn (User $by, ?string $workflow) => $this->actingAs($by)->put("/tasks/projects/{$this->project->id}/settings", ['key' => 'CARO', 'types' => [['id' => workType('task'), 'enabled' => true, 'workflow_id' => $workflow]]]);
    $save($this->lead, $free)->assertSessionHasErrors('types.0.workflow_id');
    expect($task->refresh()->workflow_id)->not->toBe($free);
    // A type without tasks yet has nothing to go around: a project is set up from a template that way.
    app(IssueTypes::class)->saveFor($this->project->id, workType('bug'), true, $free, $this->lead);
    // Nor the way round: done without the check and then back to it, with a task that got the type later.
    $own = workIssue('Way round', [], 'bug');
    $this->actingAs($this->lead)->post("/tasks/{$own->id}/move", ['status' => 'doing'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$own->id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->put("/tasks/projects/{$this->project->id}/settings", ['key' => 'CARO', 'types' => [['id' => workType('bug'), 'enabled' => true, 'workflow_id' => null]]])->assertSessionHasErrors('types.0.workflow_id');
    expect($own->refresh()->workflow_id)->toBe($free);
    // What stays as it is does not count, and a check may be added by the lead.
    $save($this->lead, null)->assertSessionHasNoErrors();
    $save($admin, $free)->assertSessionHasNoErrors();
    expect($task->refresh()->workflow_id)->toBe($free);
    $save($this->lead, null)->assertSessionHasNoErrors();
    expect($task->refresh()->workflow_id)->not->toBe($free);
});

it('asks the database no more often for tasks of more projects, the ones changed last first (S-1768)', function () {
    $admin = workUser('admin', 'Adm In');
    $first = workIssue('Project one');
    $look = function (int $projects) use ($admin): int {
        app()->forgetScopedInstances();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($admin)->get('/tasks')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('issues', $projects)->where('issues.0.title', $projects === 1 ? 'Project one' : 'Of 6'));

        return count(DB::getQueryLog());
    };
    $look(1);
    $few = $look(1);
    foreach (range(1, 6) as $i) {
        $project = workProject("P-1000{$i}", "Extra {$i}");
        $this->travel(1)->minutes();
        app(Issues::class)->create($project->id, ['title' => "Of {$i}", 'issue_type_id' => $first->issue_type_id], [], $admin);
    }
    expect($look(7))->toBe($few);
});

it('puts tasks changed at the same moment in the order they were made, the newest first (S-1768, review)', function () {
    $made = array_map(fn (string $title): string => workIssue($title)->id, ['One', 'Two', 'Three']);
    DB::table('issues')->update(['updated_at' => '2026-12-01 09:00:00']);
    $ids = fn (string $dir): array => array_column($this->get("/tasks?sort=updated&dir={$dir}")->assertOk()->inertiaProps('issues'), 'id');
    sort($made);
    expect($ids('asc'))->toBe($made)->and($ids('desc'))->toBe(array_reverse($made));
});

it('asks the database no more often for the board over all projects with more of them (S-1768)', function () {
    $admin = workUser('admin', 'Adm In');
    $first = workIssue('Project one');
    $look = function (User $user, int $projects): int {
        app()->forgetScopedInstances();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($user)->get('/tasks?view=board')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('issues', $projects)->has('moves', $projects));

        return count(DB::getQueryLog());
    };
    $look($admin, 1);
    $few = $look($admin, 1);
    $look($this->member, 1);
    $fewOfMember = $look($this->member, 1);
    foreach (range(1, 6) as $i) {
        $project = workProject("P-1000{$i}", "Extra {$i}");
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->member->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->sole()->id]);
        app(Permissions::class)->flush();
        app(Issues::class)->create($project->id, ['title' => "Of {$i}", 'issue_type_id' => $first->issue_type_id], [], $admin);
    }
    expect($look($admin, 7))->toBe($few)->and($look($this->member, 7))->toBe($fewOfMember);
});

it('offers a new label of a project at once and a removed one no more, although the list is kept (S-1768)', function () {
    $labels = fn (): array => $this->actingAs($this->member)->get('/tasks?project='.$this->project->id)->assertOk()->inertiaProps('options')['labels'];
    $task = workIssue('First', ['labels' => ['urgent']]);
    expect($labels())->toBe(['urgent']);

    $this->actingAs($this->lead)->patch("/tasks/{$task->id}", ['labels' => ['urgent', 'web']])->assertSessionHasNoErrors();
    expect($labels())->toBe(['urgent', 'web']);

    $this->actingAs($this->lead)->patch("/tasks/{$task->id}", ['labels' => ['web']])->assertSessionHasNoErrors();
    expect($labels())->toBe(['web']);
    app(Issues::class)->delete($task->id, $this->lead);
    expect($labels())->toBe([]);
});

it('asks the database no more often for a board with more cards (0.20, review)', function () {
    $count = function (): int {
        app()->forgetScopedInstances();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->member)->get('/tasks?view=board&project='.$this->project->id)->assertOk();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 3) as $i) {
        workIssue("Few {$i}");
    }
    $count();
    $few = $count();
    foreach (range(1, 12) as $i) {
        workIssue("Many {$i}");
    }
    expect($count())->toBe($few);
});

/*
 * S-1780: what the threat model of tasks left open.
 */

it('mentions a task in the history without its number to who may not see it (S-1780, WRK-1)', function () {
    $here = workIssue('Here');
    $there = app(Issues::class)->create(workProject('P-00009', 'Hidden')->id, ['title' => 'There', 'issue_type_id' => workType('task')], [], workUser('admin', 'Boss'));
    app(Issues::class)->note($here, 'link', null, $there->id, $this->lead);
    $this->actingAs($this->member)->get("/tasks/{$here->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.history.0.field', 'link')->where('issue.history.0.new', 'a task you may not see'));
    $this->actingAs(workUser('admin', 'Seer'))->get("/tasks/{$here->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.history.0.new', app(IssueReader::class)->key($there)));
});

it('writes an edited comment into the audit log and names the rule that wrote one (S-1780, WRK-2, WRK-3)', function () {
    $task = workIssue('One');
    $comment = app(Issues::class)->comment($task, 'First words', $this->member);
    $this->actingAs($this->member)->put("/tasks/{$task->id}/comments/{$comment->id}", ['body' => 'Other words'])->assertSessionHasNoErrors();
    $entry = AuditEntry::query()->where('action', 'work.comment_edited')->sole();
    expect(json_encode($entry->contextData()))->not->toContain('words');
    app(Causation::class)->within(['r1'], fn () => app(Issues::class)->comment($task, 'By itself', $this->lead), 'Nightly', null);
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.comments.0.rule', null)->where('issue.comments.1.rule', 'Nightly'));
});

it('empties a text of the history wherever it stood, for who may delete tasks (S-1780, WRK-4)', function () {
    $task = workIssue('One', ['description' => 'Start']);
    foreach (['Password: hunter', 'Clean'] as $text) {
        app(Issues::class)->change($task->id, ['description' => $text], null, null, $this->lead);
    }
    app(Issues::class)->change($task->id, ['priority' => 'high'], null, null, $this->lead);
    $event = IssueEvent::query()->where('field', 'description')->where('new_value', 'Password: hunter')->sole();
    $other = IssueEvent::query()->where('field', 'priority')->sole();
    $this->actingAs($this->member)->delete("/tasks/{$task->id}/history/{$event->id}")->assertForbidden();
    $boss = workUser('admin', 'Boss');
    $this->actingAs($boss)->delete("/tasks/{$task->id}/history/{$other->id}")->assertNotFound();
    $this->delete('/tasks/'.workIssue('Two')->id."/history/{$event->id}")->assertNotFound();
    $this->delete("/tasks/{$task->id}/history/{$event->id}")->assertRedirect()->assertSessionHasNoErrors();
    expect(fn () => $other->update(['new_value' => 'low']))->toThrow(LogicException::class);
    expect(IssueEvent::query()->where('field', 'description')->where(fn ($q) => $q->where('old_value', 'like', '%hunter%')->orWhere('new_value', 'like', '%hunter%'))->count())->toBe(0)
        ->and(IssueEvent::query()->where('field', 'description')->where('new_value', 'Clean')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'work.history_emptied')->count())->toBe(1);
});

it('removes for good what was deleted long ago, and keeps what hours were booked on (S-1780, WRK-8)', function () {
    [$old, $booked, $young] = [workIssue('Old'), workIssue('Booked'), workIssue('Young')];
    $part = workIssue('Part', ['parent_id' => $old->id], 'subtask');
    $boss = workUser('admin', 'Boss');
    $this->actingAs($this->lead)->post("/tasks/{$old->id}/files", ['file' => UploadedFile::fake()->createWithContent('note.txt', 'hello')])->assertSessionHasNoErrors();
    $stored = StoredFile::query()->sole();
    app(Issues::class)->comment($old, 'Words', $this->lead);
    app(Issues::class)->change($booked->id, ['description' => 'Secret'], null, null, $this->lead);
    app(Issues::class)->change($booked->id, ['description' => null], null, null, $this->lead);
    app(Issues::class)->comment($booked, 'Left', $this->lead);
    IssueTime::query()->create(['issue_id' => $booked->id, 'user_id' => $this->member->id, 'work_date' => '2026-12-01', 'minutes' => 60, 'time_entry_id' => (string) Str::ulid()]);
    $kept = app(Issues::class)->comment($young, 'Stays', $this->lead);
    $gone = app(Issues::class)->comment($young, 'Goes', $this->lead);
    foreach ([$part, $old, $booked] as $issue) {
        app(Issues::class)->delete($issue->id, $boss);
    }
    app(Issues::class)->removeComment($gone, true, $boss);
    $this->travel(89)->days();
    Artisan::call('projektrack:work:prune');
    expect(Issue::query()->withTrashed()->count())->toBe(4);
    app(Issues::class)->delete($young->id, $boss);
    $this->travel(2)->days();
    Artisan::call('projektrack:work:prune');
    expect(Issue::query()->withTrashed()->orderBy('title')->pluck('title')->all())->toBe(['Booked', 'Young'])
        ->and(IssueComment::query()->withTrashed()->where('issue_id', $booked->id)->count())->toBe(0)->and(Issue::query()->withTrashed()->find($booked->id)->description)->toBeNull()->and(IssueEvent::query()->where('issue_id', $booked->id)->where('field', 'description')->count())->toBe(0)
        ->and(IssueTime::query()->count())->toBe(1)->and(IssueComment::query()->withTrashed()->pluck('id')->all())->toBe([$kept->id])
        ->and(StoredFile::query()->count())->toBe(0);
    Storage::disk($stored->disk)->assertMissing($stored->storage_key);
});

it('lets only who leads the project become the reporter by their own hand (S-1780, WFL-4)', function () {
    $task = workIssue('One');
    $role = ProjectRole::query()->where('key', 'project_member')->firstOrFail();
    app(RoleManager::class)->grantInProject($role, ['work.edit']);
    app()->forgetScopedInstances();
    $this->actingAs($this->member->fresh())->patch("/tasks/{$task->id}", ['reporter_id' => $this->member->id])->assertRedirect()->assertSessionHasErrors('reporter_id');
    $other = workIssue('Two', ['reporter_id' => $this->member->id]);
    $this->actingAs($this->lead)->patch("/tasks/{$other->id}", ['reporter_id' => $this->lead->id])->assertSessionHasNoErrors();
});

it('limits searches with a query, and no plain list (S-1780, WRK-6)', function () {
    workIssue('One');
    $this->actingAs($this->member);
    RateLimiter::increment(md5('work-query'.'work-query:'.$this->member->tenant_id.'|'.$this->member->id), 60, 120);
    $this->get('/tasks?pql='.urlencode('title ~ "One"'))->assertTooManyRequests();
    $this->get('/tasks')->assertOk();
    // A body that says something else does not get around it.
    $this->json('GET', '/tasks?pql='.urlencode('title ~ "One"'), ['pql' => ''])->assertTooManyRequests();
});

it('takes the name of the task out of the timesheet with its time (S-1781, BL-172)', function () {
    $one = timedTask('One');
    $two = workIssue('Two; part 2', ['work_package_id' => $this->package->id]);
    $this->actingAs($this->member);
    $book = function (Issue $task, int $minutes, ?string $note): IssueTime {
        $this->post("/tasks/{$task->id}/time", ['date' => '2026-12-01', 'minutes' => $minutes, 'note' => $note])->assertSessionHasNoErrors();

        return IssueTime::query()->orderByDesc('id')->firstOrFail();
    };
    $text = fn (): ?string => TimeEntry::query()->sole()->description;
    app(Timesheets::class)->book($this->member, $this->package->id, '2026-12-01', 60, 'Own words');
    $first = $book($one, 10, null);
    $login = $book($two, 20, 'Login');
    $again = $book($two, 5, 'Login');
    $plain = $book($two, 5, null);
    expect($text())->toBe('Own words; CARO-1: One; CARO-2: Login; CARO-2: Two; part 2');
    $drop = fn (IssueTime $time, Issue $task) => $this->delete("/tasks/{$task->id}/time/{$time->id}")->assertSessionHasNoErrors();
    $drop($first, $one);
    expect($text())->toBe('Own words; CARO-2: Login; CARO-2: Two; part 2');
    // Other time of the task still says the same.
    $drop($again, $two);
    expect($text())->toBe('Own words; CARO-2: Login; CARO-2: Two; part 2');
    $drop($login, $two);
    expect($text())->toBe('Own words; CARO-2: Two; part 2');
    $drop($plain, $two);
    expect($text())->toBe('Own words')->and(TimeEntry::query()->sole()->duration_minutes)->toBe(60);
    // The timer writes the title too, and the title was another one then (review).
    $timed = $book($one, 10, 'Fixed login');
    $other = $book($one, 5, null);
    TimeEntry::query()->sole()->update(['description' => 'Own words; CARO-1: One; Fixed login']);
    $drop($timed, $one);
    expect($text())->toBe('Own words; CARO-1: One');
    $this->actingAs($this->lead)->patch("/tasks/{$one->id}", ['title' => 'Renamed', 'version' => $one->fresh()->version])->assertSessionHasNoErrors();
    expect($one->fresh()->title)->toBe('Renamed');
    $this->actingAs($this->member);
    $drop($other, $one);
    expect($text())->toBe('Own words');
});

it('removes for good only what belongs to the company it runs for (S-1780, review)', function () {
    app(Issues::class)->removeComment(app(Issues::class)->comment(workIssue('One'), 'Goes', $this->lead), true, $this->lead);
    $this->travel(91)->days();
    $other = Tenant::factory()->withDomain('other.test')->create();
    app(TenantContext::class)->run($other, fn () => app(Issues::class)->prune());
    expect(IssueComment::query()->withTrashed()->count())->toBe(1);
    app(Issues::class)->prune();
    expect(IssueComment::query()->withTrashed()->count())->toBe(0);
});

it('removes everything deleted long ago in one run, however much it is (S-1780, review)', function () {
    foreach (range(1, 7) as $n) {
        app(Issues::class)->delete(workIssue("Old {$n}")->id, $this->lead);
    }
    $this->travel(91)->days();
    app(Issues::class)->prune(2);
    expect(Issue::query()->withTrashed()->count())->toBe(0);
});

it('takes a deletion back at once, with number, comments, files and links (S-1794)', function () {
    $task = workIssue('Wrong click');
    $other = workIssue('Other');
    $this->actingAs($this->lead)->post("/tasks/{$task->id}/files", ['file' => UploadedFile::fake()->createWithContent('note.txt', 'hello')])->assertSessionHasNoErrors();
    app(Issues::class)->comment($task, 'Words', $this->lead);
    $this->post("/tasks/{$task->id}/links", ['kind' => 'blocks', 'other' => app(IssueReader::class)->key($other)])->assertSessionHasNoErrors();
    $links = IssueLink::query()->count();

    $this->delete("/tasks/{$task->id}")->assertRedirect('/tasks?project='.$this->project->id);
    $undo = session('inertia.flash_data')['toast']['action']['url'];
    expect($undo)->toBe("/tasks/{$task->id}/restore");
    $this->get("/tasks/{$task->id}")->assertNotFound();

    $this->post($undo)->assertRedirect("/tasks/{$task->id}");
    $issue = $this->get("/tasks/{$task->id}")->assertOk()->inertiaProps('issue');
    expect(Issue::query()->findOrFail($task->id)->no)->toBe($task->no)
        ->and($issue['comments'])->toHaveCount(1)->and($issue['files'])->toHaveCount(1)
        ->and(IssueLink::query()->count())->toBe($links)
        ->and(IssueEvent::query()->where('issue_id', $task->id)->pluck('field')->all())->toContain('deleted', 'restored')
        ->and(AuditEntry::query()->where('action', 'work.issue_restored')->sole()->contextData())->toEqual(['no' => $task->no, 'project' => $this->project->id]);
    // Once is enough.
    $this->post($undo)->assertNotFound();
});

it('lists what was deleted in a project for 90 days, for who may delete there (S-1794)', function () {
    $task = workIssue('Gone');
    $this->travel(-91)->days();
    $long = workIssue('Long gone');
    app(Issues::class)->delete($long->id, $this->lead);
    $this->travelTo('2026-12-01 09:00:00');
    app(Issues::class)->delete($task->id, $this->lead);
    $page = "/tasks/projects/{$this->project->id}/deleted";

    $tasks = $this->actingAs($this->lead)->get($page)->assertOk()->inertiaProps('tasks');
    expect($tasks)->toHaveCount(1)->and($tasks[0])->toMatchArray(['id' => $task->id, 'title' => 'Gone', 'by' => $this->lead->name, 'at' => '2026-12-01T09:00:00Z']);
    $this->post("/tasks/{$long->id}/restore")->assertNotFound();

    $this->actingAs($this->member)->get($page)->assertForbidden();
    $this->post("/tasks/{$task->id}/restore")->assertForbidden();
    $this->actingAs(workUser('employee', 'Stranger'))->get($page)->assertNotFound();
    $this->post("/tasks/{$task->id}/restore")->assertNotFound();

    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->lead, ['work:read', 'work:write']);
    $this->getJson("/api/v1/tasks/projects/{$this->project->id}/deleted")->assertOk()->assertJsonPath('tasks.0.id', $task->id);
    $this->postJson("/api/v1/tasks/{$task->id}/restore")->assertOk();
    expect(Issue::query()->whereKey($task->id)->exists())->toBeTrue();
});

it('lets a task stand on its own when what it was part of is gone, and leaves a closed sprint (S-1794)', function () {
    $above = workIssue('Above');
    $part = workIssue('Part', ['parent_id' => $above->id], 'subtask');
    $sprint = Sprint::query()->create(['project_id' => $this->project->id, 'name' => 'S1', 'state' => 'active', 'start_date' => '2026-11-20', 'end_date' => '2026-12-04']);
    $part->update(['sprint_id' => $sprint->id]);
    app(Issues::class)->delete($part->id, $this->lead);
    app(Issues::class)->delete($above->id, $this->lead);
    $sprint->update(['state' => 'closed']);

    $this->actingAs($this->lead)->post("/tasks/{$part->id}/restore")->assertRedirect("/tasks/{$part->id}");
    expect($part->fresh()->only(['parent_id', 'sprint_id']))->toBe(['parent_id' => null, 'sprint_id' => null]);
    // It can be changed like any other.
    $this->patch("/tasks/{$part->id}", ['title' => 'Alone', 'lock_version' => $part->fresh()->lock_version])->assertSessionHasNoErrors();
    expect($part->fresh()->title)->toBe('Alone');
});

/** @param array<string, mixed> $more */
function weekTask(Issue $task, int $minutes, array $more = [], string $date = '2026-12-01'): TestResponse
{
    return test()->actingAs(test()->member)->putJson('/timesheets/cells', ['work_package_id' => test()->package->id, 'date' => $date, 'minutes' => $minutes, 'issue_id' => $task->id, ...$more]);
}

/** @return array{int, string|null, array<string, int>} minutes and text of the entry, minutes by title of the task */
function weekSaid(): array
{
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
    $entry = TimeEntry::query()->orderBy('id')->first();
    $times = IssueTime::query()->orderBy('id')->get()->groupBy(fn (IssueTime $t): string => Issue::query()->findOrFail($t->issue_id)->title);

    return [$entry->duration_minutes ?? 0, $entry?->description, $times->map(fn ($of): int => $of->sum('minutes'))->all()];
}

it('shows time on tasks in the week below their work package (S-1842)', function () {
    $one = timedTask('One');
    $two = workIssue('Two', ['work_package_id' => $this->package->id]);
    $this->actingAs($this->member)->get('/timesheets?date=2026-12-01')->assertInertia(fn (AssertableInertia $p) => $p->where('tasks', []));
    $this->post("/tasks/{$one->id}/time", ['date' => '2026-12-01', 'minutes' => 60, 'note' => 'Login'])->assertSessionHasNoErrors();
    $this->post("/tasks/{$two->id}/time", ['date' => '2026-12-02', 'minutes' => 30])->assertSessionHasNoErrors();
    $entries = TimeEntry::query()->orderBy('id')->pluck('id')->all();
    expect($this->get('/timesheets?date=2026-12-01')->assertOk()->inertiaProps('tasks'))->toBe([
        ['issue_id' => $one->id, 'entry_id' => $entries[0], 'key' => 'CARO-1', 'title' => 'One', 'minutes' => 60, 'note' => 'Login'],
        ['issue_id' => $two->id, 'entry_id' => $entries[1], 'key' => 'CARO-2', 'title' => 'Two', 'minutes' => 30, 'note' => null],
    ]);
    // Out of the project: the time stays the own one, the task is not shown any more.
    ProjectMember::query()->where('user_id', $this->member->id)->delete();
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    app(TenantModules::class)->enable('work');
    ProjectMember::query()->create(['project_id' => workProject('P-00002', 'Other')->id, 'user_id' => $this->member->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    expect($this->actingAs($this->member->fresh())->get('/timesheets?date=2026-12-01')->assertOk()->inertiaProps('tasks.0'))->toMatchArray(['key' => null, 'title' => null, 'minutes' => 60]);
    // Without tasks nothing of it.
    app(TenantModules::class)->disable('work');
    app()->forgetScopedInstances();
    expect($this->get('/timesheets?date=2026-12-01')->assertOk()->inertiaProps('tasks'))->toBeNull();
});

it('enters, changes and takes back time on a task in the week, and the work package moves with it (S-1842)', function () {
    $one = timedTask('One');
    $two = workIssue('Two', ['work_package_id' => $this->package->id]);
    weekTask($one, 90)->assertOk()->assertJsonPath('entry.duration_minutes', 90)->assertJsonPath('entry.description', 'CARO-1: One');
    weekTask($two, 30, ['description' => 'Login'])->assertOk()->assertJsonPath('entry.duration_minutes', 120);
    expect(weekSaid())->toBe([120, 'CARO-1: One; CARO-2: Login', ['One' => 90, 'Two' => 30]]);
    // Time without a task stands beside.
    app(Timesheets::class)->book($this->member, $this->package->id, '2026-12-01', 150, 'CARO-1: One; CARO-2: Login; Mail');
    weekTask($one, 60)->assertOk()->assertJsonPath('entry.duration_minutes', 120);
    expect(weekSaid())->toBe([120, 'CARO-1: One; CARO-2: Login; Mail', ['One' => 60, 'Two' => 30]]);
    weekTask($one, 90)->assertOk();
    weekTask($one, 90)->assertOk();
    expect(weekSaid()[0])->toBe(150)->and(weekSaid()[2])->toBe(['One' => 90, 'Two' => 30]);
    // Another note takes the place of the old one; left out, it stays.
    weekTask($two, 45, ['description' => 'Logout'])->assertOk();
    weekTask($two, 30)->assertOk();
    expect(weekSaid()[1])->toBe('CARO-1: One; Mail; CARO-2: Logout');
    weekTask($two, 0)->assertOk();
    expect(weekSaid())->toBe([120, 'CARO-1: One; Mail', ['One' => 90]]);
    app(Timesheets::class)->book($this->member, $this->package->id, '2026-12-01', 90, 'CARO-1: One');
    weekTask($one, 0)->assertOk()->assertJsonPath('entry', null);
    expect(weekSaid())->toBe([0, null, []]);
});

it('takes time from the newest where a task has several notes (S-1842)', function () {
    $task = timedTask('One');
    foreach (['Login' => 30, 'Logout' => 60] as $note => $minutes) {
        $this->actingAs($this->member)->post("/tasks/{$task->id}/time", ['date' => '2026-12-01', 'minutes' => $minutes, 'note' => $note])->assertSessionHasNoErrors();
    }
    weekTask($task, 80)->assertOk();
    expect(weekSaid())->toBe([80, 'CARO-1: Login; CARO-1: Logout', ['One' => 80]])->and(IssueTime::query()->orderBy('id')->pluck('minutes', 'note')->all())->toEqual(['Login' => 30, 'Logout' => 50]);
    weekTask($task, 20)->assertOk();
    expect(weekSaid())->toBe([20, 'CARO-1: Login', ['One' => 20]]);
});

it('keeps the time of a task apart by job role in the week (S-1842)', function () {
    $task = timedTask('One');
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    [$lead, $developer] = array_map(function (string $name): JobRole {
        $role = JobRole::query()->create(['name' => $name]);
        ProjectJobRole::query()->create(['project_id' => $this->project->id, 'user_id' => $this->member->id, 'job_role_id' => $role->id]);

        return $role;
    }, ['Lead', 'Developer']);
    weekTask($task, 60, ['job_role_id' => $lead->id])->assertOk();
    weekTask($task, 90, ['job_role_id' => $developer->id])->assertOk();
    weekTask($task, 30, ['job_role_id' => $lead->id])->assertOk();
    app(TenantContext::class)->set($this->tenant);
    $by = fn (): array => TimeEntry::query()->pluck('duration_minutes', 'job_role_id')->all();
    expect($by())->toEqual([$lead->id => 30, $developer->id => 90])
        ->and(IssueTime::query()->get()->mapWithKeys(fn (IssueTime $t): array => [TimeEntry::query()->findOrFail($t->time_entry_id)->job_role_id => $t->minutes])->all())->toEqual([$lead->id => 30, $developer->id => 90]);
    // The page puts each below its own row.
    $props = $this->get('/timesheets?date=2026-12-01')->assertOk();
    expect(collect($props->inertiaProps('tasks'))->pluck('minutes', 'entry_id')->all())->toEqual(TimeEntry::query()->pluck('duration_minutes', 'id')->all());
    weekTask($task, 0, ['job_role_id' => $developer->id])->assertOk()->assertJsonPath('entry', null);
    app(TenantContext::class)->set($this->tenant);
    expect($by())->toEqual([$lead->id => 30]);
});

it('keeps the work package from having less than its tasks, and empties both (S-1842)', function () {
    $task = timedTask('One');
    weekTask($task, 90)->assertOk();
    $cell = ['work_package_id' => $this->package->id, 'date' => '2026-12-01', 'description' => 'CARO-1: One'];
    $this->putJson('/timesheets/cells', [...$cell, 'minutes' => 60])->assertUnprocessable()->assertJsonPath('errors.minutes.0', '1:30 h of this time are on tasks. Enter less on the task.');
    $this->putJson('/timesheets/cells', [...$cell, 'minutes' => 120])->assertOk();
    $this->putJson('/timesheets/cells', [...$cell, 'minutes' => 90])->assertOk();
    expect(weekSaid()[2])->toBe(['One' => 90]);
    $this->putJson('/timesheets/cells', [...$cell, 'minutes' => 0])->assertOk();
    expect(weekSaid())->toBe([0, null, []]);
});

it('leaves time that was handed in and closed months as they are (S-1842)', function () {
    $task = timedTask('One');
    weekTask($task, 60)->assertOk();
    app(Timesheets::class)->submitWeek($this->member, '2026-12-01');
    // Time beside it is new time, as for the work package.
    weekTask($task, 30)->assertOk();
    app(TenantContext::class)->set($this->tenant);
    expect(TimeEntry::query()->orderBy('id')->pluck('duration_minutes')->all())->toBe([60, 30]);
    weekTask($task, 0)->assertOk();
    app(TenantContext::class)->set($this->tenant);
    expect(TimeEntry::query()->sole()->status)->toBe('submitted')->and(IssueTime::query()->sole()->minutes)->toBe(60);
    app(Timesheets::class)->setLocked($this->lead, '2026-12', true, null);
    weekTask($task, 30)->assertUnprocessable()->assertJsonValidationErrors('date');
});

it('rounds the work package of a day once, whatever stands on tasks (S-1842)', function () {
    $contract = Contract::query()->create(['project_id' => $this->project->id, 'number' => 'V-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 30, 'minimum_minutes' => 60]);
    $one = timedTask('One');
    $this->package->update(['contract_id' => $contract->id]);
    $two = workIssue('Two', ['work_package_id' => $this->package->id]);
    weekTask($one, 10)->assertJsonPath('entry.billable_minutes', 60);
    weekTask($two, 55)->assertJsonPath('entry.duration_minutes', 65)->assertJsonPath('entry.billable_minutes', 90);
    weekTask($two, 45)->assertJsonPath('entry.billable_minutes', 60);
});

it('refuses time on a task that is not seen, has another work package or no day left (S-1842)', function () {
    $task = timedTask('One');
    $other = app(WorkBreakdown::class)->add($this->project, ['name' => 'Test', 'billable' => true], null);
    weekTask($task, 60, ['work_package_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('issue_id');
    weekTask($task, 60, ['description' => str_repeat('a', 501)])->assertUnprocessable()->assertJsonValidationErrors('description');
    weekTask($task, 1500)->assertUnprocessable()->assertJsonValidationErrors('minutes');
    expect(weekSaid())->toBe([0, null, []]);
    // Moved to another work package later: less is still possible, more only there.
    weekTask($task, 60)->assertOk();
    $task->update(['work_package_id' => $other->id]);
    weekTask($task, 90)->assertUnprocessable();
    weekTask($task, 30)->assertOk();
    expect(weekSaid()[2])->toBe(['One' => 30]);
    $this->actingAs($this->stranger)->putJson('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2026-12-01', 'minutes' => 60, 'issue_id' => $task->id])->assertNotFound();
});

it('finds tasks to add to the week where the person may book (S-1842)', function () {
    $mine = timedTask('Portal login');
    $part = workIssue('Portal part', ['parent_id' => $mine->id], 'subtask');
    workIssue('Portal without package');
    $this->actingAs($this->lead);
    $mine->update(['assignee_id' => $this->member->id]);
    $found = fn (string $q): array => array_column($this->actingAs($this->member)->getJson('/timesheets/tasks?date=2026-12-01&q='.$q)->assertOk()->json('data'), 'work_package_id', 'key');
    expect($found(''))->toBe(['CARO-1' => $this->package->id])
        ->and($found('caro-2'))->toBe(['CARO-2' => $this->package->id])
        ->and($found('portal'))->toHaveCount(2)
        ->and($part->no)->toBe(2);
    expect($this->actingAs($this->stranger)->getJson('/timesheets/tasks?date=2026-12-01&q=portal')->assertOk()->json('data'))->toBe([]);
    $this->getJson('/timesheets/tasks')->assertUnprocessable();
});

it('sets time on a task over the API for who sees the task (S-1842)', function () {
    $task = timedTask('One');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->member->refresh(), ['timesheets:write', 'work:write']);
    $body = ['work_package_id' => $this->package->id, 'date' => '2026-12-01', 'minutes' => 60, 'issue_id' => $task->id];
    $this->putJson('/api/v1/timesheets/entries', $body)->assertOk()->assertJsonPath('entry.duration_minutes', 60);
    expect(weekSaid()[2])->toBe(['One' => 60]);
    $this->putJson('/api/v1/timesheets/entries', [...$body, 'issue_id' => str_repeat('0', 26)])->assertNotFound();
});

/** A returned entry on the contract of before and a draft on the one of now: both can be changed (BL-114). */
function weekTwoDrafts(Issue $first, Issue $second): void
{
    [$old, $new] = array_map(fn (string $no): Contract => Contract::query()->create(['project_id' => test()->project->id, 'number' => $no, 'contract_type' => 'time_and_material', 'status' => 'active']), ['V-1', 'V-2']);
    test()->package->update(['contract_id' => $old->id]);
    weekTask($first, 60)->assertOk();
    app(Timesheets::class)->submitWeek(test()->member, '2026-12-01');
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
    $sent = TimeEntry::query()->sole();
    test()->package->update(['contract_id' => $new->id]);
    weekTask($second, 30)->assertOk();
    app(Timesheets::class)->reject(test()->lead, [$sent->id], 'Split it.');
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
}

/** @return list<array{int, int}> minutes of each entry and of the tasks in it */
function weekEntries(): array
{
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return array_values(TimeEntry::query()->orderBy('id')->get()->map(fn (TimeEntry $e): array => [$e->duration_minutes, (int) IssueTime::query()->where('time_entry_id', $e->id)->sum('minutes')])->all());
}

it('sets and never adds where two entries of a day can be changed (S-1842)', function () {
    $one = timedTask('One');
    $two = workIssue('Two', ['work_package_id' => $this->package->id]);
    weekTwoDrafts($one, $two);
    expect(weekEntries())->toBe([[60, 60], [30, 30]]);
    // The row shows the entry booked first; the other one stands beside it, as for the work package.
    foreach ([1, 2] as $again) {
        weekTask($one, 80)->assertOk()->assertJsonPath('entry.duration_minutes', 80);
        expect(weekEntries())->toBe([[80, 80], [30, 30]]);
    }
    weekTask($one, 20)->assertOk();
    expect(weekEntries())->toBe([[20, 20], [30, 30]]);
    weekTask($two, 45)->assertOk();
    weekTask($two, 45)->assertOk();
    expect(weekEntries())->toBe([[65, 65], [30, 30]]);
    weekTask($two, 0)->assertOk();
    expect(weekEntries())->toBe([[20, 20], [30, 30]]);
});

it('takes the time of one task where the day has less than its tasks, and leaves the others (S-1842)', function () {
    $one = timedTask('One');
    $two = workIssue('Two', ['work_package_id' => $this->package->id]);
    weekTask($one, 90)->assertOk();
    weekTask($two, 30)->assertOk();
    app(TenantContext::class)->set($this->tenant);
    // From before the tasks were shown in the week.
    TimeEntry::query()->sole()->update(['duration_minutes' => 60]);
    weekTask($one, 30)->assertOk()->assertJsonPath('entry.duration_minutes', 60);
    expect(weekSaid()[2])->toBe(['One' => 30, 'Two' => 30]);
    TimeEntry::query()->sole()->update(['duration_minutes' => 40]);
    $this->delete("/tasks/{$one->id}/time/".IssueTime::query()->orderBy('id')->firstOrFail()->id)->assertRedirect();
    expect(weekSaid()[0])->toBe(30)->and(weekSaid()[2])->toBe(['Two' => 30]);
});

it('keeps a new note where the time becomes less, and none where there are several (S-1842)', function () {
    $task = timedTask('One');
    weekTask($task, 90, ['description' => 'Login'])->assertOk();
    weekTask($task, 60, ['description' => 'Logout'])->assertOk();
    expect(weekSaid()[1])->toBe('CARO-1: Logout')->and(IssueTime::query()->sole()->only(['minutes', 'note']))->toBe(['minutes' => 60, 'note' => 'Logout']);
    $this->post("/tasks/{$task->id}/time", ['date' => '2026-12-01', 'minutes' => 30, 'note' => 'Menu'])->assertSessionHasNoErrors();
    weekTask($task, 80, ['description' => 'X'])->assertOk();
    weekTask($task, 50, ['description' => 'X'])->assertOk();
    expect(weekSaid()[1])->toBe('CARO-1: Logout');
});

it('sets the time without a task as what it is, whatever the tasks have by now (S-1842)', function () {
    $task = timedTask('One');
    weekTask($task, 60)->assertOk();
    $rest = fn (int $minutes) => $this->putJson('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2026-12-01', 'minutes' => $minutes, 'without_task' => true, 'description' => 'CARO-1: One; Mail']);
    $rest(30)->assertOk()->assertJsonPath('entry.duration_minutes', 90);
    weekTask($task, 150)->assertOk();
    $rest(60)->assertOk()->assertJsonPath('entry.duration_minutes', 210);
    $rest(0)->assertOk()->assertJsonPath('entry.duration_minutes', 150);
    weekTask($task, 0)->assertOk();
    $rest(45)->assertOk()->assertJsonPath('entry.duration_minutes', 45);
    $rest(0)->assertOk()->assertJsonPath('entry', null);
});

it('lets a person take own time off a task that is gone, and nothing more (S-1842)', function () {
    $task = timedTask('One');
    weekTask($task, 60)->assertOk();
    app(TenantContext::class)->set($this->tenant);
    $task->delete();
    weekTask($task, 90)->assertUnprocessable()->assertJsonValidationErrors('issue_id');
    weekTask($task, 30, ['description' => 'Other'])->assertOk()->assertJsonPath('entry.duration_minutes', 30);
    expect(IssueTime::query()->sole()->only(['minutes', 'note']))->toBe(['minutes' => 30, 'note' => null]);
    weekTask($task, 0)->assertOk()->assertJsonPath('entry', null);
    weekTask($task, 0)->assertNotFound();
    // Time of somebody else on it opens nothing.
    $this->actingAs($this->stranger)->putJson('/timesheets/cells', ['work_package_id' => $this->package->id, 'date' => '2026-12-01', 'minutes' => 0, 'issue_id' => $task->id])->assertNotFound();
});

it('asks an app for the right to write tasks before it changes time on one, and lists it for who may read them (S-1842)', function () {
    $task = timedTask('One');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    $body = ['work_package_id' => $this->package->id, 'date' => '2026-12-01', 'minutes' => 60];
    Sanctum::actingAs($this->member->refresh(), ['timesheets:write', 'timesheets:read']);
    $this->putJson('/api/v1/timesheets/entries', [...$body, 'issue_id' => $task->id])->assertForbidden();
    $this->putJson('/api/v1/timesheets/entries', $body)->assertOk();
    $this->getJson('/api/v1/timesheets/entries?from=2026-12-01&to=2026-12-01')->assertOk()->assertJsonMissingPath('data.0.tasks');
    Sanctum::actingAs($this->member->refresh(), ['timesheets:write', 'timesheets:read', 'work:write', 'work:read']);
    $this->putJson('/api/v1/timesheets/entries', [...$body, 'issue_id' => $task->id])->assertOk();
    $this->getJson('/api/v1/timesheets/entries?from=2026-12-01&to=2026-12-01')->assertOk()->assertJsonPath('data.0.tasks', [['issue_id' => $task->id, 'key' => 'CARO-1', 'title' => 'One', 'minutes' => 60, 'note' => null]]);
});

it('keeps the sum after a returned day, a timer, time kept without a network and time taken back (S-1842)', function () {
    $task = timedTask('One');
    weekTask($task, 60)->assertOk();
    app(Timesheets::class)->submitWeek($this->member, '2026-12-01');
    weekTask($task, 30)->assertOk();
    app(TenantContext::class)->set($this->tenant);
    app(Timesheets::class)->reject($this->lead, [TimeEntry::query()->orderBy('id')->firstOrFail()->id], 'Again.');
    expect(weekEntries())->toBe([[90, 90]]);
    app(Timesheets::class)->addTo($this->member, $this->package->id, '2026-12-01', 15, 'Mail');
    expect(weekEntries())->toBe([[105, 90]]);
    $this->delete("/tasks/{$task->id}/time/".IssueTime::query()->orderBy('id')->firstOrFail()->id)->assertRedirect();
    expect(weekEntries())->toBe([[45, 30]]);
});

it('keeps in the audit log that a file for a task was refused as malware', function () {
    $task = workIssue('Server');
    [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($theirs, "stream: Win.Test.Synthetic FOUND\0");
    stream_socket_shutdown($theirs, STREAM_SHUT_WR);
    app()->bind(MalwareScan::class, fn (): MalwareScan => new MalwareScan('unix:///fake', 5, fn () => $ours));
    $this->actingAs($this->member)->post("/tasks/{$task->id}/files", ['file' => UploadedFile::fake()->createWithContent('note.txt', 'hello')])->assertSessionHasErrors('file');

    expect(AuditEntry::query()->where('action', 'files.refused')->sole()->actor_id)->toBe($this->member->id)
        ->and(IssueFile::query()->exists())->toBeFalse()->and(StoredFile::query()->exists())->toBeFalse();
});

it('orders places by their signs, whatever language the database sorts in', function () {
    $ranks = ['aa', 'ch', 'd0', 'i000li', 'i000lj', 'i000lk', 'i000lz', 'i000m0', 'zz'];
    foreach (array_reverse($ranks) as $rank) {
        DB::table('issues')->where('id', workIssue("At {$rank}")->id)->update(['rank' => $rank]);
    }
    expect(Issue::query()->orderBy('rank')->pluck('rank')->all())->toBe($ranks)->and(Issue::query()->max('rank'))->toBe('zz')
        ->and(Issue::query()->where('rank', '>', 'i000lk')->orderBy('rank')->value('rank'))->toBe('i000lz');
});
