<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Contact;
use Modules\Product\Domain\Idea;
use Modules\Product\Domain\IdeaRequest;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\IdeaVote;

require_once __DIR__.'/world.php';

/*
 * S-1941: ideas of a product and votes for them.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->url = "/api/v1/products/{$this->product->id}/ideas";
    $this->as = fn (User $user) => Sanctum::actingAs($user, ['product:read', 'product:write', 'crm:read']);
    $this->lena = pdUser('Lena', ['product.view', 'product.ideas.submit', 'crm.view']);
    $this->weber = Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Eva', 'last_name' => 'Weber', 'email_normalized' => 'weber@muster.example']);
});

it('counts the vote of who suggested an idea, and each person once', function () {
    ($this->as)($this->emir);
    $id = $this->postJson($this->url, ['title' => 'Scan the barcode of an order'])->assertCreated()->json('id');
    ($this->as)($this->lena);
    $this->postJson("{$this->url}/{$id}/vote")->assertOk();
    $this->postJson("{$this->url}/{$id}/vote")->assertOk();
    $this->getJson("{$this->url}/{$id}")->assertOk()->assertJsonPath('idea.votes', 2)->assertJsonPath('idea.state', 'new')->assertJsonPath('idea.voted', true)->assertJsonPath('idea.author', 'Emir');
    $this->deleteJson("{$this->url}/{$id}/vote")->assertOk();
    $this->getJson($this->url)->assertJsonPath('ideas.0.votes', 1)->assertJsonPath('ideas.0.voted', false);
});

it('refuses a second vote in the database too, for two windows at once', function () {
    $idea = app(Ideas::class)->suggest($this->product, 'Scan', null, null, null, $this->emir);
    expect(fn () => IdeaVote::query()->create(['idea_id' => $idea->id, 'user_id' => $this->emir->id]))->toThrow(UniqueConstraintViolationException::class);
});

it('shows an idea that sounds like the new one', function () {
    app(Ideas::class)->suggest($this->product, 'Scan the barcode of an order', null, null, null, $this->selma);
    app(Ideas::class)->suggest($this->product, 'Dark mode', null, null, null, $this->selma);
    ($this->as)($this->emir);
    $this->getJson("{$this->url}/similar?title=Scan+barcode")->assertOk()->assertJsonCount(1, 'ideas')->assertJsonPath('ideas.0.title', 'Scan the barcode of an order');
    $this->getJson("{$this->url}/similar?title=an")->assertJsonCount(0, 'ideas');
});

it('names the customer who asked and sends them nothing', function () {
    Mail::fake();
    Notification::fake();
    ($this->as)($this->lena);
    $id = $this->postJson($this->url, ['title' => 'Export', 'company_id' => $this->company->id, 'contact_id' => $this->weber->id])->assertCreated()->json('id');
    // The same customer once more, without and with the same name.
    $this->postJson("{$this->url}/{$id}/customers", ['company_id' => $this->company->id])->assertCreated();
    $this->postJson("{$this->url}/{$id}/customers", ['company_id' => $this->company->id, 'contact_id' => $this->weber->id])->assertCreated();
    $this->getJson("{$this->url}/{$id}")->assertJsonPath('idea.customers', 1)->assertJsonCount(1, 'asked')->assertJsonPath('asked.0.company', 'Muster GmbH')->assertJsonPath('asked.0.contact', 'Eva Weber');
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
});

it('gives who may not see customers the number and no name', function () {
    $idea = app(Ideas::class)->suggest($this->product, 'Export', null, $this->company->id, $this->weber->id, $this->lena);
    ($this->as)($this->emir);
    $answer = $this->getJson("{$this->url}/{$idea->id}")->assertOk()->assertJsonPath('idea.customers', 1)->assertJsonCount(0, 'asked')->getContent();
    expect($answer)->not->toContain('Muster')->not->toContain('Weber');
    $this->actingAs($this->emir)->get("/products/{$this->product->id}/ideas/{$idea->id}")->assertOk()->assertDontSee('Muster')->assertDontSee('Weber');
    ($this->as)($this->emir);
    $this->getJson("{$this->url}/contacts?company_id={$this->company->id}")->assertForbidden();
    $this->postJson("{$this->url}/{$idea->id}/customers", ['company_id' => $this->company->id])->assertForbidden();
    $this->deleteJson("{$this->url}/{$idea->id}/customers/".IdeaRequest::query()->sole()->id)->assertForbidden();
});

it('lets only who decides change the state', function () {
    $idea = app(Ideas::class)->suggest($this->product, 'Export', null, null, null, $this->emir);
    ($this->as)($this->emir);
    $this->putJson("{$this->url}/{$idea->id}/state", ['state' => 'planned'])->assertForbidden();
    $this->deleteJson("{$this->url}/{$idea->id}")->assertForbidden();
    expect($idea->refresh()->state)->toBe('new');
    ($this->as)($this->selma);
    $this->putJson("{$this->url}/{$idea->id}/state", ['state' => 'considered'])->assertOk();
    // Decided about: the author changes it no more, and neither does anybody else without the right.
    foreach ([$this->emir, $this->lena] as $user) {
        ($this->as)($user);
        $this->putJson("{$this->url}/{$idea->id}", ['title' => 'Other'])->assertForbidden();
    }
    expect($idea->refresh()->only('state', 'title'))->toBe(['state' => 'considered', 'title' => 'Export']);
});

it('offers the form where nothing is suggested yet, and only to who may', function () {
    $this->actingAs($this->emir)->get("/products/{$this->product->id}/ideas")->assertInertia(fn (AssertableInertia $p) => $p->component('Product::Ideas', false)->has('ideas', 0)->where('may.submit', true)->has('customers', 0));
    $reader = pdUser('Tarik', ['product.view']);
    $this->actingAs($reader)->get("/products/{$this->product->id}/ideas")->assertInertia(fn (AssertableInertia $p) => $p->where('may.submit', false));
    ($this->as)($reader);
    $this->postJson($this->url, ['title' => 'x'])->assertForbidden();
    $this->actingAs($this->amra)->get("/products/{$this->product->id}/ideas")->assertForbidden();
});

it('keeps ideas of another product and another company apart', function () {
    $idea = app(Ideas::class)->suggest($this->product, 'Export', null, null, null, $this->emir);
    $other = pdProduct('Shop', 'SHO', [$this->website]);
    ($this->as)($this->selma);
    $this->getJson("/api/v1/products/{$other->id}/ideas/{$idea->id}")->assertNotFound();
    $this->postJson("/api/v1/products/{$other->id}/ideas/{$idea->id}/vote")->assertNotFound();
    // A contact of one customer cannot be named for another.
    ($this->as)($this->lena);
    $this->postJson("{$this->url}/{$idea->id}/customers", ['company_id' => (string) Str::ulid()])->assertUnprocessable()->assertJsonValidationErrors('company_id');
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(Idea::query()->count())->toBe(0));
});

it('finds by text and state, the most wanted first', function () {
    $ideas = app(Ideas::class);
    $first = $ideas->suggest($this->product, 'Export 100% of orders', null, null, null, $this->emir);
    $second = $ideas->suggest($this->product, 'Dark mode', null, null, null, $this->emir);
    $ideas->vote($first, $this->lena);
    ($this->as)($this->emir);
    expect(array_column($this->getJson($this->url)->json('ideas'), 'id'))->toBe([$first->id, $second->id])
        ->and(array_column($this->getJson("{$this->url}?sort=new")->json('ideas'), 'id'))->toBe([$second->id, $first->id]);
    $this->getJson("{$this->url}?q=100%25")->assertJsonCount(1, 'ideas');
    $this->getJson("{$this->url}?state=planned")->assertJsonCount(0, 'ideas');
});

it('keeps files with the idea and lets them go with it', function () {
    Storage::fake('local');
    ($this->as)($this->emir);
    $id = $this->postJson($this->url, ['title' => 'Scan'])->json('id');
    $file = $this->post("{$this->url}/{$id}/files", ['file' => UploadedFile::fake()->createWithContent('sketch.txt', 'A sketch')], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $this->get("{$this->url}/{$id}/files/{$file}")->assertOk()->assertHeader('X-Robots-Tag');
    ($this->as)($this->lena);
    $this->deleteJson("{$this->url}/{$id}/files/{$file}")->assertForbidden();
    ($this->as)($this->selma);
    $this->deleteJson("{$this->url}/{$id}")->assertOk();
    expect(StoredFile::query()->count())->toBe(0)->and(IdeaVote::query()->count())->toBe(0);
});

it('has ideas and votes in the data of a person, and forgets a contact but not the customer', function () {
    $idea = app(Ideas::class)->suggest($this->product, 'Export', 'As a table', $this->company->id, $this->weber->id, $this->lena);
    $mine = collect(app()->tagged(PersonalRecords::TAG))->first(fn (PersonalRecords $r): bool => $r->area() === 'product')->export($this->lena);
    expect($mine['ideas'][0])->toMatchArray(['title' => 'Export', 'text' => 'As a table'])->and($mine['votes'])->toBe([['idea' => 'Export']]);
    $contact = collect(app()->tagged(ContactRecords::TAG))->first(fn (ContactRecords $r): bool => $r->area() === 'product');
    expect($contact->export('weber@muster.example'))->toBe(['asked_for' => [['title' => 'Export', 'state' => 'new']], 'answers' => []]);
    $contact->forget('weber@muster.example');
    expect(IdeaRequest::query()->sole()->only('company_id', 'contact_id'))->toBe(['company_id' => $this->company->id, 'contact_id' => null])
        ->and(app(Ideas::class)->read([$idea], $this->lena)[0]['customers'])->toBe(1);
});
