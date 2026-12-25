<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\WorkflowItems;
use Modules\Workflow\Contracts\Workflows;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\Templates;
use Modules\Workflow\Domain\WorkflowDefinition;
use Modules\Workflow\Domain\WorkflowVersion;

/*
 * PRD-WF-01, PRD-WF-02, PRD-WF-03: workflows, their versions and templates.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('workflow');
    app()->forgetScopedInstances();
    $this->admin = wfUser('admin');
    $this->actingAs($this->admin);
});

function wfUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/**
 * Items of some module on a workflow, as the test sets them.
 *
 * @param  array<string, int>  $counts
 */
function wfItems(array $counts): object
{
    $items = new class($counts) implements WorkflowItems
    {
        /** @var array<string, array{status: string, category: string}> */
        public array $followed = [];

        /** @param array<string, int> $counts */
        public function __construct(private readonly array $counts) {}

        public function countByStatus(string $workflowId): array
        {
            return $this->counts;
        }

        public function uses(string $workflowId): bool
        {
            return $this->counts !== [];
        }

        public function needs(): array
        {
            return ['field:01hq3x3x3x3x3x3x3x3x3x3x3x' => 'Origin'];
        }

        public function follow(string $workflowId, array $map, string $actorId): void
        {
            $this->followed = $map;
        }
    };
    app()->instance(WorkflowItems::class, $items);
    app()->forgetScopedInstances();

    return $items;
}

it('ships templates that are complete workflows', function (string $template) {
    $this->post('/workflows', ['name' => 'Mine', 'template' => $template])->assertSessionHasNoErrors();
    $definition = WorkflowDefinition::query()->sole();
    $props = $this->get("/workflows/{$definition->id}")->assertOk()->inertiaProps('workflow');
    // Publishing it unchanged passes every check, and shipped names keep following the language.
    $this->put("/workflows/{$definition->id}", [...array_intersect_key($props, array_flip(['name', 'statuses', 'transitions', 'version']))])->assertSessionHasNoErrors();
    expect(WorkflowVersion::query()->where('version_no', 2)->sole()->content)->toEqual(Templates::content($template));
    $workflow = app(Workflows::class)->find($definition->id);
    foreach ([...$workflow->statuses, ...$workflow->transitions] as $named) {
        expect($named['name'])->not->toContain('workflow:');
    }
})->with(Templates::keys());

it('says who may move an item where, and what it needs first', function () {
    $w = app(Workflows::class)->standard('content');
    $keys = fn (array $list): array => array_column($list, 'key');
    expect($w->initial()['key'])->toBe('idea')->and($keys($w->available('review', wfPerson(['assignee' => true]))))->toBe(['back'])->and($keys($w->available('review', wfPerson(['lead' => true]))))->toBe(['approve', 'back'])
        ->and(Workflow::missing($w->transition('back'), ['assignee' => true]))->toBe(['comment'])->and(Workflow::missing($w->transition('back'), ['comment' => true]))->toBe([])
        // Made once, also when asked again.
        ->and(app(Workflows::class)->standard('content')->id)->toBe($w->id);
});

it('moves items out of a status that is gone, or refuses', function () {
    $id = app(Workflows::class)->standard('scrum')->id;
    $items = wfItems(['todo' => 2, 'review' => 3]);
    $props = $this->get("/workflows/{$id}")->inertiaProps('workflow');
    $input = ['name' => 'Ours', 'version' => 1, 'statuses' => array_values(array_filter($props['statuses'], fn (array $s): bool => $s['key'] !== 'review')), 'transitions' => array_values(array_filter($props['transitions'], fn (array $t): bool => $t['to'] !== 'review'))];

    $this->put("/workflows/{$id}", $input)->assertSessionHasErrors('replace');
    expect(WorkflowVersion::query()->count())->toBe(1);
    $this->put("/workflows/{$id}", [...$input, 'replace' => ['review' => 'done']])->assertSessionHasNoErrors();
    expect($items->followed)->toBe(['todo' => ['status' => 'todo', 'category' => 'todo'], 'doing' => ['status' => 'doing', 'category' => 'in_progress'], 'review' => ['status' => 'done', 'category' => 'done'], 'done' => ['status' => 'done', 'category' => 'done']])
        ->and(app(Workflows::class)->find($id)->name)->toBe('Ours');
    // Two people at once: the second one started from a version that is gone.
    $this->put("/workflows/{$id}", $input)->assertSessionHasErrors('workflow');
    $this->delete("/workflows/{$id}")->assertSessionHasErrors('workflow');
    expect(fn () => WorkflowVersion::query()->firstOrFail()->update(['version_no' => 9]))->toThrow(LogicException::class);
});

it('refuses workflows nobody can work with', function (Closure $change) {
    $id = app(Workflows::class)->standard('software')->id;
    $props = $this->get("/workflows/{$id}")->inertiaProps('workflow');
    $this->put("/workflows/{$id}", $change([...array_intersect_key($props, array_flip(['name', 'statuses', 'transitions', 'version']))]))->assertSessionHasErrors('workflow');
    expect(WorkflowVersion::query()->count())->toBe(1);
})->with([
    'no end' => [fn (array $w): array => [...$w, 'statuses' => array_map(fn (array $s): array => [...$s, 'category' => 'todo'], $w['statuses'])]],
    'a status out of reach' => [fn (array $w): array => [...$w, 'statuses' => [...$w['statuses'], ['key' => 'island', 'name' => 'Island', 'category' => 'todo']]]],
    'a way to nowhere' => [fn (array $w): array => [...$w, 'transitions' => [['key' => 'x', 'name' => 'X', 'from' => [], 'to' => 'nowhere', 'who' => 'anyone', 'require' => [], 'assign' => 'keep'], ...$w['transitions']]]],
    'two with the same key' => [fn (array $w): array => [...$w, 'statuses' => [...$w['statuses'], $w['statuses'][0]]]],
    'two with the same name' => [fn (array $w): array => [...$w, 'statuses' => [['key' => 'again', 'name' => 'done', 'category' => 'todo'], ...$w['statuses']]]],
]);

it('is closed to other roles and companies', function () {
    $id = app(Workflows::class)->standard('simple')->id;
    $this->actingAs(wfUser('project_lead'))->get('/workflows')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('canDesign', false)->has('workflows', 1));
    $this->put("/workflows/{$id}", [])->assertForbidden();
    $this->post('/workflows', [])->assertForbidden();
    $this->actingAs(wfUser('employee'))->get('/workflows')->assertForbidden();
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(app(Workflows::class)->find($id))->toBeNull());
});

/**
 * @param  array<string, mixed>  $is
 * @return array{assignee: bool, reporter: bool, lead: bool, roles: list<string>, before: bool}
 */
function wfPerson(array $is): array
{
    return [...['assignee' => false, 'reporter' => false, 'lead' => false, 'roles' => [], 'before' => false], ...$is];
}

it('keeps who may take a step, what it needs and who is told, and nothing that does not exist (S-1762)', function () {
    wfItems(['todo' => 1]);
    $id = app(Workflows::class)->standard('simple')->id;
    $role = ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id;
    $props = $this->get("/workflows/{$id}")->assertInertia(fn (AssertableInertia $p) => $p->where('options.needs', [['value' => 'field:01hq3x3x3x3x3x3x3x3x3x3x3x', 'text' => 'Origin']])->has('options.roles.0.text'))->inertiaProps('workflow');
    expect($props['transitions'][0])->toMatchArray(['roles' => [], 'other' => false, 'tell' => []]);
    $put = fn (array $change, int $version = 1) => $this->put("/workflows/{$id}", ['name' => 'Ours', 'version' => $version, 'statuses' => $props['statuses'], 'transitions' => array_map(fn (array $t): array => [...array_diff_key($t, ['roles' => 1, 'other' => 1, 'tell' => 1]), ...$change], $props['transitions'])]);
    foreach ([['who' => 'role'], ['who' => 'role', 'roles' => []], ['who' => 'role', 'roles' => ['nobody']], ['tell' => ['everybody']], ['tell' => ['role:nobody']], ['require' => ['field:nothing']]] as $wrong) {
        $put($wrong)->assertSessionHasErrors();
    }
    $set = ['who' => 'role', 'roles' => [$role], 'other' => true, 'tell' => ['lead', "role:{$role}"], 'require' => ['time', 'field:01hq3x3x3x3x3x3x3x3x3x3x3x']];
    $put($set)->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $w = app(Workflows::class)->find($id);
    expect($w->transitions[0])->toMatchArray($set);
    $from = $w->transitions[0]['to'] === 'todo' ? 'done' : 'todo';
    expect($w->available($from, wfPerson([])))->toBe([])->and($w->available($from, wfPerson(['roles' => [$role]])))->not->toBe([])->and($w->available($from, wfPerson(['lead' => true])))->not->toBe([])
        ->and($w->available($from, wfPerson(['lead' => true, 'before' => true])))->toBe([]);
    // A program that knows nothing of the new parts does not take them away.
    $put(['who' => 'role'], 2)->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(Workflows::class)->find($id)->transitions[0])->toMatchArray(['roles' => [$role], 'other' => true, 'tell' => ['lead', "role:{$role}"]]);
});

it('opens an older version and brings it back as a new one, names that ship in every language (S-1763)', function () {
    $id = app(Workflows::class)->standard('scrum')->id;
    $one = $this->get("/workflows/{$id}")->assertInertia(fn (AssertableInertia $p) => $p->where('older', null))->inertiaProps('workflow');
    $two = ['name' => 'Ours', 'version' => 1, 'statuses' => [...array_map(fn (array $s): array => [...$s, 'name' => "My {$s['name']}"], $one['statuses']), ['key' => 'extra', 'name' => 'Extra', 'category' => 'done']],
        'transitions' => [...array_map(fn (array $t): array => [...$t, 'name' => "My {$t['name']}"], $one['transitions']), ['key' => 'more', 'name' => 'More', 'from' => [], 'to' => 'extra', 'who' => 'anyone', 'require' => [], 'assign' => 'keep']]];
    $this->put("/workflows/{$id}", $two)->assertSessionHasNoErrors();
    $items = wfItems(['todo' => 1, 'extra' => 2]);

    $older = $this->get("/workflows/{$id}?version=1")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('older.version', 1)->where('workflow.version', 2))->inertiaProps('older');
    expect($older['statuses'])->toEqual(array_map(fn (array $s): array => [...$s, 'x' => null, 'y' => null], $one['statuses']))->and($older['transitions'])->toEqual($one['transitions'])
        // Looking changes nothing.
        ->and(WorkflowVersion::query()->count())->toBe(2);
    $this->get("/workflows/{$id}?version=3")->assertNotFound();
    $this->get("/workflows/{$id}?version=x")->assertNotFound();
    $this->get("/workflows/{$id}?version=2")->assertInertia(fn (AssertableInertia $p) => $p->where('older', null));

    // Tasks stand on a status that version 1 does not have.
    $back = ['name' => 'Ours', 'version' => 2, 'statuses' => $older['statuses'], 'transitions' => $older['transitions']];
    $this->put("/workflows/{$id}", $back)->assertSessionHasErrors('replace');
    $this->put("/workflows/{$id}", [...$back, 'replace' => ['extra' => 'done']])->assertSessionHasNoErrors();
    $versions = WorkflowVersion::query()->orderBy('version_no')->get();
    expect($versions->pluck('version_no')->all())->toBe([1, 2, 3])->and($versions[2]->content)->toEqual(Templates::content('scrum'))->and($items->followed['extra']['status'])->toBe('done');
    app()->setLocale('bs');
    app()->forgetScopedInstances();
    expect(app(Workflows::class)->find($id)->initial()['name'])->not->toBe($one['statuses'][0]['name'])->not->toContain('workflow:');
});

it('gives an older version by API to who may read workflows, never of another company (S-1763)', function () {
    $id = app(Workflows::class)->standard('simple')->id;
    Sanctum::actingAs($this->admin, ['workflow:read']);
    $this->getJson("/api/v1/workflows/{$id}/versions/1")->assertOk()->assertJsonPath('version', 1)->assertJsonPath('statuses.0.key', 'todo')->assertJsonMissingPath('items');
    $this->getJson("/api/v1/workflows/{$id}/versions/2")->assertNotFound();
    Sanctum::actingAs(wfUser('employee'), ['workflow:read']);
    $this->getJson("/api/v1/workflows/{$id}/versions/1")->assertForbidden();
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(app(Definitions::class)->version($id, 1))->toBeNull());
});

it('keeps where a status stands in the drawing, and only a place that is one (S-1764)', function () {
    $id = app(Workflows::class)->standard('simple')->id;
    $props = $this->get("/workflows/{$id}")->inertiaProps('workflow');
    expect($props['statuses'][0])->not->toHaveKey('x');
    $put = fn (array $place, int $version = 1) => $this->put("/workflows/{$id}", ['name' => 'Ours', 'version' => $version, 'statuses' => array_map(fn (array $s): array => [...$s, ...$place], $props['statuses']), 'transitions' => $props['transitions']]);
    foreach ([['x' => -10, 'y' => 0], ['x' => 10, 'y' => 99999], ['x' => 'left', 'y' => 0], ['x' => 10]] as $wrong) {
        $put($wrong)->assertSessionHasErrors();
    }
    $put(['x' => 120, 'y' => 40])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(Workflows::class)->find($id)->statuses[1])->toMatchArray(['key' => 'doing', 'x' => 120, 'y' => 40]);
    // A program that knows no places leaves them where they are.
    $put([], 2)->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    expect(app(Workflows::class)->find($id)->statuses[1])->toMatchArray(['x' => 120, 'y' => 40]);
});

it('knows which statuses are reached only past a second person (S-1762, review)', function () {
    $step = fn (string $from, string $to, bool $other = false): array => ['key' => "{$from}-{$to}", 'name' => 'x', 'from' => [$from], 'to' => $to, 'who' => 'anyone', 'roles' => [], 'other' => $other, 'require' => [], 'assign' => 'keep', 'tell' => []];
    $statuses = array_map(fn (string $k): array => ['key' => $k, 'name' => $k, 'category' => 'todo'], ['a', 'b', 'c', 'd', 'alone']);
    $checked = fn (array $steps): array => array_values(array_filter(['a', 'b', 'c', 'd', 'alone'], fn (string $s): bool => new Workflow('w', 'W', $statuses, $steps)->checked($s)));
    expect($checked([$step('a', 'b'), $step('b', 'c', true), $step('c', 'd')]))->toBe(['c', 'd', 'alone'])
        ->and($checked([$step('a', 'b'), $step('b', 'c', true), $step('c', 'd'), $step('a', 'd')]))->toBe(['c', 'alone'])
        ->and($checked([$step('a', 'b'), $step('b', 'c')]))->toBe([]);
});

it('keeps each part of a step a program leaves out, and finds no version of an impossible number (S-1762, review)', function () {
    $id = app(Workflows::class)->standard('simple')->id;
    $role = ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id;
    $props = $this->get("/workflows/{$id}")->inertiaProps('workflow');
    $put = fn (int $version, array $change) => $this->put("/workflows/{$id}", ['name' => 'Ours', 'version' => $version, 'statuses' => $props['statuses'], 'transitions' => array_map(fn (array $t): array => [...array_diff_key($t, ['roles' => 1, 'other' => 1, 'tell' => 1]), ...$change], $props['transitions'])])->assertSessionHasNoErrors();
    $put(1, ['who' => 'role', 'roles' => [$role], 'other' => true, 'tell' => ['reporter']]);
    $put(2, ['who' => 'role', 'tell' => ['lead']]);
    app()->forgetScopedInstances();
    expect(app(Workflows::class)->find($id)->transitions[0])->toMatchArray(['roles' => [$role], 'other' => true, 'tell' => ['lead']]);
    foreach (['99999999999', '99999999999999999999999'] as $no) {
        $this->get("/workflows/{$id}?version={$no}")->assertNotFound();
    }
});

it('names own fields and roles to a viewer only as far as the workflow uses them (S-1762, review)', function () {
    $id = app(Workflows::class)->standard('simple')->id;
    wfItems(['todo' => 1]);
    $all = $this->get("/workflows/{$id}")->inertiaProps('options');
    expect($all['needs'])->toHaveCount(1)->and(count($all['roles']))->toBeGreaterThan(1);
    $viewer = User::factory()->withTwoFactor()->create();
    app(RoleManager::class)->assign($viewer, Role::query()->where('key', 'project_lead')->firstOrFail());
    app()->forgetScopedInstances();
    $seen = $this->actingAs($viewer)->get("/workflows/{$id}")->assertOk()->inertiaProps('options');
    expect($seen['needs'])->toBe([])->and($seen['roles'])->toBe([]);
});

it('brings a version without places back without them (S-1763, review)', function () {
    $id = app(Workflows::class)->standard('scrum')->id;
    $one = $this->get("/workflows/{$id}")->inertiaProps('workflow');
    $place = fn (array $s, int $i): array => [...$s, 'x' => $i * 300, 'y' => 40];
    $this->put("/workflows/{$id}", ['name' => 'Ours', 'version' => 1, 'statuses' => array_map($place, $one['statuses'], array_keys($one['statuses'])), 'transitions' => $one['transitions']])->assertSessionHasNoErrors();
    $older = $this->get("/workflows/{$id}?version=1")->inertiaProps('older');
    expect($older['statuses'][0])->toMatchArray(['x' => null, 'y' => null]);
    $this->put("/workflows/{$id}", ['name' => 'Ours', 'version' => 2, 'statuses' => $older['statuses'], 'transitions' => $older['transitions']])->assertSessionHasNoErrors();
    expect(WorkflowVersion::query()->where('workflow_definition_id', $id)->where('version_no', 3)->sole()->content)->toEqual(WorkflowVersion::query()->where('workflow_definition_id', $id)->where('version_no', 1)->sole()->content);
});

it('says in the audit log which status lost the check by a second person, and tells the numbers only to who designs (S-1780, WFL-6)', function () {
    wfItems(['todo' => 4]);
    $id = app(Workflows::class)->standard('scrum')->id;
    $put = function (int $version, bool $other) use ($id): void {
        $now = $this->get("/workflows/{$id}")->inertiaProps('workflow');
        $steps = array_map(fn (array $t): array => [...$t, 'other' => $other && $t['to'] === 'done'], $now['transitions']);
        $this->put("/workflows/{$id}", ['name' => 'Ours', 'version' => $version, 'statuses' => $now['statuses'], 'transitions' => $steps])->assertSessionHasNoErrors();
    };
    $put(1, true);
    $put(2, false);
    $entries = AuditEntry::query()->where('action', 'workflow.published')->orderBy('id')->get();
    expect($entries[0]->contextData())->not->toHaveKey('check_removed')->and($entries[1]->contextData()['check_removed'])->toBe(['Done'])
        ->and((array) $this->get("/workflows/{$id}")->inertiaProps('workflow.items'))->toBe(['todo' => 4]);
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['workflow.view']);
    app()->forgetScopedInstances();
    expect((array) $this->actingAs(wfUser('employee'))->get("/workflows/{$id}")->inertiaProps('workflow.items'))->toBe([]);
});

it('takes only so many changes of workflows a minute by API (S-1780)', function () {
    Sanctum::actingAs($this->admin, ['workflow:write']);
    foreach (range(1, 30) as $ignored) {
        $this->postJson('/api/v1/workflows', [])->assertUnprocessable();
    }
    $this->postJson('/api/v1/workflows', [])->assertTooManyRequests();
});
