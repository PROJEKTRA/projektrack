<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Automation\Happened;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Release;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-2067: a release is out.
 */

beforeEach(function () {
    pdWorld('2027-05-04 09:00:00');
    $this->product = pdProduct();
    $this->release = pdRelease('1.4', ['planned_on' => '2027-04-30', 'state' => 'in_progress']);
    $this->next = pdRelease('1.5', ['planned_on' => '2027-07-30']);
    $this->tasks = array_map(fn (int $n): Issue => pdTask($n < 5 ? $this->app_ : $this->backend, "Task {$n}", ['points' => '1', 'release_id' => $this->release->id]), range(0, 5));
    foreach (array_slice($this->tasks, 0, 4) as $task) {
        pdDone($task);
    }
    $this->url = "/products/{$this->product->id}/releases/{$this->release->id}/released";
    $this->row = fn (Release $r, $user = null): array => app(ReleasePlan::class)->read($this->product, [$r->refresh()], $user ?? $this->selma)[0];
    $this->in = fn (Release $r): int => Issue::query()->where('release_id', $r->id)->count();
});

it('keeps what was done of what was planned and moves the rest', function () {
    Event::fake([Happened::class]);
    $this->actingAs($this->selma)->put($this->url, ['released_on' => '2027-05-04', 'to' => $this->next->id])->assertSessionHasNoErrors();
    expect(($this->in)($this->release))->toBe(4)->and(($this->in)($this->next))->toBe(2)
        ->and(($this->row)($this->release))->toMatchArray(['state' => 'released', 'planned_on' => '2027-04-30', 'released_on' => '2027-05-04', 'days_late' => 4])
        ->and(($this->row)($this->release)['progress'])->toMatchArray(['count' => 6, 'done_count' => 4, 'all' => '6', 'done' => '4']);
    Event::assertDispatched(Happened::class, fn (Happened $h): bool => $h->trigger === 'product.released' && $h->values['release.name'] === 'Order App 1.4');
    // What happens to the tasks later does not change it.
    app(Issues::class)->change($this->tasks[0]->id, ['points' => '99'], null, null, $this->selma);
    expect(($this->row)($this->release)['progress']['all'])->toBe('6');
    // Nothing more can be put in, and it cannot be released twice.
    $this->put($this->url, ['released_on' => '2027-05-04', 'to' => null])->assertSessionHasErrors('release');
});

it('refuses a day in the future', function () {
    $this->actingAs($this->selma)->put($this->url, ['released_on' => '2027-05-05', 'to' => null])->assertSessionHasErrors(['released_on' => 'The day of a release is today or earlier.']);
    expect($this->release->refresh()->state)->toBe('in_progress');
});

it('is taken back on the same day, with the tasks that were moved', function (bool $tasks, int $in) {
    $this->actingAs($this->selma)->put($this->url, ['released_on' => '2027-05-03', 'to' => $this->next->id])->assertSessionHasNoErrors();
    // One of them went on meanwhile: it stays where it is.
    app(Issues::class)->change($this->tasks[4]->id, ['release_id' => null], null, null, $this->selma);
    $this->delete($this->url, ['tasks' => $tasks])->assertSessionHasNoErrors();
    expect(($this->row)($this->release))->toMatchArray(['state' => 'in_progress', 'released_on' => null])->and(($this->in)($this->release))->toBe($in);
})->with([[true, 5], [false, 4]]);

it('stays out from the next day on', function () {
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2027-05-04', null, $this->selma);
    $this->travelTo('2027-05-05 09:00:00');
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->deleteJson('/api/v1'.$this->url, ['tasks' => true])->assertUnprocessable()->assertJsonValidationErrors(['release' => 'A release can be taken back only on the day it was closed.']);
});

it('lets only who manages products say it', function () {
    $this->actingAs($this->emir)->put($this->url, ['released_on' => '2027-05-04', 'to' => null])->assertForbidden();
    Sanctum::actingAs($this->emir, ['product:read', 'product:write']);
    $this->putJson('/api/v1'.$this->url, ['released_on' => '2027-05-04', 'to' => null])->assertForbidden();
});

it('counts for a reader only the projects he may open, also afterwards', function () {
    $lena = pdUser('Lena', ['product.view'], [$this->app_]);
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2027-05-04', null, $this->selma);
    expect(($this->row)($this->release, $lena)['progress'])->toMatchArray(['count' => 5, 'done_count' => 4]);
});
