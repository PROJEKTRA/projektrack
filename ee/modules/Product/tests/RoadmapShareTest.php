<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\RoadmapShare;

require_once __DIR__.'/world.php';

/*
 * S-1937: a roadmap for somebody outside shows the least.
 */

beforeEach(function () {
    pdWorld();
    app(TenantContext::class)->current()->update(['name' => 'Primjer d.o.o.', 'default_locale' => 'en']);
    $this->product = pdProduct();
    foreach (['Offline mode', 'Faster search', 'Barcode', 'Export'] as $title) {
        pdInitiative($this->product, $title, ['starts_on' => '2027-05-03', 'ends_on' => '2027-06-14'])->forceFill(['outside' => true])->save();
    }
    pdInitiative($this->product, 'Secret plan');
    pdInitiative($this->product, 'Another secret');
    $this->base = '/api/v1/products/roadmap/shares';
    $this->share = function (array $choice = []): string {
        Sanctum::actingAs($this->selma, ['product:read', 'product:write', 'product:share']);
        $url = $this->postJson($this->base, $choice)->assertCreated()->json('url');
        auth()->forgetGuards();

        return $url;
    };
    // The whole answer, not only what the page draws.
    // What the page is made of, without tokens and names of files, which may hold any digits.
    $this->columns = fn (string $url): string => json_encode($this->get($url)->assertOk()->inertiaProps('columns'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $this->open = fn (string $url): string => html_entity_decode((string) $this->get($url)->assertOk()->assertHeader('X-Robots-Tag')->getContent());
});

it('shows titles in now, next and later, and nothing else at first', function () {
    $url = ($this->share)(['recipient' => 'weber@muster.example']);
    expect(($this->columns)($url))->not->toContain('2027')->not->toContain('when')->not->toContain('state')->not->toContain('goal')->not->toContain('product');
    $text = ($this->open)($url);
    expect($text)->toContain('Offline mode')->toContain('Faster search')->toContain('Barcode')->toContain('Export')->toContain('Primjer d.o.o.')
        ->not->toContain('secret')->not->toContain('Secret')->not->toContain('2027-0')->not->toContain('Selma')->not->toContain('Order App')->not->toContain('Planned')->not->toContain('percent')->not->toContain('weber@');
});

it('says the quarter without the day anywhere in the page', function () {
    $url = ($this->share)(['dates' => 'quarter']);
    expect(($this->columns)($url))->toContain('second quarter 2027')->not->toContain('14')->not->toContain('03')->not->toContain('06');
    expect(($this->open)($url))->not->toContain('2027-06')->not->toContain('06/14')->not->toContain('14/06')->not->toContain('14.06')->not->toContain('June');
});

it('shows days, state, product and goal when they are chosen', function () {
    $this->actingAs($this->selma)->post("/products/{$this->product->id}/goals", ['title' => 'Fewer calls'])->assertSessionHasNoErrors();
    Initiative::query()->where('title', 'Export')->sole()->forceFill(['goal_id' => Goal::query()->sole()->id])->save();
    $url = ($this->share)(['dates' => 'day', 'states' => true, 'products' => true, 'goals' => true]);
    expect(($this->columns)($url))->toContain('Order App')->toContain('Planned')->toContain('14')->toContain('Fewer calls');
    expect(($this->open)($url))->not->toContain('Selma');
});

it('follows the marks and the plan at the next visit', function () {
    $url = ($this->share)();
    $marked = Initiative::query()->where('title', 'Export')->sole();
    Sanctum::actingAs($this->selma, ['product:share']);
    $this->putJson("/api/v1/products/{$this->product->id}/initiatives/{$marked->id}/outside", ['outside' => false])->assertOk();
    auth()->forgetGuards();
    expect(($this->open)($url))->not->toContain('Export')->toContain('Barcode');
});

it('ends with its time, by withdrawal and with the account, and names nothing then', function (string $how) {
    $url = ($this->share)();
    match ($how) {
        'time' => $this->travel(31)->days(),
        'withdrawn' => (function () {
            Sanctum::actingAs($this->selma, ['product:read', 'product:share']);
            $this->deleteJson("{$this->base}/".RoadmapShare::query()->sole()->id)->assertOk();
            $this->getJson($this->base)->assertJsonPath('links.0.ended', true);
            auth()->forgetGuards();
        })(),
        'account' => $this->selma->forceFill(['deactivated_at' => now()])->save(),
    };
    $gone = $this->get($url);
    $never = $this->get('/s/shl_'.str_repeat('a', 43));
    expect($gone->status())->toBe($never->status())->and((string) $gone->getContent())->not->toContain('Primjer')->not->toContain('Offline')->not->toContain('oadmap');
})->with(['time', 'withdrawn', 'account']);

it('makes no link to an address that is not allowed', function () {
    app(Settings::class)->save('core', [...app(Settings::class)->values('core'), 'external_share_domains' => 'muster.example'], $this->selma);
    Sanctum::actingAs($this->selma, ['product:share']);
    $this->postJson($this->base, ['recipient' => 'somebody@demo.example'])->assertUnprocessable()->assertJsonValidationErrors('recipient');
    $this->postJson($this->base, [])->assertUnprocessable()->assertJsonValidationErrors('recipient');
    expect(RoadmapShare::query()->count())->toBe(0);
    $this->postJson($this->base, ['recipient' => 'weber@muster.example'])->assertCreated();
});

it('is for people with the right, and for apps with the scope', function () {
    $mirza = pdUser('Mirza', ['product.view', 'product.manage']);
    $entry = Initiative::query()->where('title', 'Secret plan')->sole();
    $this->actingAs($mirza)->get('/products/roadmap')->assertInertia(fn (AssertableInertia $p) => $p->where('may.share', false));
    $this->actingAs($mirza)->get('/products/roadmap/shares')->assertForbidden();
    $this->actingAs($mirza)->post('/products/roadmap/shares')->assertForbidden();
    // What is marked is outside at once, so the mark needs the right too.
    $this->actingAs($mirza)->put("/products/{$this->product->id}/initiatives/{$entry->id}/outside", ['outside' => true])->assertForbidden();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->postJson($this->base)->assertForbidden();
    $this->putJson("/api/v1/products/{$this->product->id}/initiatives/{$entry->id}/outside", ['outside' => true])->assertForbidden();
    expect(RoadmapShare::query()->count())->toBe(0)->and($entry->refresh()->outside)->toBeFalse();
    ($this->share)();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->deleteJson("{$this->base}/".RoadmapShare::query()->sole()->id)->assertForbidden();
});

it('shows nothing of it to another company, which can neither mark nor withdraw', function () {
    $url = ($this->share)();
    $share = RoadmapShare::query()->sole()->id;
    $entry = Initiative::query()->where('title', 'Secret plan')->sole();
    $other = Tenant::factory()->withDomain('other.test')->create();
    $stranger = app(TenantContext::class)->run($other, function (): User {
        foreach (['projects', 'work', 'product'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        app()->forgetScopedInstances();

        return pdUser('Stranger', ['product.view', 'product.manage', 'product.roadmaps.share']);
    });
    app()->forgetScopedInstances();
    $this->actingAs($stranger)->get('http://other.test/products/roadmap/shares')->assertInertia(fn (AssertableInertia $p) => $p->has('links', 0)->has('entries', 0));
    $this->delete("http://other.test/products/roadmap/shares/{$share}")->assertNotFound();
    $this->put("http://other.test/products/{$this->product->id}/initiatives/{$entry->id}/outside", ['outside' => true])->assertNotFound();
    auth()->forgetGuards();
    app()->forgetScopedInstances();
    $this->get($url)->assertOk();
    expect(DB::table('product_initiatives')->where('id', $entry->id)->value('outside'))->toBeFalsy();
});

it('makes no link when nothing is marked', function () {
    Initiative::query()->update(['outside' => false]);
    Sanctum::actingAs($this->selma, ['product:share']);
    $this->postJson($this->base)->assertUnprocessable()->assertJsonValidationErrors(['marked' => 'No entry is marked for outside.']);
    expect(RoadmapShare::query()->count())->toBe(0);
});

it('previews the page of the customer word for word, and lists links with their last visit', function () {
    $url = ($this->share)(['dates' => 'quarter', 'states' => true]);
    Sanctum::actingAs($this->selma, ['product:read']);
    $preview = $this->postJson("{$this->base}/preview", ['dates' => 'quarter', 'states' => true])->assertOk()->json();
    $this->getJson($this->base)->assertJsonPath('links.0.visited', null)->assertJsonCount(6, 'entries');
    auth()->forgetGuards();
    $this->get($url)->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Shared', false)->where('columns', $preview['columns'])->where('title', $preview['title']));
    Sanctum::actingAs($this->selma, ['product:read']);
    expect($this->getJson($this->base)->json('links.0.visited'))->not->toBeNull();
});
