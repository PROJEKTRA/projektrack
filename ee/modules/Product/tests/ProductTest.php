<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\ProductProject;
use Modules\Product\Domain\Release;

require_once __DIR__.'/world.php';

/*
 * S-1932: a product over several projects.
 */

beforeEach(fn () => pdWorld());

/** @return array<string, mixed> */
function pdForm(array $more = []): array
{
    return ['name' => 'Order App', 'key' => 'ord', 'description' => 'Orders on the phone', 'responsible_id' => null, 'color' => 'teal', 'projects' => [test()->app_->id, test()->backend->id], ...$more];
}

it('creates a product with its projects and the person who made it as responsible', function () {
    $this->actingAs($this->selma)->post('/products', pdForm())->assertSessionHasNoErrors()->assertRedirect();
    $product = Product::query()->sole();

    $this->get("/products/{$product->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Product', false)
        ->where('product.key', 'ORD')->where('product.responsible.name', 'Selma')->where('product.projects.0.name', 'App')->where('product.projects.1.name', 'Backend')->where('may.manage', true));
    expect(json_decode((string) AuditEntry::query()->where('action', 'product.created')->sole()->context, true))->toEqual(['key' => 'ORD', 'name' => 'Order App']);
});

it('refuses a key that is taken, whatever its case', function () {
    pdProduct();

    $this->actingAs($this->selma)->post('/products', pdForm(['projects' => []]))->assertSessionHasErrors(['key' => 'Another product already uses this key.']);
    expect(Product::query()->count())->toBe(1);
});

it('gives the same answer for a project one may not see and for one that is not there', function () {
    $mirza = pdUser('Mirza', ['product.view', 'product.manage'], [$this->app_]);
    $payroll = pdProject('Payroll');
    Sanctum::actingAs($mirza, ['product:read', 'product:write']);
    $hidden = $this->postJson('/api/v1/products', pdForm(['projects' => [$payroll->id]]))->assertUnprocessable()->json();
    $gone = $this->postJson('/api/v1/products', pdForm(['projects' => [strtolower((string) Str::ulid())]]))->assertUnprocessable()->json();

    expect($hidden)->toBe($gone)->and($hidden['errors'])->toHaveKey('projects')->and(Product::query()->count())->toBe(0);
});

it('leaves projects a person may not open unnamed and in the product', function () {
    $product = pdProduct();
    $mirza = pdUser('Mirza', ['product.view', 'product.manage'], [$this->app_, $this->website]);
    $this->actingAs($mirza)->get("/products/{$product->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('product.projects', 1)->where('product.projects.0.name', 'App')->has('projects', 2))->assertDontSee('Backend');

    $this->put("/products/{$product->id}/projects", ['projects' => [$this->website->id]])->assertSessionHasNoErrors();

    expect($product->projects()->pluck('project_id')->sort()->values()->all())->toBe(collect([$this->backend->id, $this->website->id])->sort()->values()->all());
});

it('takes a project for one product only and names the other', function () {
    pdProduct('Warehouse', 'WH', [$this->backend]);

    $this->actingAs($this->selma)->post('/products', pdForm())->assertSessionHasErrors(['projects' => 'Backend already works for Warehouse. A project works for one product.']);
    expect(Product::query()->count())->toBe(1);
});

it('reads a closed product, changes nothing in it, and opens it again', function () {
    $product = pdProduct();
    $this->actingAs($this->selma)->put("/products/{$product->id}/closed", ['closed' => true])->assertSessionHasNoErrors();

    $this->put("/products/{$product->id}", pdForm(['name' => 'Other']))->assertSessionHasErrors('product');
    $this->put("/products/{$product->id}/projects", ['projects' => []])->assertSessionHasErrors('product');
    $this->get("/products/{$product->id}")->assertOk();
    expect($product->refresh()->name)->toBe('Order App')->and($this->app_->refresh()->status)->toBe('active');

    $this->put("/products/{$product->id}/closed", ['closed' => false])->assertSessionHasNoErrors();
    $this->put("/products/{$product->id}", pdForm(['name' => 'Other']))->assertSessionHasNoErrors();
    expect($product->refresh()->name)->toBe('Other');
});

it('answers 403 without the right of the module, on the page and by API', function () {
    $product = pdProduct();
    $this->actingAs($this->amra)->get('/products')->assertForbidden();
    $this->get("/products/{$product->id}")->assertForbidden();
    // Who only reads changes nothing.
    $this->actingAs($this->emir)->get('/products')->assertInertia(fn (AssertableInertia $p) => $p->where('may.manage', false)->missing('people')->missing('projects'));
    $this->post('/products', pdForm(['key' => 'NEW']))->assertForbidden();
    $this->put("/products/{$product->id}/closed", ['closed' => true])->assertForbidden();

    Sanctum::actingAs($this->amra, ['product:read', 'product:write']);
    $this->getJson('/api/v1/products')->assertForbidden();
    $this->putJson("/api/v1/products/{$product->id}", pdForm())->assertForbidden();
});

it('answers 404 to a person of another company', function () {
    $product = pdProduct();
    $other = Tenant::factory()->withDomain('other.test')->create();
    $stranger = app(TenantContext::class)->run($other, function (): User {
        foreach (['projects', 'work', 'product'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        app()->forgetScopedInstances();

        return pdUser('Stranger', ['product.view', 'product.manage']);
    });
    app()->forgetScopedInstances();

    $this->actingAs($stranger)->get("http://other.test/products/{$product->id}")->assertNotFound();
    $this->put("http://other.test/products/{$product->id}", pdForm())->assertNotFound();
    $this->get('http://other.test/products')->assertInertia(fn (AssertableInertia $p) => $p->has('products', 0));
});

it('says the same by API as on the page, and nothing while the module is off', function () {
    $product = pdProduct();
    Sanctum::actingAs($this->selma, ['product:read']);
    $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('products.0.key', 'ORD')->assertJsonMissingPath('people');
    $this->putJson("/api/v1/products/{$product->id}", pdForm())->assertForbidden();

    app(TenantModules::class)->disable('product');
    app()->forgetScopedInstances();
    $this->getJson("/api/v1/products/{$product->id}")->assertNotFound();
});

it('shows on the page of the product where it stands: open goals, what is in work now, the next releases', function () {
    $this->product = pdProduct();
    $this->actingAs($this->selma)->post("/products/{$this->product->id}/goals", ['title' => 'Fewer calls', 'ends_on' => '2027-06-30'])->assertSessionHasNoErrors();
    pdInitiative($this->product, 'Offline mode', ['horizon' => 'now']);
    pdInitiative($this->product, 'Some day');
    pdInitiative($this->product, 'Finished', ['horizon' => 'now', 'state' => 'done']);
    pdRelease('1.4');

    $this->get("/products/{$this->product->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('goals', 1)->where('goals.0.title', 'Fewer calls')->has('initiatives', 1)->where('initiatives.0.title', 'Offline mode')->has('releases', 1));
});

it('is not there for an account of a customer', function () {
    $product = pdProduct();
    $idea = app(Ideas::class)->suggest($product, 'Export', null, null, null, $this->selma);
    $customer = User::factory()->create(['user_type' => 'portal', 'locale' => 'en']);
    foreach (['', '/goals', '/roadmap', '/ideas', "/ideas/{$idea->id}", '/backlog', '/releases', '/initiatives'] as $page) {
        $at = $page === '/roadmap' ? '/products/roadmap' : "/products/{$product->id}{$page}";
        $answer = $this->actingAs($customer)->get($at);
        expect($answer->status())->toBeIn([302, 403, 404])->and((string) $answer->getContent())->not->toContain('Order App');
        app('auth')->forgetGuards();
        Sanctum::actingAs($customer, ['product:read', 'product:write', 'product:share']);
        $this->getJson("/api/v1{$at}")->assertNotFound();
        app('auth')->forgetGuards();
    }
});

it('names the other product when two people give one project to two products at the same moment', function () {
    $product = pdProduct();
    $other = pdProduct('Shop', 'SHO', []);
    $race = function () use ($product): void {
        // The other person is a moment earlier, after the question whether the project is free.
        ProductProject::creating(function (ProductProject $link) use ($product): void {
            if ($link->product_id !== $product->id && ProductProject::query()->where('project_id', $this->website->id)->doesntExist()) {
                $other = fn () => DB::table('product_projects')->insertOrIgnore(['id' => (string) Str::ulid(), 'tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'project_id' => $this->website->id, 'created_at' => now(), 'updated_at' => now()]);
                $other();
                // One connection plays both: what the other person kept stays when this one is rolled back.
                Event::listen(TransactionRolledBack::class, $other);
            }
        });
    };
    $race();
    $this->actingAs($this->selma)->put("/products/{$other->id}/projects", ['projects' => [$this->website->id]])->assertSessionHasErrors('projects');
    $this->post('/products', ['name' => 'Third', 'key' => 'THI', 'projects' => [$this->website->id]])->assertSessionHasErrors('projects')->assertSessionDoesntHaveErrors('key');
});

it('leaves out nothing of a name when it is told with its version', function (string $name, ?string $version, string $label) {
    expect((new Release(['name' => $name, 'version' => $version]))->label())->toBe($label);
})->with([['Release 11.4', '1.4', 'Release 11.4 1.4'], ['App 1.4', '1.4', 'App 1.4'], ['App 1.4.1', '1.4', 'App 1.4.1 1.4'], ['App (1.4)', '1.4', 'App (1.4)'], ['App', null, 'App']]);
