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
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * PRD-GANTT-01, -02, -06 and -08, PRD-PROJ-07: the plan of a project with its
 * tasks. PRD-VIEW-01: tasks in a calendar and over time.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('work');
    app()->forgetScopedInstances();
    $this->travelTo('2026-12-01 09:00:00');
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $make = fn (string $number, string $name): Project => Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    [$this->project, $this->other] = [$make('P-00001', 'Portal'), $make('P-00002', 'Secret')];
    $user = function (string $role, string $name, ?string $in): User {
        $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
        if ($in !== null) {
            ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $in)->firstOrFail()->id]);
        }
        app()->forgetScopedInstances();

        return $user;
    };
    $this->admin = $user('admin', 'Admina', null);
    $this->lead = $user('project_lead', 'Lea', 'project_lead');
    $this->stranger = $user('project_lead', 'Sam', null);
    $wbs = app(WorkBreakdown::class);
    $of = fn (string $name, ?string $parent, ?string $start, ?string $end) => $wbs->add($this->project, ['name' => $name, 'billable' => true, 'start_date' => $start, 'end_date' => $end], $parent);
    $this->top = $of('Build', null, null, null);
    $this->first = $of('Design', $this->top->id, '2026-12-01', '2026-12-10');
    $this->second = $of('Code', $this->top->id, '2026-12-11', '2026-12-31');
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $this->task = app(Issues::class)->create($this->project->id, ['title' => 'Login', 'issue_type_id' => $type, 'work_package_id' => $this->second->id, 'due_date' => '2026-12-20'], [], $this->admin);
});

it('shows packages, tasks and milestones, and lets only those move them who may', function () {
    $url = "/projects/{$this->project->id}/plan";
    $this->actingAs($this->lead)->post("{$url}/milestones", ['name' => 'Go live', 'due_date' => '2026-12-31', 'work_package_id' => $this->top->id, 'billing_relevant' => true])->assertSessionHasNoErrors();
    $milestone = Milestone::query()->sole();
    $items = null;
    $this->get($url)->assertInertia(function (AssertableInertia $p) use (&$items) {
        $items = array_column($p->component('Projects::Plan', false)->where('manage', true)->where('today', '2026-12-01')->toArray()['props']['items'], null, 'key');
    });
    expect($items["package:{$this->top->id}"])->toMatchArray(['from' => '2026-12-01', 'to' => '2026-12-31', 'summary' => true, 'editable' => false, 'parent' => null])
        ->and($items["package:{$this->first->id}"])->toMatchArray(['from' => '2026-12-01', 'to' => '2026-12-10', 'summary' => false, 'editable' => true, 'code' => '1.1'])
        ->and($items["issue:{$this->task->id}"])->toMatchArray(['parent' => "package:{$this->second->id}", 'start' => null, 'from' => '2026-12-20', 'to' => '2026-12-20'])
        ->and($items["milestone:{$milestone->id}"])->toMatchArray(['parent' => "package:{$this->top->id}", 'end' => '2026-12-31', 'done' => false]);

    $this->put("{$url}/items/package/{$this->first->id}", ['start' => '2026-12-02', 'end' => '2026-12-12'])->assertSessionHasNoErrors();
    $this->put("{$url}/items/issue/{$this->task->id}", ['start' => '2026-12-15', 'end' => '2026-12-21'])->assertSessionHasNoErrors();
    $this->put("{$url}/items/milestone/{$milestone->id}", ['end' => '2027-01-04'])->assertSessionHasNoErrors();
    $this->put("{$url}/items/milestone/{$milestone->id}", ['end' => null])->assertSessionHasErrors('end');
    $this->put("{$url}/items/package/{$this->first->id}", ['start' => '2026-12-12', 'end' => '2026-12-02'])->assertSessionHasErrors('end');
    // A package with packages below follows them; an item of nowhere is not found.
    $this->put("{$url}/items/package/{$this->top->id}", ['start' => '2026-12-02', 'end' => '2026-12-12'])->assertForbidden();
    $this->put("{$url}/items/person/{$this->top->id}", ['end' => '2026-12-12'])->assertNotFound();
    $this->put("/projects/{$this->other->id}/plan/items/package/{$this->first->id}", ['end' => '2026-12-12'])->assertForbidden();
    expect($this->first->refresh()->end_date->toDateString())->toBe('2026-12-12')->and($this->task->refresh()->start_date->toDateString())->toBe('2026-12-15')->and($milestone->refresh()->due_date->toDateString())->toBe('2027-01-04');

    $this->delete("{$url}/milestones/{$milestone->id}")->assertSessionHasNoErrors();
    expect(Milestone::query()->count())->toBe(0);
    $this->actingAs($this->stranger)->get($url)->assertForbidden();
    $this->post("{$url}/milestones", ['name' => 'No', 'due_date' => '2026-12-31'])->assertForbidden();
});

it('marks dependencies that do not hold and refuses circles', function () {
    $url = "/projects/{$this->project->id}/plan";
    [$a, $b, $t] = ["package:{$this->first->id}", "package:{$this->second->id}", "issue:{$this->task->id}"];
    $this->actingAs($this->lead);
    $late = function (string $kind, int $lag, string $from, string $to) use ($url): bool {
        $this->post("{$url}/links", ['from' => $from, 'to' => $to, 'kind' => $kind, 'lag' => $lag])->assertSessionHasNoErrors();
        $links = null;
        $this->get($url)->assertInertia(function (AssertableInertia $p) use (&$links) {
            $links = $p->toArray()['props']['links'];
        });

        return array_find($links, fn (array $l): bool => $l['from'] === $from && $l['to'] === $to)['late'];
    };
    // Design 1 to 10, code 11 to 31: the next day is right on time.
    expect($late('FS', 0, $a, $b))->toBeFalse()->and($late('FS', 1, $a, $b))->toBeTrue()->and($late('FS', -3, $a, $b))->toBeFalse()
        ->and($late('SS', 10, $a, $b))->toBeFalse()->and($late('SS', 11, $a, $b))->toBeTrue()
        ->and($late('FF', 21, $a, $b))->toBeFalse()->and($late('FF', 22, $a, $b))->toBeTrue()
        ->and($late('SF', 30, $a, $b))->toBeFalse()->and($late('SF', 31, $a, $b))->toBeTrue();
    // A milestone on the day something ends is in time.
    $this->post("{$url}/milestones", ['name' => 'M', 'due_date' => '2026-12-10']);
    $m = 'milestone:'.Milestone::query()->sole()->id;
    expect($late('FS', 0, $a, $m))->toBeFalse()->and($late('FS', 0, $m, $t))->toBeFalse();

    $refused = fn (string $from, string $to) => $this->post("{$url}/links", ['from' => $from, 'to' => $to, 'kind' => 'FS'])->assertSessionHasErrors('to');
    $refused($t, $a);
    $refused($a, $a);
    $refused("package:{$this->top->id}", $a);
    $refused($a, 'package:'.strtolower((string) str()->ulid()));
    $this->post("{$url}/links", ['from' => $a, 'to' => $b, 'kind' => 'XX'])->assertSessionHasErrors('kind');
});

it('prints the plan and answers the API without tasks', function () {
    $url = "/projects/{$this->project->id}/plan";
    foreach (['en', 'ar'] as $locale) {
        $this->lead->forceFill(['locale' => $locale])->save();
        $pdf = $this->actingAs($this->lead)->get("{$url}/export?paper=a3&landscape=1")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        expect($pdf)->toStartWith('%PDF')->and(preg_match('/MediaBox \[0 0 1190\.\d+ 841\.\d+\]/', $pdf))->toBe(1);
    }
    $this->get("{$url}/export?paper=a9&landscape=1")->assertSessionHasErrors('paper');
    auth()->logout();
    $this->flushSession();

    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->lead->refresh(), ['projects:read', 'projects:write']);
    $api = "/api/v1/projects/{$this->project->id}/plan";
    $id = $this->postJson("{$api}/milestones", ['name' => 'Go', 'due_date' => '2026-12-31'])->assertCreated()->json('id');
    $link = $this->postJson("{$api}/links", ['from' => "package:{$this->first->id}", 'to' => "milestone:{$id}", 'kind' => 'FS'])->assertCreated()->json('id');
    $this->putJson("{$api}/items/package/{$this->second->id}", ['start' => '2026-12-12', 'end' => '2026-12-30'])->assertNoContent();
    $this->putJson("{$api}/items/issue/{$this->task->id}", ['end' => '2026-12-30'])->assertNotFound();
    $answer = $this->getJson($api)->assertOk()->json();
    expect(array_count_values(array_column($answer['items'], 'type')))->toBe(['package' => 3, 'milestone' => 1])->and($answer['links'][0]['id'])->toBe($link);
    $this->deleteJson("{$api}/links/{$link}")->assertNoContent();
    $this->getJson("/api/v1/projects/{$this->other->id}/plan")->assertForbidden();
});

it('shows tasks in a month and over time', function () {
    $later = Issue::query()->findOrFail($this->task->id)->replicate()->fill(['no' => 99, 'title' => 'Later', 'due_date' => '2027-02-10']);
    $later->save();
    $titles = function (string $query): array {
        $found = null;
        $this->actingAs($this->lead)->get("/tasks?{$query}")->assertInertia(function (AssertableInertia $p) use (&$found) {
            $found = array_column($p->toArray()['props']['issues'], 'title');
        });

        return $found;
    };
    expect($titles('view=calendar'))->toBe(['Login'])->and($titles('view=calendar&month=2027-02'))->toBe(['Later'])->and($titles('view=calendar&month=nonsense'))->toBe(['Login'])
        ->and($titles('view=timeline'))->toEqualCanonicalizing(['Login', 'Later']);
});
