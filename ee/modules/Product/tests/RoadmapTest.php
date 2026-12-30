<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Goals;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Initiatives;
use Modules\Product\Domain\Products;
use Modules\Product\Domain\Roadmap;

require_once __DIR__.'/world.php';

/*
 * S-1934 and S-1935: the roadmap over time and as now, next and later.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->offline = pdInitiative($this->product, 'Offline mode', ['starts_on' => '2027-03-01', 'ends_on' => '2027-06-15']);
    $this->place = fn (Initiative $i, array $to) => $this->actingAs($this->selma)->put("/products/{$i->product_id}/initiatives/{$i->id}/place", $to);
});

it('shows initiatives and releases of a product, and of all active ones', function () {
    $release = pdRelease('1.4', ['planned_on' => '2027-04-30']);
    $other = pdProduct('Warehouse', 'WH', []);
    pdInitiative($other, 'Scanner', ['state' => 'dropped']);
    pdInitiative($other, 'Labels');

    $this->actingAs($this->emir)->get("/products/roadmap?product={$this->product->id}&zoom=quarter")->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Roadmap', false)
        ->has('initiatives', 1)->where('initiatives.0.starts_on', '2027-03-01')->where('initiatives.0.ends_on', '2027-06-15')->where('releases.0.id', $release->id)->where('releases.0.planned_on', '2027-04-30')->where('may.manage', false));
    $this->get('/products/roadmap')->assertInertia(fn (AssertableInertia $p) => $p->has('initiatives', 2)->where('product', null));
    $this->get('/products/roadmap?state=dropped')->assertInertia(fn (AssertableInertia $p) => $p->where('initiatives.0.title', 'Scanner')->has('releases', 0));
    // One of a closed product is shown when it is asked for.
    app(Products::class)->close($other, true, $this->selma);
    $this->get('/products/roadmap')->assertInertia(fn (AssertableInertia $p) => $p->has('initiatives', 1));
    $this->get("/products/roadmap?product={$other->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('initiatives', 1));
});

it('filters by goal and person', function () {
    $goal = app(Goals::class)->save($this->product, null, ['title' => 'Fewer calls', 'reason' => null, 'parent_id' => null, 'responsible_id' => null, 'starts_on' => null, 'ends_on' => null], $this->selma);
    pdInitiative($this->product, 'Dark mode', ['goal_id' => $goal->id, 'responsible_id' => $this->emir->id]);
    foreach (["goal={$goal->id}", "person={$this->emir->id}"] as $filter) {
        $this->actingAs($this->selma)->get("/products/roadmap?{$filter}")->assertInertia(fn (AssertableInertia $p) => $p->has('initiatives', 1)->where('initiatives.0.title', 'Dark mode'));
    }
    // A goal that is gone is no filter.
    Goal::query()->delete();
    $this->get("/products/roadmap?goal={$goal->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('initiatives', 2));
});

it('does not save an end before the start', function () {
    ($this->place)($this->offline, ['ends_on' => '2027-02-01'])->assertSessionHasErrors(['ends_on' => 'The end is before the start.']);
    expect($this->offline->refresh()->ends_on?->toDateString())->toBe('2027-06-15');
    ($this->place)($this->offline, ['starts_on' => '2027-04-01', 'ends_on' => '2027-07-15'])->assertSessionHasNoErrors();
    expect($this->offline->refresh())->starts_on->toDateString()->toBe('2027-04-01')->horizon->toBe('later');
});

it('keeps the column and the place in it, with the change in the history', function () {
    [$a, $b, $c] = array_map(fn (string $t): Initiative => pdInitiative($this->product, $t, ['horizon' => 'next']), ['A', 'B', 'C']);
    $order = fn (): array => array_column(array_filter($this->getJson('/products/roadmap?view=columns')->original->getData()['page']['props']['initiatives'], fn (array $i): bool => $i['horizon'] === 'next'), 'title');

    ($this->place)($this->offline, ['horizon' => 'next', 'before' => $b->id])->assertSessionHasNoErrors();
    expect($order())->toBe(['A', 'Offline mode', 'B', 'C']);
    ($this->place)($a, ['horizon' => 'next'])->assertSessionHasNoErrors();
    expect($order())->toBe(['Offline mode', 'B', 'C', 'A']);
    $this->get("/products/{$this->product->id}/initiatives/{$this->offline->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('history.0.field', 'horizon')->where('history.0.old', 'later')->where('history.0.new', 'next'));
});

it('says when the days and the column disagree, and moves nothing', function (string $horizon, ?string $start, ?string $end, string $state, ?string $hint) {
    $this->travelTo('2026-12-29 10:00:00');
    $i = pdInitiative($this->product, 'Dark mode', ['horizon' => $horizon, 'starts_on' => $start, 'ends_on' => $end, 'state' => $state]);
    expect(pdInitiativeRow($i))->toMatchArray(['hint' => $hint, 'horizon' => $horizon]);
})->with([
    'later, begins in 10 days' => ['later', '2027-01-08', null, 'planned', 'begins'],
    'later, begins in May' => ['later', '2027-05-01', null, 'planned', null],
    'now, begins in May' => ['now', '2027-05-01', null, 'planned', 'begins'],
    'next, has begun' => ['next', '2026-12-01', null, 'planned', 'begins'],
    'now, was to be over' => ['now', '2026-11-01', '2026-12-28', 'in_progress', 'ended'],
    'done' => ['now', '2026-11-01', '2026-12-28', 'done', null],
    'no days' => ['now', null, null, 'planned', null],
]);

it('shows the teams of an initiative only where one may open their project', function () {
    app(Initiatives::class)->put($this->product, $this->offline, [pdTask($this->app_, 'One')->id, pdTask($this->backend, 'Two')->id], [], false, $this->selma);
    $teams = fn (): array => array_column($this->get('/products/roadmap?view=columns&lanes=team')->original->getData()['page']['props']['initiatives'][0]['projects'], 'name');
    $this->actingAs($this->selma);
    expect($teams())->toBe(['App', 'Backend']);
    $this->actingAs(pdUser('Lena', ['product.view'], [$this->app_]));
    expect($teams())->toBe(['App']);
});

it('lets who may only read filter and not move', function () {
    Sanctum::actingAs($this->emir, ['product:read', 'product:write']);
    $this->getJson('/api/v1/products/roadmap?view=columns')->assertOk()->assertJsonPath('initiatives.0.title', 'Offline mode');
    $this->putJson("/api/v1/products/{$this->product->id}/initiatives/{$this->offline->id}/place", ['horizon' => 'now'])->assertForbidden();
    expect($this->offline->refresh()->horizon)->toBe('later');
});

it('keeps a roadmap under a name', function () {
    $this->actingAs($this->selma)->post('/views', ['list' => 'roadmap', 'name' => 'Until the autumn', 'shared' => true, 'address' => ['zoom' => 'quarter', 'product' => $this->product->id, 'nonsense' => 'x']])->assertSessionHasNoErrors();
    $this->actingAs($this->emir)->get('/products/roadmap')->assertInertia(fn (AssertableInertia $p) => $p->where('saved.views.0.name', 'Until the autumn')->where('saved.views.0.address', ['product' => $this->product->id, 'zoom' => 'quarter']));
});

it('puts what has no day after what has one', function () {
    foreach ([['1.6', null], ['1.4', '2027-04-30'], ['1.5', '2027-05-30']] as [$version, $day]) {
        pdRelease($version, ['planned_on' => $day, 'starts_on' => null]);
    }
    expect(array_column(app(Roadmap::class)->read(['product' => $this->product->id], $this->selma)['releases'], 'version'))->toBe(['1.4', '1.5', '1.6']);
});

it('has nothing yet: an empty roadmap', function () {
    $empty = pdProduct('Shop', 'SHO', []);
    $this->actingAs($this->selma)->get("/products/roadmap?product={$empty->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('initiatives', [])->where('releases', []));
});

it('counts the progress of releases for an app, and not for the page that shows none', function () {
    pdTask($this->app_, 'One', ['points' => '5', 'release_id' => pdRelease('1.4')->id]);
    $this->actingAs($this->selma)->get('/products/roadmap')->assertInertia(fn (AssertableInertia $page) => $page->where('releases.0.progress', null)->etc());
    Sanctum::actingAs($this->selma, ['product:read']);
    $this->getJson('/api/v1/products/roadmap')->assertOk()->assertJsonPath('releases.0.progress.all', '5');
});
