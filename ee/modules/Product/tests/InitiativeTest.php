<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\InitiativeItem;
use Modules\Product\Domain\Initiatives;
use Modules\Product\Domain\ProductEvent;
use Modules\Projects\Domain\Project;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-2063: an initiative gathers epics of several projects.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->offline = pdInitiative($this->product, 'Offline mode', ['ends_on' => '2027-06-15']);
    $this->url = "/products/{$this->product->id}/initiatives";
});

/** An epic of a project with tasks of these points; the first ones are done. */
function pdEpic(Project $project, string $title, array $points, int $done = 0): Issue
{
    $epic = pdTask($project, $title, [], 'epic');
    foreach ($points as $n => $value) {
        $task = pdTask($project, "{$title} {$n}", ['parent_id' => $epic->id, 'points' => (string) $value]);
        if ($n < $done) {
            pdDone($task);
        }
    }

    return $epic;
}

it('shows what is done of the epics of two teams', function () {
    $app = pdEpic($this->app_, 'Cache', [10, 10], 1);
    $back = pdEpic($this->backend, 'Sync', [20]);
    $this->actingAs($this->selma)->put("{$this->url}/{$this->offline->id}/items", ['add' => [$app->id, $back->id]])->assertSessionHasNoErrors();

    $this->get("{$this->url}/{$this->offline->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Initiative', false)
        ->where('initiative.progress.percent', 25)->where('initiative.progress.all', '40')->where('initiative.projects.0.name', 'App')->where('initiative.projects.1.name', 'Backend')->has('items', 2));
    // The epic and its tasks say where they belong.
    $this->get("/tasks/{$app->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.initiative.name', 'Offline mode'));
    $task = Issue::query()->where('parent_id', $app->id)->firstOrFail();
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('issue.initiative.href', "{$this->url}/{$this->offline->id}"));
});

it('refuses a task that is in already through its epic', function () {
    $epic = pdEpic($this->app_, 'Cache', [3, 5]);
    $task = Issue::query()->where('parent_id', $epic->id)->orderBy('number')->firstOrFail();
    $put = fn (Initiative $in, array $add, bool $move = false) => $this->actingAs($this->selma)->put("{$this->url}/{$in->id}/items", ['add' => $add, 'move' => $move]);
    $put($this->offline, [$epic->id])->assertSessionHasNoErrors();
    $put($this->offline, [$task->id])->assertSessionHasErrors(['items' => 'APP-2 is in an initiative already, through its epic.']);

    // The other way round the task goes with its epic and counts once; from another initiative only when asked to.
    $dark = pdInitiative($this->product, 'Dark mode');
    $other = pdEpic($this->app_, 'Colors', [2, 2]);
    $part = Issue::query()->where('parent_id', $other->id)->firstOrFail();
    $put($dark, [$part->id])->assertSessionHasNoErrors();
    $put($this->offline, [$other->id])->assertSessionHasErrors('move');
    $put($this->offline, [$other->id], true)->assertSessionHasNoErrors();
    expect(pdInitiativeRow($this->offline)['progress']['all'])->toBe('12')->and(pdInitiativeRow($dark)['progress']['count'])->toBe(0);
});

it('asks before it moves an epic from one initiative to another', function () {
    $epic = pdEpic($this->app_, 'Cache', [3]);
    $dark = pdInitiative($this->product, 'Dark mode');
    app(Initiatives::class)->put($this->product, $this->offline, [$epic->id], [], false, $this->selma);

    $this->actingAs($this->selma)->put("{$this->url}/{$dark->id}/items", ['add' => [$epic->id]])->assertSessionHasErrors(['move' => 'APP-1 is in the initiative Offline mode. Move it from there?']);
    expect(InitiativeItem::query()->sole()->initiative_id)->toBe($this->offline->id);
    $this->put("{$this->url}/{$dark->id}/items", ['add' => [$epic->id], 'move' => true])->assertSessionHasNoErrors();
    expect(InitiativeItem::query()->sole()->initiative_id)->toBe($dark->id)->and(pdInitiativeRow($this->offline)['progress']['count'])->toBe(0)->and(pdInitiativeRow($dark)['progress']['count'])->toBe(1);
});

it('marks work that goes on after the plan', function () {
    $task = pdTask($this->app_, 'Late', ['start_date' => '2027-02-01', 'due_date' => '2027-06-30']);
    app(Initiatives::class)->put($this->product, $this->offline, [$task->id], [], false, $this->selma);

    expect(pdInitiativeRow($this->offline))->toMatchArray(['ends_on' => '2027-06-15', 'over' => true])->and(pdInitiativeRow($this->offline)['progress'])->toMatchArray(['first' => '2027-02-01', 'last' => '2027-06-30']);
    app(Issues::class)->change($task->id, ['due_date' => '2027-06-15'], null, null, $this->selma);
    expect(pdInitiativeRow($this->offline)['over'])->toBeFalse();
});

it('leaves epics and tasks when it is deleted, and comes back for 90 days', function () {
    $epic = pdEpic($this->app_, 'Cache', [3]);
    $task = pdTask($this->app_, 'Alone');
    app(Initiatives::class)->put($this->product, $this->offline, [$epic->id, $task->id], [], false, $this->selma);
    $this->actingAs($this->selma)->delete("{$this->url}/{$this->offline->id}")->assertRedirect($this->url);
    $this->get("{$this->url}/{$this->offline->id}")->assertNotFound();
    expect(Issue::query()->count())->toBe(3);

    // Meanwhile the task went elsewhere: it stays there.
    $dark = pdInitiative($this->product, 'Dark mode');
    $this->put("{$this->url}/{$dark->id}/items", ['add' => [$task->id]])->assertSessionHasNoErrors();
    $this->get($this->url)->assertInertia(fn (AssertableInertia $p) => $p->where('deleted.0.title', 'Offline mode'));
    $this->delete("{$this->url}/{$this->offline->id}/deleted")->assertSessionHasNoErrors();
    expect(InitiativeItem::query()->where('initiative_id', $this->offline->id)->pluck('issue_id')->all())->toBe([$epic->id]);

    $this->delete("{$this->url}/{$this->offline->id}");
    $this->travel(91)->days();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->deleteJson("/api/v1{$this->url}/{$this->offline->id}/deleted")->assertNotFound();
    $this->artisan('projektrack:product:prune')->assertSuccessful();
    expect(Initiative::query()->withTrashed()->pluck('title')->all())->toBe(['Dark mode']);
});

it('answers the same for an epic one may not open and for one that is not there', function () {
    $mirza = pdUser('Mirza', ['product.view', 'product.manage'], [$this->app_]);
    $hidden = pdEpic($this->backend, 'Secret plan', [5]);
    $this->actingAs($mirza);
    foreach ([$hidden->id, '01jgm0000000000000000000aa'] as $id) {
        $this->put("{$this->url}/{$this->offline->id}/items", ['add' => [$id]])->assertSessionHasErrors(['items' => 'There is no such task.']);
    }
    // Put in by somebody else, it is neither in the list nor in the history nor in the sums of who may not open it.
    app(Initiatives::class)->put($this->product, $this->offline, [$hidden->id], [], false, $this->selma);
    $this->get("{$this->url}/{$this->offline->id}")->assertDontSee('Secret plan')->assertDontSee('BACK-1')->assertInertia(fn (AssertableInertia $p) => $p->has('items', 0)->has('initiative.projects', 0)->where('initiative.progress.count', 0)
        ->where('history', fn ($h): bool => ! collect($h)->contains('field', 'item')));
    // Nor can it be taken out by guessing.
    $this->put("{$this->url}/{$this->offline->id}/items", ['remove' => [$hidden->id]])->assertSessionHasNoErrors();
    expect(InitiativeItem::query()->count())->toBe(1);
});

it('explains itself while there is none, and lets only a manager write', function () {
    $product = pdProduct('Warehouse', 'WH', []);
    $this->actingAs($this->emir)->get("/products/{$product->id}/initiatives")->assertInertia(fn (AssertableInertia $p) => $p->has('initiatives', 0)->where('may.manage', false)->has('deleted', 0));
    $this->post("/products/{$product->id}/initiatives", ['title' => 'x', 'state' => 'planned'])->assertForbidden();

    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->postJson("/api/v1/products/{$product->id}/initiatives", ['title' => 'x', 'state' => 'planned', 'starts_on' => '2027-02-02', 'ends_on' => '2027-02-01'])->assertUnprocessable()->assertJsonValidationErrors(['ends_on' => 'The end is before the start.']);
    $id = $this->postJson("/api/v1/products/{$product->id}/initiatives", ['title' => 'Scanner', 'state' => 'planned'])->assertCreated()->json('id');
    // Of another product it is not there.
    $this->getJson("/api/v1/products/{$this->product->id}/initiatives/{$id}")->assertNotFound();
});

it('counts a task once that gets an epic of another initiative, or comes back under one', function () {
    $epic = pdEpic($this->app_, 'Cache', [10]);
    $dark = pdInitiative($this->product, 'Dark mode');
    $put = fn (Initiative $in, array $add) => app(Initiatives::class)->put($this->product, $in, $add, [], false, $this->selma);
    [$late, $gone] = [pdTask($this->app_, 'Late', ['points' => '90']), pdTask($this->app_, 'Gone', ['points' => '7', 'parent_id' => pdTask($this->app_, 'Colors', [], 'epic')->id])];
    pdDone($late);
    $put($this->offline, [$epic->id]);
    $put($dark, [$late->id, $gone->id]);
    $sums = fn (): array => array_column(array_map(fn (array $i): array => [$i['title'], $i['progress']['all']], app(Initiatives::class)->rows($this->product, $this->selma)), 1, 0);
    expect($sums())->toEqualCanonicalizing(['Offline mode' => '10', 'Dark mode' => '97']);

    app(Issues::class)->change($late->id, ['parent_id' => $epic->id], null, null, $this->selma);
    expect($sums())->toEqualCanonicalizing(['Offline mode' => '100', 'Dark mode' => '7']);

    app(Issues::class)->delete($gone->id, $this->selma);
    $put($this->offline, [$gone->parent_id]);
    app(Issues::class)->restore(Issue::query()->withTrashed()->findOrFail($gone->id), $this->selma);
    expect($sums())->toEqualCanonicalizing(['Offline mode' => '107', 'Dark mode' => '0']);
    // The history of the initiative says that the tasks left.
    expect(ProductEvent::query()->where('about_id', $dark->id)->where('field', 'item')->whereNull('new_value')->count())->toBe(2);
});

it('refuses an epic with one of its tasks in every order', function (bool $epicFirst) {
    $epic = pdEpic($this->app_, 'Cache', [3]);
    $both = [$epic->id, Issue::query()->where('parent_id', $epic->id)->firstOrFail()->id];
    $this->actingAs($this->selma)->put("{$this->url}/{$this->offline->id}/items", ['add' => $epicFirst ? $both : array_reverse($both)])->assertSessionHasErrors('items');
})->with([true, false]);
