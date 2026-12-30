<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Contact;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\Initiative;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

require_once __DIR__.'/world.php';

/*
 * S-2073: an idea becomes work.
 */

beforeEach(function () {
    pdWorld();
    $this->product = pdProduct();
    $this->idea = app(Ideas::class)->suggest($this->product, 'Scan the barcode of an order', 'With the camera', null, null, $this->emir);
    app(Ideas::class)->vote($this->idea, $this->selma);
    $this->url = "/api/v1/products/{$this->product->id}/ideas/{$this->idea->id}";
    $this->epic = array_find(app(IssueTypes::class)->all(), fn ($t): bool => $t->standard === 'epic')->id;
    $this->make = ['project_id' => $this->app_->id, 'type_id' => $this->epic, 'title' => 'Scan the barcode of an order', 'description' => 'With the camera'];
    Sanctum::actingAs($this->selma, ['product:read', 'product:write', 'work:read']);
});

it('makes an epic of an idea, once, and both show each other', function () {
    $key = $this->postJson("{$this->url}/work", $this->make)->assertCreated()->assertJsonPath('work.kind', 'task')->json('work.key');
    $this->postJson("{$this->url}/work", $this->make)->assertCreated()->assertJsonPath('work.key', $key);
    $epic = Issue::query()->sole();
    expect($epic->only('title', 'description', 'project_id'))->toBe(['title' => 'Scan the barcode of an order', 'description' => 'With the camera', 'project_id' => $this->app_->id]);
    $this->getJson($this->url)->assertJsonPath('work.key', $key)->assertJsonPath('idea.state', 'new');
    $this->getJson("/api/v1/tasks/{$epic->id}")->assertOk()->assertJsonPath('idea.name', 'Scan the barcode of an order')->assertJsonPath('idea.votes', 2)->assertJsonPath('idea.customers', 0);
});

it('sets the idea to planned only when that is wanted', function () {
    $this->postJson("{$this->url}/work", [...$this->make, 'plan' => true])->assertCreated();
    expect($this->idea->refresh()->state)->toBe('planned');
});

it('makes an initiative', function () {
    $this->postJson("{$this->url}/work", ['title' => 'Scanning', 'description' => null])->assertCreated()->assertJsonPath('work.kind', 'initiative')->assertJsonPath('work.title', 'Scanning');
    expect(Initiative::query()->sole()->title)->toBe('Scanning')->and(Issue::query()->count())->toBe(0);
});

it('links work that is there already', function () {
    $task = pdTask($this->app_, 'Barcode');
    $this->putJson("{$this->url}/work", ['task_id' => $task->id])->assertOk()->assertJsonPath('work.title', 'Barcode');
    expect(Issue::query()->count())->toBe(1);
    $other = pdTask($this->website, 'Not of this product');
    $this->putJson("{$this->url}/work", ['task_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('task_id');
    $this->deleteJson("{$this->url}/work")->assertOk();
    $this->getJson($this->url)->assertJsonPath('work', null);
    expect(Issue::query()->count())->toBe(2);
});

it('makes nothing where the person may not make tasks', function () {
    $lena = pdUser('Lena', ['product.view', 'product.ideas.submit', 'product.ideas.manage'], [$this->app_]);
    Sanctum::actingAs($lena, ['product:read', 'product:write']);
    $this->postJson("{$this->url}/work", [...$this->make, 'project_id' => $this->backend->id])->assertForbidden();
    // An initiative is the plan of the product, and needs the right for that.
    $this->postJson("{$this->url}/work", ['title' => 'Scanning'])->assertForbidden();
    Sanctum::actingAs($this->emir, ['product:read', 'product:write']);
    $this->postJson("{$this->url}/work", $this->make)->assertForbidden();
    expect(Issue::query()->count())->toBe(0)->and(Initiative::query()->count())->toBe(0);
});

it('stays without the link when the epic is deleted, and its history says so', function () {
    $this->postJson("{$this->url}/work", $this->make)->assertCreated();
    app(Issues::class)->delete(Issue::query()->sole()->id, $this->selma);
    $answer = $this->getJson($this->url)->assertOk()->assertJsonPath('work', null)->json('history');
    expect(array_map(fn (array $h): array => [$h['field'], $h['old'], $h['new']], array_slice($answer, 0, 2)))->toBe([['work', 'there', null], ['work', null, 'there']]);
});

it('does not name customers in the task, only how many asked', function () {
    $lena = pdUser('Lena', ['crm.view', 'product.view', 'product.ideas.submit']);
    $weber = Contact::query()->create(['company_id' => $this->company->id, 'last_name' => 'Weber', 'email_normalized' => 'weber@muster.example']);
    app(Ideas::class)->ask($this->idea, $this->company->id, $weber->id, $lena);
    $this->postJson("{$this->url}/work", $this->make)->assertCreated();
    Sanctum::actingAs($this->emir, ['product:read', 'work:read']);
    $text = $this->getJson('/api/v1/tasks/'.Issue::query()->sole()->id)->assertOk()->assertJsonPath('idea.customers', 1)->getContent();
    expect($text)->not->toContain('Weber')->not->toContain('Muster');
});

it('leaves the idea as it was where the person cannot open what it became', function () {
    $this->postJson("{$this->url}/work", $this->make)->assertCreated();
    $lena = pdUser('Lena', ['product.view', 'product.manage', 'product.ideas.manage'], [$this->backend]);
    Sanctum::actingAs($lena, ['product:read', 'product:write']);
    $this->postJson("{$this->url}/work", ['title' => 'Scanning', 'plan' => true])->assertNotFound();
    expect($this->idea->refresh()->state)->toBe('new');
});
