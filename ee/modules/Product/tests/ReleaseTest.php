<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Release;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-1933: a release with dates and tasks in it.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
});

/** How many tasks a release counts, as a person reads it. */
function pdCount(Release $release, ?User $user = null): int
{
    return app(ReleasePlan::class)->read(test()->product, [$release], $user ?? test()->selma)[0]['progress']['count'];
}

it('plans a release over two projects and writes the change into the history of both tasks', function () {
    $app = pdTask($this->app_, 'Login', ['points' => '3']);
    $back = pdTask($this->backend, 'Tokens');
    $this->actingAs($this->selma)->post("/products/{$this->product->id}/releases", ['name' => 'Order App', 'version' => '1.4', 'state' => 'planned', 'starts_on' => '2027-03-01', 'planned_on' => '2027-04-30'])->assertSessionHasNoErrors();
    $release = Release::query()->sole();
    $this->put("/products/{$this->product->id}/releases/{$release->id}/tasks", ['add' => [$app->id, $back->id]])->assertSessionHasNoErrors();

    $this->get("/products/{$this->product->id}/releases/{$release->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Release', false)
        ->where('release.label', 'Order App 1.4')->where('release.progress.count', 2)->where('release.progress.percent', 0)->has('tasks', 2)->where('tasks', fn ($rows): bool => collect($rows)->pluck('project')->sort()->values()->all() === ['App', 'Backend']));
    expect(IssueEvent::query()->where('field', 'release_id')->where('new_value', $release->id)->count())->toBe(2);
    $history = $this->get("/tasks/{$app->id}")->assertOk()->inertiaProps('issue.history');
    expect($history[0])->toMatchArray(['field' => 'release', 'old' => null, 'new' => 'Order App 1.4']);
});

it('counts the tasks of an epic in its release, and one with its own release there', function () {
    $epic = pdTask($this->app_, 'Offline', [], 'epic');
    $tasks = array_map(fn (int $n): Issue => pdTask($this->app_, "Part {$n}", ['parent_id' => $epic->id]), range(1, 5));
    [$four, $five] = [pdRelease(), pdRelease('1.5')];
    app(Issues::class)->change($tasks[4]->id, ['release_id' => $five->id], null, null, $this->selma);
    app(Issues::class)->change($epic->id, ['release_id' => $four->id], null, null, $this->selma);

    expect(pdCount($four))->toBe(4)->and(pdCount($five))->toBe(1);
    // A sub-task goes with its task and counts nothing of its own.
    $part = pdTask($this->app_, 'Detail', ['parent_id' => $tasks[0]->id], 'subtask');
    expect(pdCount($four))->toBe(4);
    $this->actingAs($this->selma)->patchJson("/tasks/{$part->id}", ['release_id' => $four->id])->assertUnprocessable()->assertJsonValidationErrors(['release_id' => 'A sub-task goes with its task into a release.']);
});

it('refuses a planned day before the start and says so at the field', function () {
    $this->actingAs($this->selma)->post("/products/{$this->product->id}/releases", ['name' => '1.4', 'state' => 'planned', 'starts_on' => '2027-03-01', 'planned_on' => '2027-02-28'])
        ->assertSessionHasErrors(['planned_on' => 'The planned day is before the start.']);
    expect(Release::query()->count())->toBe(0);
});

it('takes no task of a project that is not in the product', function () {
    $web = pdTask($this->website, 'Contact form');
    $release = pdRelease();

    $this->actingAs($this->selma)->put("/products/{$this->product->id}/releases/{$release->id}/tasks", ['add' => [$web->id]])
        ->assertSessionHasErrors(['tasks' => 'WEBS-1: Website is not a project of Order App. Add the project to the product first.']);
    expect($web->refresh()->release_id)->toBeNull();
});

it('drops a release and sends what is open where the person says, without losing a task', function (bool $other) {
    [$four, $five] = [pdRelease(), pdRelease('1.5')];
    $epic = pdTask($this->app_, 'Offline', ['release_id' => $four->id], 'epic');
    [$open, $done] = [pdTask($this->app_, 'Open part', ['parent_id' => $epic->id]), pdTask($this->app_, 'Done part', ['parent_id' => $epic->id])];
    $alone = pdTask($this->backend, 'Alone', ['release_id' => $four->id]);
    pdDone($done);
    $this->actingAs($this->selma)->put("/products/{$this->product->id}/releases/{$four->id}/dropped", [])->assertSessionHasErrors('to');
    $this->put("/products/{$this->product->id}/releases/{$four->id}/dropped", ['to' => $other ? $five->id : null])->assertSessionHasNoErrors();

    expect($four->refresh()->state)->toBe('dropped')->and(pdCount($five))->toBe($other ? 2 : 0)->and(pdCount($four))->toBe(1)
        ->and($alone->refresh()->release_id)->toBe($other ? $five->id : null)->and($open->refresh()->release_id)->toBeNull()->and($done->refresh()->release_id)->toBe($four->id)
        ->and(Issue::query()->count())->toBe(4);
    // Nothing more goes into it.
    $this->patchJson("/tasks/{$alone->id}", ['release_id' => $four->id])->assertUnprocessable();
})->with([true, false]);

it('lets a person put a task in who may change the task, and not move the dates of the release', function () {
    $task = pdTask($this->app_, 'Login');
    $release = pdRelease();
    $this->actingAs($this->emir)->put("/products/{$this->product->id}/releases/{$release->id}/tasks", ['add' => [$task->id]])->assertSessionHasErrors(['tasks' => 'APP-1: you may not do this in its project.']);
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_member')->firstOrFail(), ['work.edit']);
    app()->forgetScopedInstances();
    $this->put("/products/{$this->product->id}/releases/{$release->id}/tasks", ['add' => [$task->id]])->assertSessionHasNoErrors();
    expect($task->refresh()->release_id)->toBe($release->id);

    $this->put("/products/{$this->product->id}/releases/{$release->id}", ['name' => 'x', 'state' => 'planned', 'planned_on' => '2028-01-01'])->assertForbidden();
    $this->put("/products/{$this->product->id}/releases/{$release->id}/dropped", ['to' => null])->assertForbidden();
    expect($release->refresh()->planned_on->toDateString())->toBe('2027-04-30');
});

it('answers the same for a task one may not open and for one that is not there', function () {
    $mirza = pdUser('Mirza', ['product.view', 'product.manage'], [$this->app_]);
    $hidden = pdTask($this->backend, 'Secret plan', ['release_id' => pdRelease()->id]);
    $release = Release::query()->sole();
    $this->actingAs($mirza);
    foreach ([$hidden->id, '01jgm0000000000000000000aa'] as $id) {
        $this->put("/products/{$this->product->id}/releases/{$release->id}/tasks", ['add' => [$id]])->assertSessionHasErrors(['tasks' => 'There is no such task.']);
    }
    // Neither the title nor that there is one, until the company shows whole figures.
    $this->get("/products/{$this->product->id}/releases/{$release->id}")->assertDontSee('Secret plan')->assertInertia(fn (AssertableInertia $p) => $p->has('tasks', 0)->where('release.progress.count', 0)->where('release.progress.beyond', false));
    app(Settings::class)->save('product', ['whole_figures' => true], $this->selma, only: true);
    app()->forgetScopedInstances();
    $this->get("/products/{$this->product->id}/releases/{$release->id}")->assertDontSee('Secret plan')->assertInertia(fn (AssertableInertia $p) => $p->has('tasks', 0)->where('release.progress.count', 1)->where('release.progress.beyond', true));
});

it('hides the field everywhere while the module is off and has its values when it is on again', function () {
    $release = pdRelease();
    $task = pdTask($this->app_, 'Login', ['release_id' => $release->id]);
    $this->actingAs($this->selma)->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.release.name', 'Order App 1.4')->has('options.releases', 1));
    expect($this->get('/tasks/export?format=csv')->getContent())->toContain('Order App 1.4')->toContain('Release');

    app(TenantModules::class)->disable('product');
    app()->forgetScopedInstances();
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->missing('issue.release')->missing('options.releases')->where('issue.history', fn ($h): bool => ! collect($h)->contains('field', 'release')));
    expect($this->get('/tasks/export?format=csv')->getContent())->not->toContain('Order App')->not->toContain('Release');
    // Nobody takes away what they do not see.
    $this->patchJson("/tasks/{$task->id}", ['release_id' => null])->assertUnprocessable();
    $this->patch("/tasks/{$task->id}", ['title' => 'Sign in'])->assertSessionHasNoErrors();

    app(TenantModules::class)->enable('product');
    app()->forgetScopedInstances();
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.release.name', 'Order App 1.4'));
});

it('changes the release of many tasks at once', function () {
    $tasks = array_map(fn (int $n): Issue => pdTask($this->app_, "Task {$n}"), range(1, 3));
    $web = pdTask($this->website, 'Contact form');
    $release = pdRelease();
    $lead = pdUser('Tarik', ['product.view', 'work.view', 'work.edit', 'work.bulk_edit']);
    Sanctum::actingAs($lead, ['work:read', 'work:write', 'product:read']);

    $this->postJson('/api/v1/tasks/bulk', ['ids' => [...array_map(fn (Issue $i): string => $i->id, $tasks), $web->id], 'release_id' => $release->id])->assertOk()->assertJsonPath('changed', 3)->assertJsonPath('refused.0.key', 'WEBS-1');
    expect(pdCount($release))->toBe(3);
    // A token without the scope of products reads no release.
    Sanctum::actingAs($lead, ['work:read']);
    $this->getJson("/api/v1/tasks/{$tasks[0]->id}")->assertOk()->assertJsonMissingPath('release');
});

it('keeps a project in the product while tasks of it are in an open release', function () {
    $task = pdTask($this->backend, 'Tokens', ['release_id' => pdRelease()->id]);
    $this->actingAs($this->selma)->put("/products/{$this->product->id}/projects", ['projects' => [$this->app_->id]])
        ->assertSessionHasErrors(['projects' => 'Backend stays: 1 of its tasks is in an open release or an initiative. Take it out first.']);

    app(Issues::class)->change($task->id, ['release_id' => null], null, null, $this->selma);
    $this->put("/products/{$this->product->id}/projects", ['projects' => [$this->app_->id]])->assertSessionHasNoErrors();
});

it('brings a deleted task back without a release that is over', function () {
    $release = pdRelease();
    $task = pdTask($this->app_, 'Login', ['release_id' => $release->id]);
    app(Issues::class)->delete($task->id, $this->selma);
    app(ReleasePlan::class)->drop($this->product, $release->id, null, $this->selma);

    $this->actingAs($this->selma);
    expect(app(Issues::class)->restore(Issue::query()->onlyTrashed()->findOrFail($task->id), $this->selma)->release_id)->toBeNull();
});

it('knows a release only in its product', function () {
    $release = pdRelease();
    $other = pdProduct('Warehouse', 'WH', []);
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);

    $this->getJson("/api/v1/products/{$other->id}/releases/{$release->id}")->assertNotFound();
    $this->putJson("/api/v1/products/{$other->id}/releases/{$release->id}/dropped", ['to' => null])->assertNotFound();
    $this->getJson("/api/v1/products/{$this->product->id}/releases/{$release->id}")->assertOk()->assertJsonPath('release.label', 'Order App 1.4')->assertJsonMissingPath('others');
    $this->getJson("/api/v1/products/{$this->product->id}/releases")->assertOk()->assertJsonPath('releases.0.state', 'planned');
});

it('tells who may not see products nothing about a release or its product', function () {
    $release = pdRelease();
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_member')->firstOrFail(), ['work.edit']);
    $lena = pdUser('Lena', ['projects.view'], [$this->website]);
    $task = pdTask($this->website, 'Write texts');
    $say = fn (string $id): string => (string) $this->patchJson("/api/v1/tasks/{$task->id}", ['release_id' => $id])->assertUnprocessable()->getContent();
    Sanctum::actingAs($lena, ['work:read', 'work:write']);
    $answer = $say($release->id);
    expect($answer)->toBe($say((string) Str::ulid()))->not->toContain('Order App')->not->toContain('1.4');
    // The same for an app that reads no products, whoever it works for.
    Sanctum::actingAs($this->selma, ['work:read', 'work:write']);
    expect($say($release->id))->toBe($answer);
    Sanctum::actingAs($this->selma, ['work:read', 'work:write', 'product:read']);
    expect($say($release->id))->toContain('Order App');
});

it('does not open a release again that went out while somebody wrote', function () {
    $release = pdRelease();
    app(ReleasePlan::class)->release($this->product, $release->id, now()->toDateString(), null, $this->selma);
    // The form was open since before.
    expect(fn () => app(ReleasePlan::class)->save($this->product, $release, ['name' => 'Order App', 'version' => '1.4', 'description' => null, 'state' => 'in_progress', 'starts_on' => null, 'planned_on' => null], $this->selma))->toThrow(ValidationException::class)
        ->and(fn () => app(ReleasePlan::class)->put($release, [pdTask($this->app_, 'Late')->id], [], $this->selma))->toThrow(ValidationException::class)
        ->and($release->fresh()?->state)->toBe('released');
});

it('sends no open task to a release that is out', function () {
    [$from, $to] = [pdRelease('1.4'), pdRelease('1.5')];
    pdTask($this->app_, 'Open', ['release_id' => $from->id]);
    app(ReleasePlan::class)->release($this->product, $to->id, now()->toDateString(), null, $this->selma);
    expect(fn () => app(ReleasePlan::class)->release($this->product, $from->id, now()->toDateString(), $to->id, $this->selma))->toThrow(ValidationException::class)->and($from->fresh()?->state)->toBe('planned');
});

it('lists 500 tasks and says how many there are', function () {
    $release = pdRelease();
    pdCopies(pdTask($this->app_, 'Task', ['release_id' => $release->id]), 1, 509);
    $this->actingAs($this->selma)->get("/products/{$this->product->id}/releases/{$release->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('tasks', 500)->where('total', 510)->where('release.progress.count', 510));
});
