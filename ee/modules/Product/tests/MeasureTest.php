<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-1939: points, sizes, hours or the number of tasks.
 */

beforeEach(function () {
    pdWorld();
    $this->product = null;
});

/**
 * @param  list<array<string, mixed>>  $tasks  values of the tasks of a release
 * @return array<string, mixed> the progress of the release as Selma reads it
 */
function pdMeasured(string $measure, array $tasks): array
{
    $test = test();
    $test->product ??= pdProduct(measure: $measure);
    $release = app(ReleasePlan::class)->save($test->product, null, ['name' => '1.4', 'version' => null, 'description' => null, 'state' => 'planned', 'starts_on' => null, 'planned_on' => null], $test->selma);
    foreach ($tasks as $n => $values) {
        pdTask($n % 2 === 0 ? $test->app_ : $test->backend, "Task {$n}", ['release_id' => $release->id, ...$values]);
    }
    $test->release = $release;

    return app(ReleasePlan::class)->read($test->product, [$release], $test->selma)[0]['progress'];
}

it('counts sizes with the points the company gave them', function () {
    expect(pdMeasured('sizes', [['size' => 'S'], ['size' => 'S'], ['size' => 'L']]))->toMatchArray(['unit' => 'sizes', 'all' => '12', 'count' => 3, 'missing' => 0]);
});

it('says how many tasks have no estimate', function () {
    $estimated = array_fill(0, 6, ['points' => '2']);
    expect(pdMeasured('points', [...$estimated, [], [], [], []]))->toMatchArray(['all' => '12', 'count' => 10, 'missing' => 4]);

    // The four can be opened: each row says what it has.
    $tasks = $this->actingAs($this->selma)->get("/products/{$this->product->id}/releases/{$this->release->id}")->inertiaProps('tasks');
    expect(array_filter($tasks, fn (array $t): bool => $t['points'] === null))->toHaveCount(4);
});

it('counts hours after a change of the measure and keeps points and sizes of the tasks', function () {
    pdMeasured('points', [['points' => '3', 'size' => 'M', 'estimate_minutes' => 90], ['points' => '5', 'estimate_minutes' => 45]]);
    $before = DB::table('issues')->orderBy('id')->get(['points', 'size', 'estimate_minutes'])->all();
    $this->actingAs($this->selma)->put("/products/{$this->product->id}", ['name' => 'Order App', 'key' => 'ORD', 'measure' => 'minutes'])->assertSessionHasNoErrors();

    expect(app(ReleasePlan::class)->read($this->product->refresh(), [$this->release], $this->selma)[0]['progress'])->toMatchArray(['unit' => 'minutes', 'all' => '135'])
        ->and(DB::table('issues')->orderBy('id')->get(['points', 'size', 'estimate_minutes'])->all())->toEqual($before);
});

it('adds half points exactly', function () {
    expect(pdMeasured('points', [['points' => '0.5'], ['points' => '2.5']])['all'])->toBe('3')
        ->and(pdMeasured('points', array_fill(0, 3, ['points' => '0.1']))['all'])->toBe('0.3');
});

it('makes no hours from points', function () {
    $progress = pdMeasured('points', [['points' => '8', 'estimate_minutes' => 60]]);
    expect($progress['unit'])->toBe('points')->and($progress['all'])->toBe('8')->and(json_encode($progress))->not->toContain('minutes');
});

it('asks for a size only where the product counts in sizes', function () {
    pdMeasured('sizes', [['size' => 'S']]);
    $task = pdTask($this->website, 'Contact form');
    $this->actingAs($this->selma)->getJson(route('work.options', $this->app_->id))->assertJsonPath('sizes', ['XS', 'S', 'M', 'L', 'XL']);
    $this->get("/tasks/{$task->id}")->assertInertia(fn (AssertableInertia $p) => $p->missing('options.sizes')->where('issue.size', null));
    $this->patchJson("/tasks/{$task->id}", ['size' => 'XXL'])->assertUnprocessable()->assertJsonValidationErrors('size');
});

it('lets a person read the estimate who may not change the task', function () {
    pdMeasured('sizes', []);
    $task = pdTask($this->app_, 'Login', ['size' => 'L']);
    Sanctum::actingAs($this->emir, ['work:read', 'work:write', 'product:read']);
    $this->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('size', 'L');
    $this->patchJson("/api/v1/tasks/{$task->id}", ['size' => 'S'])->assertForbidden();
    expect(app(Issues::class)->change($task->id, ['size' => 'M'], null, null, $this->selma)->size)->toBe('M');
});

it('rounds the percent down', function (string $done, string $open, ?int $percent) {
    $progress = pdMeasured('points', []);
    $row = fn (string $points): Issue => pdTask($this->app_, "Work of {$points}", ['points' => $points, 'release_id' => $this->release->id]);
    pdDone($row($done));
    $row($open);
    expect(app(ReleasePlan::class)->read($this->product, [$this->release], $this->selma)[0]['progress']['percent'])->toBe($percent);
})->with([['0.5', '99.5', 0], ['99.9', '0.1', 99], ['100', '0', 100]]);

it('says 100 percent with the number of open tasks without an estimate beside it', function () {
    pdMeasured('points', [[]]);
    pdDone(pdTask($this->app_, 'Done', ['points' => '100', 'release_id' => $this->release->id]));
    expect(app(ReleasePlan::class)->read($this->product, [$this->release], $this->selma)[0]['progress'])->toMatchArray(['percent' => 100, 'missing' => 1, 'count' => 2, 'done_count' => 1]);
});
