<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\SharedLinks\ExternalSharing;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Goals;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Products;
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

it('is among the links outside the policy when the policy changes later, and ends with the others', function () {
    $url = ($this->share)(['recipient' => 'weber@muster.example']);
    app(Settings::class)->save('core', [...app(Settings::class)->values('core'), 'external_share_domains' => 'demo.example'], $this->selma);
    $found = app(ExternalSharing::class)->report();
    expect($found['total'])->toBe(1)->and($found['links'][0])->toMatchArray(['type' => 'product_roadmap', 'recipient' => 'weber@muster.example']);
    expect(app(ExternalSharing::class)->revoke($this->selma))->toBe(1);
    $this->get($url)->assertNotFound();
});

it('can be withdrawn and unmarked without a license, but not made or marked', function () {
    $url = ($this->share)();
    $marked = Initiative::query()->where('title', 'Export')->sole();
    $hidden = Initiative::query()->where('title', 'Secret plan')->sole();
    pdEndLicense();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write', 'product:share']);
    $at = fn (Initiative $i): string => "/api/v1/products/{$this->product->id}/initiatives/{$i->id}/outside";
    $this->postJson($this->base)->assertForbidden();
    $this->putJson($at($hidden), ['outside' => true])->assertForbidden();
    $this->putJson($at($marked), ['outside' => false])->assertOk();
    expect($hidden->refresh()->outside)->toBeFalse()->and($marked->refresh()->outside)->toBeFalse();
    // What is out stays readable until somebody ends it, and that must work.
    auth()->forgetGuards();
    $this->get($url)->assertOk();
    $this->actingAs($this->selma)->delete('/products/roadmap/shares/'.RoadmapShare::query()->sole()->id)->assertRedirect();
    auth()->forgetGuards();
    $this->get($url)->assertNotFound();
});

it('shows nothing of a product that was closed, makes no new link to it, and lets its entries be unmarked', function () {
    $url = ($this->share)(['product_id' => $this->product->id]);
    $marked = Initiative::query()->where('title', 'Export')->sole();
    app(Products::class)->close($this->product, true, $this->selma);
    expect(($this->open)($url))->not->toContain('Export')->not->toContain('Barcode');
    Sanctum::actingAs($this->selma, ['product:read', 'product:share']);
    $this->postJson($this->base, ['product_id' => $this->product->id])->assertUnprocessable();
    $at = "/api/v1/products/{$this->product->id}/initiatives/{$marked->id}/outside";
    $this->putJson($at, ['outside' => true])->assertUnprocessable();
    $this->putJson($at, ['outside' => false])->assertOk();
    expect($marked->refresh()->outside)->toBeFalse()->and(RoadmapShare::query()->count())->toBe(1);
});

it('has in the audit log who put an entry outside and who took it back', function () {
    $entry = Initiative::query()->where('title', 'Secret plan')->sole();
    Sanctum::actingAs($this->selma, ['product:share']);
    foreach ([true, true, false] as $outside) {
        $this->putJson("/api/v1/products/{$this->product->id}/initiatives/{$entry->id}/outside", ['outside' => $outside])->assertOk();
    }
    $log = AuditEntry::query()->where('action', 'product.outside_changed')->oldest('id')->get();
    // Marked twice is marked once.
    expect($log->map(fn (AuditEntry $e): array => array_intersect_key($e->contextData(), ['title' => 1, 'product' => 1, 'outside' => 1]))->all())->toEqual([['title' => 'Secret plan', 'product' => 'ORD', 'outside' => 'yes'], ['title' => 'Secret plan', 'product' => 'ORD', 'outside' => 'no']])
        ->and($log->pluck('actor_id')->unique()->all())->toBe([$this->selma->id]);
});

it('asks for the password, locks after wrong ones, and is gone while the module is off', function () {
    $url = ($this->share)(['password' => 'roadmap-2027']);
    $closed = $this->get($url)->assertOk();
    expect((string) $closed->getContent())->not->toContain('Export')->not->toContain('Primjer');
    foreach (range(1, SharedLinks::MAX_FAILED_PASSWORDS) as $n) {
        $this->post($url, ['password' => "wrong-{$n}-word"]);
    }
    // The right one does not open a locked link either.
    $this->post($url, ['password' => 'roadmap-2027']);
    expect((string) $this->get($url)->getContent())->not->toContain('Export');

    $open = ($this->share)();
    app(TenantModules::class)->disable('product');
    app()->forgetScopedInstances();
    $this->get($open)->assertNotFound();
});

it('is changed outside only by who may share, person or app', function () {
    $lena = pdUser('Lena', ['product.view', 'product.manage', 'projects.view']);
    $goal = app(Goals::class)->save($this->product, null, ['title' => 'Faster orders', 'reason' => null, 'parent_id' => null, 'responsible_id' => null, 'starts_on' => null, 'ends_on' => null], $this->selma);
    $entry = Initiative::query()->where('title', 'Export')->sole();
    $entry->update(['goal_id' => $goal->id]);
    $free = Initiative::query()->where('title', 'Secret plan')->sole();
    $base = "/api/v1/products/{$this->product->id}";
    $values = fn (Initiative $i, array $more = []): array => [...$i->refresh()->only('title', 'description', 'goal_id', 'responsible_id', 'state', 'horizon'), 'starts_on' => $i->starts_on?->toDateString(), 'ends_on' => $i->ends_on?->toDateString(), ...$more];
    $before = $entry->refresh()->toArray();

    foreach ([[$lena, ['product:read', 'product:write', 'product:share']], [$this->selma, ['product:read', 'product:write']]] as [$user, $scopes]) {
        Sanctum::actingAs($user, $scopes);
        foreach ([['title' => 'Export for Muster'], ['ends_on' => '2027-12-01'], ['state' => 'dropped'], ['horizon' => 'now'], ['goal_id' => null]] as $change) {
            $this->putJson("{$base}/initiatives/{$entry->id}", $values($entry, $change))->assertUnprocessable()->assertJsonValidationErrors('product');
        }
        $this->putJson("{$base}/initiatives/{$entry->id}/place", ['horizon' => 'now'])->assertUnprocessable();
        $this->putJson("{$base}/goals/{$goal->id}", ['title' => 'Better margins'])->assertUnprocessable();
        $this->putJson($base, ['name' => 'Order App for Muster', 'key' => 'ORD'])->assertUnprocessable();
        expect($entry->refresh()->toArray())->toEqual($before)->and($goal->refresh()->title)->toBe('Faster orders');
        // What nobody outside reads is theirs to change, and so is every entry that is not outside.
        $this->putJson("{$base}/initiatives/{$entry->id}", array_diff_key($values($entry, ['description' => "Written by {$user->name}"]), ['horizon' => 1]))->assertOk();
        $this->putJson("{$base}/goals/{$goal->id}", ['title' => 'Faster orders', 'reason' => 'Asked for'])->assertOk();
        $this->putJson("{$base}/initiatives/{$free->id}", $values($free, ['title' => "Plan of {$user->name}"]))->assertOk();
        $before = $entry->refresh()->toArray();
    }
    // Taking away is always possible; bringing back what stands outside is not.
    Sanctum::actingAs($lena, ['product:read', 'product:write']);
    $this->deleteJson("{$base}/initiatives/{$entry->id}")->assertOk();
    $this->deleteJson("{$base}/initiatives/{$entry->id}/deleted")->assertUnprocessable();
    $this->putJson("{$base}/closed", ['closed' => true])->assertOk();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write', 'product:share']);
    $this->putJson("{$base}/closed", ['closed' => false])->assertOk();
    $this->deleteJson("{$base}/initiatives/{$entry->id}/deleted")->assertOk();
    $this->putJson("{$base}/initiatives/{$entry->id}", $values($entry, ['title' => 'Export for all']))->assertOk();
    $this->putJson("{$base}/closed", ['closed' => true])->assertOk();
    Sanctum::actingAs($lena, ['product:read', 'product:write', 'product:share']);
    $this->putJson("{$base}/closed", ['closed' => false])->assertUnprocessable();
});
