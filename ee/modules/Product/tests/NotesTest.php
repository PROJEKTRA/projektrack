<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Ai\Answer;
use App\Ai\Gateway;
use App\Models\AuditEntry;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\ReleaseNote;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/world.php';

/*
 * S-2065: notes of a release from its finished tasks.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->release = pdRelease();
    $this->url = "/products/{$this->product->id}/releases/{$this->release->id}/notes";
    $this->task = function (string $title, string $type = 'task', bool $done = true, array $labels = [], $project = null) {
        $task = pdTask($project ?? $this->app_, $title, ['release_id' => $this->release->id], $type);
        app(Issues::class)->change($task->id, [], $labels, null, $this->selma);
        $task->refresh();
        if ($done) {
            pdDone($task);
        }

        return $task;
    };
    $this->page = fn (): array => $this->getJson('/api/v1'.$this->url)->assertOk()->json();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write', 'ai:write']);
});

it('makes a draft from finished tasks, without keys, without those for inside', function () {
    ($this->task)('Orders without a network', 'story');
    ($this->task)('Search is faster');
    ($this->task)('The total was wrong', 'bug');
    ($this->task)('New build server', labels: ['Internal']);
    ($this->task)('Dark mode', 'story', done: false);
    $offer = ($this->page)()['offer'];
    expect($offer['count'])->toBe(3)->and($offer['texts']['en'])->toBe("New\n- Orders without a network\n\nBetter\n- Search is faster\n\nRepaired\n- The total was wrong")
        ->and($offer['texts']['bs'])->toContain('- Search is faster')->not->toContain('Better');
});

it('leaves the text of the writer and offers only what is new', function () {
    ($this->task)('Search is faster');
    $offer = ($this->page)()['offer'];
    $this->putJson('/api/v1'.$this->url, ['texts' => ['en' => 'You find an order at once.'], 'tasks' => $offer['tasks'], 'saved_at' => null])->assertOk();
    ($this->task)('The total was wrong', 'bug');
    $page = ($this->page)();
    expect($page['draft']['texts'])->toBe(['en' => 'You find an order at once.'])->and($page['offer']['texts']['en'])->toBe("Repaired\n- The total was wrong");
});

it('names the language that is missing and publishes the others when asked to', function () {
    app(TenantContext::class)->current()->update(['default_locale' => 'bs']);
    $this->postJson("/api/v1{$this->url}/published")->assertUnprocessable()->assertJsonValidationErrors(['texts' => 'Write the notes first.']);
    $this->putJson('/api/v1'.$this->url, ['texts' => ['bs' => 'Pretraga je brža.'], 'saved_at' => null])->assertOk();
    $answer = $this->postJson("/api/v1{$this->url}/published")->assertUnprocessable()->json('errors.partly.0');
    expect($answer)->toContain('en')->and(ReleaseNote::query()->sole()->version)->toBeNull();
    $this->postJson("/api/v1{$this->url}/published", ['partly' => true])->assertCreated()->assertJsonPath('version', 1);
});

it('keeps version 1 when a word is corrected', function () {
    foreach (['You find an ordr at once.', 'You find an order at once.'] as $n => $text) {
        $this->putJson('/api/v1'.$this->url, ['texts' => ['en' => $text], 'saved_at' => null])->assertOk();
        $this->postJson("/api/v1{$this->url}/published", ['partly' => true])->assertJsonPath('version', $n + 1);
    }
    expect(array_column(($this->page)()['versions'], 'texts', 'version'))->toEqual([2 => ['en' => 'You find an order at once.'], 1 => ['en' => 'You find an ordr at once.']])
        ->and(AuditEntry::query()->where('action', 'product.notes_published')->count())->toBe(2);
    expect(fn () => ReleaseNote::query()->where('version', 1)->firstOrFail()->update(['texts' => ['en' => 'x']]))->toThrow(LogicException::class);
});

it('does not take a release back whose notes are published', function () {
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2027-01-04', null, $this->selma);
    $this->putJson('/api/v1'.$this->url, ['texts' => ['en' => 'Faster.'], 'saved_at' => null])->assertOk();
    $this->postJson("/api/v1{$this->url}/published", ['partly' => true])->assertCreated();
    $this->deleteJson("/api/v1/products/{$this->product->id}/releases/{$this->release->id}/released")->assertUnprocessable()->assertJsonValidationErrors(['release' => 'The notes of this release are published, so it stays out.']);
});

it('shows a reader what is published and nothing else', function () {
    ($this->task)('Search is faster');
    $this->putJson('/api/v1'.$this->url, ['texts' => ['en' => 'Secret draft'], 'saved_at' => null])->assertOk();
    $this->actingAs($this->emir)->get($this->url)->assertDontSee('Secret draft')->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Notes', false)->where('draft', null)->where('offer', null)->has('versions', 0)->where('may.ai', false));
    Sanctum::actingAs($this->emir, ['product:read', 'product:write']);
    $this->postJson("/api/v1{$this->url}/published", ['partly' => true])->assertForbidden();
    $this->putJson('/api/v1'.$this->url, ['texts' => ['en' => 'x']])->assertForbidden();
});

it('offers no title of a project the writer may not open', function () {
    ($this->task)('Secret plan', project: $this->backend);
    ($this->task)('Search is faster');
    $lena = pdUser('Lena', ['product.view', 'product.manage'], [$this->app_]);
    Sanctum::actingAs($lena, ['product:read', 'product:write']);
    expect(($this->page)()['offer'])->toMatchArray(['count' => 1])->and(($this->page)()['offer']['texts']['en'])->not->toContain('Secret');
});

it('makes sentences only where AI is switched on, and keeps none of them', function () {
    $ask = ['text' => "Better\n- Search is faster", 'language' => 'en'];
    $this->postJson("/api/v1{$this->url}/proposal", $ask)->assertNotFound();
    $gateway = Mockery::mock(Gateway::class);
    $gateway->shouldReceive('available')->andReturn(true);
    $gateway->shouldReceive('ask')->once()->withArgs(fn ($user, $use, $data): bool => $use === 'product.notes' && $data === ['texts' => $ask['text']])->andReturn(new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', 'You find an order at once.'));
    $this->app->instance(Gateway::class, $gateway);
    $this->postJson("/api/v1{$this->url}/proposal", $ask)->assertOk()->assertExactJson(['text' => 'You find an order at once.']);
    expect(ReleaseNote::query()->count())->toBe(0);
});

it('gives an app a proposal only with the scope for AI', function () {
    $gateway = Mockery::mock(Gateway::class);
    $gateway->shouldReceive('available')->andReturn(true);
    $gateway->shouldReceive('ask')->once()->andReturn(new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', 'You find an order at once.'));
    $this->app->instance(Gateway::class, $gateway);
    $ask = ['text' => 'Search is faster', 'language' => 'en'];
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->postJson("/api/v1{$this->url}/proposal", $ask)->assertForbidden();
    Sanctum::actingAs($this->selma, ['product:write', 'ai:write']);
    $this->postJson("/api/v1{$this->url}/proposal", $ask)->assertOk();
});

it('does not overwrite the draft of somebody else', function () {
    ($this->task)('Search is faster');
    $save = fn (string $text, ?string $seen) => $this->putJson("/api/v1{$this->url}", ['texts' => ['en' => $text], 'saved_at' => $seen]);
    $save('First', null)->assertOk();
    $seen = ($this->page)()['draft']['saved_at'];
    $this->travel(1)->minutes();
    $save('Of Emir', $seen)->assertOk();
    $this->travel(1)->minutes();
    $save('Of Selma', $seen)->assertUnprocessable()->assertJsonValidationErrors('texts');
    $save('Of Selma', null)->assertUnprocessable();
    expect(($this->page)()['draft']['texts']['en'])->toBe('Of Emir');
    $save('Of both', ($this->page)()['draft']['saved_at'])->assertOk();
});
