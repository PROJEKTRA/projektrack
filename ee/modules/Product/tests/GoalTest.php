<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Settings\Settings;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Goals;
use Modules\Product\Domain\Initiatives;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-2061: goals whose progress is counted from the tasks.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->url = "/products/{$this->product->id}/goals";
});

function pdGoal(string $title, ?Goal $below = null): Goal
{
    return app(Goals::class)->save(test()->product, null, ['title' => $title, 'reason' => null, 'parent_id' => $below?->id, 'responsible_id' => null, 'starts_on' => null, 'ends_on' => null], test()->selma);
}

/** An initiative of a goal with one task done and one open. */
function pdWork(Goal $goal, int $done, int $open): void
{
    $test = test();
    $tasks = array_map(fn (int $points): Issue => pdTask($test->app_, "Work of {$points}", ['points' => (string) $points]), array_filter([$done, $open]));
    if ($done > 0) {
        pdDone($tasks[0]);
    }
    app(Initiatives::class)->put($test->product, pdInitiative($test->product, "For {$goal->title}", ['goal_id' => $goal->id]), array_map(fn (Issue $t): string => $t->id, array_values($tasks)), [], false, $test->selma);
}

/** @return array<string, mixed> */
function pdGoalRow(Goal $goal): array
{
    return app(Goals::class)->read(test()->product, [$goal->refresh()], test()->selma)[0];
}

it('counts the work of two initiatives', function () {
    $goal = pdGoal('Fewer calls');
    pdWork($goal, 30, 10);
    pdWork($goal, 0, 20);

    $this->actingAs($this->selma)->get($this->url)->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Goals', false)
        ->where('goals.0.progress.percent', 50)->where('goals.0.progress.done', '30')->where('goals.0.progress.all', '60')->has('goals.0.initiatives', 2));
});

it('counts the goal below in the one above, each task once', function () {
    $upper = pdGoal('Fewer calls');
    $lower = pdGoal('Orders without help', $upper);
    pdWork($upper, 10, 10);
    pdWork($lower, 30, 30);

    expect(pdGoalRow($upper)['progress'])->toMatchArray(['percent' => 50, 'done' => '40', 'all' => '80'])->and(pdGoalRow($lower)['progress']['all'])->toBe('60');
    // There are two levels and no circle.
    $this->actingAs($this->selma)->post($this->url, ['title' => 'Third', 'parent_id' => $lower->id])->assertSessionHasErrors('parent_id');
    $this->put("{$this->url}/{$upper->id}", ['title' => 'Fewer calls', 'parent_id' => $lower->id])->assertSessionHasErrors('parent_id');
});

it('says that the percent is without tasks that have no estimate', function () {
    $goal = pdGoal('Fewer calls');
    $tasks = array_map(fn (int $n): string => pdTask($this->app_, "Task {$n}", $n < 15 ? ['points' => '1'] : [])->id, range(0, 19));
    app(Initiatives::class)->put($this->product, pdInitiative($this->product, 'Plan', ['goal_id' => $goal->id]), $tasks, [], false, $this->selma);
    expect(pdGoalRow($goal)['progress'])->toMatchArray(['missing' => 5, 'count' => 20, 'percent' => 0]);
});

it('shows no percent where there is no work', function () {
    expect(pdGoalRow(pdGoal('Empty'))['progress'])->toMatchArray(['percent' => null, 'count' => 0]);
});

it('keeps state, sentence and progress of the day a goal is closed', function () {
    $goal = pdGoal('Fewer calls');
    pdWork($goal, 30, 30);
    $put = fn (array $data) => $this->actingAs($this->selma)->put("{$this->url}/{$goal->id}/closed", $data);
    $put(['state' => 'not_reached'])->assertSessionHasErrors(['outcome' => 'Write one sentence why.']);
    $put(['state' => 'not_reached', 'outcome' => 'The scanner came too late.'])->assertSessionHasNoErrors();

    $open = Issue::query()->where('status_category', '!=', 'done')->firstOrFail();
    app(Issues::class)->change($open->id, ['points' => '99'], null, null, $this->selma);
    pdDone($open);
    expect(pdGoalRow($goal))->toMatchArray(['state' => 'not_reached', 'outcome' => 'The scanner came too late.'])->and(pdGoalRow($goal)['progress'])->toMatchArray(['percent' => 50, 'all' => '60']);
    // Opened again it counts as before.
    $put(['state' => 'open'])->assertSessionHasNoErrors();
    expect(pdGoalRow($goal)['progress'])->toMatchArray(['percent' => 100, 'all' => '129']);
});

it('shows the same percent to a person who may not open a project only when the company says so', function (bool $whole, ?int $percent, bool $beyond) {
    $amra = pdUser('Lena', ['product.view'], [$this->app_]);
    $goal = pdGoal('Fewer calls');
    pdWork($goal, 10, 0);
    $secret = pdTask($this->backend, 'Secret plan', ['points' => '10']);
    app(Initiatives::class)->put($this->product, pdInitiative($this->product, 'Other', ['goal_id' => $goal->id]), [$secret->id], [], false, $this->selma);
    app(Settings::class)->save('product', ['whole_figures' => $whole], $this->selma, only: true);
    app()->forgetScopedInstances();
    // Also in the picture of a closed goal.
    foreach (['open', 'reached'] as $state) {
        app(Goals::class)->close($this->product, $goal->id, $state, null, $this->selma);
        $this->actingAs($amra)->get($this->url)->assertDontSee('Secret plan')->assertInertia(fn (AssertableInertia $p) => $p->where('goals.0.progress.percent', $percent)->where('goals.0.progress.beyond', $beyond));
    }
})->with([[true, 50, true], [false, 100, false]]);

it('lets only a manager of products change a goal', function () {
    $goal = pdGoal('Fewer calls');
    $this->actingAs($this->emir)->put("{$this->url}/{$goal->id}", ['title' => 'x'])->assertForbidden();
    Sanctum::actingAs($this->emir, ['product:read', 'product:write']);
    $this->putJson("/api/v1{$this->url}/{$goal->id}", ['title' => 'x'])->assertForbidden();
    $this->putJson("/api/v1{$this->url}/{$goal->id}/closed", ['state' => 'reached'])->assertForbidden();
    $this->getJson("/api/v1{$this->url}/{$goal->id}")->assertOk()->assertJsonPath('goal.title', 'Fewer calls');
    // A goal of another product is not there.
    $other = pdProduct('Warehouse', 'WH', []);
    $this->getJson("/api/v1/products/{$other->id}/goals/{$goal->id}")->assertNotFound();
});

it('leaves initiatives and lower goals when a goal is deleted', function () {
    $upper = pdGoal('Fewer calls');
    $lower = pdGoal('Orders without help', $upper);
    $initiative = pdInitiative($this->product, 'Plan', ['goal_id' => $upper->id]);
    $this->actingAs($this->selma)->delete("{$this->url}/{$upper->id}")->assertSessionHasNoErrors();
    expect($lower->refresh()->parent_id)->toBeNull()->and($initiative->refresh()->goal_id)->toBeNull();
});

it('keeps the progress of the day it was closed when the end is corrected', function () {
    $goal = pdGoal('Fewer calls');
    pdWork($goal, 10, 110);
    $close = fn (string $state) => app(Goals::class)->close($this->product, $goal->id, $state, 'Not enough', $this->selma);
    $close('reached');
    expect(pdGoalRow($goal)['progress']['percent'])->toBe(8);
    pdDone(Issue::query()->where('status_category', '!=', 'done')->sole());
    $close('not_reached');
    expect(pdGoalRow($goal))->toMatchArray(['state' => 'not_reached'])->and(pdGoalRow($goal)['progress']['percent'])->toBe(8);
    $close('open');
    expect(pdGoalRow($goal)['progress']['percent'])->toBe(100);
});

it('does not count a dropped goal in the one above', function () {
    $goal = pdGoal('Fewer calls');
    $below = pdGoal('Fewer mails', $goal);
    pdWork($goal, 10, 10);
    pdWork($below, 0, 60);
    expect(pdGoalRow($goal)['progress']['all'])->toBe('80');
    app(Goals::class)->close($this->product, $below->id, 'dropped', 'No time', $this->selma);
    expect(pdGoalRow($goal)['progress']['all'])->toBe('20')->and(pdGoalRow($below)['progress']['all'])->toBe('60');
});

it('has nothing yet: no goals', function () {
    $this->actingAs($this->selma)->get($this->url)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('goals', []));
});
