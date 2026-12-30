<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Settings\Settings;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Backlog;
use Modules\Product\Domain\BacklogItem;
use Modules\Product\Domain\Release;
use Modules\Work\Contracts\ProductTasks;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-1938: one backlog over all projects of a product.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->a = pdTask($this->app_, 'Login');
    $this->b = pdTask($this->backend, 'Interface');
    $this->c = pdTask($this->app_, 'Search');
    $this->url = "/products/{$this->product->id}/backlog";
    $this->order = fn ($user = null, string $query = ''): array => array_column($this->actingAs($user ?? $this->selma)->get($this->url.$query)->assertOk()->original->getData()['page']['props']['rows'], 'title', 'place');
    $this->inProject = fn ($project): array => array_column(app(ProductTasks::class)->open([$project->id]), 'id');
});

it('orders tasks of two projects in one line and leaves the orders of the projects', function () {
    $before = [($this->inProject)($this->app_), ($this->inProject)($this->backend)];
    expect(($this->order)())->toBe([1 => 'Login', 2 => 'Search', 3 => 'Interface']);
    $this->put("{$this->url}/{$this->b->id}/place", ['place' => 1])->assertSessionHasNoErrors();
    expect(($this->order)())->toBe([1 => 'Interface', 2 => 'Login', 3 => 'Search'])
        ->and([($this->inProject)($this->app_), ($this->inProject)($this->backend)])->toBe($before);
    // A task that comes later stands at the end; one that is done leaves without a hole in the numbers.
    pdTask($this->app_, 'New one');
    pdDone($this->a);
    expect(($this->order)())->toBe([1 => 'Interface', 2 => 'Search', 3 => 'New one']);
    $this->put("{$this->url}/{$this->b->id}/place", ['place' => 900])->assertSessionHasNoErrors();
    expect(($this->order)())->toBe([1 => 'Search', 2 => 'New one', 3 => 'Interface']);
});

it('keeps a task out of ready while something is missing', function () {
    $this->actingAs($this->selma)->put("/products/{$this->product->id}", ['name' => 'Order App', 'key' => 'ORD', 'ready_needs' => ['estimate', 'description']])->assertSessionHasNoErrors();
    $refine = fn (string $state) => $this->put("{$this->url}/{$this->c->id}/refinement", ['refinement' => $state]);
    $refine('discussion')->assertSessionHasNoErrors();
    $refine('ready')->assertSessionHasErrors(['refinement' => 'It is not ready yet. Missing: a description, an estimate.']);
    expect(BacklogItem::query()->sole()->refinement)->toBe('discussion');
    app(Issues::class)->change($this->c->id, ['points' => '3', 'description' => 'Find an order by its number.'], null, null, $this->selma);
    $refine('ready')->assertSessionHasNoErrors();
    expect(($this->order)(null, '?refinement=ready'))->toBe([2 => 'Search'])->and(($this->order)(null, '?refinement=new'))->toBe([1 => 'Login', 3 => 'Interface']);
    // A change of the order keeps the state.
    $this->put("{$this->url}/{$this->c->id}/place", ['place' => 1]);
    expect(($this->order)(null, '?refinement=ready'))->toBe([1 => 'Search']);
});

it('lets a project take over the order after a preview, and undo it on the same day', function () {
    $mirza = pdUser('Mirza', ['product.view', 'work.edit'], [$this->app_]);
    $this->actingAs($this->selma)->put("{$this->url}/{$this->c->id}/place", ['place' => 1]);
    $morning = ($this->inProject)($this->app_);

    $this->actingAs($mirza)->get(route('work.backlog', $this->app_->id))->assertInertia(fn (AssertableInertia $p) => $p->where('product.name', 'Order App')->where('product.href', "{$this->url}/order?project={$this->app_->id}"));
    $this->get("{$this->url}/order?project={$this->app_->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Order', false)->has('rows', 2)->where('rows.0.title', 'Search')->where('rows.0.was', 2)->where('rows.0.now', 1)->where('taken', false));
    expect(($this->inProject)($this->app_))->toBe($morning);

    $this->put("{$this->url}/order", ['project' => $this->app_->id])->assertSessionHasNoErrors();
    expect(($this->inProject)($this->app_))->toBe([$this->c->id, $this->a->id]);
    $this->delete("{$this->url}/order?project={$this->app_->id}")->assertSessionHasNoErrors();
    expect(($this->inProject)($this->app_))->toBe($morning);

    // Another project than the own one is not to be ordered, nor is it there.
    $this->put("{$this->url}/order", ['project' => $this->backend->id])->assertNotFound();
    $this->actingAs($this->emir)->put("{$this->url}/order", ['project' => $this->app_->id])->assertForbidden();
    $this->actingAs($mirza);

    // The next day it stays.
    $this->put("{$this->url}/order", ['project' => $this->app_->id]);
    $this->travel(1)->days();
    Sanctum::actingAs($mirza, ['product:read', 'product:write']);
    $this->deleteJson("/api/v1{$this->url}/order?project={$this->app_->id}")->assertUnprocessable()->assertJsonValidationErrors(['project' => 'The order can be undone only on the day it was taken over.']);
});

it('loads a long backlog in parts and moves by number', function () {
    foreach (range(1, 105) as $n) {
        pdTask($this->app_, "Task {$n}");
    }
    $this->actingAs($this->selma)->get($this->url)->assertInertia(fn (AssertableInertia $p) => $p->has('rows', Backlog::PER_PAGE)->where('total', 108)->where('pages', 2));
    $this->get("{$this->url}?page=2")->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 8)->where('rows.0.place', 101));
    $this->put("{$this->url}/{$this->a->id}/place", ['place' => 104])->assertSessionHasNoErrors();
    expect(($this->order)(null, '?page=2')[104])->toBe('Login');
});

it('leaves out tasks of a project one may not open, and tells how many only when the company says so', function (bool $whole, int $hidden) {
    $lena = pdUser('Lena', ['product.view', 'product.manage'], [$this->app_]);
    $this->actingAs($this->selma)->put("{$this->url}/{$this->b->id}/place", ['place' => 2]);
    app(Settings::class)->save('product', ['whole_figures' => $whole], $this->selma, only: true);
    app()->forgetScopedInstances();

    $this->actingAs($lena)->get($this->url)->assertDontSee('Interface')->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 2)->where('all', 2)->where('hidden', $hidden)->has('projects', 1));
    $this->put("{$this->url}/{$this->b->id}/place", ['place' => 1])->assertNotFound();
    $this->put("{$this->url}/{$this->b->id}/refinement", ['refinement' => 'ready'])->assertNotFound();
    // What she does not see keeps its place among the others.
    $this->put("{$this->url}/{$this->c->id}/place", ['place' => 1])->assertSessionHasNoErrors();
    expect(($this->order)())->toBe([1 => 'Search', 2 => 'Login', 3 => 'Interface']);
})->with([[true, 1], [false, 0]]);

it('lets who may only see filter and not move', function () {
    Sanctum::actingAs($this->emir, ['product:read', 'product:write']);
    $this->getJson("/api/v1{$this->url}?project={$this->app_->id}")->assertOk()->assertJsonPath('total', 2);
    $this->putJson("/api/v1{$this->url}/{$this->a->id}/place", ['place' => 2])->assertForbidden();
    $this->putJson("/api/v1{$this->url}/{$this->a->id}/refinement", ['refinement' => 'ready'])->assertForbidden();
});

it('leaves out tasks of a project whose name one may know but whose tasks one may not see', function () {
    // She may open every project, and sees tasks only where she is a member.
    $lena = pdUser('Lena', ['product.view', 'product.manage', 'projects.view'], [$this->app_]);
    $this->actingAs($lena)->get($this->url)->assertOk()->assertDontSee('Interface')->assertInertia(fn (AssertableInertia $p) => $p->has('rows', 2)->where('all', 2)->where('total', 2)->where('hidden', 0));
    $this->put("{$this->url}/{$this->b->id}/refinement", ['refinement' => 'discussion'])->assertNotFound();
    $this->put("{$this->url}/{$this->b->id}/place", ['place' => 1])->assertNotFound();
    // The last place she sees is the second one, not the one behind a task she does not see.
    $this->put("{$this->url}/{$this->a->id}/place", ['place' => 2])->assertSessionHasNoErrors();
    expect(($this->order)($lena))->toBe([1 => 'Search', 2 => 'Login']);
    // Nor is she told how many of them the plan counts on.
    pdRelease('1.4', ['state' => 'planned']);
    $this->b->update(['release_id' => Release::query()->sole()->id]);
    $why = $this->put("/products/{$this->product->id}/projects", ['projects' => [$this->app_->id]])->assertSessionHasErrors('projects');
    expect(session('errors')->first('projects'))->toContain('Backend')->not->toMatch('/\d/');
});

it('has nothing yet, and offers to make a task only to who may', function (array $rights, bool $may) {
    $empty = pdProduct('Shop', 'SHO', []);
    $lena = pdUser('Lena', ['product.view', ...$rights]);
    $this->actingAs($lena)->get("/products/{$empty->id}/backlog")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('all', 0)->where('rows', [])->where('may.create', $may));
})->with([[[], false], [['work.view', 'work.create'], true]]);
