<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\IssueFile;
use Modules\Work\Domain\IssueLink;
use Modules\Work\Domain\IssueNotice;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Rank;
use Modules\Work\Domain\Sprint;
use Modules\Workflow\Contracts\Workflows;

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
    Artisan::call('queue:work', ['--stop-when-empty' => true]);
    app(TenantContext::class)->set($tenant);
}

function workType(string $standard): string
{
    return array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === $standard)->id;
}

/** @param array<string, mixed> $more */
function issue(string $title, array $more = [], string $type = 'task'): Issue
{
    test()->actingAs(test()->lead)->post('/tasks/projects/'.test()->project->id, ['title' => $title, 'issue_type_id' => workType($type), ...$more])->assertSessionHasNoErrors()->assertRedirect();

    return Issue::query()->where('title', $title)->firstOrFail();
}

it('numbers the tasks of a project and lists only what a person may see', function () {
    $one = issue('First', ['labels' => ['Web ', 'web', 'urgent'], 'points' => '2.5', 'estimate_minutes' => 90]);
    issue('Second');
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
    $task = issue('Work');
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
    $task = issue('Work');
    $this->patch("/tasks/{$task->id}", ['title' => 'Mine', 'version' => 1])->assertSessionHasNoErrors();
    $this->patch("/tasks/{$task->id}", ['title' => 'Late', 'version' => 1])->assertSessionHasErrors('version');
    expect($task->refresh()->title)->toBe('Mine');
});

it('holds the levels: epics above work, sub-tasks below it', function () {
    $epic = issue('Epic', [], 'epic');
    $task = issue('Task', ['parent_id' => $epic->id]);
    $part = issue('Part', ['parent_id' => $task->id], 'subtask');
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
    $task = issue('Build', [], 'story');
    $this->post("/tasks/{$task->id}/move", ['status' => 'doing']);
    $software = app(Workflows::class)->standard('software');
    $admin = workUser('admin', 'Admin');
    $this->actingAs($this->lead)->get('/tasks/types')->assertForbidden();
    $this->actingAs($admin)->put('/tasks/types/'.workType('story'), ['name' => 'Story', 'level' => 0, 'workflow_id' => $software->id, 'active' => true])->assertSessionHasNoErrors();
    expect($task->refresh()->only(['workflow_id', 'status']))->toBe(['workflow_id' => $software->id, 'status' => 'doing']);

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

it('tells who gets a task, who is named and who watches', function () {
    Notification::fake();
    $task = issue('Work', ['assignee_id' => $this->member->id]);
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
    $one = issue('One');
    $two = issue('Two');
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

    $ids = array_map(fn (int $n) => issue("T{$n}")->id, range(1, 4));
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
    issue('One');
    issue('Epic', [], 'epic');
    $url = "/tasks/projects/{$this->project->id}/board";
    $simple = app(Workflows::class)->standard('simple')->id;
    $this->get($url)->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Board', false)->has('board.columns', 3)->has('board.cards', 1)->where('board.cards.0.column', "{$simple}.todo"));

    $column = fn (string ...$s) => ['name' => 'Open', 'limit' => 3, 'statuses' => array_map(fn ($k) => "{$simple}.{$k}", $s)];
    $this->put($url, ['kind' => 'kanban', 'columns' => [$column('todo'), $column('todo')]])->assertSessionHasErrors('columns');
    $this->put($url, ['kind' => 'kanban', 'columns' => [$column('todo', 'doing')]])->assertSessionHasNoErrors();
    $this->get($url)->assertInertia(fn (AssertableInertia $p) => $p->has('board.columns', 2)->where('board.columns.0.limit', 3)->where('board.columns.1.category', 'done'));
    $this->actingAs($this->member)->put($url, ['kind' => 'scrum', 'columns' => []])->assertForbidden();
});

it('runs a sprint from plan to burndown', function () {
    $project = "/tasks/projects/{$this->project->id}";
    [$a, $b, $c] = [issue('A', ['points' => 5]), issue('B', ['points' => 3]), issue('C', ['points' => 1])];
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
    $this->get("{$project}/backlog")->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Backlog', false)->has('backlog.sprints', 1)->has('backlog.issues', 2));
});

it('books time on a task into the timesheet', function () {
    app(TenantModules::class)->enable('timesheets');
    app()->forgetScopedInstances();
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $task = issue('Work', ['work_package_id' => $package->id]);
    $part = issue('Part', ['parent_id' => $task->id], 'subtask');
    $bare = issue('Bare');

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
    $other = issue('Other');
    $this->actingAs($this->lead)->patch("/tasks/{$other->id}", ['fields' => [$areas->id => [$areas->options[0]['id']]]])->assertSessionHasErrors("fields.{$areas->id}");
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('issue.fields', 4)->has('options.fields', 4)->where('issue.history.0.name', 'Areas')->where('issue.history.0.old', 'Shop, App'));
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
